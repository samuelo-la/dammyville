<?php

use App\Models\AcademicSession;
use App\Models\FeeStructure;
use App\Models\FeeType;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Term;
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
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

uses(RefreshDatabase::class);

function phase2bSchool(string $name, string $code): School
{
    return School::create(['name' => $name, 'code' => $code]);
}

function phase2bStaff(School $school): User
{
    $user = User::factory()->make();
    $user->forceFill(['school_id' => $school->id, 'role' => User::ROLE_SCHOOL_ADMIN])->save();

    return $user->refresh();
}

function phase2bContext(User $staff): array
{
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
    $schoolClass = app(SchoolClassService::class)->create($staff, ['name' => 'JSS 1']);
    $student = app(StudentService::class)->create($staff, [
        'student_id' => 'P2B-STU-001',
        'admission_number' => 'P2B-ADM-001',
        'first_name' => 'Ada',
        'last_name' => 'Student',
    ]);
    $enrollment = app(StudentEnrollmentService::class)->enroll(
        $staff,
        $student,
        $session,
        $term,
        $schoolClass,
    );

    return [$session, $term, $schoolClass, $student, $enrollment];
}

function phase2bFeeType(User $staff, string $code = 'TUITION'): FeeType
{
    return app(FeeTypeService::class)->create($staff, [
        'name' => $code,
        'code' => $code,
    ]);
}

function phase2bFeeStructure(
    User $staff,
    SchoolClass $schoolClass,
    AcademicSession $session,
    Term $term,
    FeeType $feeType,
    string $amount,
    bool $required,
): FeeStructure {
    return app(FeeStructureService::class)->create(
        $staff,
        $schoolClass,
        $session,
        $term,
        $feeType,
        ['amount' => $amount, 'is_required' => $required],
    );
}

it('creates school-scoped fee types and rejects duplicates', function () {
    $school = phase2bSchool('Fee Type School', 'P2B1');
    $staff = phase2bStaff($school);
    $feeType = phase2bFeeType($staff);

    expect($feeType->school_id)->toBe($school->id)
        ->and(fn () => phase2bFeeType($staff))->toThrow(QueryException::class);
});

it('rejects fee type creation for another school and ignores a foreign school id', function () {
    $firstStaff = phase2bStaff(phase2bSchool('First School', 'P2B2'));
    $secondStaff = phase2bStaff(phase2bSchool('Second School', 'P2B3'));
    $feeType = app(FeeTypeService::class)->create($firstStaff, [
        'name' => 'Registration',
        'code' => 'REGISTRATION',
        'school_id' => $secondStaff->school_id,
    ]);

    expect($feeType->school_id)->toBe($firstStaff->school_id)
        ->and(fn () => app(FeeTypeService::class)->update($firstStaff, FeeType::query()->whereKey($feeType->id)->firstOrFail(), [
            'name' => 'Changed',
        ]))->not->toThrow(ValidationException::class)
        ->and(fn () => app(FeeTypeService::class)->update($firstStaff, phase2bFeeType($secondStaff, 'OTHER'), [
            'name' => 'Invalid',
        ]))->toThrow(ValidationException::class);
});

it('creates valid fee structures and enforces their relationships', function () {
    $staff = phase2bStaff(phase2bSchool('Structure School', 'P2B4'));
    [$session, $term, $schoolClass] = array_slice(phase2bContext($staff), 0, 3);
    $feeType = phase2bFeeType($staff);

    $structure = phase2bFeeStructure($staff, $schoolClass, $session, $term, $feeType, '12500.50', true);

    expect($structure->school_id)->toBe($staff->school_id)
        ->and($structure->class_id)->toBe($schoolClass->id)
        ->and($structure->academic_session_id)->toBe($session->id)
        ->and($structure->term_id)->toBe($term->id)
        ->and($structure->fee_type_id)->toBe($feeType->id)
        ->and($structure->amount)->toBe('12500.50')
        ->and($structure->is_required)->toBeTrue();
});

it('rejects cross-school and mismatched fee structures and ignores foreign school ids', function () {
    $firstStaff = phase2bStaff(phase2bSchool('First School', 'P2B5'));
    $secondStaff = phase2bStaff(phase2bSchool('Second School', 'P2B6'));
    [$session, $term, $schoolClass] = array_slice(phase2bContext($firstStaff), 0, 3);
    [$otherSession, $otherTerm, $otherClass] = array_slice(phase2bContext($secondStaff), 0, 3);
    $firstFeeType = phase2bFeeType($firstStaff);
    $secondFeeType = phase2bFeeType($secondStaff, 'OTHER');

    expect(fn () => app(FeeStructureService::class)->create(
        $firstStaff,
        $otherClass,
        $session,
        $term,
        $firstFeeType,
        ['amount' => '10.00', 'school_id' => $secondStaff->school_id],
    ))->toThrow(ValidationException::class)
        ->and(fn () => app(FeeStructureService::class)->create(
            $firstStaff,
            $schoolClass,
            $otherSession,
            $otherTerm,
            $secondFeeType,
            ['amount' => '10.00'],
        ))->toThrow(ValidationException::class);
});

