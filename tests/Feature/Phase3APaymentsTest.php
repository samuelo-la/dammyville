<?php

use App\Contracts\PaymentGateway;
use App\Models\EmailDelivery;
use App\Models\Payment;
use App\Models\Receipt;
use App\Models\School;
use App\Models\User;
use App\Payments\PaymentInitializationRequest;
use App\Payments\PaymentInitializationResult;
use App\Payments\PaymentReconciliationEvidence;
use App\Payments\PaymentReconciliationResult;
use App\Payments\PaymentRetryHandle;
use App\Payments\PaymentVerificationResult;
use App\Services\AcademicSessionService;
use App\Services\FeeStructureService;
use App\Services\FeeTypeService;
use App\Services\InvoiceGenerationService;
use App\Services\Payments\FakePaymentGateway;
use App\Services\Payments\PaymentGatewayException;
use App\Services\Payments\PaymentService;
use App\Services\ReceiptService;
use App\Services\SchoolClassService;
use App\Services\StudentEnrollmentService;
use App\Services\StudentService;
use App\Services\TermService;
use Illuminate\Database\QueryException;
use Illuminate\Events\Dispatcher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Ramsey\Uuid\Uuid;

uses(RefreshDatabase::class);

// RefreshDatabase opens a baseline transaction before each test. Roll it back
// so payment initialization can enforce the same strict transaction guard used
// in production without a PHPUnit-specific exemption.
beforeEach(function (): void {
    DB::rollBack();
});

function phase3Context(string $code = 'P3A'): array
{
    $school = School::create(['name' => 'Phase 3A School', 'code' => $code]);
    config(['school.id' => $school->id]);

    $staff = User::factory()->make();
    $staff->forceFill(['school_id' => $school->id, 'role' => User::ROLE_SCHOOL_ADMIN])->save();
    $staff->refresh();

    $session = app(AcademicSessionService::class)->create($staff, [
        'name' => '2026/2027',
        'start_date' => '2026-09-01',
        'end_date' => '2027-07-31',
    ]);
    $term = app(TermService::class)->create($staff, $session, [
        'name' => 'First Term',
        'code' => 'FIRST',
        'sort_order' => 1,
    ]);
    $class = app(SchoolClassService::class)->create($staff, ['name' => 'JSS 1']);
    $student = app(StudentService::class)->create($staff, [
        'student_id' => 'P3A-STU-001',
        'admission_number' => 'P3A-ADM-001',
        'first_name' => 'Ada',
        'last_name' => 'Student',
    ]);
    $enrollment = app(StudentEnrollmentService::class)->enroll($staff, $student, $session, $term, $class);
    $feeType = app(FeeTypeService::class)->create($staff, [
        'name' => 'Tuition',
        'code' => 'TUITION',
    ]);
    app(FeeStructureService::class)->create($staff, $class, $session, $term, $feeType, [
        'amount' => '100.00',
        'is_required' => true,
    ]);

    $invoice = app(InvoiceGenerationService::class)->generate($staff, $enrollment);

    return [$school, $staff, $student, $invoice];
}

function phase3PaymentService(): PaymentService
{
    return app(PaymentService::class);
}

it('binds the fake gateway without external credentials', function () {
    expect(app(PaymentGateway::class))->toBeInstanceOf(FakePaymentGateway::class);
});

it('fails closed for unsupported gateway configurations', function (string $driver) {
    config(['payment.driver' => $driver]);
    app()->detectEnvironment(fn (): string => 'production');
    app()->forgetInstance(PaymentGateway::class);

    expect(fn () => app(PaymentGateway::class))
        ->toThrow(LogicException::class);

    config(['payment.driver' => 'fake']);
    app()->detectEnvironment(fn (): string => 'testing');
    app()->forgetInstance(PaymentGateway::class);
})->with(['', 'invalid', 'paystack', 'fake']);

it('fails closed when the gateway driver configuration is missing', function () {
    config()->offsetUnset('payment.driver');
    app()->detectEnvironment(fn (): string => 'production');
    app()->forgetInstance(PaymentGateway::class);

    expect(fn () => app(PaymentGateway::class))
        ->toThrow(LogicException::class);
})->after(function () {
    config(['payment.driver' => 'fake']);
    app()->detectEnvironment(fn (): string => 'testing');
    app()->forgetInstance(PaymentGateway::class);
});

it('allows the explicitly configured fake gateway in local and testing environments', function (string $environment) {
    config(['payment.driver' => 'fake']);
    app()->detectEnvironment(fn (): string => $environment);
    app()->forgetInstance(PaymentGateway::class);

    expect(app(PaymentGateway::class))->toBeInstanceOf(FakePaymentGateway::class);
})->with(['local', 'testing']);

it('initializes a server-controlled pending partial payment', function () {
    [, $staff, $student, $invoice] = phase3Context();

    $payment = phase3PaymentService()->initialize($staff, $invoice, [
        'amount' => '25.50',
        'parent_email' => 'parent@example.test',
        'parent_phone' => '08000000000',
        'school_id' => 999999,
        'status' => 'SUCCESSFUL',
        'amount_paid' => '100.00',
        'idempotency_key' => 'server-controlled-001',
    ]);

    expect($payment->status)->toBe('PENDING')
        ->and($payment->amount)->toBe('25.50')
        ->and($payment->school_id)->toBe($staff->school_id)
        ->and($payment->student_id)->toBe($student->id)
        ->and($payment->invoice_id)->toBe($invoice->id)
        ->and($payment->payment_reference)->not->toBeEmpty()
        ->and($payment->provider_reference)->toStartWith('FAKE-');
});

it('rejects invalid payment amounts and overpayments', function (mixed $amount) {
    [, $staff, , $invoice] = phase3Context();

    expect(fn () => phase3PaymentService()->initialize($staff, $invoice, ['amount' => $amount]))
        ->toThrow(ValidationException::class);
})->with([0, '0.00', '-1.00', '10.001', '100.01', 10.5]);

it('rejects payments for paid or cancelled invoices', function (string $status) {
    [, $staff, , $invoice] = phase3Context();
    $invoice->status = $status;

    if ($status === 'PAID') {
        $invoice->amount_paid = $invoice->total_amount;
        $invoice->balance = '0.00';
    }

    $invoice->save();

    expect(fn () => phase3PaymentService()->initialize($staff, $invoice, ['amount' => '10.00']))
        ->toThrow(ValidationException::class);
})->with(['PAID', 'CANCELLED']);

it('marks definitive provider initialization rejections as failed without applying funds', function () {
    [, $staff, , $invoice] = phase3Context();
    /** @var FakePaymentGateway $gateway */
    $gateway = app(PaymentGateway::class);
    $gateway->queueInitializationResult(PaymentInitializationResult::definitiveFailure('simulated provider rejection'));

    $payment = phase3PaymentService()->initialize($staff, $invoice, ['amount' => '10.00', 'idempotency_key' => 'failed-init-001']);

    expect($payment->status)->toBe('FAILED')
        ->and($invoice->fresh()->amount_paid)->toBe('0.00')
        ->and($invoice->fresh()->balance)->toBe('100.00');
});

it('leaves explicit indeterminate initialization unresolved and refuses retry', function () {
    [, $staff, , $invoice] = phase3Context('P3I');
    $service = phase3PaymentService();
    /** @var FakePaymentGateway $gateway */
    $gateway = app(PaymentGateway::class);
    $gateway->queueInitializationResult(PaymentInitializationResult::indeterminate(
        'The provider outcome could not be confirmed.',
        'FAKE-UNCONFIRMED-001',
    ));

    expect(fn () => $service->initialize($staff, $invoice, ['amount' => '10.00']))
        ->toThrow(PaymentGatewayException::class);

    $pending = Payment::query()->where('invoice_id', $invoice->id)->firstOrFail();

    expect($pending->status)->toBe('PENDING')
        ->and($pending->provider_reference)->toBeNull()
        ->and($pending->metadata['initialization_state'])->toBe('INDETERMINATE')
        ->and($pending->metadata['initialization_provider_reference'])->toBe('FAKE-UNCONFIRMED-001');

    expect(fn () => $service->initialize(
        $staff,
        $invoice,
        ['amount' => '10.00'],
        $service->issueRetryHandle($staff, $invoice, $pending),
    ))->toThrow(PaymentGatewayException::class);
});

it('reconciles an indeterminate initialization into one successful payment', function () {
    [$school, $staff, , $invoice] = phase3Context('P3R');
    $school->update(['email' => 'school@example.test']);
    $service = phase3PaymentService();
    /** @var FakePaymentGateway $gateway */
    $gateway = app(PaymentGateway::class);
    $gateway->queueInitializationResult(PaymentInitializationResult::indeterminate(
        'The provider outcome could not be confirmed.',
        'FAKE-RECONCILE-001',
    ));

    expect(fn () => $service->initialize($staff, $invoice, [
        'amount' => '25.00',
        'parent_email' => 'parent@example.test',
    ]))
        ->toThrow(PaymentGatewayException::class);

    $payment = Payment::query()->where('invoice_id', $invoice->id)->firstOrFail();
    $gateway->queueReconciliationResult(PaymentReconciliationResult::successful(
        $payment->payment_reference,
        'FAKE-RECONCILE-001',
        2500,
        'NGN',
    ));

    $reconciled = $service->reconcile($staff, $payment->payment_reference);

    expect($reconciled->status)->toBe('SUCCESSFUL')
        ->and($invoice->fresh()->amount_paid)->toBe('25.00')
        ->and($payment->fresh()->allocations)->toHaveCount(1)
        ->and($payment->fresh()->receipt)->toBeInstanceOf(Receipt::class)
        ->and(EmailDelivery::query()->where('payment_id', $payment->id)->count())->toBe(2);
});

it('creates an immutable receipt snapshot after successful verification', function () {
    [$school, $staff, $student, $invoice] = phase3Context('P3RCP');
    $school->update(['email' => ' finance@P3.test ']);
    $payment = phase3PaymentService()->initialize($staff, $invoice, [
        'amount' => '25.00',
        'parent_email' => 'parent@example.test',
        'parent_phone' => '08000000000',
    ]);

    $reconciled = phase3PaymentService()->verify($staff, $payment->payment_reference);
    $receipt = $reconciled->fresh()->receipt;

    expect($receipt)->toBeInstanceOf(Receipt::class)
        ->and(Receipt::query()->where('payment_id', $payment->id)->count())->toBe(1)
        ->and($receipt->snapshot['school']['code'])->toBe('P3RCP')
        ->and($receipt->snapshot['student']['student_id'])->toBe($student->student_id)
        ->and($receipt->snapshot['enrollment']['class'])->toBe('JSS 1')
        ->and($receipt->snapshot['invoice']['invoice_number'])->toBe($invoice->invoice_number)
        ->and($receipt->snapshot['invoice']['remaining_balance'])->toBe('75.00')
        ->and($receipt->snapshot['payment']['amount'])->toBe('25.00')
        ->and($receipt->snapshot['payment']['payment_source'])->toBe('FAKE')
        ->and($receipt->snapshot['payment']['provider_reference'])->toBe($payment->provider_reference)
        ->and($receipt->snapshot['payment']['paid_at'])->toBe($reconciled->paid_at->toISOString())
        ->and($receipt->snapshot['allocated_items'][0]['description'])->toBe('Tuition')
        ->and($receipt->snapshot['allocated_items'][0]['amount'])->toBe('25.00')
        ->and(EmailDelivery::query()->where('receipt_id', $receipt->id)->pluck('email_type')->all())
        ->toEqualCanonicalizing([
            EmailDelivery::TYPE_PARENT_RECEIPT,
            EmailDelivery::TYPE_SCHOOL_RECEIPT,
        ])
        ->and(EmailDelivery::query()->where('receipt_id', $receipt->id)->pluck('recipient_email')->all())
        ->toEqualCanonicalizing(['parent@example.test', 'finance@p3.test']);

    $originalSnapshot = $receipt->snapshot;
    $student->first_name = 'Changed';
    $student->save();
    $invoice->invoice_number = 'CHANGED-INVOICE';
    $invoice->save();

    expect($receipt->fresh()->snapshot)->toBe($originalSnapshot);

    $receipt->snapshot = ['changed' => true];

    expect(fn () => $receipt->save())->toThrow(LogicException::class);
    expect(fn () => $receipt->delete())->toThrow(LogicException::class)
        ->and(Receipt::query()->whereKey($receipt->id)->exists())->toBeTrue();
});

