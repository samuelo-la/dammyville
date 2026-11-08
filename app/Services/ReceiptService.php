<?php

namespace App\Services;

use App\Models\EmailDelivery;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\PaymentAllocation;
use App\Models\Receipt;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;
use RuntimeException;

class ReceiptService
{
    public function createForSuccessfulPayment(Payment $payment): Receipt
    {
        $sourcePayment = Payment::query()->whereKey($payment->getKey())->firstOrFail();

        return DB::transaction(function () use ($sourcePayment): Receipt {
            $invoice = Invoice::query()
                ->whereKey($sourcePayment->invoice_id)
                ->lockForUpdate()
                ->firstOrFail();
            $lockedPayment = Payment::query()
                ->whereKey($sourcePayment->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($lockedPayment->invoice_id !== $sourcePayment->invoice_id) {
                throw new LogicException('The payment invoice changed while receipt creation was in progress.');
            }

            $items = $invoice->items()
                ->lockForUpdate()
                ->orderBy('id')
                ->get();

            return $this->createForFinalizedPayment($lockedPayment, $invoice, $items);
        });
    }

    /**
     * The caller must already hold the invoice, payment, and invoice-item
     * locks inside the established finalization transaction.
     */
    public function createForFinalizedPayment(
        Payment $payment,
        Invoice $invoice,
        Collection $items,
    ): Receipt {
        if (DB::transactionLevel() < 1) {
            throw new LogicException(
                'Finalized receipt creation requires an active transaction holding invoice, payment, and invoice-item locks.',
            );
        }

        $payment->load(['school', 'invoice']);
        $invoice->load([
            'school',
            'student',
            'studentEnrollment.schoolClass',
            'academicSession',
            'term',
        ]);

        $requestedItemIds = $items->modelKeys();
        $items = $invoice->items()
            ->whereKey($requestedItemIds)
            ->with('invoice')
            ->lockForUpdate()
            ->orderBy('id')
            ->get();

        if ($items->modelKeys() !== $requestedItemIds) {
            throw new LogicException('The locked payment invoice items changed during receipt creation.');
        }

        $this->validateFinalizedPayment($payment, $invoice, $items);

        $existingReceipt = Receipt::query()
            ->where('payment_id', $payment->id)
            ->first();

        if ($existingReceipt !== null) {
            $this->createPendingEmailDeliveries($existingReceipt, $payment);

            return $existingReceipt;
        }

        $allocations = PaymentAllocation::query()
            ->where('payment_id', $payment->id)
            ->with('invoiceItem.feeType')
            ->orderBy('id')
            ->get();

        $this->validateAllocations($payment, $invoice, $items, $allocations);

        $snapshot = $this->snapshot($payment, $invoice, $allocations);
        $lastException = null;

        for ($attempt = 0; $attempt < 3; $attempt++) {
            try {
                $receipt = DB::transaction(function () use ($payment, $invoice, $snapshot): Receipt {
                    $receipt = new Receipt;
                    $receipt->school_id = $payment->school_id;
                    $receipt->payment_id = $payment->id;
                    $receipt->invoice_id = $invoice->id;
                    $receipt->receipt_number = $this->uniqueReceiptNumber();
                    $receipt->snapshot = $snapshot;
                    $receipt->generated_at = now();
                    $receipt->save();

                    return $receipt;
                });

                $this->createPendingEmailDeliveries($receipt, $payment);

                return $receipt;
            } catch (QueryException $exception) {
                $lastException = $exception;
                $constraint = $this->uniqueConstraint($exception);

                if ($constraint === 'payment_id') {
                    $existingReceipt = Receipt::query()
                        ->where('payment_id', $payment->id)
                        ->first();

                    if ($existingReceipt !== null) {
                        $this->createPendingEmailDeliveries($existingReceipt, $payment);

                        return $existingReceipt;
                    }

                    throw $exception;
                }

                if ($constraint !== 'receipt_number') {
                    throw $exception;
                }
            }
        }

        throw $lastException ?? new RuntimeException('Unable to generate a payment receipt.');
    }

    private function createPendingEmailDeliveries(Receipt $receipt, Payment $payment): void
    {
        $payment->loadMissing('school');

        $recipients = [
            EmailDelivery::TYPE_PARENT_RECEIPT => $payment->parent_email,
            EmailDelivery::TYPE_SCHOOL_RECEIPT => $payment->school?->email,
        ];

        foreach ($recipients as $emailType => $recipientEmail) {
            if (
                ! is_string($recipientEmail)
                || ! EmailDelivery::isValidRecipient($recipientEmail)
            ) {
                continue;
            }

            $normalizedRecipient = EmailDelivery::normalizeRecipient($recipientEmail);
            $deliveryKey = EmailDelivery::deliveryKey($receipt->id, $emailType, $normalizedRecipient);

            $delivery = EmailDelivery::query()
                ->where('delivery_key', $deliveryKey)
                ->first();

            if ($delivery !== null) {
                continue;
            }

            for ($attempt = 0; $attempt < 3; $attempt++) {
                try {
                    DB::transaction(function () use (
                        $deliveryKey,
                        $emailType,
                        $normalizedRecipient,
                        $payment,
                        $receipt,
                    ): void {
                        $delivery = new EmailDelivery;
                        $delivery->school_id = $payment->school_id;
                        $delivery->payment_id = $payment->id;
                        $delivery->receipt_id = $receipt->id;
                        $delivery->delivery_key = $deliveryKey;
                        $delivery->recipient_email = $normalizedRecipient;
                        $delivery->email_type = $emailType;
                        $delivery->status = EmailDelivery::STATUS_PENDING;
                        $delivery->attempts = 0;
                        $delivery->save();
                    });

                    continue 2;
                } catch (QueryException $exception) {
                    if (! $this->isDeliveryKeyConstraint($exception)) {
                        throw $exception;
                    }

                    $existingDelivery = EmailDelivery::query()
                        ->where('delivery_key', $deliveryKey)
                        ->first();

                    if ($existingDelivery !== null) {
                        continue 2;
                    }

                    if ($attempt === 2) {
                        throw $exception;
                    }
                }
            }
        }
    }

    private function isDeliveryKeyConstraint(QueryException $exception): bool
    {
        $sqlState = $exception->errorInfo[0] ?? null;
        $driverCode = $exception->errorInfo[1] ?? null;
        $message = strtolower((string) ($exception->errorInfo[2] ?? $exception->getMessage()));

        return (
            $driverCode === 1062
            || $driverCode === 2601
            || $driverCode === 2627
            || $sqlState === '23505'
            || ($driverCode === 19 && str_contains($message, 'unique constraint failed'))
        ) && (
            str_contains($message, 'email_deliveries_delivery_key_unique')
            || str_contains($message, 'email_deliveries.delivery_key')
        );
    }

    private function validateFinalizedPayment(
        Payment $payment,
        Invoice $invoice,
        Collection $items,
    ): void {
        if ($payment->status !== 'SUCCESSFUL') {
            throw new LogicException('Only successful payments can receive receipts.');
        }

        if (
            $payment->school_id !== $invoice->school_id
            || $payment->invoice_id !== $invoice->id
            || $payment->student_id !== $invoice->student_id
            || $payment->school === null
            || $payment->school->id !== $invoice->school_id
            || $payment->invoice === null
            || $payment->invoice->id !== $invoice->id
            || $payment->currency !== 'NGN'
            || $invoice->currency !== 'NGN'
            || $payment->paid_at === null
            || $payment->verified_at === null
            || $invoice->school === null
            || $invoice->school->id !== $payment->school_id
            || $invoice->student === null
            || $invoice->student->school_id !== $payment->school_id
            || $invoice->studentEnrollment === null
            || $invoice->studentEnrollment->school_id !== $payment->school_id
            || $invoice->studentEnrollment->student_id !== $payment->student_id
            || $invoice->studentEnrollment->id !== $invoice->student_enrollment_id
            || $invoice->studentEnrollment->schoolClass === null
            || $invoice->studentEnrollment->schoolClass->school_id !== $payment->school_id
            || $invoice->academicSession === null
            || $invoice->academicSession->school_id !== $payment->school_id
            || $invoice->term === null
            || $invoice->term->school_id !== $payment->school_id
            || $items->isEmpty()
        ) {
            throw new LogicException('The payment receipt relationships are invalid.');
        }

        foreach ($items as $item) {
            if (
                $item->school_id !== $payment->school_id
                || $item->invoice_id !== $invoice->id
                || $item->invoice === null
                || $item->invoice->id !== $invoice->id
            ) {
                throw new LogicException('The payment receipt item relationships are invalid.');
            }
        }
    }

    private function validateAllocations(
        Payment $payment,
        Invoice $invoice,
        Collection $items,
        Collection $allocations,
    ): void {
        $itemIds = $items->modelKeys();
        $allocatedCents = 0;

        foreach ($allocations as $allocation) {
            $item = $allocation->invoiceItem;

            if (
                $allocation->school_id !== $payment->school_id
                || $allocation->payment_id !== $payment->id
                || $allocation->amount === null
                || $item === null
                || ! in_array($item->id, $itemIds, true)
                || $item->invoice_id !== $invoice->id
                || $item->school_id !== $payment->school_id
                || $this->toCents((string) $allocation->amount) <= 0
            ) {
                throw new LogicException('The payment receipt allocations are invalid.');
            }

            $allocatedCents += $this->toCents((string) $allocation->amount);
        }

        if ($allocatedCents !== $this->toCents((string) $payment->amount)) {
            throw new LogicException('The payment receipt allocations are incomplete.');
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function snapshot(
        Payment $payment,
        Invoice $invoice,
        Collection $allocations,
    ): array {
        return [
            'school' => [
                'id' => $payment->school_id,
                'name' => $invoice->school->name,
                'code' => $invoice->school->code,
                'address' => $invoice->school->address,
                'phone' => $invoice->school->phone,
                'email' => $invoice->school->email,
                'website' => $invoice->school->website,
                'primary_color' => $invoice->school->primary_color,
                'secondary_color' => $invoice->school->secondary_color,
                'logo_reference' => null,
            ],
            'student' => [
                'id' => $payment->student_id,
                'student_id' => $invoice->student->student_id,
                'first_name' => $invoice->student->first_name,
                'last_name' => $invoice->student->last_name,
            ],
            'enrollment' => [
                'id' => $invoice->studentEnrollment->id,
                'class' => $invoice->studentEnrollment->schoolClass->name,
                'academic_session' => $invoice->academicSession->name,
                'term' => $invoice->term->name,
            ],
            'invoice' => [
                'id' => $invoice->id,
                'invoice_number' => $invoice->invoice_number,
                'currency' => $invoice->currency,
                'remaining_balance' => (string) $invoice->balance,
            ],
            'payment' => [
                'id' => $payment->id,
                'payment_reference' => $payment->payment_reference,
                'provider_reference' => $payment->provider_reference,
                'amount' => (string) $payment->amount,
                'currency' => $payment->currency,
                'payment_source' => $payment->payment_source,
                'payment_method' => $payment->payment_method,
                'paid_at' => $payment->paid_at?->toISOString(),
            ],
            'allocated_items' => $allocations->map(function (PaymentAllocation $allocation): array {
                return [
                    'invoice_item_id' => $allocation->invoice_item_id,
                    'description' => $allocation->invoiceItem->description,
                    'fee_type' => $allocation->invoiceItem->feeType?->name,
                    'amount' => (string) $allocation->amount,
                ];
            })->values()->all(),
        ];
    }

    private function uniqueReceiptNumber(): string
    {
        do {
            $receiptNumber = 'RCT-'.now()->format('Y').'-'.strtoupper(Str::random(12));
        } while (Receipt::query()->where('receipt_number', $receiptNumber)->exists());

        return $receiptNumber;
    }

    private function toCents(string $amount): int
    {
        if (preg_match('/^\d+(?:\.\d{1,2})?$/', $amount) !== 1) {
            throw new LogicException('A receipt amount is invalid.');
        }

        [$whole, $fraction] = array_pad(explode('.', $amount, 2), 2, '0');

        return ((int) $whole * 100) + (int) str_pad($fraction, 2, '0');
    }

    private function uniqueConstraint(QueryException $exception): ?string
    {
        $sqlState = $exception->errorInfo[0] ?? null;
        $driverCode = $exception->errorInfo[1] ?? null;
        $driverMessage = strtolower((string) ($exception->errorInfo[2] ?? $exception->getMessage()));

        $isUniqueViolation = $driverCode === 1062
            || $sqlState === '23505'
            || ($driverCode === 19 && str_contains($driverMessage, 'unique constraint failed'));

        if (! $isUniqueViolation) {
            return null;
        }

        if (
            str_contains($driverMessage, 'receipts_payment_id_unique')
            || str_contains($driverMessage, 'receipts.payment_id')
        ) {
            return 'payment_id';
        }

        if (
            str_contains($driverMessage, 'receipts_receipt_number_unique')
            || str_contains($driverMessage, 'receipts.receipt_number')
        ) {
            return 'receipt_number';
        }

        return 'unrelated';
    }
}
