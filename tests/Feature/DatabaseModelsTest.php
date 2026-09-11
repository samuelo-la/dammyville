<?php

use App\Models\AcademicSession;
use App\Models\EmailDelivery;
use App\Models\FeeType;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\Payment;
use App\Models\PaymentAllocation;
use App\Models\Receipt;
use App\Models\Refund;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Models\StudentEnrollment;
use App\Models\Term;
use App\Models\WebhookEvent;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

function persistModel(Model $model, array $attributes): Model
{
    $model->forceFill($attributes)->save();

    return $model;
}

function createAcademicContext(School $school, string $suffix = ''): array
{
    $academicSession = persistModel(new AcademicSession, [
        'school_id' => $school->id,
        'name' => "2026/2027{$suffix}",
        'start_date' => '2026-09-01',
        'end_date' => '2027-07-31',
        'is_current' => true,
    ]);
    $term = persistModel(new Term, [
        'school_id' => $school->id,
        'academic_session_id' => $academicSession->id,
        'name' => "First Term{$suffix}",
        'code' => "FIRST{$suffix}",
        'sort_order' => '1',
    ]);
    $schoolClass = persistModel(new SchoolClass, [
        'school_id' => $school->id,
        'name' => "JSS 1{$suffix}",
    ]);

    return [$academicSession, $term, $schoolClass];
}

it('persists the academic and student relationships with model casts', function () {
    $school = School::create([
        'name' => 'Dammyville Private School',
        'code' => 'DMY',
    ]);
    [$academicSession, $term, $schoolClass] = createAcademicContext($school);
    $student = persistModel(new Student, [
        'school_id' => $school->id,
        'student_id' => 'DMY-STU-001',
        'admission_number' => 'ADM-001',
        'first_name' => 'Ada',
        'last_name' => 'Example',
    ]);
    $enrollment = persistModel(new StudentEnrollment, [
        'school_id' => $school->id,
        'student_id' => $student->id,
        'academic_session_id' => $academicSession->id,
        'term_id' => $term->id,
        'class_id' => $schoolClass->id,
    ]);

    expect($term->academicSession->is($academicSession))->toBeTrue()
        ->and($term->sort_order)->toBeInt()
        ->and($student->enrollments->first()->is($enrollment))->toBeTrue()
        ->and($enrollment->schoolClass->is($schoolClass))->toBeTrue()
        ->and($school->students->first()->is($student))->toBeTrue();
});

it('enforces school-scoped student identities while allowing reuse across schools', function () {
    $firstSchool = School::create(['name' => 'First School', 'code' => 'ONE']);
    $secondSchool = School::create(['name' => 'Second School', 'code' => 'TWO']);

    persistModel(new Student, [
        'school_id' => $firstSchool->id,
        'student_id' => 'STU-001',
        'admission_number' => 'ADM-001',
        'first_name' => 'First',
        'last_name' => 'Student',
    ]);

    expect(fn () => persistModel(new Student, [
        'school_id' => $firstSchool->id,
        'student_id' => 'STU-001',
        'admission_number' => 'ADM-002',
        'first_name' => 'Duplicate',
        'last_name' => 'Student',
    ]))->toThrow(QueryException::class);

    expect(fn () => persistModel(new Student, [
        'school_id' => $firstSchool->id,
        'student_id' => 'STU-002',
        'admission_number' => 'ADM-001',
        'first_name' => 'Duplicate',
        'last_name' => 'Student',
    ]))->toThrow(QueryException::class);

    $secondStudent = persistModel(new Student, [
        'school_id' => $secondSchool->id,
        'student_id' => 'STU-001',
        'admission_number' => 'ADM-001',
        'first_name' => 'Second',
        'last_name' => 'Student',
    ]);

    expect($secondStudent->exists)->toBeTrue();
});

