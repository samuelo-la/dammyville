<?php

use App\Models\Invoice;
use App\Models\School;
use App\Models\User;
use App\Services\AcademicSessionService;
use App\Services\FeeStructureService;
use App\Services\FeeTypeService;
use App\Services\InvoiceGenerationService;
use App\Services\SchoolClassService;
use App\Services\StudentEnrollmentService;
use App\Services\StudentService;
use App\Services\TermService;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

/*
 * Writes here deliberately bypass the services and models (query builder only)
 * to prove the database itself rejects impossible financial states.
 */
uses(RefreshDatabase::class);

/**
 * A ₦1,000.00 UNPAID invoice with a single ₦1,000.00 item.
 */
function constraintInvoice(): Invoice
{
    $school = School::create(['name' => 'Constraint School', 'code' => 'CK']);
    $admin = User::factory()->make();
    $admin->forceFill(['school_id' => $school->id, 'role' => User::ROLE_SCHOOL_ADMIN])->save();
    $admin->refresh();

    $session = app(AcademicSessionService::class)->create($admin, [
        'name' => '2026/2027',
        'start_date' => '2026-09-01',
        'end_date' => '2027-07-31',
    ]);
    $term = app(TermService::class)->create($admin, $session, [
        'name' => 'First Term',
        'code' => 'FIRST',
        'sort_order' => 1,
    ]);
    $schoolClass = app(SchoolClassService::class)->create($admin, ['name' => 'JSS 1']);
    $student = app(StudentService::class)->create($admin, [
        'student_id' => 'CK-STU-001',
        'admission_number' => 'CK-ADM-001',
        'first_name' => 'Ada',
        'last_name' => 'Student',
    ]);
    $enrollment = app(StudentEnrollmentService::class)->enroll($admin, $student, $session, $term, $schoolClass);
    $feeType = app(FeeTypeService::class)->create($admin, ['name' => 'Tuition', 'code' => 'TUITION']);
    app(FeeStructureService::class)->create(
        $admin,
        $schoolClass,
        $session,
        $term,
        $feeType,
        ['amount' => '1000.00', 'is_required' => true],
    );

    return app(InvoiceGenerationService::class)->generate($admin, $enrollment);
}

/**
 * @param  array<string, mixed>  $overrides
 */
function constraintPaymentRow(Invoice $invoice, array $overrides = []): array
{
    return array_merge([
        'school_id' => $invoice->school_id,
        'invoice_id' => $invoice->id,
        'student_id' => $invoice->student_id,
        'payment_reference' => 'CK-PAY-'.uniqid(),
        'amount' => '400.00',
        'payment_source' => 'PAYSTACK',
        'created_at' => now(),
        'updated_at' => now(),
    ], $overrides);
}

function assertViolatesCheck(Closure $write, string $constraint): void
{
    try {
        $write();
    } catch (QueryException $exception) {
        expect($exception->getMessage())->toContain($constraint);

        return;
    }

    test()->fail("Expected the write to violate [{$constraint}], but it succeeded.");
}

it('rejects impossible invoice states written directly to the database', function (array $changes, string $constraint) {
    $invoice = constraintInvoice();

    assertViolatesCheck(
        fn () => DB::table('invoices')->where('id', $invoice->id)->update($changes),
        $constraint,
    );

    expect(DB::table('invoices')->where('id', $invoice->id)->value('balance'))->toBe('1000.00');
})->with([
    'overpaid' => [['amount_paid' => '1500.00', 'balance' => '-500.00', 'status' => 'CANCELLED'], 'chk_invoices_paid_within_total'],
    'negative amount paid' => [['amount_paid' => '-1.00', 'balance' => '1001.00', 'status' => 'CANCELLED'], 'chk_invoices_paid_within_total'],
    'balance out of step' => [['balance' => '999.00'], 'chk_invoices_balance_matches'],
    'unknown status' => [['status' => 'REFUNDED'], 'chk_invoices_status'],
    'paid with a balance' => [['status' => 'PAID'], 'chk_invoices_status_matches_amounts'],
    'unpaid with money received' => [['amount_paid' => '100.00', 'balance' => '900.00'], 'chk_invoices_status_matches_amounts'],
    'partially paid with nothing received' => [['status' => 'PARTIALLY_PAID'], 'chk_invoices_status_matches_amounts'],
    'partially paid with nothing outstanding' => [['amount_paid' => '1000.00', 'balance' => '0.00', 'status' => 'PARTIALLY_PAID'], 'chk_invoices_status_matches_amounts'],
]);