it('captures historical school branding and contact data in the receipt snapshot', function () {
    [$school, $staff, , $invoice] = phase3Context('P3BRAND');
    $school->update([
        'address' => '1 School Road',
        'phone' => '+2348000000000',
        'email' => 'accounts@brand.test',
        'website' => 'https://brand.test',
        'primary_color' => '#123456',
        'secondary_color' => '#abcdef',
        'logo_path' => 'branding/current-logo.png',
    ]);
    $payment = phase3PaymentService()->initialize($staff, $invoice, ['amount' => '25.00']);

    $receipt = phase3PaymentService()->verify($staff, $payment->payment_reference)->receipt;
    $originalSchoolSnapshot = $receipt->snapshot['school'];

    $school->update([
        'name' => 'Changed School',
        'address' => '2 New Road',
        'phone' => '+2348111111111',
        'email' => 'new-accounts@brand.test',
        'website' => 'https://new-brand.test',
        'primary_color' => '#654321',
        'secondary_color' => '#fedcba',
        'logo_path' => 'branding/replaced-logo.png',
    ]);

    expect($originalSchoolSnapshot)->toMatchArray([
        'name' => 'Phase 3A School',
        'code' => 'P3BRAND',
        'address' => '1 School Road',
        'phone' => '+2348000000000',
        'email' => 'accounts@brand.test',
        'website' => 'https://brand.test',
        'primary_color' => '#123456',
        'secondary_color' => '#abcdef',
        'logo_reference' => null,
    ])->and($receipt->fresh()->snapshot['school'])->toBe($originalSchoolSnapshot)
        ->and($receipt->fresh()->snapshot['school']['logo_reference'])->toBeNull();
});

it('tracks PDF lifecycle independently while preserving receipt immutability', function () {
    [, $staff, , $invoice] = phase3Context('P3PDF');
    $payment = phase3PaymentService()->initialize($staff, $invoice, ['amount' => '25.00']);
    $receipt = phase3PaymentService()->verify($staff, $payment->payment_reference)->receipt;
    $originalSnapshot = $receipt->snapshot;
    $originalGeneratedAt = $receipt->generated_at;

    expect($receipt->pdf_status)->toBe(Receipt::PDF_STATUS_PENDING)
        ->and($receipt->pdf_attempts)->toBe(0)
        ->and($receipt->pdf_processing_started_at)->toBeNull()
        ->and($receipt->pdf_generated_at)->toBeNull()
        ->and($receipt->pdf_failure_reason)->toBeNull()
        ->and($receipt->email_status)->toBeNull()
        ->and($receipt->emailed_at)->toBeNull()
        ->and($originalGeneratedAt)->not->toBeNull();

    expect(fn () => $receipt->transitionPdfTo(Receipt::PDF_STATUS_GENERATED))
        ->toThrow(LogicException::class);

    $receipt->transitionPdfTo(Receipt::PDF_STATUS_PROCESSING);
    $receipt->save();
    $receipt = $receipt->fresh();

    expect($receipt->pdf_attempts)->toBe(1)
        ->and($receipt->pdf_processing_started_at)->not->toBeNull()
        ->and($receipt->pdf_failure_reason)->toBeNull()
        ->and($receipt->pdf_generated_at)->toBeNull();

    $receipt->transitionPdfTo(Receipt::PDF_STATUS_FAILED, failureReason: " <b>Temporary\nrenderer failure</b> ");
    $receipt->save();
    $receipt = $receipt->fresh();

    expect($receipt->pdf_processing_started_at)->toBeNull()
        ->and($receipt->pdf_failure_reason)->toBe('Temporary renderer failure')
        ->and($receipt->pdf_generated_at)->toBeNull();

    $receipt->transitionPdfTo(Receipt::PDF_STATUS_PROCESSING);
    $receipt->save();
    $receipt = $receipt->fresh();

    expect($receipt->pdf_attempts)->toBe(2)
        ->and($receipt->pdf_processing_started_at)->not->toBeNull()
        ->and($receipt->pdf_failure_reason)->toBeNull()
        ->and($receipt->pdf_generated_at)->toBeNull();

    expect(fn () => $receipt->transitionPdfTo(Receipt::PDF_STATUS_GENERATED))
        ->toThrow(LogicException::class, 'valid receipt PDF file path');

    $receipt->transitionPdfTo(
        Receipt::PDF_STATUS_GENERATED,
        filePath: 'receipts/'.$receipt->receipt_number.'.pdf',
    );
    $receipt->save();
    $receipt = $receipt->fresh();

    expect($receipt->pdf_status)->toBe(Receipt::PDF_STATUS_GENERATED)
        ->and($receipt->pdf_generated_at)->not->toBeNull()
        ->and($receipt->pdf_processing_started_at)->toBeNull()
        ->and($receipt->pdf_failure_reason)->toBeNull()
        ->and($receipt->file_path)->toBe('receipts/'.$receipt->receipt_number.'.pdf')
        ->and($receipt->snapshot)->toBe($originalSnapshot)
        ->and($receipt->generated_at)->toEqual($originalGeneratedAt);

    expect(fn () => $receipt->transitionPdfTo(Receipt::PDF_STATUS_PROCESSING))
        ->toThrow(LogicException::class);

    expect(fn () => $receipt->transitionPdfTo(
        Receipt::PDF_STATUS_GENERATED,
        filePath: 'receipts/replaced.pdf',
    ))->toThrow(LogicException::class, 'cannot be changed');

    $receipt->file_path = 'receipts/replaced.pdf';
    expect(fn () => $receipt->save())
        ->toThrow(LogicException::class, 'Generated receipt PDFs are immutable');

    $receipt = $receipt->fresh();
    $receipt->pdf_generated_at = now()->addMinute();
    expect(fn () => $receipt->save())
        ->toThrow(LogicException::class, 'Generated receipt PDFs are immutable');

    $receipt = $receipt->fresh();
    $receipt->payment_id = 0;
    $receipt->invoice_id = 0;
    $receipt->receipt_number = 'CHANGED-RECEIPT';
    $receipt->snapshot = ['changed' => true];
    expect(fn () => $receipt->save())
        ->toThrow(LogicException::class, 'Payment receipt snapshots are immutable');

    $receipt = $receipt->fresh();
    expect($receipt->payment_id)->toBe($payment->id)
        ->and($receipt->invoice_id)->toBe($invoice->id)
        ->and($receipt->receipt_number)->not->toBe('CHANGED-RECEIPT')
        ->and($receipt->snapshot)->toBe($originalSnapshot);
});

it('creates one pending parent delivery after successful verification', function () {
    [$school, $staff, , $invoice] = phase3Context('P3OUTBOX');
    $school->update(['email' => 'school@example.test']);
    $payment = phase3PaymentService()->initialize($staff, $invoice, [
        'amount' => '10.00',
        'parent_email' => ' Parent@Example.Test ',
    ]);

    phase3PaymentService()->verify($staff, $payment->payment_reference);

    $receipt = $payment->fresh()->receipt;
    $delivery = EmailDelivery::query()
        ->where('receipt_id', $receipt->id)
        ->where('email_type', EmailDelivery::TYPE_PARENT_RECEIPT)
        ->first();

    expect($delivery)->toBeInstanceOf(EmailDelivery::class)
        ->and($delivery->recipient_email)->toBe('parent@example.test')
        ->and($delivery->status)->toBe(EmailDelivery::STATUS_PENDING)
        ->and($delivery->attempts)->toBe(0)
        ->and($delivery->delivery_key)->toBe(
            EmailDelivery::deliveryKey($receipt->id, EmailDelivery::TYPE_PARENT_RECEIPT, 'parent@example.test'),
        );
});

it('generates opaque deterministic delivery keys for distinct identities', function () {
    $maximumEmail = str_repeat('a', 64).'@'
        .str_repeat('b', 63).'.'
        .str_repeat('c', 63).'.'
        .str_repeat('d', 61);

    $key = EmailDelivery::deliveryKey(10, EmailDelivery::TYPE_PARENT_RECEIPT, ' Parent@Example.Test ');

    expect($key)->toHaveLength(64)
        ->and($key)->toBe(
            EmailDelivery::deliveryKey(10, EmailDelivery::TYPE_PARENT_RECEIPT, 'parent@example.test'),
        )
        ->and($key)->not->toBe(
            EmailDelivery::deliveryKey(11, EmailDelivery::TYPE_PARENT_RECEIPT, 'parent@example.test'),
        )
        ->and($key)->not->toBe(
            EmailDelivery::deliveryKey(10, EmailDelivery::TYPE_SCHOOL_RECEIPT, 'parent@example.test'),
        )
        ->and($key)->not->toBe(
            EmailDelivery::deliveryKey(10, EmailDelivery::TYPE_PARENT_RECEIPT, 'other@example.test'),
        )
        ->and($key)->not->toContain('parent@example.test')
        ->and(EmailDelivery::deliveryKey(10, EmailDelivery::TYPE_PARENT_RECEIPT, $maximumEmail))
        ->toHaveLength(64);
});

it('stores a maximum-length valid recipient with a bounded delivery key', function () {
    [$school, $staff, , $invoice] = phase3Context('P3MAXMAIL');
    $school->update(['email' => null]);
    $maximumEmail = str_repeat('a', 64).'@'
        .str_repeat('b', 63).'.'
        .str_repeat('c', 63).'.'
        .str_repeat('d', 61);
    $payment = phase3PaymentService()->initialize($staff, $invoice, [
        'amount' => '10.00',
        'parent_email' => $maximumEmail,
    ]);

    phase3PaymentService()->verify($staff, $payment->payment_reference);

    $delivery = EmailDelivery::query()->firstOrFail();

    expect($delivery->recipient_email)->toBe($maximumEmail)
        ->and($delivery->delivery_key)->toHaveLength(64);
});

it('does not create deliveries for missing or invalid recipients', function () {
    [$school, $staff, , $invoice] = phase3Context('P3NOEMAIL');
    $school->update(['email' => 'not-an-email']);
    $payment = phase3PaymentService()->initialize($staff, $invoice, ['amount' => '10.00']);

    phase3PaymentService()->verify($staff, $payment->payment_reference);

    expect(EmailDelivery::query()->count())->toBe(0)
        ->and($payment->fresh()->receipt)->toBeInstanceOf(Receipt::class);
});