it('connects financial records through allocations and related operational records', function () {
    $school = School::create(['name' => 'Financial School', 'code' => 'FIN']);
    [$academicSession, $term, $schoolClass] = createAcademicContext($school, '-FIN');
    $student = persistModel(new Student, [
        'school_id' => $school->id,
        'student_id' => 'FIN-STU-001',
        'admission_number' => 'FIN-ADM-001',
        'first_name' => 'Finance',
        'last_name' => 'Student',
    ]);
    $enrollment = persistModel(new StudentEnrollment, [
        'school_id' => $school->id,
        'student_id' => $student->id,
        'academic_session_id' => $academicSession->id,
        'term_id' => $term->id,
        'class_id' => $schoolClass->id,
    ]);
    $feeType = persistModel(new FeeType, [
        'school_id' => $school->id,
        'name' => 'Tuition',
        'code' => 'TUITION',
        'is_active' => true,
    ]);
    $invoice = persistModel(new Invoice, [
        'school_id' => $school->id,
        'student_id' => $student->id,
        'student_enrollment_id' => $enrollment->id,
        'academic_session_id' => $academicSession->id,
        'term_id' => $term->id,
        'invoice_number' => 'FIN-INV-001',
        'total_amount' => '50000.00',
        'balance' => '50000.00',
    ]);
    $invoiceItem = persistModel(new InvoiceItem, [
        'school_id' => $school->id,
        'invoice_id' => $invoice->id,
        'fee_type_id' => $feeType->id,
        'description' => 'Tuition',
        'quantity' => '1.00',
        'unit_amount' => '50000.00',
        'total_amount' => '50000.00',
        'balance' => '50000.00',
    ]);
    $payment = persistModel(new Payment, [
        'school_id' => $school->id,
        'invoice_id' => $invoice->id,
        'student_id' => $student->id,
        'payment_reference' => 'FIN-PAY-001',
        'paystack_reference' => 'FIN-PAYSTACK-001',
        'amount' => '50000.00',
        'payment_source' => 'PAYSTACK',
        'status' => 'SUCCESS',
        'metadata' => ['channel' => 'card'],
    ]);
    $allocation = persistModel(new PaymentAllocation, [
        'school_id' => $school->id,
        'payment_id' => $payment->id,
        'invoice_item_id' => $invoiceItem->id,
        'amount' => '50000.00',
    ]);
    $receipt = persistModel(new Receipt, [
        'school_id' => $school->id,
        'payment_id' => $payment->id,
        'invoice_id' => $invoice->id,
        'receipt_number' => 'FIN-REC-001',
        'snapshot' => ['student_id' => 'FIN-STU-001', 'amount' => '50000.00'],
    ]);
    $webhook = persistModel(new WebhookEvent, [
        'school_id' => $school->id,
        'payment_id' => $payment->id,
        'event_name' => 'charge.success',
        'paystack_reference' => $payment->paystack_reference,
        'signature_verified' => true,
        'payload' => ['event' => 'charge.success'],
    ]);
    $emailDelivery = persistModel(new EmailDelivery, [
        'school_id' => $school->id,
        'payment_id' => $payment->id,
        'receipt_id' => $receipt->id,
        'recipient_email' => 'parent@example.test',
        'email_type' => 'receipt',
        'attempts' => '2',
    ]);
    $refund = persistModel(new Refund, [
        'payment_id' => $payment->id,
        'paystack_refund_reference' => 'FIN-REF-001',
        'amount' => '50000.00',
        'status' => 'PENDING',
        'metadata' => ['reason' => 'duplicate'],
    ]);

    expect($invoice->paymentAllocations->first()->is($allocation))->toBeTrue()
        ->and($allocation->payment->is($payment))->toBeTrue()
        ->and($allocation->invoiceItem->is($invoiceItem))->toBeTrue()
        ->and($payment->receipt->is($receipt))->toBeTrue()
        ->and($payment->webhookEvents->first()->is($webhook))->toBeTrue()
        ->and($payment->emailDeliveries->first()->is($emailDelivery))->toBeTrue()
        ->and($payment->refunds->first()->is($refund))->toBeTrue()
        ->and($payment->metadata)->toBe(['channel' => 'card'])
        ->and($receipt->snapshot)->toBe(['student_id' => 'FIN-STU-001', 'amount' => '50000.00'])
        ->and($webhook->signature_verified)->toBeTrue()
        ->and($webhook->payload)->toBe(['event' => 'charge.success'])
        ->and($emailDelivery->attempts)->toBeInt();
});

