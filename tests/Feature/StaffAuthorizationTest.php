<?php

use App\Models\Invoice;
use App\Models\School;
use App\Models\Student;
use App\Models\User;
use App\Services\AcademicSessionService;
use App\Services\FeeStructureService;
use App\Services\FeeTypeService;
use App\Services\InvoiceGenerationService;
use App\Services\SchoolClassService;
use App\Services\StudentEnrollmentService;
use App\Services\StudentService;
use App\Services\TermService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;

uses(RefreshDatabase::class);

function authzSchool(string $code): School
{
    return School::create(['name' => "{$code} School", 'code' => $code]);
}

function authzStaff(School $school, string $role, string $status = User::STATUS_ACTIVE): User
{
    $user = User::factory()->make();
    $user->forceFill([
        'school_id' => $school->id,
        'role' => $role,
        'status' => $status,
    ])->save();

    return $user->refresh();
}

/**
 * @return array{adminManaged: list<Model>, invoice: Invoice}
 */
function authzRecords(User $admin): array
{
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
        'student_id' => 'AUTHZ-STU-001',
        'admission_number' => 'AUTHZ-ADM-001',
        'first_name' => 'Ada',
        'last_name' => 'Student',
    ]);
    $enrollment = app(StudentEnrollmentService::class)->enroll($admin, $student, $session, $term, $schoolClass);
    $feeType = app(FeeTypeService::class)->create($admin, ['name' => 'Tuition', 'code' => 'TUITION']);
    $feeStructure = app(FeeStructureService::class)->create(
        $admin,
        $schoolClass,
        $session,
        $term,
        $feeType,
        ['amount' => '1000.00', 'is_required' => true],
    );
    $invoice = app(InvoiceGenerationService::class)->generate($admin, $enrollment);

    return [
        'adminManaged' => [$session, $term, $schoolClass, $student, $enrollment, $feeType, $feeStructure],
        'invoice' => $invoice,
    ];
}

it('lets school admins view, create, and update every Phase 2 record', function () {
    $admin = authzStaff(authzSchool('AZ1'), User::ROLE_SCHOOL_ADMIN);
    ['adminManaged' => $records, 'invoice' => $invoice] = authzRecords($admin);

    foreach ([...$records, $invoice] as $record) {
        expect(Gate::forUser($admin)->allows('viewAny', $record::class))->toBeTrue()
            ->and(Gate::forUser($admin)->allows('view', $record))->toBeTrue()
            ->and(Gate::forUser($admin)->allows('create', $record::class))->toBeTrue()
            ->and(Gate::forUser($admin)->allows('update', $record))->toBeTrue();
    }
});

it('gives accountants read-only access to academic, student, and fee records', function () {
    $school = authzSchool('AZ2');
    $accountant = authzStaff($school, User::ROLE_ACCOUNTANT);
    ['adminManaged' => $records] = authzRecords(authzStaff($school, User::ROLE_SCHOOL_ADMIN));

    foreach ($records as $record) {
        expect(Gate::forUser($accountant)->allows('viewAny', $record::class))->toBeTrue()
            ->and(Gate::forUser($accountant)->allows('view', $record))->toBeTrue()
            ->and(Gate::forUser($accountant)->allows('create', $record::class))->toBeFalse()
            ->and(Gate::forUser($accountant)->allows('update', $record))->toBeFalse()
            ->and(Gate::forUser($accountant)->allows('delete', $record))->toBeFalse();
    }
});

it('lets accountants view, create, and update invoices but never delete them', function () {
    $school = authzSchool('AZ3');
    $accountant = authzStaff($school, User::ROLE_ACCOUNTANT);
    ['invoice' => $invoice] = authzRecords(authzStaff($school, User::ROLE_SCHOOL_ADMIN));

    expect(Gate::forUser($accountant)->allows('viewAny', Invoice::class))->toBeTrue()
        ->and(Gate::forUser($accountant)->allows('view', $invoice))->toBeTrue()
        ->and(Gate::forUser($accountant)->allows('create', Invoice::class))->toBeTrue()
        ->and(Gate::forUser($accountant)->allows('update', $invoice))->toBeTrue()
        ->and(Gate::forUser($accountant)->allows('delete', $invoice))->toBeFalse();
});

it('denies every ability to inactive staff in any role', function (string $role) {
    $school = authzSchool('AZ4');
    $inactive = authzStaff($school, $role, 'inactive');
    ['adminManaged' => $records, 'invoice' => $invoice] = authzRecords(authzStaff($school, User::ROLE_SCHOOL_ADMIN));

    foreach ([...$records, $invoice] as $record) {
        expect(Gate::forUser($inactive)->allows('viewAny', $record::class))->toBeFalse()
            ->and(Gate::forUser($inactive)->allows('view', $record))->toBeFalse()
            ->and(Gate::forUser($inactive)->allows('create', $record::class))->toBeFalse()
            ->and(Gate::forUser($inactive)->allows('update', $record))->toBeFalse()
            ->and(Gate::forUser($inactive)->allows('delete', $record))->toBeFalse();
    }
})->with([
    'school admin' => [User::ROLE_SCHOOL_ADMIN],
    'accountant' => [User::ROLE_ACCOUNTANT],
]);

it('denies every ability to staff without a recognised role', function () {
    $school = authzSchool('AZ5');
    $unknownRole = authzStaff($school, 'PARENT');
    ['adminManaged' => $records, 'invoice' => $invoice] = authzRecords(authzStaff($school, User::ROLE_SCHOOL_ADMIN));

    foreach ([...$records, $invoice] as $record) {
        expect(Gate::forUser($unknownRole)->allows('viewAny', $record::class))->toBeFalse()
            ->and(Gate::forUser($unknownRole)->allows('view', $record))->toBeFalse()
            ->and(Gate::forUser($unknownRole)->allows('create', $record::class))->toBeFalse()
            ->and(Gate::forUser($unknownRole)->allows('update', $record))->toBeFalse();
    }
});

it('stops inactive staff from using school services', function () {
    $inactiveAdmin = authzStaff(authzSchool('AZ6'), User::ROLE_SCHOOL_ADMIN, 'inactive');

    expect(fn () => app(StudentService::class)->create($inactiveAdmin, [
        'student_id' => 'AUTHZ-STU-002',
        'admission_number' => 'AUTHZ-ADM-002',
        'first_name' => 'Blocked',
        'last_name' => 'Student',
    ]))->toThrow(AuthorizationException::class)
        ->and(Student::query()->count())->toBe(0);
});

it('stops staff of an inactive school from using school services', function () {
    $school = authzSchool('AZ7');
    $admin = authzStaff($school, User::ROLE_SCHOOL_ADMIN);
    $school->update(['status' => 'inactive']);

    expect(fn () => app(StudentService::class)->create($admin, [
        'student_id' => 'AUTHZ-STU-003',
        'admission_number' => 'AUTHZ-ADM-003',
        'first_name' => 'Blocked',
        'last_name' => 'Student',
    ]))->toThrow(AuthorizationException::class)
        ->and(Student::query()->count())->toBe(0);
});
