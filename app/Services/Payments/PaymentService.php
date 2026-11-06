<?php

namespace App\Services\Payments;

use App\Contracts\PaymentGateway;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\PaymentAllocation;
use App\Models\User;
use App\Payments\PaymentInitializationRequest;
use App\Payments\PaymentInitializationResult;
use App\Payments\PaymentReconciliationEvidence;
use App\Payments\PaymentReconciliationRequest;
use App\Payments\PaymentReconciliationResult;
use App\Payments\PaymentRetryHandle;
use App\Payments\PaymentVerificationRequest;
use App\Payments\PaymentVerificationResult;
use App\Services\ReceiptService;
use App\Services\SchoolContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use LogicException;
use Throwable;

class PaymentService
{
    public function __construct(
        private readonly SchoolContext $schoolContext,
        private readonly PaymentGateway $gateway,
        private readonly ReceiptService $receiptService,
    ) {}

    public function initialize(User $user, Invoice $invoice, array $attributes, ?PaymentRetryHandle $retryHandle = null): Payment
    {
        $transactionLevel = DB::transactionLevel();

        if ($transactionLevel > 0) {
            throw new LogicException('Payment initialization cannot run inside an existing database transaction.');
        }

        $school = $this->schoolContext->currentSchool();
        $this->assertUserBelongsToSchool($user, $school->id);

        $amountCents = $this->parseAmountCents($attributes['amount'] ?? null);
        $idempotencyKey = $retryHandle === null
            ? $this->generateIdempotencyKey()
            : null;

        try {
            $payment = DB::transaction(function () use ($user, $invoice, $school, $attributes, $amountCents, $idempotencyKey, $retryHandle): Payment {
                $lockedInvoice = Invoice::query()
                    ->whereKey($invoice->id)
                    ->where('school_id', $school->id)
                    ->lockForUpdate()
                    ->firstOrFail();
                $lockedInvoice->load(['student', 'studentEnrollment', 'items']);
                $this->validateInvoice($lockedInvoice, $school->id);

                $balanceCents = $this->toCents((string) $lockedInvoice->balance);

                if ($amountCents > $balanceCents) {
                    throw ValidationException::withMessages([
                        'amount' => 'The payment amount cannot exceed the invoice balance.',
                    ]);
                }

                $hasIndeterminateAttempt = Payment::query()
                    ->where('invoice_id', $lockedInvoice->id)
                    ->where('school_id', $school->id)
                    ->where('status', 'PENDING')
                    ->lockForUpdate()
                    ->get()
                    ->contains(function (Payment $existingPayment): bool {
                        return ($existingPayment->metadata['initialization_state'] ?? null) === 'INDETERMINATE';
                    });

                if ($hasIndeterminateAttempt) {
                    throw new PaymentGatewayException(
                        'Payment initialization requires explicit provider reconciliation before creating another attempt.',
                    );
                }

                $existing = $retryHandle === null
                    ? null
                    : Payment::query()->whereKey($retryHandle->paymentId)->lockForUpdate()->first();

                if ($retryHandle !== null && (
                    $existing === null
                    || ! $retryHandle->matches($existing)
                    || $existing->invoice_id !== $lockedInvoice->id
                    || $existing->school_id !== $school->id
                    || $existing->recorded_by !== $user->id
                    || $existing->currency !== 'NGN'
                    || ! in_array($existing->status, ['PENDING'], true)
                )) {
                    throw ValidationException::withMessages([
                        'payment' => 'The payment retry handle is invalid.',
                    ]);
                }

                if ($retryHandle !== null) {
                    if ($this->toCents((string) $existing->amount) !== $amountCents) {
                        throw ValidationException::withMessages([
                            'amount' => 'The retry amount does not match the payment attempt.',
                        ]);
                    }

                    return $existing;
                }

                if ($existing !== null) {
                    if ($this->toCents((string) $existing->amount) !== $amountCents) {
                        throw ValidationException::withMessages([
                            'idempotency_key' => 'The idempotency key was already used with a different amount.',
                        ]);
                    }

                    return $existing;
                }

                $payment = new Payment;
                $payment->school_id = $school->id;
                $payment->invoice_id = $lockedInvoice->id;
                $payment->student_id = $lockedInvoice->student_id;
                $payment->payment_reference = $this->uniqueReference('PAY');
                $payment->idempotency_key = $idempotencyKey;
                $payment->currency = 'NGN';
                $payment->amount = $this->formatCents($amountCents);
                $payment->payment_source = 'FAKE';
                $payment->status = 'PENDING';
                $payment->metadata = ['retry_handle_nonce' => Str::uuid()->toString()];
                $payment->parent_email = is_string($attributes['parent_email'] ?? null)
                    ? $attributes['parent_email']
                    : null;
                $payment->parent_phone = is_string($attributes['parent_phone'] ?? null)
                    ? $attributes['parent_phone']
                    : null;
                $payment->recorded_by = $user->id;
                $payment->save();

                return $payment;
            });
        } catch (QueryException $exception) {
            if ($retryHandle === null
                && $idempotencyKey !== null
                && $this->isUniqueConstraintViolation($exception)) {
                $existing = Payment::query()
                    ->where('invoice_id', $invoice->id)
                    ->where('idempotency_key', $idempotencyKey)
                    ->first();

                if ($existing !== null && $this->toCents((string) $existing->amount) === $amountCents) {
                    return $existing;
                }
            }

            throw $exception;
        }

        if ($payment->status !== 'PENDING' || $payment->provider_reference !== null) {
            return $payment;
        }

        if (($payment->metadata['initialization_state'] ?? null) === 'INDETERMINATE') {
            throw new PaymentGatewayException(
                'Payment initialization requires explicit provider reconciliation before retrying.',
            );
        }

        try {
            $result = $this->gateway->initialize(new PaymentInitializationRequest(
                $payment->payment_reference,
                $payment->idempotency_key,
                $amountCents,
                'NGN',
            ));
        } catch (Throwable $exception) {
            $this->throwIndeterminateOutcome(
                $payment,
                'Payment initialization outcome is indeterminate.',
                $exception,
            );
        }

        if (! $this->isValidInitializationResult($result)) {
            $this->throwIndeterminateOutcome(
                $payment,
                'The payment provider returned an invalid initialization result.',
            );
        }

        if ($result->status === PaymentInitializationResult::INDETERMINATE) {
            $this->throwIndeterminateOutcome(
                $payment,
                'Payment initialization requires explicit provider reconciliation before retrying.',
                null,
                $result->providerReference,
            );
        }

        if ($result->status === PaymentInitializationResult::DEFINITIVE_FAILURE) {
            return DB::transaction(function () use ($payment): Payment {
                $lockedPayment = Payment::query()->whereKey($payment->id)->lockForUpdate()->firstOrFail();
                $lockedPayment->status = 'FAILED';
                $lockedPayment->save();

                return $lockedPayment;
            });
        }

        if (
            $result->status !== PaymentInitializationResult::SUCCESSFUL
            || $result->amountCents !== $amountCents
            || strtoupper($result->currency) !== 'NGN'
        ) {
            $this->throwIndeterminateOutcome(
                $payment,
                'The payment provider returned an invalid initialization result.',
            );
        }

        try {
            return DB::transaction(function () use ($payment, $result): Payment {
                $lockedPayment = Payment::query()->whereKey($payment->id)->lockForUpdate()->firstOrFail();

                if ($lockedPayment->provider_reference !== null) {
                    return $lockedPayment;
                }

                $lockedPayment->provider_reference = $result->providerReference;
                $lockedPayment->save();

                return $lockedPayment->refresh();
            });
        } catch (QueryException $exception) {
            $this->throwIndeterminateOutcome(
                $payment,
                'The payment provider reference could not be stored safely.',
                $exception,
            );
        }
    }