it('enforces globally unique payment references and receipt numbers', function () {
    $school = School::create(['name' => 'Unique School', 'code' => 'UNQ']);
    [$academicSession, $term, $schoolClass] = createAcademicContext($school, '-UNQ');
    $student = persistModel(new Student, [
        'school_id' => $school->id,
        'student_id' => 'UNQ-STU-001',
        'admission_number' => 'UNQ-ADM-001',
        'first_name' => 'Unique',
        'last_name' => 'Student',
    ]);
    $enrollment = persistModel(new StudentEnrollment, [
        'school_id' => $school->id,
        'student_id' => $student->id,
        'academic_session_id' => $academicSession->id,
        'term_id' => $term->id,
        'class_id' => $schoolClass->id,
    ]);
    $invoice = persistModel(new Invoice, [
        'school_id' => $school->id,
        'student_id' => $student->id,
        'student_enrollment_id' => $enrollment->id,
        'academic_session_id' => $academicSession->id,
        'term_id' => $term->id,
        'invoice_number' => 'UNQ-INV-001',
    ]);
    $paymentAttributes = [
        'school_id' => $school->id,
        'invoice_id' => $invoice->id,
        'student_id' => $student->id,
        'payment_reference' => 'UNQ-PAY-001',
        'paystack_reference' => 'UNQ-PAYSTACK-001',
        'amount' => '1.00',
        'payment_source' => 'PAYSTACK',
    ];
    $firstPayment = persistModel(new Payment, $paymentAttributes);

    expect(fn () => persistModel(new Payment, $paymentAttributes + [
        'payment_reference' => 'UNQ-PAY-002',
        'paystack_reference' => 'UNQ-PAYSTACK-001',
    ]))->toThrow(QueryException::class);

    persistModel(new Receipt, [
        'school_id' => $school->id,
        'payment_id' => $firstPayment->id,
        'invoice_id' => $invoice->id,
        'receipt_number' => 'UNQ-REC-001',
        'snapshot' => [],
    ]);

    $secondPayment = persistModel(new Payment, array_merge($paymentAttributes, [
        'payment_reference' => 'UNQ-PAY-002',
        'paystack_reference' => 'UNQ-PAYSTACK-002',
    ]));

    expect(fn () => persistModel(new Receipt, [
        'school_id' => $school->id,
        'payment_id' => $secondPayment->id,
        'invoice_id' => $invoice->id,
        'receipt_number' => 'UNQ-REC-001',
        'snapshot' => [],
    ]))->toThrow(QueryException::class);

    expect(fn () => persistModel(new Receipt, [
        'school_id' => $school->id,
        'payment_id' => $firstPayment->id,
        'invoice_id' => $invoice->id,
        'receipt_number' => 'UNQ-REC-002',
        'snapshot' => [],
    ]))->toThrow(QueryException::class);
});

it('does not mass assign protected tenancy and financial attributes', function () {
    $payment = new Payment;

    $payment->fill([
        'school_id' => 99,
        'status' => 'SUCCESS',
        'amount' => '100.00',
        'parent_email' => 'parent@example.test',
    ]);

    expect($payment->school_id)->toBeNull()
        ->and($payment->status)->toBeNull()
        ->and($payment->amount)->toBeNull()
        ->and($payment->parent_email)->toBe('parent@example.test');
});