it('rejects impossible invoice item states written directly to the database', function (array $changes, string $constraint) {
    $item = constraintInvoice()->items->firstOrFail();

    assertViolatesCheck(
        fn () => DB::table('invoice_items')->where('id', $item->id)->update($changes),
        $constraint,
    );

    expect(DB::table('invoice_items')->where('id', $item->id)->value('balance'))->toBe('1000.00');
})->with([
    'zero quantity' => [['quantity' => '0.00', 'total_amount' => '0.00', 'balance' => '0.00'], 'chk_invoice_items_quantity_positive'],
    'negative unit amount' => [['quantity' => '0.01', 'unit_amount' => '-0.01', 'total_amount' => '0.00', 'balance' => '0.00'], 'chk_invoice_items_amounts_non_negative'],
    'total not quantity times unit' => [['total_amount' => '999.00', 'balance' => '999.00'], 'chk_invoice_items_total_matches'],
    'overpaid' => [['amount_paid' => '1001.00', 'balance' => '-1.00'], 'chk_invoice_items_paid_within_total'],
    'balance out of step' => [['balance' => '1.00'], 'chk_invoice_items_balance_matches'],
]);

it('rejects non-positive payment, allocation, and refund amounts and negative fees', function () {
    $invoice = constraintInvoice();
    $item = $invoice->items->firstOrFail();
    $paymentId = DB::table('payments')->insertGetId(constraintPaymentRow($invoice));

    assertViolatesCheck(
        fn () => DB::table('payments')->insert(constraintPaymentRow($invoice, ['amount' => '0.00'])),
        'chk_payments_amount_positive',
    );
    assertViolatesCheck(
        fn () => DB::table('payment_allocations')->insert([
            'school_id' => $invoice->school_id,
            'payment_id' => $paymentId,
            'invoice_item_id' => $item->id,
            'amount' => '0.00',
        ]),
        'chk_payment_allocations_amount_positive',
    );
    assertViolatesCheck(
        fn () => DB::table('refunds')->insert(['payment_id' => $paymentId, 'amount' => '-5.00']),
        'chk_refunds_amount_positive',
    );
    assertViolatesCheck(
        fn () => DB::table('fee_structures')->update(['amount' => '-1.00']),
        'chk_fee_structures_amount_non_negative',
    );
});

it('accepts consistent partial, full, and cancelled payment states', function () {
    $invoice = constraintInvoice();
    $item = $invoice->items->firstOrFail();

    DB::table('invoice_items')->where('id', $item->id)->update(['amount_paid' => '400.00', 'balance' => '600.00']);
    DB::table('invoices')->where('id', $invoice->id)
        ->update(['amount_paid' => '400.00', 'balance' => '600.00', 'status' => 'PARTIALLY_PAID']);
    expect($invoice->fresh()->status)->toBe('PARTIALLY_PAID');

    DB::table('invoice_items')->where('id', $item->id)->update(['amount_paid' => '1000.00', 'balance' => '0.00']);
    DB::table('invoices')->where('id', $invoice->id)
        ->update(['amount_paid' => '1000.00', 'balance' => '0.00', 'status' => 'PAID']);
    expect($invoice->fresh()->status)->toBe('PAID');

    DB::table('invoices')->where('id', $invoice->id)
        ->update(['amount_paid' => '400.00', 'balance' => '600.00', 'status' => 'CANCELLED']);
    expect($invoice->fresh()->status)->toBe('CANCELLED');
});