    public function issueRetryHandle(User $user, Invoice $invoice, Payment $payment): PaymentRetryHandle
    {
        $school = $this->schoolContext->currentSchool();
        $this->assertUserBelongsToSchool($user, $school->id);
        $persistedPayment = Payment::query()
            ->whereKey($payment->id)
            ->where('invoice_id', $invoice->id)
            ->where('school_id', $school->id)
            ->where('recorded_by', $user->id)
            ->where('status', 'PENDING')
            ->firstOrFail();

        if ($persistedPayment->getKey() !== $payment->getKey()
            || $persistedPayment->idempotency_key !== $payment->idempotency_key
            || $persistedPayment->provider_reference !== $payment->provider_reference) {
            throw ValidationException::withMessages([
                'payment' => 'The payment retry handle is invalid.',
            ]);
        }

        return PaymentRetryHandle::issue($persistedPayment);
    }

    public function verify(User $user, string $paymentReference): Payment
    {
        if (DB::transactionLevel() > 0) {
            throw new LogicException('Payment verification cannot run inside an existing database transaction.');
        }

        $school = $this->schoolContext->currentSchool();
        $this->assertUserBelongsToSchool($user, $school->id);

        $payment = Payment::query()
            ->where('school_id', $school->id)
            ->where('payment_reference', $paymentReference)
            ->firstOrFail();

        if ($this->isTerminalPayment($payment)) {
            return $payment;
        }

        $invoice = Invoice::query()
            ->whereKey($payment->invoice_id)
            ->where('school_id', $school->id)
            ->firstOrFail();
        $invoice->load(['student', 'studentEnrollment', 'items']);
        $this->validateInvoice($invoice, $school->id);

        if (
            $payment->student_id !== $invoice->student_id
            || ! $this->isValidProviderReference($payment->provider_reference)
        ) {
            throw ValidationException::withMessages([
                'payment' => 'The payment relationship is invalid.',
            ]);
        }

        $expectedAmountCents = $this->toCents((string) $payment->amount);
        $providerReference = $payment->provider_reference;

        try {
            $result = $this->gateway->verify(new PaymentVerificationRequest(
                $payment->payment_reference,
                $providerReference,
                $expectedAmountCents,
                'NGN',
            ));
        } catch (Throwable) {
            return DB::transaction(function () use ($paymentReference, $school, $invoice): Payment {
                Invoice::query()
                    ->whereKey($invoice->id)
                    ->where('school_id', $school->id)
                    ->lockForUpdate()
                    ->firstOrFail();

                $lockedPayment = Payment::query()
                    ->where('school_id', $school->id)
                    ->where('payment_reference', $paymentReference)
                    ->lockForUpdate()
                    ->firstOrFail();

                if ($lockedPayment->status !== 'SUCCESSFUL') {
                    $this->markVerificationRetryable($lockedPayment);
                }

                return $lockedPayment->refresh();
            });
        }

        return $this->finalizeVerifiedResult(
            $user,
            $paymentReference,
            $school->id,
            $result,
            $providerReference,
            $expectedAmountCents,
            $invoice->id,
        );
    }