it('enforces unique delivery identity at the database level', function () {
    [$school, $staff, , $invoice] = phase3Context('P3UNQDEL');
    $payment = phase3PaymentService()->initialize($staff, $invoice, [
        'amount' => '10.00',
        'parent_email' => 'parent@example.test',
    ]);
    phase3PaymentService()->verify($staff, $payment->payment_reference);
    $delivery = EmailDelivery::query()->firstOrFail();

    expect(fn () => DB::table('email_deliveries')->insert([
        'school_id' => $school->id,
        'payment_id' => $payment->id,
        'receipt_id' => $delivery->receipt_id,
        'delivery_key' => $delivery->delivery_key,
        'recipient_email' => $delivery->recipient_email,
        'email_type' => $delivery->email_type,
        'status' => EmailDelivery::STATUS_PENDING,
        'attempts' => 0,
        'created_at' => now(),
        'updated_at' => now(),
    ]))->toThrow(QueryException::class);
});

it('does not duplicate a receipt when generation is repeated', function () {
    [, $staff, , $invoice] = phase3Context('P3RCP2');
    $payment = phase3PaymentService()->initialize($staff, $invoice, [
        'amount' => '10.00',
        'parent_email' => 'parent@example.test',
    ]);
    phase3PaymentService()->verify($staff, $payment->payment_reference);

    $receiptService = app(ReceiptService::class);
    $first = $receiptService->createForSuccessfulPayment($payment->fresh());
    $second = $receiptService->createForSuccessfulPayment($payment->fresh());

    expect($second->id)->toBe($first->id)
        ->and(Receipt::query()->where('payment_id', $payment->id)->count())->toBe(1)
        ->and(EmailDelivery::query()->where('receipt_id', $first->id)->count())->toBe(1);
});

