<?php

use App\Models\School;
use App\Models\StudentEnrollment;
use App\Models\User;
use App\Services\AcademicSessionService;
use App\Services\FeeStructureService;
use App\Services\FeeTypeService;
use App\Services\InvoiceGenerationService;
use App\Services\SchoolClassService;
use App\Services\StudentEnrollmentService;
use App\Services\StudentService;
use App\Services\TermService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

/**
 * @return array{User, StudentEnrollment}
 */
function timezoneInvoiceContext(): array
{
    $school = School::create(['name' => 'Timezone School', 'code' => 'TZ']);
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
        'student_id' => 'TZ-STU-001',
        'admission_number' => 'TZ-ADM-001',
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

    return [$admin, $enrollment];
}

it('runs the application in the Africa/Lagos timezone', function () {
    expect(config('app.timezone'))->toBe('Africa/Lagos')
        ->and(date_default_timezone_get())->toBe('Africa/Lagos')
        ->and(now()->getTimezone()->getName())->toBe('Africa/Lagos');
});

it('pins MySQL and MariaDB sessions to the Lagos UTC offset', function (string $connection) {
    expect(config("database.connections.{$connection}.timezone"))->toBe('+01:00');
})->with(['mysql', 'mariadb']);

it('dates invoices by the Lagos calendar day when UTC is still on the previous day', function () {
    [$admin, $enrollment] = timezoneInvoiceContext();
    $this->travelTo(CarbonImmutable::parse('2026-11-28 23:30:00', 'UTC'));

    $invoice = app(InvoiceGenerationService::class)->generate($admin, $enrollment);

    expect($invoice->invoice_number)->toStartWith('TZ-20261129-')
        ->and($invoice->fresh()->issued_at->format('Y-m-d H:i'))->toBe('2026-11-29 00:30')
        ->and($invoice->fresh()->issued_at->getTimezone()->getName())->toBe('Africa/Lagos');
});