    public function reconcile(User $user, string $paymentReference): Payment
    {
        if (DB::transactionLevel() > 0) {
            throw new LogicException('Payment reconciliation cannot run inside an existing database transaction.');
        }

        $school = $this->schoolContext->currentSchool();
        $this->assertUserBelongsToSchool($user, $school->id);

        $payment = Payment::query()
            ->where('school_id', $school->id)
            ->where('payment_reference', $paymentReference)
            ->firstOrFail();

        if ($this->isTerminalPayment($payment)) {
            return $payment;
        }

        $invoice = Invoice::query()
            ->whereKey($payment->invoice_id)
            ->where('school_id', $school->id)
            ->firstOrFail();
        $invoice->load(['student', 'studentEnrollment', 'items']);
        $this->validateInvoice($invoice, $school->id);

        $providerReference = $payment->provider_reference
            ?? ($payment->metadata['initialization_provider_reference'] ?? null);

        if ($providerReference !== null && ! $this->isValidProviderReference($providerReference)) {
            throw ValidationException::withMessages([
                'payment' => 'The payment relationship is invalid.',
            ]);
        }

        $expectedAmountCents = $this->toCents((string) $payment->amount);

        try {
            $result = $this->gateway->reconcile(new PaymentReconciliationRequest(
                $payment->payment_reference,
                $providerReference,
                $expectedAmountCents,
                'NGN',
            ));
        } catch (Throwable) {
            return DB::transaction(function () use ($paymentReference, $school, $invoice): Payment {
                Invoice::query()
                    ->whereKey($invoice->id)
                    ->where('school_id', $school->id)
                    ->lockForUpdate()
                    ->firstOrFail();

                $lockedPayment = Payment::query()
                    ->where('school_id', $school->id)
                    ->where('payment_reference', $paymentReference)
                    ->lockForUpdate()
                    ->firstOrFail();

                if ($lockedPayment->status !== 'SUCCESSFUL') {
                    $this->markReconciliationIndeterminate($lockedPayment);
                }

                return $lockedPayment->refresh();
            });
        }

        if (! $this->isValidReconciliationResult($result)
            || ! $this->isCorrelatedReconciliationResult($result, $paymentReference, $providerReference)) {
            return $this->markReconciliationIndeterminateByPayment(
                $paymentReference,
                $school->id,
                $invoice->id,
                $result->providerReference,
            );
        }

        if ($result->status === PaymentReconciliationResult::INDETERMINATE) {
            return $this->markReconciliationIndeterminateByPayment(
                $paymentReference,
                $school->id,
                $invoice->id,
                $result->providerReference,
            );
        }

        if ($result->status === PaymentReconciliationResult::DEFINITIVE_FAILURE) {
            return DB::transaction(function () use ($paymentReference, $school, $invoice): Payment {
                Invoice::query()
                    ->whereKey($invoice->id)
                    ->where('school_id', $school->id)
                    ->lockForUpdate()
                    ->firstOrFail();

                $lockedPayment = Payment::query()
                    ->where('school_id', $school->id)
                    ->where('payment_reference', $paymentReference)
                    ->lockForUpdate()
                    ->firstOrFail();

                if (! $this->isTerminalPayment($lockedPayment)) {
                    $lockedPayment->status = 'FAILED';
                    $lockedPayment->metadata = array_merge(
                        is_array($lockedPayment->metadata) ? $lockedPayment->metadata : [],
                        ['reconciliation_state' => 'DEFINITIVE_FAILURE'],
                    );
                    $lockedPayment->save();
                }

                return $lockedPayment->refresh();
            });
        }

        return $this->finalizeVerifiedResult(
            $user,
            $paymentReference,
            $school->id,
            PaymentVerificationResult::successful(
                (string) $result->providerReference,
                $result->amountCents,
                $result->currency,
            ),
            $providerReference,
            $expectedAmountCents,
            $invoice->id,
        );
    }