it('keeps finalization successful after a delivery unique-key race', function () {
    [$school, $staff, , $invoice] = phase3Context('P3DELrace');
    $payment = phase3PaymentService()->initialize($staff, $invoice, [
        'amount' => '25.00',
        'parent_email' => 'parent@example.test',
    ]);
    $injected = false;
    $originalDispatcher = EmailDelivery::getEventDispatcher();
    EmailDelivery::setEventDispatcher(new Dispatcher(app()));
    EmailDelivery::creating(function (EmailDelivery $delivery) use (&$injected): void {
        if ($injected) {
            return;
        }

        $injected = true;
        DB::table('email_deliveries')->insert([
            'school_id' => $delivery->school_id,
            'payment_id' => $delivery->payment_id,
            'receipt_id' => $delivery->receipt_id,
            'delivery_key' => $delivery->delivery_key,
            'recipient_email' => $delivery->recipient_email,
            'email_type' => $delivery->email_type,
            'status' => EmailDelivery::STATUS_PENDING,
            'attempts' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    });

    try {
        $finalizedPayment = phase3PaymentService()->verify($staff, $payment->payment_reference);
    } finally {
        EmailDelivery::setEventDispatcher($originalDispatcher);
    }

    expect($injected)->toBeTrue()
        ->and($finalizedPayment->status)->toBe('SUCCESSFUL')
        ->and(EmailDelivery::query()->where('payment_id', $payment->id)->count())->toBe(1)
        ->and($payment->fresh()->receipt)->toBeInstanceOf(Receipt::class)
        ->and($invoice->fresh()->amount_paid)->toBe('25.00')
        ->and($invoice->fresh()->balance)->toBe('75.00');
});

it('does not classify unrelated unique errors as delivery-key conflicts when a matching row exists', function () {
    [, $staff, , $invoice] = phase3Context('P3DELUNREL');
    $payment = phase3PaymentService()->initialize($staff, $invoice, [
        'amount' => '10.00',
        'parent_email' => 'parent@example.test',
    ]);
    phase3PaymentService()->verify($staff, $payment->payment_reference);
    $delivery = EmailDelivery::query()->firstOrFail();
    $exception = new QueryException(
        'testing',
        'delivery insert',
        [],
        new RuntimeException('UNIQUE constraint failed: email_deliveries.receipt_id'),
    );
    $exception->errorInfo = ['23000', 19, 'UNIQUE constraint failed: email_deliveries.receipt_id'];
    $method = new ReflectionMethod(ReceiptService::class, 'isDeliveryKeyConstraint');
    $method->setAccessible(true);

    expect($delivery->delivery_key)->not->toBeEmpty()
        ->and($method->invoke(app(ReceiptService::class), $exception))->toBeFalse();
});

it('recognizes SQL Server delivery-key unique constraint codes', function (int $driverCode) {
    $exception = new QueryException(
        'testing',
        'delivery insert',
        [],
        new RuntimeException('Violation of UNIQUE KEY constraint email_deliveries_delivery_key_unique'),
    );
    $exception->errorInfo = ['23000', $driverCode, 'Violation of UNIQUE KEY constraint email_deliveries_delivery_key_unique'];
    $method = new ReflectionMethod(ReceiptService::class, 'isDeliveryKeyConstraint');
    $method->setAccessible(true);

    expect($method->invoke(app(ReceiptService::class), $exception))->toBeTrue();
})->with([
    [2601],
    [2627],
]);

it('does not classify other SQL Server unique constraints as delivery-key conflicts', function () {
    $exception = new QueryException(
        'testing',
        'delivery insert',
        [],
        new RuntimeException('Violation of UNIQUE KEY constraint email_deliveries_receipt_id_unique'),
    );
    $exception->errorInfo = ['23000', 2627, 'Violation of UNIQUE KEY constraint email_deliveries_receipt_id_unique'];
    $method = new ReflectionMethod(ReceiptService::class, 'isDeliveryKeyConstraint');
    $method->setAccessible(true);

    expect($method->invoke(app(ReceiptService::class), $exception))->toBeFalse();
});

it('requires an active transaction for internal finalized receipt creation', function () {
    [, $staff, , $invoice] = phase3Context('P3TX');
    $payment = phase3PaymentService()->initialize($staff, $invoice, ['amount' => '10.00']);
    phase3PaymentService()->verify($staff, $payment->payment_reference);
    $receiptService = app(ReceiptService::class);

    expect(fn () => $receiptService->createForFinalizedPayment(
        $payment->fresh(),
        $invoice->fresh(),
        $invoice->items,
    ))->toThrow(LogicException::class, 'requires an active transaction');
});

it('rejects a mismatched payment and invoice during receipt creation', function () {
    [, $staff, , $invoice] = phase3Context('P3MISMATCH');
    $payment = phase3PaymentService()->initialize($staff, $invoice, ['amount' => '10.00']);
    $payment->status = 'SUCCESSFUL';
    $payment->paid_at = now();
    $payment->verified_at = now();
    $payment->save();
    [, , , $otherInvoice] = phase3Context('P3MISMATCH2');

    expect(fn () => DB::transaction(function () use ($payment, $otherInvoice): void {
        app(ReceiptService::class)->createForFinalizedPayment(
            $payment->fresh(),
            $otherInvoice->fresh(),
            $otherInvoice->items,
        );
    }))->toThrow(LogicException::class, 'relationships are invalid');

    expect(Receipt::query()->where('payment_id', $payment->id)->exists())->toBeFalse();
});

it('refreshes stale preloaded relationships before building a receipt snapshot', function () {
    [, $staff, $student, $invoice] = phase3Context('P3STALE');
    $payment = phase3PaymentService()->initialize($staff, $invoice, ['amount' => '10.00']);
    phase3PaymentService()->verify($staff, $payment->payment_reference);
    $receiptService = app(ReceiptService::class);
    [, , $otherStudent, $otherInvoice] = phase3Context('P3STALE2');
    $existingReceipt = $payment->fresh()->receipt;
    Receipt::query()->whereKey($existingReceipt->id)->delete();
    $payment->setRelation('school', $otherInvoice->school);
    $payment->setRelation('invoice', $otherInvoice);
    $invoice->setRelation('school', $otherInvoice->school);
    $invoice->setRelation('student', $otherStudent);
    $invoice->setRelation('studentEnrollment', $otherInvoice->studentEnrollment);

    $receipt = DB::transaction(function () use ($payment, $invoice, $receiptService): Receipt {
        $lockedInvoice = $invoice->newQuery()->whereKey($invoice->id)->lockForUpdate()->firstOrFail();
        $lockedPayment = $payment->newQuery()->whereKey($payment->id)->lockForUpdate()->firstOrFail();
        $items = $lockedInvoice->items()->lockForUpdate()->orderBy('id')->get();

        $lockedPayment->setRelation('school', $payment->school);
        $lockedPayment->setRelation('invoice', $payment->invoice);
        $lockedInvoice->setRelation('school', $invoice->school);
        $lockedInvoice->setRelation('student', $invoice->student);
        $lockedInvoice->setRelation('studentEnrollment', $invoice->studentEnrollment);

        return $receiptService->createForFinalizedPayment($lockedPayment, $lockedInvoice, $items);
    });

    expect($receipt->snapshot['school']['code'])->toBe('P3STALE')
        ->and($receipt->snapshot['student']['student_id'])->toBe($student->student_id)
        ->and($receipt->snapshot['invoice']['invoice_number'])->toBe($invoice->invoice_number);
});

it('retries after a receipt-number unique constraint violation during insertion', function () {
    [, $staff, , $invoice] = phase3Context('P3COL');
    $service = phase3PaymentService();
    $firstPayment = $service->initialize($staff, $invoice, ['amount' => '10.00']);
    $secondPayment = $service->initialize($staff, $invoice, ['amount' => '10.00']);
    $injected = false;
    $originalDispatcher = Receipt::getEventDispatcher();
    Receipt::setEventDispatcher(new Dispatcher(app()));
    Receipt::creating(function (Receipt $receipt) use (&$injected, $firstPayment): void {
        if ($injected) {
            return;
        }

        $injected = true;
        DB::table('receipts')->insert([
            'school_id' => $receipt->school_id,
            'payment_id' => $firstPayment->id,
            'invoice_id' => $receipt->invoice_id,
            'receipt_number' => $receipt->receipt_number,
            'snapshot' => json_encode([]),
            'generated_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    });

    try {
        Str::createRandomStringsUsingSequence(['DUPLICATE123', 'UNIQUEVALUE1']);
        $secondReceipt = $service->verify($staff, $secondPayment->payment_reference)->receipt;
    } finally {
        Str::createRandomStringsUsing(null);
        Receipt::setEventDispatcher($originalDispatcher);
    }

    expect($injected)->toBeTrue()
        ->and(Receipt::query()->where('payment_id', $firstPayment->id)->exists())->toBeFalse()
        ->and(Receipt::query()
            ->where('payment_id', $secondPayment->id)
            ->count())->toBe(1)
        ->and($secondReceipt->receipt_number)->toEndWith('UNIQUEVALUE1')
        ->and($secondReceipt->receipt_number)->not->toEndWith('DUPLICATE123');
});

it('rethrows an unrelated unique receipt database error', function () {
    [, $staff, , $invoice] = phase3Context('P3UNQ');
    $service = phase3PaymentService();
    $firstPayment = $service->initialize($staff, $invoice, ['amount' => '10.00']);
    $service->verify($staff, $firstPayment->payment_reference);
    $payment = $service->initialize($staff, $invoice, ['amount' => '10.00']);
    $exception = new QueryException(
        'testing',
        'receipt insert',
        [],
        new RuntimeException('UNIQUE constraint failed: receipts.unrelated_key'),
    );
    $exception->errorInfo = ['23000', 19, 'UNIQUE constraint failed: receipts.unrelated_key'];
    $originalDispatcher = Receipt::getEventDispatcher();
    Receipt::setEventDispatcher(new Dispatcher(app()));
    Receipt::creating(function () use ($exception): void {
        throw $exception;
    });

    try {
        expect(fn () => $service->verify($staff, $payment->payment_reference))
            ->toThrow(QueryException::class);
    } finally {
        Receipt::setEventDispatcher($originalDispatcher);
    }
});

it('classifies a payment receipt unique constraint from SQLite driver evidence', function () {
    $exception = new QueryException(
        'testing',
        'receipt insert',
        [],
        new RuntimeException('UNIQUE constraint failed: receipts.payment_id'),
    );
    $exception->errorInfo = ['23000', 19, 'UNIQUE constraint failed: receipts.payment_id'];
    $method = new ReflectionMethod(ReceiptService::class, 'uniqueConstraint');
    $method->setAccessible(true);

    $constraint = $method->invoke(app(ReceiptService::class), $exception);

    expect($constraint)->toBe('payment_id');
});

it('preserves the final receipt-number database exception after retries are exhausted', function () {
    [, $staff, , $invoice] = phase3Context('P3EXH');
    $service = phase3PaymentService();
    $firstPayment = $service->initialize($staff, $invoice, ['amount' => '10.00']);
    $service->verify($staff, $firstPayment->payment_reference);
    $payment = $service->initialize($staff, $invoice, ['amount' => '10.00']);
    $exception = new QueryException(
        'testing',
        'receipt insert',
        [],
        new RuntimeException('UNIQUE constraint failed: receipts.receipt_number'),
    );
    $exception->errorInfo = ['23000', 19, 'UNIQUE constraint failed: receipts.receipt_number'];
    $originalDispatcher = Receipt::getEventDispatcher();
    Receipt::setEventDispatcher(new Dispatcher(app()));
    Receipt::creating(function () use ($exception): void {
        throw $exception;
    });

    try {
        expect(fn () => $service->verify($staff, $payment->payment_reference))
            ->toThrow(QueryException::class, 'UNIQUE constraint failed: receipts.receipt_number');
    } finally {
        Receipt::setEventDispatcher($originalDispatcher);
    }
});

it('does not create receipts for pending failed or indeterminate payments', function () {
    [, $staff, , $pendingInvoice] = phase3Context('P3PEN');
    $pending = phase3PaymentService()->initialize($staff, $pendingInvoice, ['amount' => '10.00']);

    expect(Receipt::query()->where('payment_id', $pending->id)->exists())->toBeFalse();

    [, $failedStaff, , $failedInvoice] = phase3Context('P3FAI');
    $gateway = app(PaymentGateway::class);
    $gateway->queueInitializationResult(PaymentInitializationResult::definitiveFailure('rejected'));
    $failed = phase3PaymentService()->initialize($failedStaff, $failedInvoice, ['amount' => '10.00']);

    expect(Receipt::query()->where('payment_id', $failed->id)->exists())->toBeFalse();

    [, $indeterminateStaff, , $indeterminateInvoice] = phase3Context('P3IND');
    $gateway->queueInitializationResult(PaymentInitializationResult::indeterminate('timeout'));
    expect(fn () => phase3PaymentService()->initialize($indeterminateStaff, $indeterminateInvoice, ['amount' => '10.00']))
        ->toThrow(PaymentGatewayException::class);
    $indeterminate = Payment::query()->where('invoice_id', $indeterminateInvoice->id)->firstOrFail();

    expect(Receipt::query()->where('payment_id', $indeterminate->id)->exists())->toBeFalse();
});

it('rejects receipt generation for an unrelated invoice', function () {
    [, $staff, , $invoice] = phase3Context('P3REL');
    $payment = phase3PaymentService()->initialize($staff, $invoice, ['amount' => '10.00']);
    phase3PaymentService()->verify($staff, $payment->payment_reference);
    [, , , $otherInvoice] = phase3Context('P3REL2');

    expect(fn () => app(ReceiptService::class)->createForFinalizedPayment(
        $payment->fresh(),
        $otherInvoice,
        $otherInvoice->items,
    ))->toThrow(LogicException::class);
});

it('marks an indeterminate initialization failed only after definitive reconciliation failure', function () {
    [, $staff, , $invoice] = phase3Context('P3S');
    $service = phase3PaymentService();
    /** @var FakePaymentGateway $gateway */
    $gateway = app(PaymentGateway::class);
    $gateway->queueInitializationResult(PaymentInitializationResult::indeterminate(
        'provider timeout',
        'FAKE-RECONCILE-FAILURE-001',
    ));

    expect(fn () => $service->initialize($staff, $invoice, ['amount' => '10.00']))
        ->toThrow(PaymentGatewayException::class);

    $payment = Payment::query()->where('invoice_id', $invoice->id)->firstOrFail();
    $gateway->queueReconciliationResult(PaymentReconciliationResult::definitiveFailure(
        $payment->payment_reference,
        'FAKE-RECONCILE-FAILURE-001',
        PaymentReconciliationEvidence::fromValidatedProviderResponse(
            'FAKE-RECONCILE-FAILURE-001',
            'FAKE-EVIDENCE-001',
        ),
        'No provider transaction exists.',
    ));

    $reconciled = $service->reconcile($staff, $payment->payment_reference);

    expect($reconciled->status)->toBe('FAILED')
        ->and($reconciled->metadata['reconciliation_state'])->toBe('DEFINITIVE_FAILURE')
        ->and($invoice->fresh()->amount_paid)->toBe('0.00')
        ->and($payment->fresh()->allocations)->toHaveCount(0);
});

it('does not reverse a definitive reconciliation failure with a later success', function () {
    [, $staff, , $invoice] = phase3Context('P3S2');
    $service = phase3PaymentService();
    /** @var FakePaymentGateway $gateway */
    $gateway = app(PaymentGateway::class);
    $gateway->queueInitializationResult(PaymentInitializationResult::indeterminate(
        'provider timeout',
        'FAKE-RECONCILE-FAILURE-002',
    ));

    expect(fn () => $service->initialize($staff, $invoice, ['amount' => '10.00']))
        ->toThrow(PaymentGatewayException::class);

    $payment = Payment::query()->where('invoice_id', $invoice->id)->firstOrFail();
    $providerReference = 'FAKE-RECONCILE-FAILURE-002';
    $gateway->queueReconciliationResult(PaymentReconciliationResult::definitiveFailure(
        $payment->payment_reference,
        $providerReference,
        PaymentReconciliationEvidence::fromValidatedProviderResponse($providerReference, 'FAKE-EVIDENCE-002'),
        'No provider transaction exists.',
    ));

    $failed = $service->reconcile($staff, $payment->payment_reference);
    $reconciliationCalls = 0;
    $gateway->observeReconciliation(function () use (&$reconciliationCalls): void {
        $reconciliationCalls++;
    });
    $gateway->queueReconciliationResult(PaymentReconciliationResult::successful(
        $payment->payment_reference,
        'FAKE-LATE-SUCCESS',
        1000,
        'NGN',
    ));

    $repeated = $service->reconcile($staff, $payment->payment_reference);

    expect($failed->status)->toBe('FAILED')
        ->and($repeated->status)->toBe('FAILED')
        ->and($reconciliationCalls)->toBe(0)
        ->and($invoice->fresh()->amount_paid)->toBe('0.00')
        ->and($invoice->fresh()->status)->toBe('UNPAID')
        ->and($payment->fresh()->allocations)->toHaveCount(0);
});

it('keeps a payment pending when definitive reconciliation failure is not correlated', function () {
    [, $staff, , $invoice] = phase3Context('P3S3');
    $service = phase3PaymentService();
    /** @var FakePaymentGateway $gateway */
    $gateway = app(PaymentGateway::class);
    $gateway->queueInitializationResult(PaymentInitializationResult::indeterminate('provider timeout'));

    expect(fn () => $service->initialize($staff, $invoice, ['amount' => '10.00']))
        ->toThrow(PaymentGatewayException::class);

    $payment = Payment::query()->where('invoice_id', $invoice->id)->firstOrFail();
    $gateway->queueReconciliationResult(PaymentReconciliationResult::definitiveFailure(
        $payment->payment_reference,
        'FAKE-WRONG-REFERENCE',
        PaymentReconciliationEvidence::fromValidatedProviderResponse('FAKE-WRONG-REFERENCE', 'FAKE-EVIDENCE-003'),
        'No provider transaction exists.',
    ));

    $reconciled = $service->reconcile($staff, $payment->payment_reference);

    expect($reconciled->status)->toBe('PENDING')
        ->and($reconciled->metadata['reconciliation_state'])->toBe('INDETERMINATE')
        ->and($invoice->fresh()->amount_paid)->toBe('0.00')
        ->and($payment->fresh()->allocations)->toHaveCount(0);
});

it('keeps an indeterminate payment pending when reconciliation is unavailable', function () {
    [, $staff, , $invoice] = phase3Context('P3T');
    $service = phase3PaymentService();
    /** @var FakePaymentGateway $gateway */
    $gateway = app(PaymentGateway::class);
    $gateway->queueInitializationResult(PaymentInitializationResult::indeterminate('provider timeout'));

    expect(fn () => $service->initialize($staff, $invoice, ['amount' => '10.00']))
        ->toThrow(PaymentGatewayException::class);

    $payment = Payment::query()->where('invoice_id', $invoice->id)->firstOrFail();
    $gateway->queueReconciliationException(new RuntimeException('provider unavailable'));

    $reconciled = $service->reconcile($staff, $payment->payment_reference);

    expect($reconciled->status)->toBe('PENDING')
        ->and($reconciled->metadata['reconciliation_state'])->toBe('INDETERMINATE')
        ->and($invoice->fresh()->amount_paid)->toBe('0.00');
});

it('keeps a payment pending when definitive reconciliation has no evidence', function () {
    [, $staff, , $invoice] = phase3Context('P3S4');
    $service = phase3PaymentService();
    /** @var FakePaymentGateway $gateway */
    $gateway = app(PaymentGateway::class);
    $gateway->queueInitializationResult(PaymentInitializationResult::indeterminate(
        'provider timeout',
        'FAKE-RECONCILE-FAILURE-004',
    ));

    expect(fn () => $service->initialize($staff, $invoice, ['amount' => '10.00']))
        ->toThrow(PaymentGatewayException::class);

    $payment = Payment::query()->where('invoice_id', $invoice->id)->firstOrFail();
    $gateway->queueReconciliationResult(PaymentReconciliationResult::definitiveFailure(
        $payment->payment_reference,
        'FAKE-RECONCILE-FAILURE-004',
        null,
        'No provider transaction exists.',
    ));

    $reconciled = $service->reconcile($staff, $payment->payment_reference);

    expect($reconciled->status)->toBe('PENDING')
        ->and($reconciled->metadata['reconciliation_state'])->toBe('INDETERMINATE')
        ->and($invoice->fresh()->amount_paid)->toBe('0.00');
});

it('rejects invalid definitive reconciliation evidence', function () {
    expect(fn () => PaymentReconciliationEvidence::fromValidatedProviderResponse('FAKE-REF', ''))
        ->toThrow(LogicException::class);
});

it('does not allocate twice when reconciliation is repeated', function () {
    [, $staff, , $invoice] = phase3Context('P3U');
    $service = phase3PaymentService();
    /** @var FakePaymentGateway $gateway */
    $gateway = app(PaymentGateway::class);
    $gateway->queueInitializationResult(PaymentInitializationResult::indeterminate(
        'provider timeout',
        'FAKE-RECONCILE-002',
    ));

    expect(fn () => $service->initialize($staff, $invoice, ['amount' => '10.00']))
        ->toThrow(PaymentGatewayException::class);

    $payment = Payment::query()->where('invoice_id', $invoice->id)->firstOrFail();
    $gateway->queueReconciliationResult(PaymentReconciliationResult::successful(
        $payment->payment_reference,
        'FAKE-RECONCILE-002',
        1000,
        'NGN',
    ));
    $service->reconcile($staff, $payment->payment_reference);
    $repeated = $service->reconcile($staff, $payment->payment_reference);

    expect($repeated->status)->toBe('SUCCESSFUL')
        ->and($invoice->fresh()->amount_paid)->toBe('10.00')
        ->and($payment->fresh()->allocations)->toHaveCount(1);
});

it('does not finalize reconciliation when provider identity data conflicts', function (string $providerReference, int $amountCents, string $currency) {
    [, $staff, , $invoice] = phase3Context('P3V');
    $service = phase3PaymentService();
    /** @var FakePaymentGateway $gateway */
    $gateway = app(PaymentGateway::class);
    $gateway->queueInitializationResult(PaymentInitializationResult::indeterminate(
        'provider timeout',
        'FAKE-RECONCILE-003',
    ));

    expect(fn () => $service->initialize($staff, $invoice, ['amount' => '25.00']))
        ->toThrow(PaymentGatewayException::class);

    $payment = Payment::query()->where('invoice_id', $invoice->id)->firstOrFail();
    $gateway->queueReconciliationResult(PaymentReconciliationResult::successful(
        $payment->payment_reference,
        $providerReference,
        $amountCents,
        $currency,
    ));

    $reconciled = $service->reconcile($staff, $payment->payment_reference);

    expect($reconciled->status)->toBe('PENDING')
        ->and($invoice->fresh()->amount_paid)->toBe('0.00')
        ->and($payment->fresh()->allocations)->toHaveCount(0);
})->with([
    ['FAKE-WRONG', 2500, 'NGN'],
    ['FAKE-RECONCILE-003', 2501, 'NGN'],
    ['FAKE-RECONCILE-003', 2500, 'USD'],
]);

it('rolls back reconciliation finalization after financial mutations are attempted', function () {
    [, $staff, , $invoice] = phase3Context('P3W');
    $service = phase3PaymentService();
    /** @var FakePaymentGateway $gateway */
    $gateway = app(PaymentGateway::class);
    $gateway->queueInitializationResult(PaymentInitializationResult::indeterminate(
        'provider timeout',
        'FAKE-RECONCILE-004',
    ));

    expect(fn () => $service->initialize($staff, $invoice, ['amount' => '25.00']))
        ->toThrow(PaymentGatewayException::class);

    $payment = Payment::query()->where('invoice_id', $invoice->id)->firstOrFail();
    $initialItem = $invoice->items()->firstOrFail();
    $initialItemPaid = $initialItem->amount_paid;
    $initialItemBalance = $initialItem->balance;
    $initialMetadata = $payment->metadata;
    $initialPaidAt = $payment->paid_at;
    $initialVerifiedAt = $payment->verified_at;
    Payment::updated(function (Payment $updatedPayment): void {
        if ($updatedPayment->status === 'SUCCESSFUL') {
            throw new RuntimeException('simulated post-payment mutation failure');
        }
    });
    $gateway->queueReconciliationResult(PaymentReconciliationResult::successful(
        $payment->payment_reference,
        'FAKE-RECONCILE-004',
        2500,
        'NGN',
    ));

    try {
        expect(fn () => $service->reconcile($staff, $payment->payment_reference))
            ->toThrow(RuntimeException::class);
    } finally {
        Payment::flushEventListeners();
    }

    expect($payment->fresh()->status)->toBe('PENDING')
        ->and($invoice->fresh()->amount_paid)->toBe('0.00')
        ->and($invoice->fresh()->balance)->toBe('100.00')
        ->and($invoice->fresh()->status)->toBe('UNPAID')
        ->and($payment->fresh()->provider_reference)->toBeNull()
        ->and($payment->fresh()->paid_at)->toBe($initialPaidAt)
        ->and($payment->fresh()->verified_at)->toBe($initialVerifiedAt)
        ->and($payment->fresh()->metadata)->toBe($initialMetadata)
        ->and($payment->fresh()->allocations)->toHaveCount(0)
        ->and(EmailDelivery::query()->where('payment_id', $payment->id)->count())->toBe(0)
        ->and($invoice->items()->firstOrFail()->amount_paid)->toBe($initialItemPaid)
        ->and($invoice->items()->firstOrFail()->balance)->toBe($initialItemBalance);
});

it('rolls back a receipt created during finalization when receipt persistence fails later', function () {
    [, $staff, , $invoice] = phase3Context('P3RCP3');
    $service = phase3PaymentService();
    $payment = $service->initialize($staff, $invoice, ['amount' => '25.00']);
    $originalDispatcher = Receipt::getEventDispatcher();
    Receipt::setEventDispatcher(new Dispatcher(app()));
    Receipt::created(function (): void {
        throw new RuntimeException('simulated receipt persistence failure');
    });

    try {
        expect(fn () => $service->verify($staff, $payment->payment_reference))
            ->toThrow(RuntimeException::class);
    } finally {
        Receipt::setEventDispatcher($originalDispatcher);
    }

    expect($payment->fresh()->status)->toBe('PENDING')
        ->and($payment->fresh()->allocations)->toHaveCount(0)
        ->and($payment->fresh()->receipt)->toBeNull()
        ->and(EmailDelivery::query()->where('payment_id', $payment->id)->count())->toBe(0)
        ->and($invoice->fresh()->amount_paid)->toBe('0.00')
        ->and($invoice->fresh()->balance)->toBe('100.00')
        ->and($invoice->items()->firstOrFail()->amount_paid)->toBe('0.00')
        ->and($invoice->items()->firstOrFail()->balance)->toBe('100.00');
});

it('rolls back pending delivery records when finalization fails after outbox creation', function () {
    [$school, $staff, , $invoice] = phase3Context('P3OUTBOXRB');
    $school->update(['email' => 'school@example.test']);
    $payment = phase3PaymentService()->initialize($staff, $invoice, [
        'amount' => '25.00',
        'parent_email' => 'parent@example.test',
    ]);
    $service = phase3PaymentService();
    $originalDispatcher = EmailDelivery::getEventDispatcher();
    EmailDelivery::setEventDispatcher(new Dispatcher(app()));
    EmailDelivery::created(function (): void {
        throw new RuntimeException('simulated outbox persistence failure');
    });

    try {
        expect(fn () => $service->verify($staff, $payment->payment_reference))
            ->toThrow(RuntimeException::class, 'simulated outbox persistence failure');
    } finally {
        EmailDelivery::setEventDispatcher($originalDispatcher);
    }

    expect($payment->fresh()->status)->toBe('PENDING')
        ->and($payment->fresh()->receipt)->toBeNull()
        ->and(EmailDelivery::query()->where('payment_id', $payment->id)->count())->toBe(0)
        ->and($invoice->fresh()->amount_paid)->toBe('0.00');
});

it('rejects reconciliation inside a caller-owned transaction before contacting the gateway', function () {
    [, $staff, , $invoice] = phase3Context('P3X');
    $service = phase3PaymentService();
    /** @var FakePaymentGateway $gateway */
    $gateway = app(PaymentGateway::class);
    $gateway->queueInitializationResult(PaymentInitializationResult::indeterminate('provider timeout'));

    expect(fn () => $service->initialize($staff, $invoice, ['amount' => '10.00']))
        ->toThrow(PaymentGatewayException::class);

    $payment = Payment::query()->where('invoice_id', $invoice->id)->firstOrFail();
    $reconciliationCalls = 0;
    $gateway->observeReconciliation(function () use (&$reconciliationCalls): void {
        $reconciliationCalls++;
    });

    DB::beginTransaction();

    expect(fn () => $service->reconcile($staff, $payment->payment_reference))
        ->toThrow(LogicException::class);

    DB::rollBack();

    expect($reconciliationCalls)->toBe(0)
        ->and($payment->fresh()->status)->toBe('PENDING')
        ->and(Payment::query()->where('invoice_id', $invoice->id)->count())->toBe(1);
});

it('refuses a fresh initialization while an indeterminate attempt exists', function () {
    [, $staff, , $invoice] = phase3Context('P3K');
    $service = phase3PaymentService();
    /** @var FakePaymentGateway $gateway */
    $gateway = app(PaymentGateway::class);
    $gateway->queueInitializationException(new PaymentGatewayException('provider timeout'));

    expect(fn () => $service->initialize($staff, $invoice, ['amount' => '10.00']))
        ->toThrow(PaymentGatewayException::class);

    $initialAttempt = Payment::query()->where('invoice_id', $invoice->id)->firstOrFail();
    $initializationCalls = 0;
    $gateway->observeInitialization(function () use (&$initializationCalls): void {
        $initializationCalls++;
    });

    expect(fn () => $service->initialize($staff, $invoice, ['amount' => '10.00']))
        ->toThrow(PaymentGatewayException::class);

    expect($initializationCalls)->toBe(0)
        ->and(Payment::query()->where('invoice_id', $invoice->id)->count())->toBe(1)
        ->and($initialAttempt->fresh()->metadata['initialization_state'])->toBe('INDETERMINATE');
});

it('allows a fresh initialization when no indeterminate attempt exists', function () {
    [, $staff, , $invoice] = phase3Context('P3L');
    $service = phase3PaymentService();
    /** @var FakePaymentGateway $gateway */
    $gateway = app(PaymentGateway::class);
    $initializationCalls = 0;
    $gateway->observeInitialization(function () use (&$initializationCalls): void {
        $initializationCalls++;
    });

    $first = $service->initialize($staff, $invoice, ['amount' => '10.00']);
    $second = $service->initialize($staff, $invoice, ['amount' => '10.00']);

    expect($first->id)->not->toBe($second->id)
        ->and($initializationCalls)->toBe(2)
        ->and(Payment::query()->where('invoice_id', $invoice->id)->count())->toBe(2);
});

it('does not let another invoice indeterminate attempt block a fresh attempt', function () {
    [, $staff, , $invoice] = phase3Context('P3M');
    $service = phase3PaymentService();
    $otherInvoice = $invoice->replicate();
    $otherInvoice->invoice_number = 'INV-OTHER-P3M';
    $otherInvoice->save();
    $otherItem = $invoice->items()->firstOrFail()->replicate();
    $otherItem->invoice_id = $otherInvoice->id;
    $otherItem->save();
    /** @var FakePaymentGateway $gateway */
    $gateway = app(PaymentGateway::class);
    $gateway->queueInitializationResult(PaymentInitializationResult::indeterminate('provider timeout'));

    expect(fn () => $service->initialize($staff, $otherInvoice, ['amount' => '10.00']))
        ->toThrow(PaymentGatewayException::class);

    $payment = $service->initialize($staff, $invoice, ['amount' => '10.00']);

    expect($payment->invoice_id)->toBe($invoice->id)
        ->and(Payment::query()->where('invoice_id', $invoice->id)->count())->toBe(1)
        ->and(Payment::query()->where('invoice_id', $otherInvoice->id)->count())->toBe(1);
});

it('rejects initialization inside a level-one application transaction', function () {
    [, $staff, , $invoice] = phase3Context('P3N');
    $service = phase3PaymentService();
    /** @var FakePaymentGateway $gateway */
    $gateway = app(PaymentGateway::class);
    $initializationCalls = 0;
    $gateway->observeInitialization(function () use (&$initializationCalls): void {
        $initializationCalls++;
    });

    DB::beginTransaction();

    try {
        expect(fn () => $service->initialize($staff, $invoice, ['amount' => '10.00']))
            ->toThrow(LogicException::class);
    } finally {
        DB::rollBack();
    }

    expect($initializationCalls)->toBe(0)
        ->and(Payment::query()->where('invoice_id', $invoice->id)->count())->toBe(0);
});

it('rejects initialization in the test harness without a transaction exemption', function () {
    [, $staff, , $invoice] = phase3Context('P3P');
    $service = phase3PaymentService();
    /** @var FakePaymentGateway $gateway */
    $gateway = app(PaymentGateway::class);
    $initializationCalls = 0;
    $gateway->observeInitialization(function () use (&$initializationCalls): void {
        $initializationCalls++;
    });
    DB::beginTransaction();

    try {
        expect(fn () => $service->initialize($staff, $invoice, ['amount' => '10.00']))
            ->toThrow(LogicException::class);
    } finally {
        DB::rollBack();
    }

    expect($initializationCalls)->toBe(0)
        ->and(Payment::query()->where('invoice_id', $invoice->id)->count())->toBe(0);
});

it('preserves the provider failure when indeterminate state persistence fails', function () {
    [, $staff, , $invoice] = phase3Context('P3O');
    $service = phase3PaymentService();
    /** @var FakePaymentGateway $gateway */
    $gateway = app(PaymentGateway::class);
    $providerFailure = new PaymentGatewayException('provider timeout');
    $gateway->queueInitializationException($providerFailure);
    $gateway->observeInitialization(function (PaymentInitializationRequest $request): void {
        Payment::query()
            ->where('payment_reference', $request->paymentReference)
            ->delete();
    });

    expect(fn () => $service->initialize($staff, $invoice, ['amount' => '10.00']))
        ->toThrow(fn (PaymentGatewayException $exception): bool => $exception->getMessage() === 'Payment initialization outcome is indeterminate and could not be recorded locally.'
            && $exception->getPrevious() === $providerFailure
        );
});

it('reports marker persistence failure for an explicit indeterminate result', function () {
    [, $staff, , $invoice] = phase3Context('P3Q');
    $service = phase3PaymentService();
    /** @var FakePaymentGateway $gateway */
    $gateway = app(PaymentGateway::class);
    $gateway->queueInitializationResult(PaymentInitializationResult::indeterminate('provider timeout'));
    $gateway->observeInitialization(function (PaymentInitializationRequest $request): void {
        Payment::query()
            ->where('payment_reference', $request->paymentReference)
            ->delete();
    });

    expect(fn () => $service->initialize($staff, $invoice, ['amount' => '10.00']))
        ->toThrow(fn (PaymentGatewayException $exception): bool => $exception->markerPersistenceFailure !== null
            && $exception->getPrevious() === null);
});

it('reports marker persistence failure for a malformed result', function () {
    [, $staff, , $invoice] = phase3Context('P3R');
    $service = phase3PaymentService();
    /** @var FakePaymentGateway $gateway */
    $gateway = app(PaymentGateway::class);
    $gateway->queueInitializationResult(PaymentInitializationResult::successful('FAKE-MALFORMED', 9999, 'USD'));
    $gateway->observeInitialization(function (PaymentInitializationRequest $request): void {
        Payment::query()
            ->where('payment_reference', $request->paymentReference)
            ->delete();
    });

    expect(fn () => $service->initialize($staff, $invoice, ['amount' => '10.00']))
        ->toThrow(fn (PaymentGatewayException $exception): bool => $exception->markerPersistenceFailure !== null
            && $exception->getPrevious() === null);
});

it('rejects contradictory initialization results before they reach the service', function () {
    expect(fn () => PaymentInitializationResult::successful('', 1000, 'NGN'))
        ->toThrow(LogicException::class);

    expect(fn () => PaymentInitializationResult::successful('FAKE-VALID', 0, 'NGN'))
        ->toThrow(LogicException::class);
});

it('marks malformed initialization results as indeterminate without applying funds', function () {
    [, $staff, , $invoice] = phase3Context('P3J');
    $service = phase3PaymentService();
    /** @var FakePaymentGateway $gateway */
    $gateway = app(PaymentGateway::class);
    $gateway->queueInitializationResult(PaymentInitializationResult::successful(
        'FAKE-MALFORMED-AMOUNT',
        9999,
        'USD',
    ));

    expect(fn () => $service->initialize($staff, $invoice, ['amount' => '10.00']))
        ->toThrow(PaymentGatewayException::class);

    $payment = Payment::query()->where('invoice_id', $invoice->id)->firstOrFail();

    expect($payment->status)->toBe('PENDING')
        ->and($payment->provider_reference)->toBeNull()
        ->and($payment->metadata['initialization_state'])->toBe('INDETERMINATE')
        ->and($invoice->fresh()->amount_paid)->toBe('0.00');
});

it('reuses an initialization attempt through its server-issued payment handle', function () {
    [, $staff, , $invoice] = phase3Context('P3E');
    $service = phase3PaymentService();

    $first = $service->initialize($staff, $invoice, [
        'amount' => '10.00',
    ]);
    $second = $service->initialize($staff, $invoice, [
        'amount' => '10.00',
        'status' => 'SUCCESSFUL',
        'balance' => '0.00',
    ], $service->issueRetryHandle($staff, $invoice, $first));

    expect($second->id)->toBe($first->id)
        ->and(Payment::query()->where('invoice_id', $invoice->id)->count())->toBe(1);
});

it('rethrows retry-handle database exceptions without looking up a nullable key', function () {
    [, $staff, , $invoice] = phase3Context('P3T');
    $service = phase3PaymentService();
    $payment = $service->initialize($staff, $invoice, ['amount' => '10.00']);
    $handle = $service->issueRetryHandle($staff, $invoice, $payment);
    $unrelated = $payment->replicate();
    $unrelated->payment_reference = 'PAY-NULL-'.Str::random(24);
    $unrelated->idempotency_key = null;
    $unrelated->provider_reference = null;
    $unrelated->metadata = ['retry_handle_nonce' => Str::uuid()->toString()];
    $unrelated->save();
    $exception = new QueryException(
        'testing',
        'payment insert',
        [],
        new RuntimeException('unrelated database failure'),
    );

    DB::partialMock()
        ->shouldReceive('transactionLevel')
        ->andReturn(0);
    DB::partialMock()
        ->shouldReceive('transaction')
        ->once()
        ->andThrow($exception);

    expect(fn () => $service->initialize($staff, $invoice, ['amount' => '10.00'], $handle))
        ->toThrow(QueryException::class);

    expect($unrelated->fresh()->id)->not->toBeNull();
});

it('recovers only the matching payment after a genuine unique-key conflict', function () {
    [, $staff, , $invoice] = phase3Context('P3U');
    $service = phase3PaymentService();
    $first = $service->initialize($staff, $invoice, ['amount' => '10.00']);
    $idempotencyUuid = Uuid::fromString((string) Str::after($first->idempotency_key, 'IDEMP-'));
    Str::createUuidsUsingSequence([
        $idempotencyUuid,
        Uuid::uuid4(),
    ]);

    try {
        $recovered = $service->initialize($staff, $invoice, ['amount' => '10.00']);
    } finally {
        Str::createUuidsUsing(null);
    }

    expect($recovered->id)->toBe($first->id)
        ->and(Payment::query()->where('invoice_id', $invoice->id)->count())->toBe(1);
});

it('rethrows unrelated initialization database errors instead of returning an existing payment', function () {
    [, $staff, , $invoice] = phase3Context('P3V');
    $service = phase3PaymentService();
    $existing = $service->initialize($staff, $invoice, ['amount' => '10.00']);
    $intendedUuid = Uuid::fromString('11111111-1111-4111-8111-111111111111');
    $intendedKey = 'IDEMP-'.strtoupper($intendedUuid->toString());
    $existing->idempotency_key = $intendedKey;
    $existing->save();
    $exception = new QueryException(
        'testing',
        'payment insert',
        [],
        new RuntimeException('unrelated database failure'),
    );

    Str::createUuidsUsingSequence([$intendedUuid]);

    try {
        DB::partialMock()
            ->shouldReceive('transactionLevel')
            ->andReturn(0);
        DB::partialMock()
            ->shouldReceive('transaction')
            ->once()
            ->andThrow($exception);

        expect(fn () => $service->initialize($staff, $invoice, ['amount' => '10.00']))
            ->toThrow(QueryException::class);
    } finally {
        Str::createUuidsUsing(null);
    }

    expect($existing->fresh()->id)->not->toBeNull()
        ->and($existing->fresh()->idempotency_key)->toBe($intendedKey)
        ->and(Payment::query()->where('invoice_id', $invoice->id)->count())->toBe(1);
});

it('does not recover a payment for a non-unique MySQL integrity error', function () {
    [, $staff, , $invoice] = phase3Context('P3W');
    $service = phase3PaymentService();
    $existing = $service->initialize($staff, $invoice, ['amount' => '10.00']);
    $intendedUuid = Uuid::fromString('22222222-2222-4222-8222-222222222222');
    $existing->idempotency_key = 'IDEMP-'.strtoupper($intendedUuid->toString());
    $existing->save();
    $previous = new PDOException('Cannot add or update a child row');
    $previous->errorInfo = ['23000', 1452, 'Cannot add or update a child row'];
    $exception = new QueryException('testing', 'payment insert', [], $previous);

    Str::createUuidsUsingSequence([$intendedUuid]);

    try {
        DB::partialMock()
            ->shouldReceive('transactionLevel')
            ->andReturn(0);
        DB::partialMock()
            ->shouldReceive('transaction')
            ->once()
            ->andThrow($exception);

        expect(fn () => $service->initialize($staff, $invoice, ['amount' => '10.00']))
            ->toThrow(QueryException::class);
    } finally {
        Str::createUuidsUsing(null);
    }
});

it('does not recover a payment for a non-unique SQLite integrity error', function () {
    [, $staff, , $invoice] = phase3Context('P3X');
    $service = phase3PaymentService();
    $existing = $service->initialize($staff, $invoice, ['amount' => '10.00']);
    $intendedUuid = Uuid::fromString('33333333-3333-4333-8333-333333333333');
    $existing->idempotency_key = 'IDEMP-'.strtoupper($intendedUuid->toString());
    $existing->save();
    $previous = new PDOException('FOREIGN KEY constraint failed');
    $previous->errorInfo = ['23000', 19, 'FOREIGN KEY constraint failed'];
    $exception = new QueryException('testing', 'payment insert', [], $previous);

    Str::createUuidsUsingSequence([$intendedUuid]);

    try {
        DB::partialMock()
            ->shouldReceive('transactionLevel')
            ->andReturn(0);
        DB::partialMock()
            ->shouldReceive('transaction')
            ->once()
            ->andThrow($exception);

        expect(fn () => $service->initialize($staff, $invoice, ['amount' => '10.00']))
            ->toThrow(QueryException::class);
    } finally {
        Str::createUuidsUsing(null);
    }
});

it('recovers a matching payment for a SQLite unique constraint error', function () {
    [, $staff, , $invoice] = phase3Context('P3Y');
    $service = phase3PaymentService();
    $existing = $service->initialize($staff, $invoice, ['amount' => '10.00']);
    $intendedUuid = Uuid::fromString('44444444-4444-4444-8444-444444444444');
    $existing->idempotency_key = 'IDEMP-'.strtoupper($intendedUuid->toString());
    $existing->save();
    $previous = new PDOException('UNIQUE constraint failed: payments.invoice_idempotency_key');
    $previous->errorInfo = ['23000', 19, 'UNIQUE constraint failed: payments.invoice_idempotency_key'];
    $exception = new QueryException('testing', 'payment insert', [], $previous);

    Str::createUuidsUsingSequence([$intendedUuid]);

    try {
        DB::partialMock()
            ->shouldReceive('transactionLevel')
            ->andReturn(0);
        DB::partialMock()
            ->shouldReceive('transaction')
            ->once()
            ->andThrow($exception);

        $recovered = $service->initialize($staff, $invoice, ['amount' => '10.00']);
    } finally {
        Str::createUuidsUsing(null);
    }

    expect($recovered->id)->toBe($existing->id);
});

it('leaves initialization indeterminate and refuses blind retries after a provider exception', function () {
    [, $staff, , $invoice] = phase3Context('P3F');
    $service = phase3PaymentService();
    /** @var FakePaymentGateway $gateway */
    $gateway = app(PaymentGateway::class);
    $gateway->queueInitializationException(new PaymentGatewayException('temporary provider failure'));
    expect(fn () => $service->initialize($staff, $invoice, ['amount' => '10.00']))
        ->toThrow(PaymentGatewayException::class);

    $pending = Payment::query()->where('invoice_id', $invoice->id)->firstOrFail();
    expect($pending->status)->toBe('PENDING')
        ->and($pending->provider_reference)->toBeNull()
        ->and($pending->metadata['initialization_state'])->toBe('INDETERMINATE');

    expect(fn () => $service->initialize($staff, $invoice, [
        'amount' => '10.00',
    ], $service->issueRetryHandle($staff, $invoice, $pending)))->toThrow(PaymentGatewayException::class);
});

it('normalizes unexpected initialization exceptions without retrying', function () {
    [, $staff, , $invoice] = phase3Context('P3H');
    $service = phase3PaymentService();
    /** @var FakePaymentGateway $gateway */
    $gateway = app(PaymentGateway::class);
    $gateway->queueInitializationException(new RuntimeException('network timeout'));

    expect(fn () => $service->initialize($staff, $invoice, ['amount' => '10.00']))
        ->toThrow(PaymentGatewayException::class);

    $payment = Payment::query()->where('invoice_id', $invoice->id)->firstOrFail();

    expect($payment->status)->toBe('PENDING')
        ->and($payment->metadata['initialization_state'])->toBe('INDETERMINATE');
});

it('applies a successful payment deterministically and idempotently', function () {
    [, $staff, $student, $invoice] = phase3Context();
    $service = phase3PaymentService();
    $payment = $service->initialize($staff, $invoice, ['amount' => '25.50', 'idempotency_key' => 'success-payment-001']);

    $verified = $service->verify($staff, $payment->payment_reference);
    $repeated = $service->verify($staff, $payment->payment_reference);
    $freshInvoice = $invoice->fresh();

    expect($verified->status)->toBe('SUCCESSFUL')
        ->and($repeated->status)->toBe('SUCCESSFUL')
        ->and($freshInvoice->amount_paid)->toBe('25.50')
        ->and($freshInvoice->balance)->toBe('74.50')
        ->and($freshInvoice->status)->toBe('PARTIALLY_PAID')
        ->and($payment->fresh()->allocations)->toHaveCount(1)
        ->and($payment->fresh()->allocations->sum('amount'))->toBe(25.5)
        ->and($student->fresh()->payments)->toHaveCount(1);
});

it('does not downgrade a successful payment after a conflicting provider result', function () {
    [, $staff, , $invoice] = phase3Context('P3Z');
    $service = phase3PaymentService();
    $payment = $service->initialize($staff, $invoice, ['amount' => '25.50']);
    $service->verify($staff, $payment->payment_reference);
    /** @var FakePaymentGateway $gateway */
    $gateway = app(PaymentGateway::class);
    $gateway->setVerificationResult($payment->provider_reference, PaymentVerificationResult::failed());

    $repeated = $service->verify($staff, $payment->payment_reference);

    expect($repeated->status)->toBe('SUCCESSFUL')
        ->and($invoice->fresh()->amount_paid)->toBe('25.50')
        ->and($payment->fresh()->allocations)->toHaveCount(1);
});

it('calls the provider without an open database transaction', function () {
    [, $staff, , $invoice] = phase3Context('P3V');
    $service = phase3PaymentService();
    $payment = $service->initialize($staff, $invoice, ['amount' => '25.50', 'idempotency_key' => 'outside-transaction-001']);
    /** @var FakePaymentGateway $gateway */
    $gateway = app(PaymentGateway::class);
    $transactionLevel = null;
    $baselineTransactionLevel = DB::transactionLevel();
    $gateway->observeVerification(function () use (&$transactionLevel): void {
        $transactionLevel = DB::transactionLevel();
    });

    $verified = $service->verify($staff, $payment->payment_reference);

    expect($transactionLevel)->toBe($baselineTransactionLevel)
        ->and($verified->status)->toBe('SUCCESSFUL');
});

it('rejects verification inside a caller-owned transaction before contacting the gateway', function () {
    [, $staff, , $invoice] = phase3Context('P3X');
    $service = phase3PaymentService();
    $payment = $service->initialize($staff, $invoice, ['amount' => '25.50']);
    /** @var FakePaymentGateway $gateway */
    $gateway = app(PaymentGateway::class);
    $called = false;
    $gateway->observeVerification(function () use (&$called): void {
        $called = true;
    });

    DB::beginTransaction();

    try {
        expect(fn () => $service->verify($staff, $payment->payment_reference))
            ->toThrow(LogicException::class);
    } finally {
        DB::rollBack();
    }

    expect($called)->toBeFalse()
        ->and($payment->fresh()->status)->toBe('PENDING')
        ->and($invoice->fresh()->amount_paid)->toBe('0.00')
        ->and($payment->fresh()->allocations)->toHaveCount(0);
});

it('does not apply a provider result when persisted payment state changes during verification', function () {
    [, $staff, , $invoice] = phase3Context('P3W');
    $service = phase3PaymentService();
    $payment = $service->initialize($staff, $invoice, ['amount' => '25.50', 'idempotency_key' => 'stale-verification-001']);
    /** @var FakePaymentGateway $gateway */
    $gateway = app(PaymentGateway::class);
    $gateway->observeVerification(function () use ($payment): void {
        $changedPayment = $payment->fresh();
        $changedPayment->amount = '30.00';
        $changedPayment->save();
    });

    expect(fn () => $service->verify($staff, $payment->payment_reference))
        ->toThrow(ValidationException::class);

    expect($payment->fresh()->status)->toBe('PENDING')
        ->and($invoice->fresh()->amount_paid)->toBe('0.00')
        ->and($payment->fresh()->allocations)->toHaveCount(0);
});

it('does not finalize a payment after its invoice relationship changes during verification', function () {
    [, $staff, , $invoice] = phase3Context('P3Y');
    $service = phase3PaymentService();
    $payment = $service->initialize($staff, $invoice, ['amount' => '25.50']);
    $otherInvoice = $invoice->replicate();
    $otherInvoice->invoice_number = 'INV-OTHER-P3Y';
    $otherInvoice->save();
    $otherItem = $invoice->items->first()->replicate();
    $otherItem->invoice_id = $otherInvoice->id;
    $otherItem->save();
    /** @var FakePaymentGateway $gateway */
    $gateway = app(PaymentGateway::class);
    $gateway->observeVerification(function () use ($payment, $otherInvoice): void {
        $changedPayment = $payment->fresh();
        $changedPayment->invoice_id = $otherInvoice->id;
        $changedPayment->save();
    });

    expect(fn () => $service->verify($staff, $payment->payment_reference))
        ->toThrow(ValidationException::class);

    expect($payment->fresh()->status)->toBe('PENDING')
        ->and($invoice->fresh()->amount_paid)->toBe('0.00')
        ->and($otherInvoice->fresh()->amount_paid)->toBe('0.00')
        ->and($payment->fresh()->allocations)->toHaveCount(0);
});

it('keeps verification pending after an unexpected provider exception', function () {
    [, $staff, , $invoice] = phase3Context('P3I');
    $service = phase3PaymentService();
    $payment = $service->initialize($staff, $invoice, ['amount' => '10.00', 'idempotency_key' => 'unexpected-verify-001']);
    /** @var FakePaymentGateway $gateway */
    $gateway = app(PaymentGateway::class);
    $gateway->queueVerificationException(new RuntimeException('network timeout'));

    $verified = $service->verify($staff, $payment->payment_reference);

    expect($verified->status)->toBe('PENDING')
        ->and($verified->metadata['verification_state'])->toBe('RETRYABLE_ERROR')
        ->and($invoice->fresh()->amount_paid)->toBe('0.00');
});

it('rejects invalid persisted provider references before contacting the gateway', function (?string $providerReference) {
    [, $staff, , $invoice] = phase3Context('P3Q');
    $service = phase3PaymentService();
    $payment = $service->initialize($staff, $invoice, ['amount' => '10.00']);
    $payment->provider_reference = $providerReference;
    $payment->save();
    /** @var FakePaymentGateway $gateway */
    $gateway = app(PaymentGateway::class);
    $called = false;
    $gateway->observeVerification(function () use (&$called): void {
        $called = true;
    });

    expect(fn () => $service->verify($staff, $payment->payment_reference))
        ->toThrow(ValidationException::class);

    expect($called)->toBeFalse()
        ->and($payment->fresh()->status)->toBe('PENDING')
        ->and($invoice->fresh()->amount_paid)->toBe('0.00')
        ->and($payment->fresh()->allocations)->toHaveCount(0);
})->with([null, '', '   ', "bad\nreference"]);

it('supports partial payment followed by full settlement', function () {
    [, $staff, , $invoice] = phase3Context();
    $service = phase3PaymentService();

    $first = $service->initialize($staff, $invoice, ['amount' => '25.00', 'idempotency_key' => 'partial-payment-001']);
    $service->verify($staff, $first->payment_reference);
    $second = $service->initialize($staff, $invoice->fresh(), ['amount' => '75.00', 'idempotency_key' => 'partial-payment-002']);
    $service->verify($staff, $second->payment_reference);

    $settledInvoice = $invoice->fresh();

    expect($settledInvoice->amount_paid)->toBe('100.00')
        ->and($settledInvoice->balance)->toBe('0.00')
        ->and($settledInvoice->status)->toBe('PAID')
        ->and($settledInvoice->items->first()->amount_paid)->toBe('100.00')
        ->and($settledInvoice->items->first()->balance)->toBe('0.00');
});

it('does not apply failed, abandoned, mismatched, or incorrectly valued verifications', function (PaymentVerificationResult $result, string $expectedStatus) {
    [, $staff, , $invoice] = phase3Context();
    $service = phase3PaymentService();
    $payment = $service->initialize($staff, $invoice, ['amount' => '25.00', 'idempotency_key' => 'failed-verify-001']);
    /** @var FakePaymentGateway $gateway */
    $gateway = app(PaymentGateway::class);
    $gateway->setVerificationResult($payment->provider_reference, $result);

    $verified = $service->verify($staff, $payment->payment_reference);
    $freshInvoice = $invoice->fresh();

    expect($verified->status)->toBe($expectedStatus)
        ->and($freshInvoice->amount_paid)->toBe('0.00')
        ->and($freshInvoice->balance)->toBe('100.00')
        ->and($payment->fresh()->allocations)->toHaveCount(0);
})->with([
    [PaymentVerificationResult::failed(), 'PENDING'],
    [PaymentVerificationResult::abandoned(), 'PENDING'],
    [PaymentVerificationResult::successful('FAKE-WRONG', 2500, 'NGN'), 'PENDING'],
    [PaymentVerificationResult::successful('unused', 2501, 'NGN'), 'PENDING'],
    [PaymentVerificationResult::successful('unused', 2500, 'USD'), 'PENDING'],
    [new PaymentVerificationResult('SUCCESSFUL', null, 2500, 'NGN'), 'PENDING'],
    [PaymentVerificationResult::providerError(), 'PENDING'],
    [new PaymentVerificationResult('UNKNOWN', null, 0, 'NGN'), 'PENDING'],
    [new PaymentVerificationResult('FAILED', null, 1, 'NGN'), 'PENDING'],
    [new PaymentVerificationResult('SUCCESSFUL', null, 2500, 'NGN'), 'PENDING'],
]);

it('validates every payment verification result factory without allocating funds', function (
    PaymentVerificationResult $result,
    string $status,
    ?string $providerReference,
    int $amountCents,
    string $currency
) {
    expect($result->status)->toBe($status)
        ->and($result->providerReference)->toBe($providerReference)
        ->and($result->amountCents)->toBe($amountCents)
        ->and($result->currency)->toBe($currency);
})->with([
    [PaymentVerificationResult::successful('FAKE-FACTORY', 2500, 'NGN'), 'SUCCESSFUL', 'FAKE-FACTORY', 2500, 'NGN'],
    [PaymentVerificationResult::failed(), 'FAILED', null, 0, 'NGN'],
    [PaymentVerificationResult::abandoned(), 'ABANDONED', null, 0, 'NGN'],
    [PaymentVerificationResult::providerError(), 'ERROR', null, 0, 'NGN'],
]);

it('does not allocate funds when invoice items change during provider verification', function () {
    [, $staff, , $invoice] = phase3Context('P3X');
    $service = phase3PaymentService();
    $payment = $service->initialize($staff, $invoice, ['amount' => '25.00']);
    /** @var FakePaymentGateway $gateway */
    $gateway = app(PaymentGateway::class);
    $gateway->observeVerification(function () use ($invoice): void {
        $item = $invoice->items()->firstOrFail();
        $item->unit_amount = '90.00';
        $item->total_amount = '90.00';
        $item->balance = '90.00';
        $item->save();
    });

    expect(fn () => $service->verify($staff, $payment->payment_reference))
        ->toThrow(ValidationException::class);

    expect($payment->fresh()->status)->toBe('PENDING')
        ->and($invoice->fresh()->amount_paid)->toBe('0.00')
        ->and($payment->fresh()->allocations)->toHaveCount(0);
});

it('keeps repeated failed verification idempotent', function () {
    [, $staff, , $invoice] = phase3Context('P3C');
    $service = phase3PaymentService();
    $payment = $service->initialize($staff, $invoice, ['amount' => '25.00', 'idempotency_key' => 'duplicate-ref-001']);
    /** @var FakePaymentGateway $gateway */
    $gateway = app(PaymentGateway::class);
    $gateway->setVerificationResult($payment->provider_reference, PaymentVerificationResult::failed());

    $service->verify($staff, $payment->payment_reference);
    $repeated = $service->verify($staff, $payment->payment_reference);

    expect($repeated->status)->toBe('PENDING')
        ->and($invoice->fresh()->amount_paid)->toBe('0.00')
        ->and($payment->fresh()->allocations)->toHaveCount(0);
});

it('allows a later successful verification after a non-final provider outcome', function () {
    [, $staff, , $invoice] = phase3Context('P3R');
    $service = phase3PaymentService();
    $payment = $service->initialize($staff, $invoice, ['amount' => '25.00']);
    /** @var FakePaymentGateway $gateway */
    $gateway = app(PaymentGateway::class);
    $gateway->setVerificationResult($payment->provider_reference, PaymentVerificationResult::failed());

    expect($service->verify($staff, $payment->payment_reference)->status)->toBe('PENDING');

    $gateway->setVerificationResult(
        $payment->provider_reference,
        PaymentVerificationResult::successful($payment->provider_reference, 2500, 'NGN'),
    );

    expect($service->verify($staff, $payment->payment_reference)->status)->toBe('SUCCESSFUL')
        ->and($invoice->fresh()->amount_paid)->toBe('25.00')
        ->and($payment->fresh()->allocations)->toHaveCount(1);
});

it('does not let a verification exception permanently block recovery from non-final statuses', function (string $status) {
    [, $staff, , $invoice] = phase3Context('P3S'.$status);
    $service = phase3PaymentService();
    $payment = $service->initialize($staff, $invoice, ['amount' => '25.00']);
    $payment->status = $status;
    $payment->save();

    /** @var FakePaymentGateway $gateway */
    $gateway = app(PaymentGateway::class);
    $gateway->queueVerificationException(new RuntimeException('temporary verification failure'));

    expect($service->verify($staff, $payment->payment_reference)->status)->toBe($status);

    $gateway->setVerificationResult(
        $payment->provider_reference,
        PaymentVerificationResult::successful($payment->provider_reference, 2500, 'NGN'),
    );

    expect($service->verify($staff, $payment->payment_reference)->status)->toBe('SUCCESSFUL')
        ->and($invoice->fresh()->amount_paid)->toBe('25.00')
        ->and($payment->fresh()->allocations)->toHaveCount(1);
})->with(['FAILED', 'ABANDONED']);

it('rejects duplicate provider references during initialization', function () {
    [, $staff, , $invoice] = phase3Context('P3D');
    $service = phase3PaymentService();
    $first = $service->initialize($staff, $invoice, ['amount' => '25.00', 'idempotency_key' => 'multi-item-001']);
    $invoice->refresh();
    /** @var FakePaymentGateway $gateway */
    $gateway = app(PaymentGateway::class);
    $gateway->queueInitializationResult(PaymentInitializationResult::successful(
        $first->provider_reference,
        2500,
        'NGN',
    ));

    expect(fn () => $service->initialize($staff, $invoice, [
        'amount' => '25.00',
        'idempotency_key' => 'duplicate-ref-002',
    ]))
        ->toThrow(PaymentGatewayException::class);
});

it('rejects reusing an idempotency key with a different amount', function () {
    [, $staff, , $invoice] = phase3Context('P3J');
    $service = phase3PaymentService();
    $payment = $service->initialize($staff, $invoice, [
        'amount' => '25.00',
    ]);

    expect(fn () => $service->initialize($staff, $invoice, [
        'amount' => '30.00',
    ], $service->issueRetryHandle($staff, $invoice, $payment)))->toThrow(ValidationException::class);
});

it('cannot use a client-supplied idempotency value to select an existing attempt', function () {
    [, $staff, , $invoice] = phase3Context('P3K');
    $service = phase3PaymentService();

    $first = $service->initialize($staff, $invoice, [
        'amount' => '10.00',
    ]);
    $second = $service->initialize($staff, $invoice, [
        'amount' => '10.00',
        'idempotency_key' => $first->idempotency_key,
    ]);

    expect($second->id)->not->toBe($first->id)
        ->and(Payment::query()->where('invoice_id', $invoice->id)->count())->toBe(2);
});

it('rejects a stale retry handle after persisted payment identity changes', function () {
    [, $staff, , $invoice] = phase3Context('P3L');
    $service = phase3PaymentService();
    $payment = $service->initialize($staff, $invoice, ['amount' => '10.00']);
    $handle = $service->issueRetryHandle($staff, $invoice, $payment);
    $payment->amount = '11.00';
    $payment->save();

    expect(fn () => $service->initialize($staff, $invoice, ['amount' => '11.00'], $handle))
        ->toThrow(ValidationException::class);
});

it('rejects a retry handle across invoice boundaries', function () {
    [, $staff, , $invoice] = phase3Context('P3M');
    $service = phase3PaymentService();
    $payment = $service->initialize($staff, $invoice, ['amount' => '10.00']);
    $handle = $service->issueRetryHandle($staff, $invoice, $payment);
    $otherInvoice = $invoice->replicate();
    $otherInvoice->invoice_number = 'INV-OTHER';
    $otherInvoice->save();

    expect(fn () => $service->initialize($staff, $otherInvoice, ['amount' => '10.00'], $handle))
        ->toThrow(ValidationException::class);
});

it('does not accept a fabricated payment model as a retry handle', function () {
    [, $staff, , $invoice] = phase3Context('P3N');
    $service = phase3PaymentService();
    $payment = $service->initialize($staff, $invoice, ['amount' => '10.00']);
    $payment->id = $payment->id + 1000;

    expect(fn () => $service->initialize($staff, $invoice, ['amount' => '10.00'], $payment))
        ->toThrow(TypeError::class);
});

it('does not issue a retry handle from an unsaved payment model', function () {
    expect(fn () => PaymentRetryHandle::issue(new Payment([
        'metadata' => ['retry_handle_nonce' => 'fabricated'],
    ])))->toThrow(LogicException::class);
});

it('allocates across multiple invoice items without over-allocation', function () {
    [, $staff, , $invoice] = phase3Context('P3B');
    $secondItem = $invoice->items()->first()->replicate();
    $secondItem->description = 'Development Levy';
    $secondItem->unit_amount = '40.00';
    $secondItem->total_amount = '40.00';
    $secondItem->amount_paid = '0.00';
    $secondItem->balance = '40.00';
    $secondItem->save();
    $invoice->total_amount = '140.00';
    $invoice->balance = '140.00';
    $invoice->save();

    $service = phase3PaymentService();
    $payment = $service->initialize($staff, $invoice->fresh(), ['amount' => '120.00', 'idempotency_key' => 'multi-item-002']);
    $service->verify($staff, $payment->payment_reference);

    $items = $invoice->fresh()->items;

    expect($items[0]->amount_paid)->toBe('100.00')
        ->and($items[0]->balance)->toBe('0.00')
        ->and($items[1]->amount_paid)->toBe('20.00')
        ->and($items[1]->balance)->toBe('20.00')
        ->and($payment->fresh()->allocations->sum('amount'))->toBe(120.0);
});

it('refuses to apply a payment when invoice and item aggregates are inconsistent', function () {
    [, $staff, , $invoice] = phase3Context('P3G');
    // The invoice row is internally valid (passes CHECK constraints) but its
    // aggregate disagrees with its items, which only the service can detect.
    $invoice->amount_paid = '1.00';
    $invoice->balance = '99.00';
    $invoice->status = 'PARTIALLY_PAID';
    $invoice->save();
    $service = phase3PaymentService();
    $payment = $service->initialize($staff, $invoice->fresh(), ['amount' => '10.00', 'idempotency_key' => 'inconsistent-state-001']);

    expect(fn () => $service->verify($staff, $payment->payment_reference))
        ->toThrow(ValidationException::class);

    expect($payment->fresh()->status)->toBe('PENDING')
        ->and($invoice->fresh()->amount_paid)->toBe('1.00')
        ->and($invoice->fresh()->balance)->toBe('99.00')
        ->and($payment->fresh()->allocations)->toHaveCount(0);
});
