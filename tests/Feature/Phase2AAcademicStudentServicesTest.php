<?php

use App\Models\AcademicSession;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Models\StudentEnrollment;
use App\Models\Term;
use App\Models\User;
use App\Services\AcademicSessionService;
use App\Services\SchoolClassService;
use App\Services\StudentEnrollmentService;
use App\Services\StudentService;
use App\Services\TermService;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

uses(RefreshDatabase::class);

function phase2School(string $name, string $code): School
{
    return School::create(['name' => $name, 'code' => $code]);
}

function phase2Staff(School $school): User
{
    $user = User::factory()->make();
    $user->forceFill(['school_id' => $school->id, 'role' => User::ROLE_SCHOOL_ADMIN])->save();

    return $user->refresh();
}

function phase2Session(User $staff, string $name = '2026/2027'): AcademicSession
{
    return app(AcademicSessionService::class)->create($staff, [
        'name' => $name,
        'start_date' => '2026-09-01',
        'end_date' => '2027-07-31',
    ]);
}

function phase2Term(User $staff, AcademicSession $session, string $code = 'FIRST'): Term
{
    return app(TermService::class)->create($staff, $session, [
        'name' => 'First Term',
        'code' => $code,
        'sort_order' => 1,
    ]);
}

function phase2Class(User $staff, string $name = 'JSS 1'): SchoolClass
{
    return app(SchoolClassService::class)->create($staff, ['name' => $name]);
}

function phase2Student(User $staff, string $studentId = 'STU-001'): Student
{
    return app(StudentService::class)->create($staff, [
        'student_id' => $studentId,
        'admission_number' => "ADM-{$studentId}",
        'first_name' => 'Ada',
        'last_name' => 'Student',
    ]);
}

it('creates a school-scoped academic structure and enrollment', function () {
    $school = phase2School('Phase 2A School', 'P2A');
    $staff = phase2Staff($school);

    $session = phase2Session($staff);
    $term = phase2Term($staff, $session);
    $schoolClass = phase2Class($staff);
    $student = phase2Student($staff);
    $enrollment = app(StudentEnrollmentService::class)->enroll(
        $staff,
        $student,
        $session,
        $term,
        $schoolClass,
    );

    expect($session->school_id)->toBe($school->id)
        ->and($term->academic_session_id)->toBe($session->id)
        ->and($schoolClass->school_id)->toBe($school->id)
        ->and($student->school_id)->toBe($school->id)
        ->and($enrollment->school_id)->toBe($school->id)
        ->and($enrollment->student_id)->toBe($student->id);
});

it('rejects a term for a session from another school', function () {
    $firstStaff = phase2Staff(phase2School('First School', 'P2B1'));
    $secondStaff = phase2Staff(phase2School('Second School', 'P2B2'));
    $session = phase2Session($secondStaff);

    expect(fn () => phase2Term($firstStaff, $session))->toThrow(ValidationException::class);
});

it('rejects enrollment when the student and class belong to different schools', function () {
    $firstStaff = phase2Staff(phase2School('First School', 'P2C1'));
    $secondStaff = phase2Staff(phase2School('Second School', 'P2C2'));
    $session = phase2Session($firstStaff);
    $term = phase2Term($firstStaff, $session);
    $student = phase2Student($firstStaff);
    $schoolClass = phase2Class($secondStaff);

    expect(fn () => app(StudentEnrollmentService::class)->enroll(
        $firstStaff,
        $student,
        $session,
        $term,
        $schoolClass,
    ))->toThrow(ValidationException::class);
});

it('rejects enrollment when the student and session belong to different schools', function () {
    $firstStaff = phase2Staff(phase2School('First School', 'P2D1'));
    $secondStaff = phase2Staff(phase2School('Second School', 'P2D2'));
    $session = phase2Session($firstStaff);
    $term = phase2Term($firstStaff, $session);
    $schoolClass = phase2Class($firstStaff);
    $student = phase2Student($secondStaff);

    expect(fn () => app(StudentEnrollmentService::class)->enroll(
        $firstStaff,
        $student,
        $session,
        $term,
        $schoolClass,
    ))->toThrow(ValidationException::class);
});