    private function finalizeVerifiedResult(
        User $user,
        string $paymentReference,
        int $schoolId,
        PaymentVerificationResult $result,
        ?string $providerReference,
        int $expectedAmountCents,
        int $invoiceId,
    ): Payment {
        return DB::transaction(function () use ($user, $paymentReference, $schoolId, $result, $providerReference, $expectedAmountCents, $invoiceId): Payment {
            $lockedInvoice = Invoice::query()
                ->whereKey($invoiceId)
                ->where('school_id', $schoolId)
                ->lockForUpdate()
                ->firstOrFail();

            $lockedPayment = Payment::query()
                ->where('school_id', $schoolId)
                ->where('payment_reference', $paymentReference)
                ->lockForUpdate()
                ->firstOrFail();

            if ($this->isTerminalPayment($lockedPayment)) {
                return $lockedPayment;
            }

            $expectedProviderReference = $providerReference ?? $result->providerReference;

            if ($lockedPayment->provider_reference === null && $expectedProviderReference !== null) {
                $lockedPayment->provider_reference = $expectedProviderReference;
                $lockedPayment->save();
            }

            if (
                $lockedPayment->invoice_id !== $lockedInvoice->id
                || $lockedPayment->student_id !== $lockedInvoice->student_id
                || $lockedPayment->provider_reference !== $expectedProviderReference
                || $this->toCents((string) $lockedPayment->amount) !== $expectedAmountCents
                || $lockedPayment->currency !== 'NGN'
                || ! $this->isValidProviderReference($lockedPayment->provider_reference)
            ) {
                throw ValidationException::withMessages([
                    'payment' => 'The payment changed while verification was in progress.',
                ]);
            }

            if (! $this->isValidVerificationResult($result)) {
                $this->markVerificationRetryable($lockedPayment);

                return $lockedPayment->refresh();
            }

            if ($result->status === 'ERROR') {
                $this->markVerificationRetryable($lockedPayment);

                return $lockedPayment->refresh();
            }

            if ($result->status !== 'SUCCESSFUL') {
                $this->markVerificationRetryable($lockedPayment);

                return $lockedPayment->refresh();
            }

            if (
                $result->providerReference !== $lockedPayment->provider_reference
                || $result->amountCents !== $this->toCents((string) $lockedPayment->amount)
                || strtoupper($result->currency) !== 'NGN'
            ) {
                $this->markVerificationRetryable($lockedPayment);

                return $lockedPayment->refresh();
            }

            $lockedInvoice->load(['student', 'studentEnrollment']);
            $items = $lockedInvoice->items()->lockForUpdate()->orderBy('id')->get();
            $lockedInvoice->setRelation('items', $items);
            $this->validateInvoice($lockedInvoice, $schoolId);

            $this->applySuccessfulPayment($user, $lockedPayment, $lockedInvoice, $items);
            $this->receiptService->createForFinalizedPayment($lockedPayment, $lockedInvoice, $items);

            return $lockedPayment->refresh();
        });
    }