it('rejects duplicate fee structures', function () {
    $staff = phase2bStaff(phase2bSchool('Duplicate Structure School', 'P2B7'));
    [$session, $term, $schoolClass] = array_slice(phase2bContext($staff), 0, 3);
    $feeType = phase2bFeeType($staff);
    phase2bFeeStructure($staff, $schoolClass, $session, $term, $feeType, '100.00', true);

    expect(fn () => phase2bFeeStructure($staff, $schoolClass, $session, $term, $feeType, '200.00', false))
        ->toThrow(QueryException::class);
});

it('rejects negative fee amounts', function () {
    $staff = phase2bStaff(phase2bSchool('Negative Amount School', 'P2B7N'));
    [$session, $term, $schoolClass] = array_slice(phase2bContext($staff), 0, 3);

    expect(fn () => phase2bFeeStructure(
        $staff,
        $schoolClass,
        $session,
        $term,
        phase2bFeeType($staff),
        '-1.00',
        true,
    ))->toThrow(ValidationException::class);
});

it('allows zero fee amounts', function () {
    $staff = phase2bStaff(phase2bSchool('Zero Amount School', 'P2B7Z'));
    [$session, $term, $schoolClass] = array_slice(phase2bContext($staff), 0, 3);

    $structure = phase2bFeeStructure(
        $staff,
        $schoolClass,
        $session,
        $term,
        phase2bFeeType($staff),
        '0.00',
        true,
    );

    expect($structure->amount)->toBe('0.00');
});

it('rejects fee amounts with more than two decimal places', function () {
    $staff = phase2bStaff(phase2bSchool('Precision Amount School', 'P2B7P'));
    [$session, $term, $schoolClass] = array_slice(phase2bContext($staff), 0, 3);

    expect(fn () => phase2bFeeStructure(
        $staff,
        $schoolClass,
        $session,
        $term,
        phase2bFeeType($staff),
        '10.001',
        true,
    ))->toThrow(ValidationException::class);
});

it('generates invoices with required fees and selected optional fees', function () {
    $staff = phase2bStaff(phase2bSchool('Invoice School', 'P2B8'));
    [$session, $term, $schoolClass, $student, $enrollment] = phase2bContext($staff);
    $required = phase2bFeeStructure($staff, $schoolClass, $session, $term, phase2bFeeType($staff), '10000.25', true);
    $optional = phase2bFeeStructure($staff, $schoolClass, $session, $term, phase2bFeeType($staff, 'UNIFORM'), '2500.75', false);

    $invoice = app(InvoiceGenerationService::class)->generate($staff, $enrollment, [$optional->id]);

    expect($invoice->invoice_number)->toStartWith('P2B8-')
        ->and($invoice->currency)->toBe('NGN')
        ->and($invoice->total_amount)->toBe('12501.00')
        ->and($invoice->amount_paid)->toBe('0.00')
        ->and($invoice->balance)->toBe('12501.00')
        ->and($invoice->status)->toBe('UNPAID')
        ->and($invoice->student_id)->toBe($student->id)
        ->and($invoice->items)->toHaveCount(2)
        ->and($invoice->items->pluck('description')->all())->toContain('TUITION', 'UNIFORM')
        ->and($required->fresh()->amount)->toBe('10000.25');
});

it('calculates invoice item quantity, unit amount, and total amount', function () {
    $staff = phase2bStaff(phase2bSchool('Item Arithmetic School', 'P2B8A'));
    [$session, $term, $schoolClass, , $enrollment] = phase2bContext($staff);
    phase2bFeeStructure($staff, $schoolClass, $session, $term, phase2bFeeType($staff), '125.50', true);

    $item = app(InvoiceGenerationService::class)->generate($staff, $enrollment)->items->firstOrFail();

    expect($item->quantity)->toBe('1.00')
        ->and($item->unit_amount)->toBe('125.50')
        ->and($item->total_amount)->toBe('125.50')
        ->and($item->balance)->toBe('125.50');
});