it('rejects enrollment when the term belongs to another school', function () {
    $firstStaff = phase2Staff(phase2School('First School', 'P2E1'));
    $secondStaff = phase2Staff(phase2School('Second School', 'P2E2'));
    $session = phase2Session($firstStaff);
    $otherSession = phase2Session($secondStaff);
    $term = phase2Term($secondStaff, $otherSession);
    $schoolClass = phase2Class($firstStaff);
    $student = phase2Student($firstStaff);

    expect(fn () => app(StudentEnrollmentService::class)->enroll(
        $firstStaff,
        $student,
        $session,
        $term,
        $schoolClass,
    ))->toThrow(ValidationException::class);
});

it('rejects enrollment when the term belongs to a different session', function () {
    $staff = phase2Staff(phase2School('Session School', 'P2F'));
    $firstSession = phase2Session($staff, '2026/2027');
    $secondSession = phase2Session($staff, '2027/2028');
    $term = phase2Term($staff, $secondSession);
    $schoolClass = phase2Class($staff);
    $student = phase2Student($staff);

    expect(fn () => app(StudentEnrollmentService::class)->enroll(
        $staff,
        $student,
        $firstSession,
        $term,
        $schoolClass,
    ))->toThrow(ValidationException::class);
});

it('rejects moving a term to a session from another school', function () {
    $firstStaff = phase2Staff(phase2School('First School', 'P2F1'));
    $secondStaff = phase2Staff(phase2School('Second School', 'P2F2'));
    $firstSession = phase2Session($firstStaff);
    $secondSession = phase2Session($secondStaff);
    $term = phase2Term($firstStaff, $firstSession);

    expect(fn () => app(TermService::class)->update(
        $firstStaff,
        $term,
        $secondSession,
        ['name' => 'Moved Term'],
    ))->toThrow(ValidationException::class);
});

it('preserves enrollment history across academic sessions and terms', function () {
    $staff = phase2Staff(phase2School('History School', 'P2G'));
    $firstSession = phase2Session($staff, '2026/2027');
    $secondSession = phase2Session($staff, '2027/2028');
    $firstTerm = phase2Term($staff, $firstSession, 'FIRST-2026');
    $secondTerm = phase2Term($staff, $secondSession, 'FIRST-2027');
    $schoolClass = phase2Class($staff);
    $student = phase2Student($staff);
    $service = app(StudentEnrollmentService::class);

    $service->enroll($staff, $student, $firstSession, $firstTerm, $schoolClass);
    $service->enroll($staff, $student, $secondSession, $secondTerm, $schoolClass);

    expect($student->enrollments()->count())->toBe(2);
});

it('rejects duplicate enrollment for the same student session and term', function () {
    $staff = phase2Staff(phase2School('Duplicate School', 'P2H'));
    $session = phase2Session($staff);
    $term = phase2Term($staff, $session);
    $schoolClass = phase2Class($staff);
    $student = phase2Student($staff);
    $service = app(StudentEnrollmentService::class);

    $service->enroll($staff, $student, $session, $term, $schoolClass);

    expect(fn () => $service->enroll(
        $staff,
        $student,
        $session,
        $term,
        $schoolClass,
    ))->toThrow(QueryException::class);
});

it('scopes service queries and policies to the staff school', function () {
    $firstStaff = phase2Staff(phase2School('First School', 'P2I1'));
    $secondStaff = phase2Staff(phase2School('Second School', 'P2I2'));
    $firstSession = phase2Session($firstStaff, '2026/2027');
    $secondSession = phase2Session($secondStaff, '2027/2028');

    expect(app(AcademicSessionService::class)->forUser($firstStaff)->pluck('id')->all())
        ->toBe([$firstSession->id])
        ->and(Gate::forUser($firstStaff)->allows('view', $firstSession))->toBeTrue()
        ->and(Gate::forUser($firstStaff)->allows('view', $secondSession))->toBeFalse()
        ->and(Gate::forUser($firstStaff)->allows('viewAny', AcademicSession::class))->toBeTrue();
});