    private function applySuccessfulPayment(
        User $user,
        Payment $payment,
        Invoice $invoice,
        Collection $items,
    ): void {
        if ($payment->allocations()->exists()) {
            throw ValidationException::withMessages([
                'payment' => 'The payment has already been allocated.',
            ]);
        }

        $totalCents = $this->toCents((string) $invoice->total_amount);
        $amountPaidCents = $this->toCents((string) $invoice->amount_paid);
        $balanceCents = $this->toCents((string) $invoice->balance);

        $itemTotalsCents = 0;
        $itemPaidCents = 0;
        $itemBalancesCents = 0;

        foreach ($items as $item) {
            $itemTotalCents = $this->toCents((string) $item->total_amount);
            $itemPaid = $this->toCents((string) $item->amount_paid);
            $itemBalance = $this->toCents((string) $item->balance);

            if ($itemTotalCents < 0 || $itemPaid < 0 || $itemBalance < 0 || $itemBalance !== $itemTotalCents - $itemPaid) {
                throw ValidationException::withMessages([
                    'invoice' => 'The invoice item balances are inconsistent.',
                ]);
            }

            $itemTotalsCents += $itemTotalCents;
            $itemPaidCents += $itemPaid;
            $itemBalancesCents += $itemBalance;
        }

        if (
            $totalCents < 0
            || $amountPaidCents < 0
            || $balanceCents < 0
            || $amountPaidCents + $balanceCents !== $totalCents
            || $itemTotalsCents !== $totalCents
            || $itemPaidCents !== $amountPaidCents
            || $itemBalancesCents !== $balanceCents
        ) {
            throw ValidationException::withMessages([
                'invoice' => 'The invoice balances are inconsistent.',
            ]);
        }

        $paymentCents = $this->toCents((string) $payment->amount);

        if ($paymentCents <= 0 || $paymentCents > $balanceCents) {
            throw ValidationException::withMessages([
                'payment' => 'The payment cannot be applied to the invoice balance.',
            ]);
        }

        $remainingCents = $paymentCents;

        foreach ($items as $item) {
            $itemTotalCents = $this->toCents((string) $item->total_amount);
            $itemPaidCents = $this->toCents((string) $item->amount_paid);
            $itemBalanceCents = $this->toCents((string) $item->balance);

            if (
                $itemTotalCents < 0
                || $itemPaidCents < 0
                || $itemBalanceCents < 0
                || $itemPaidCents + $itemBalanceCents !== $itemTotalCents
            ) {
                throw ValidationException::withMessages([
                    'invoice' => 'The invoice item balances are inconsistent.',
                ]);
            }

            $allocationCents = min($remainingCents, $itemBalanceCents);

            if ($allocationCents === 0) {
                continue;
            }

            $allocation = new PaymentAllocation;
            $allocation->school_id = $invoice->school_id;
            $allocation->payment_id = $payment->id;
            $allocation->invoice_item_id = $item->id;
            $allocation->amount = $this->formatCents($allocationCents);
            $allocation->save();

            $item->amount_paid = $this->formatCents($itemPaidCents + $allocationCents);
            $item->balance = $this->formatCents($itemBalanceCents - $allocationCents);
            $item->save();

            $remainingCents -= $allocationCents;
        }

        if ($remainingCents !== 0) {
            throw ValidationException::withMessages([
                'payment' => 'The payment could not be allocated without exceeding invoice items.',
            ]);
        }

        $invoice->amount_paid = $this->formatCents($amountPaidCents + $paymentCents);
        $invoice->balance = $this->formatCents($balanceCents - $paymentCents);
        $invoice->status = $invoice->balance === '0.00' ? 'PAID' : 'PARTIALLY_PAID';
        $invoice->save();

        $payment->status = 'SUCCESSFUL';
        $payment->paid_at = now();
        $payment->verified_at = now();
        $payment->verified_by = $user->id;
        $payment->save();
    }