it('excludes optional fees unless explicitly selected', function () {
    $staff = phase2bStaff(phase2bSchool('Optional School', 'P2B9'));
    [$session, $term, $schoolClass, , $enrollment] = phase2bContext($staff);
    phase2bFeeStructure($staff, $schoolClass, $session, $term, phase2bFeeType($staff), '100.00', true);
    phase2bFeeStructure($staff, $schoolClass, $session, $term, phase2bFeeType($staff, 'OPTIONAL'), '50.00', false);

    $invoice = app(InvoiceGenerationService::class)->generate($staff, $enrollment);

    expect($invoice->total_amount)->toBe('100.00')
        ->and($invoice->items)->toHaveCount(1);
});

it('rejects optional fees that do not apply to the enrollment', function () {
    $staff = phase2bStaff(phase2bSchool('Invalid Optional School', 'P2BA'));
    [$session, $term, $schoolClass, , $enrollment] = phase2bContext($staff);
    phase2bFeeStructure($staff, $schoolClass, $session, $term, phase2bFeeType($staff), '100.00', true);
    $otherType = phase2bFeeType($staff, 'OTHER');

    expect(fn () => app(InvoiceGenerationService::class)->generate($staff, $enrollment, [$otherType->id]))
        ->toThrow(ValidationException::class);
});

it('preserves invoice snapshots after fee structures change', function () {
    $staff = phase2bStaff(phase2bSchool('Snapshot School', 'P2BB'));
    [$session, $term, $schoolClass, , $enrollment] = phase2bContext($staff);
    $feeType = phase2bFeeType($staff);
    $structure = phase2bFeeStructure($staff, $schoolClass, $session, $term, $feeType, '300.00', true);
    $invoice = app(InvoiceGenerationService::class)->generate($staff, $enrollment);

    $structure->update(['amount' => '500.00']);

    expect($invoice->fresh()->total_amount)->toBe('300.00')
        ->and($invoice->items()->firstOrFail()->unit_amount)->toBe('300.00');
});

it('prevents duplicate active invoices and permits a new invoice after cancellation', function () {
    $staff = phase2bStaff(phase2bSchool('Duplicate Invoice School', 'P2BC'));
    [$session, $term, $schoolClass, , $enrollment] = phase2bContext($staff);
    phase2bFeeStructure($staff, $schoolClass, $session, $term, phase2bFeeType($staff), '300.00', true);
    $service = app(InvoiceGenerationService::class);
    $invoice = $service->generate($staff, $enrollment);

    expect(fn () => $service->generate($staff, $enrollment))->toThrow(ValidationException::class);

    $invoice->status = 'CANCELLED';
    $invoice->save();
    expect($service->generate($staff, $enrollment)->id)->not->toBe($invoice->id);
});

it('rejects a second invoice once the enrollment invoice is fully paid', function () {
    $staff = phase2bStaff(phase2bSchool('Paid Invoice School', 'P2BL'));
    [$session, $term, $schoolClass, , $enrollment] = phase2bContext($staff);
    phase2bFeeStructure($staff, $schoolClass, $session, $term, phase2bFeeType($staff), '300.00', true);
    $service = app(InvoiceGenerationService::class);
    $invoice = $service->generate($staff, $enrollment);
    $invoice->amount_paid = '300.00';
    $invoice->balance = '0.00';
    $invoice->status = 'PAID';
    $invoice->save();

    expect(fn () => $service->generate($staff, $enrollment))->toThrow(ValidationException::class)
        ->and(Invoice::query()->count())->toBe(1);
});

it('rejects invoice generation when no fees apply to the enrollment', function () {
    $staff = phase2bStaff(phase2bSchool('No Fees School', 'P2BM'));
    [, , , , $enrollment] = phase2bContext($staff);

    expect(fn () => app(InvoiceGenerationService::class)->generate($staff, $enrollment))
        ->toThrow(ValidationException::class)
        ->and(Invoice::query()->count())->toBe(0)
        ->and(InvoiceItem::query()->count())->toBe(0);
});

it('rejects invoice generation when the included fees total zero', function () {
    $staff = phase2bStaff(phase2bSchool('Zero Total School', 'P2BN'));
    [$session, $term, $schoolClass, , $enrollment] = phase2bContext($staff);
    phase2bFeeStructure($staff, $schoolClass, $session, $term, phase2bFeeType($staff), '0.00', true);
    $optional = phase2bFeeStructure($staff, $schoolClass, $session, $term, phase2bFeeType($staff, 'UNIFORM'), '2500.00', false);

    expect(fn () => app(InvoiceGenerationService::class)->generate($staff, $enrollment))
        ->toThrow(ValidationException::class)
        ->and(Invoice::query()->count())->toBe(0)
        ->and(app(InvoiceGenerationService::class)->generate($staff, $enrollment, [$optional->id])->total_amount)
        ->toBe('2500.00');
});

