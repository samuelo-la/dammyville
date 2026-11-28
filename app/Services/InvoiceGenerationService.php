<?php

namespace App\Services;

use App\Models\FeeStructure;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\School;
use App\Models\StudentEnrollment;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class InvoiceGenerationService
{
    public function __construct(private readonly SchoolContext $schoolContext) {}

    /**
     * @param  array<int, int>  $optionalFeeStructureIds
     */
    public function generate(
        User $user,
        StudentEnrollment $enrollment,
        array $optionalFeeStructureIds = [],
    ): Invoice {
        $school = $this->schoolContext->schoolFor($user);

        return DB::transaction(function () use ($school, $enrollment, $optionalFeeStructureIds): Invoice {
            $lockedEnrollment = StudentEnrollment::query()
                ->whereKey($enrollment->id)
                ->lockForUpdate()
                ->firstOrFail();
            $lockedEnrollment->load(['student', 'academicSession', 'term', 'schoolClass']);
            $this->validateEnrollment($school, $lockedEnrollment);

            $existing = Invoice::query()
                ->where('school_id', $school->id)
                ->where('student_enrollment_id', $lockedEnrollment->id)
                ->where('academic_session_id', $lockedEnrollment->academic_session_id)
                ->where('term_id', $lockedEnrollment->term_id)
                ->where('status', '!=', 'CANCELLED')
                ->lockForUpdate()
                ->first();

            if ($existing !== null) {
                throw ValidationException::withMessages([
                    'invoice' => 'A non-cancelled invoice already exists for this enrollment.',
                ]);
            }

            $structures = FeeStructure::query()
                ->where('school_id', $school->id)
                ->where('class_id', $lockedEnrollment->class_id)
                ->where('academic_session_id', $lockedEnrollment->academic_session_id)
                ->where('term_id', $lockedEnrollment->term_id)
                ->with('feeType')
                ->lockForUpdate()
                ->get();

            foreach ($structures as $structure) {
                $this->schoolContext->assertSameSchool($school, $structure, $structure->feeType);
            }

            $selectedOptionalIds = array_values(array_unique(array_map('intval', $optionalFeeStructureIds)));
            $selectedOptional = $structures->whereIn('id', $selectedOptionalIds);

            if (
                $selectedOptional->count() !== count($selectedOptionalIds)
                || $selectedOptional->contains(fn (FeeStructure $structure): bool => $structure->is_required)
            ) {
                throw ValidationException::withMessages([
                    'optional_fee_structure_ids' => 'Each optional fee must apply to this enrollment.',
                ]);
            }

            $included = $structures->filter(
                fn (FeeStructure $structure): bool => $structure->is_required
                    || in_array($structure->id, $selectedOptionalIds, true),
            )->values();

            $totalCents = $included->sum(
                fn (FeeStructure $structure): int => $this->toCents((string) $structure->amount),
            );

            if ($included->isEmpty() || $totalCents <= 0) {
                throw ValidationException::withMessages([
                    'invoice' => 'No payable fees apply to this enrollment.',
                ]);
            }

            $invoice = new Invoice;
            $invoice->school_id = $school->id;
            $invoice->student_id = $lockedEnrollment->student_id;
            $invoice->student_enrollment_id = $lockedEnrollment->id;
            $invoice->academic_session_id = $lockedEnrollment->academic_session_id;
            $invoice->term_id = $lockedEnrollment->term_id;
            $invoice->invoice_number = $this->uniqueInvoiceNumber($school->code);
            $invoice->currency = 'NGN';
            $invoice->total_amount = $this->formatCents($totalCents);
            $invoice->amount_paid = '0.00';
            $invoice->balance = $invoice->total_amount;
            $invoice->status = 'UNPAID';
            $invoice->issued_at = now();
            $invoice->save();

            foreach ($included as $structure) {
                $amount = $this->formatCents($this->toCents((string) $structure->amount));
                $item = new InvoiceItem;
                $item->school_id = $school->id;
                $item->invoice_id = $invoice->id;
                $item->fee_type_id = $structure->fee_type_id;
                $item->description = $structure->feeType->name;
                $item->quantity = '1.00';
                $item->unit_amount = $amount;
                $item->total_amount = $amount;
                $item->amount_paid = '0.00';
                $item->balance = $amount;
                $item->save();
            }

            return $invoice->load('items');
        });
    }

    private function validateEnrollment(School $school, StudentEnrollment $enrollment): void
    {
        $this->schoolContext->assertSameSchool(
            $school,
            $enrollment,
            $enrollment->student,
            $enrollment->academicSession,
            $enrollment->term,
            $enrollment->schoolClass,
        );

        if (
            (int) $enrollment->student->id !== (int) $enrollment->student_id
            || (int) $enrollment->schoolClass->id !== (int) $enrollment->class_id
            || (int) $enrollment->academicSession->id !== (int) $enrollment->academic_session_id
            || (int) $enrollment->term->id !== (int) $enrollment->term_id
        ) {
            throw ValidationException::withMessages([
                'enrollment' => 'The enrollment relationships are invalid.',
            ]);
        }

        if ((int) $enrollment->term->academic_session_id !== (int) $enrollment->academic_session_id) {
            throw ValidationException::withMessages([
                'enrollment' => 'The enrollment term must belong to its academic session.',
            ]);
        }
    }

    private function uniqueInvoiceNumber(string $schoolCode): string
    {
        do {
            $invoiceNumber = strtoupper($schoolCode).'-'.now()->format('Ymd').'-'.strtoupper(Str::random(8));
        } while (Invoice::query()->where('invoice_number', $invoiceNumber)->exists());

        return $invoiceNumber;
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