    private function validateInvoice(Invoice $invoice, int $schoolId): void
    {
        if (
            $invoice->school_id !== $schoolId
            || $invoice->student === null
            || $invoice->student->school_id !== $schoolId
            || $invoice->student_id !== $invoice->student->id
            || $invoice->studentEnrollment === null
            || $invoice->studentEnrollment->school_id !== $schoolId
            || $invoice->studentEnrollment->student_id !== $invoice->student_id
            || $invoice->studentEnrollment->id !== $invoice->student_enrollment_id
        ) {
            throw ValidationException::withMessages([
                'invoice' => 'The invoice relationship is invalid.',
            ]);
        }

        if (in_array($invoice->status, ['PAID', 'CANCELLED'], true)) {
            throw ValidationException::withMessages([
                'invoice' => 'The invoice is not payable.',
            ]);
        }

        if ($invoice->currency !== 'NGN' || $this->toCents((string) $invoice->balance) <= 0) {
            throw ValidationException::withMessages([
                'invoice' => 'The invoice has no payable balance.',
            ]);
        }

        $totalCents = $this->toCents((string) $invoice->total_amount);
        $amountPaidCents = $this->toCents((string) $invoice->amount_paid);
        $balanceCents = $this->toCents((string) $invoice->balance);
        $itemTotalCents = 0;

        foreach ($invoice->items as $item) {
            if ($item->school_id !== $schoolId || $item->invoice_id !== $invoice->id) {
                throw ValidationException::withMessages([
                    'invoice' => 'The invoice item relationship is invalid.',
                ]);
            }

            $itemTotal = $this->toCents((string) $item->total_amount);
            $itemPaid = $this->toCents((string) $item->amount_paid);
            $itemBalance = $this->toCents((string) $item->balance);

            if ($itemTotal < 0 || $itemPaid < 0 || $itemBalance < 0 || $itemPaid + $itemBalance !== $itemTotal) {
                throw ValidationException::withMessages([
                    'invoice' => 'The invoice item balances are inconsistent.',
                ]);
            }

            $itemTotalCents += $itemTotal;
        }

        if ($itemTotalCents !== $totalCents || $amountPaidCents < 0 || $balanceCents < 0 || $amountPaidCents + $balanceCents !== $totalCents) {
            throw ValidationException::withMessages([
                'invoice' => 'The invoice balances are inconsistent.',
            ]);
        }
    }

    private function assertUserBelongsToSchool(User $user, int $schoolId): void
    {
        if ($user->school_id !== $schoolId) {
            throw new AuthorizationException('The user is not assigned to the active school.');
        }
    }