it('authorizes every Phase 2A policy within the staff school only', function () {
    $firstStaff = phase2Staff(phase2School('First School', 'P2L1'));
    $secondStaff = phase2Staff(phase2School('Second School', 'P2L2'));
    $firstSession = phase2Session($firstStaff, '2026/2027');
    $secondSession = phase2Session($secondStaff, '2027/2028');
    $firstTerm = phase2Term($firstStaff, $firstSession);
    $secondTerm = phase2Term($secondStaff, $secondSession);
    $firstClass = phase2Class($firstStaff);
    $secondClass = phase2Class($secondStaff);
    $firstStudent = phase2Student($firstStaff);
    $secondStudent = phase2Student($secondStaff);
    $firstEnrollment = app(StudentEnrollmentService::class)->enroll(
        $firstStaff,
        $firstStudent,
        $firstSession,
        $firstTerm,
        $firstClass,
    );
    $secondEnrollment = app(StudentEnrollmentService::class)->enroll(
        $secondStaff,
        $secondStudent,
        $secondSession,
        $secondTerm,
        $secondClass,
    );
    $records = [
        [$firstSession, $secondSession],
        [$firstTerm, $secondTerm],
        [$firstClass, $secondClass],
        [$firstStudent, $secondStudent],
        [$firstEnrollment, $secondEnrollment],
    ];
    $models = [
        AcademicSession::class,
        Term::class,
        SchoolClass::class,
        Student::class,
        StudentEnrollment::class,
    ];
    $unassignedUser = User::factory()->make();

    foreach ($records as [$sameSchool, $otherSchool]) {
        expect(Gate::forUser($firstStaff)->allows('view', $sameSchool))->toBeTrue()
            ->and(Gate::forUser($firstStaff)->allows('view', $otherSchool))->toBeFalse()
            ->and(Gate::forUser($firstStaff)->allows('update', $sameSchool))->toBeTrue()
            ->and(Gate::forUser($firstStaff)->allows('update', $otherSchool))->toBeFalse()
            ->and(Gate::forUser($firstStaff)->allows('delete', $sameSchool))->toBe(
                ! ($sameSchool instanceof Student),
            )
            ->and(Gate::forUser($firstStaff)->allows('delete', $otherSchool))->toBeFalse();
    }

    foreach ($models as $model) {
        expect(Gate::forUser($firstStaff)->allows('create', $model))->toBeTrue()
            ->and(Gate::forUser($unassignedUser)->allows('create', $model))->toBeFalse();
    }
});

it('ignores tampered school ids across all Phase 2A services', function () {
    $school = phase2School('Authoritative School', 'P2M1');
    $otherSchool = phase2School('Tampering School', 'P2M2');
    $staff = phase2Staff($school);
    $session = app(AcademicSessionService::class)->create($staff, [
        'name' => '2026/2027',
        'start_date' => '2026-09-01',
        'end_date' => '2027-07-31',
        'school_id' => $otherSchool->id,
    ]);
    $term = app(TermService::class)->create($staff, $session, [
        'name' => 'First Term',
        'code' => 'FIRST',
        'school_id' => $otherSchool->id,
    ]);
    $schoolClass = app(SchoolClassService::class)->create($staff, [
        'name' => 'JSS 1',
        'school_id' => $otherSchool->id,
    ]);
    $student = app(StudentService::class)->create($staff, [
        'student_id' => 'TAMPER-001',
        'admission_number' => 'TAMPER-ADM-001',
        'first_name' => 'Tampered',
        'last_name' => 'Student',
        'school_id' => $otherSchool->id,
    ]);
    $enrollment = app(StudentEnrollmentService::class)->enroll(
        $staff,
        $student,
        $session,
        $term,
        $schoolClass,
        ['school_id' => $otherSchool->id],
    );

    expect($session->school_id)->toBe($school->id)
        ->and($term->school_id)->toBe($school->id)
        ->and($schoolClass->school_id)->toBe($school->id)
        ->and($student->school_id)->toBe($school->id)
        ->and($enrollment->school_id)->toBe($school->id);
});

it('rejects updates to records owned by another school', function () {
    $firstStaff = phase2Staff(phase2School('First School', 'P2J1'));
    $secondStaff = phase2Staff(phase2School('Second School', 'P2J2'));
    $student = phase2Student($secondStaff);

    expect(fn () => app(StudentService::class)->update($firstStaff, $student, [
        'first_name' => 'Changed',
    ]))->toThrow(ValidationException::class);
});

it('deactivates students without removing enrollment history', function () {
    $staff = phase2Staff(phase2School('Inactive School', 'P2K'));
    $session = phase2Session($staff);
    $term = phase2Term($staff, $session);
    $schoolClass = phase2Class($staff);
    $student = phase2Student($staff);

    app(StudentEnrollmentService::class)->enroll($staff, $student, $session, $term, $schoolClass);
    $inactiveStudent = app(StudentService::class)->deactivate($staff, $student);

    expect($inactiveStudent->status)->toBe('inactive')
        ->and(StudentEnrollment::query()->whereBelongsTo($student)->exists())->toBeTrue();
});