it('rejects invoice generation across schools', function () {
    $firstStaff = phase2bStaff(phase2bSchool('First Invoice School', 'P2BD'));
    $secondStaff = phase2bStaff(phase2bSchool('Second Invoice School', 'P2BE'));
    [, , , , $otherEnrollment] = phase2bContext($secondStaff);

    expect(fn () => app(InvoiceGenerationService::class)->generate($firstStaff, $otherEnrollment))
        ->toThrow(ValidationException::class);
});

it('authorizes fee types, fee structures, and invoices by school', function () {
    $firstStaff = phase2bStaff(phase2bSchool('First Auth School', 'P2BF'));
    $secondStaff = phase2bStaff(phase2bSchool('Second Auth School', 'P2BG'));
    [$session, $term, $schoolClass, , $enrollment] = phase2bContext($firstStaff);
    $feeType = phase2bFeeType($firstStaff);
    $structure = phase2bFeeStructure($firstStaff, $schoolClass, $session, $term, $feeType, '100.00', true);
    $invoice = app(InvoiceGenerationService::class)->generate($firstStaff, $enrollment);
    $otherFeeType = phase2bFeeType($secondStaff, 'OTHER');
    $unassigned = User::factory()->make();

    foreach ([[$feeType, $otherFeeType], [$structure, $structure->replicate(['id'])], [$invoice, $invoice->replicate(['id'])]] as [$sameSchool, $otherSchool]) {
        $otherSchool->school_id = $secondStaff->school_id;
        expect(Gate::forUser($firstStaff)->allows('view', $sameSchool))->toBeTrue()
            ->and(Gate::forUser($firstStaff)->allows('view', $otherSchool))->toBeFalse()
            ->and(Gate::forUser($firstStaff)->allows('update', $sameSchool))->toBeTrue()
            ->and(Gate::forUser($firstStaff)->allows('update', $otherSchool))->toBeFalse();
    }

    foreach ([FeeType::class, FeeStructure::class, Invoice::class] as $model) {
        expect(Gate::forUser($firstStaff)->allows('create', $model))->toBeTrue()
            ->and(Gate::forUser($unassigned)->allows('create', $model))->toBeFalse();
    }
});

it('denies invoice deletion even for same-school users', function () {
    $staff = phase2bStaff(phase2bSchool('Invoice Delete School', 'P2BI'));
    [$session, $term, $schoolClass, , $enrollment] = phase2bContext($staff);
    phase2bFeeStructure($staff, $schoolClass, $session, $term, phase2bFeeType($staff), '100.00', true);
    $invoice = app(InvoiceGenerationService::class)->generate($staff, $enrollment);

    expect(Gate::forUser($staff)->allows('delete', $invoice))->toBeFalse();
});

it('revalidates the locked enrollment relationships before generating an invoice', function () {
    $staff = phase2bStaff(phase2bSchool('Locked Enrollment School', 'P2BJ'));
    $otherStaff = phase2bStaff(phase2bSchool('Foreign Enrollment School', 'P2BK'));
    [$session, $term, $schoolClass, , $enrollment] = phase2bContext($staff);
    [, , , $foreignStudent] = phase2bContext($otherStaff);
    phase2bFeeStructure($staff, $schoolClass, $session, $term, phase2bFeeType($staff), '100.00', true);
    $enrollment->load(['student', 'academicSession', 'term', 'schoolClass']);
    DB::table('student_enrollments')->where('id', $enrollment->id)->update([
        'student_id' => $foreignStudent->id,
    ]);

    expect(fn () => app(InvoiceGenerationService::class)->generate($staff, $enrollment))
        ->toThrow(ValidationException::class)
        ->and(Invoice::query()->count())->toBe(0);
});

it('rolls back the invoice when an invoice item fails', function () {
    $staff = phase2bStaff(phase2bSchool('Rollback School', 'P2BH'));
    [$session, $term, $schoolClass, , $enrollment] = phase2bContext($staff);
    phase2bFeeStructure($staff, $schoolClass, $session, $term, phase2bFeeType($staff), '100.00', true);
    $listener = fn (): never => throw new RuntimeException('Invoice item failure');
    Event::listen('eloquent.creating: '.InvoiceItem::class, $listener);

    try {
        expect(fn () => app(InvoiceGenerationService::class)->generate($staff, $enrollment))
            ->toThrow(RuntimeException::class);
    } finally {
        Event::forget('eloquent.creating: '.InvoiceItem::class);
    }

    expect(Invoice::query()->count())->toBe(0)
        ->and(InvoiceItem::query()->count())->toBe(0);
});