    private function parseAmountCents(mixed $amount): int
    {
        if (! is_string($amount) && ! is_int($amount)) {
            throw ValidationException::withMessages([
                'amount' => 'The payment amount must be a non-negative number with up to two decimals.',
            ]);
        }

        $amountString = (string) $amount;

        if (! preg_match('/^\d+(?:\.\d{1,2})?$/', $amountString)) {
            throw ValidationException::withMessages([
                'amount' => 'The payment amount must be a non-negative number with up to two decimals.',
            ]);
        }

        $cents = $this->toCents($amountString);

        if ($cents <= 0) {
            throw ValidationException::withMessages([
                'amount' => 'The payment amount must be greater than zero.',
            ]);
        }

        return $cents;
    }

    private function generateIdempotencyKey(): string
    {
        return 'IDEMP-'.strtoupper(Str::uuid()->toString());
    }

    private function markInitializationIndeterminate(int $paymentId, ?string $providerReference = null): void
    {
        DB::transaction(function () use ($paymentId, $providerReference): void {
            $payment = Payment::query()->whereKey($paymentId)->lockForUpdate()->firstOrFail();
            $metadata = is_array($payment->metadata) ? $payment->metadata : [];
            $metadata['initialization_state'] = 'INDETERMINATE';
            $metadata['initialization_attempts'] = ((int) ($metadata['initialization_attempts'] ?? 0)) + 1;

            if ($providerReference !== null) {
                $metadata['initialization_provider_reference'] = $providerReference;
            }

            $payment->metadata = $metadata;
            $payment->save();
        });
    }

    private function throwIndeterminateOutcome(
        Payment $payment,
        string $message,
        ?Throwable $providerException = null,
        ?string $providerReference = null,
    ): never {
        try {
            $this->markInitializationIndeterminate($payment->id, $providerReference);
        } catch (Throwable $markerException) {
            throw new PaymentGatewayException(
                'Payment initialization outcome is indeterminate and could not be recorded locally.',
                0,
                $providerException,
                $markerException,
            );
        }

        throw new PaymentGatewayException($message, 0, $providerException);
    }

    private function isValidInitializationResult(PaymentInitializationResult $result): bool
    {
        if (! in_array($result->status, [
            PaymentInitializationResult::SUCCESSFUL,
            PaymentInitializationResult::DEFINITIVE_FAILURE,
            PaymentInitializationResult::INDETERMINATE,
        ], true)
            || strtoupper($result->currency) !== 'NGN'
            || $result->amountCents < 0
            || ($result->message !== null && ! is_string($result->message))) {
            return false;
        }

        if ($result->status === PaymentInitializationResult::SUCCESSFUL) {
            return is_string($result->providerReference)
                && $result->providerReference !== ''
                && $result->amountCents > 0;
        }

        return $result->providerReference === null || $result->status === PaymentInitializationResult::INDETERMINATE;
    }

    private function markVerificationRetryable(Payment $payment): void
    {
        $metadata = is_array($payment->metadata) ? $payment->metadata : [];
        $metadata['verification_state'] = 'RETRYABLE_ERROR';
        $payment->metadata = $metadata;
        $payment->save();
    }

    private function markReconciliationIndeterminate(Payment $payment, ?string $providerReference = null): void
    {
        $metadata = is_array($payment->metadata) ? $payment->metadata : [];
        $metadata['reconciliation_state'] = 'INDETERMINATE';

        if ($providerReference !== null) {
            $metadata['reconciliation_provider_reference'] = $providerReference;
        }

        $payment->metadata = $metadata;
        $payment->save();
    }

    private function markReconciliationIndeterminateByPayment(
        string $paymentReference,
        int $schoolId,
        int $invoiceId,
        ?string $providerReference = null,
    ): Payment {
        return DB::transaction(function () use ($paymentReference, $schoolId, $invoiceId, $providerReference): Payment {
            Invoice::query()
                ->whereKey($invoiceId)
                ->where('school_id', $schoolId)
                ->lockForUpdate()
                ->firstOrFail();

            $lockedPayment = Payment::query()
                ->where('school_id', $schoolId)
                ->where('payment_reference', $paymentReference)
                ->lockForUpdate()
                ->firstOrFail();

            if ($lockedPayment->status !== 'SUCCESSFUL') {
                $this->markReconciliationIndeterminate($lockedPayment, $providerReference);
            }

            return $lockedPayment->refresh();
        });
    }

    private function isValidReconciliationResult(PaymentReconciliationResult $result): bool
    {
        if (! in_array($result->status, [
            PaymentReconciliationResult::SUCCESSFUL,
            PaymentReconciliationResult::DEFINITIVE_FAILURE,
            PaymentReconciliationResult::INDETERMINATE,
        ], true)
            || strtoupper($result->currency) !== 'NGN'
            || $result->amountCents < 0
            || ($result->message !== null && ! is_string($result->message))) {
            return false;
        }

        if ($result->status === PaymentReconciliationResult::SUCCESSFUL) {
            return is_string($result->providerReference)
                && $result->providerReference !== ''
                && $result->amountCents > 0;
        }

        if ($result->status === PaymentReconciliationResult::DEFINITIVE_FAILURE) {
            return $result->providerReference !== null
                && $result->failureEvidence instanceof PaymentReconciliationEvidence
                && $result->failureEvidence->providerReference === $result->providerReference
                && $result->failureEvidence->evidenceReference !== '';
        }

        return $result->providerReference === null || $result->status === PaymentReconciliationResult::INDETERMINATE;
    }

    private function isCorrelatedReconciliationResult(
        PaymentReconciliationResult $result,
        string $paymentReference,
        ?string $providerReference,
    ): bool {
        if ($result->paymentReference !== $paymentReference) {
            return false;
        }

        return $result->status !== PaymentReconciliationResult::DEFINITIVE_FAILURE
            || (
                $result->providerReference !== null
                && $result->providerReference === $providerReference
                && $result->failureEvidence instanceof PaymentReconciliationEvidence
                && $result->failureEvidence->providerReference === $providerReference
                && $result->failureEvidence->evidenceReference !== ''
            );
    }

    private function isTerminalPayment(Payment $payment): bool
    {
        if ($payment->status === 'SUCCESSFUL') {
            return true;
        }

        if ($payment->status !== 'FAILED' || ! is_array($payment->metadata)) {
            return false;
        }

        return ($payment->metadata['initialization_state'] ?? null) === 'DEFINITIVE_FAILURE'
            || ($payment->metadata['reconciliation_state'] ?? null) === 'DEFINITIVE_FAILURE';
    }

    private function isValidVerificationResult(PaymentVerificationResult $result): bool
    {
        if (! in_array($result->status, ['SUCCESSFUL', 'FAILED', 'ABANDONED', 'ERROR'], true)
            || strtoupper($result->currency) !== 'NGN'
            || $result->amountCents < 0
            || ($result->message !== null && ! is_string($result->message))) {
            return false;
        }

        if ($result->status === 'SUCCESSFUL') {
            return is_string($result->providerReference)
                && $result->providerReference !== ''
                && $result->amountCents > 0;
        }

        return $result->providerReference === null && $result->amountCents === 0;
    }

    private function isValidProviderReference(?string $reference): bool
    {
        return is_string($reference)
            && preg_match('/^[^\s[:cntrl:]]{1,255}$/u', $reference) === 1;
    }

    private function isUniqueConstraintViolation(QueryException $exception): bool
    {
        $sqlState = $exception->errorInfo[0] ?? null;
        $driverCode = $exception->errorInfo[1] ?? null;
        $driverMessage = strtolower((string) ($exception->errorInfo[2] ?? $exception->getMessage()));

        return $driverCode === 1062
            || $sqlState === '23505'
            || ($driverCode === 19 && str_contains($driverMessage, 'unique constraint failed'));
    }

    private function uniqueReference(string $prefix): string
    {
        do {
            $reference = $prefix.'-'.strtoupper(Str::random(24));
        } while (Payment::query()->where('payment_reference', $reference)->exists());

        return $reference;
    }

    private function toCents(string $amount): int
    {
        [$whole, $fraction] = array_pad(explode('.', $amount, 2), 2, '0');

        return ((int) $whole * 100) + (int) str_pad(substr($fraction, 0, 2), 2, '0');
    }

    private function formatCents(int $cents): string
    {
        return intdiv($cents, 100).'.'.str_pad((string) ($cents % 100), 2, '0', STR_PAD_LEFT);
    }
}
