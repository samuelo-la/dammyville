<?php

use App\Models\Invoice;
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
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\DB;

/*
 * These tests commit real data so a second database connection can see it and
 * contend for row locks, which the transaction-wrapped RefreshDatabase cannot do.
 */
uses(DatabaseTruncation::class);

afterEach(function () {
    $this->truncateTablesForAllConnections();
});

function concurrencyCompetitor(): ConnectionInterface
{
    config(['database.connections.mysql_competitor' => config('database.connections.mysql')]);

    return DB::connection('mysql_competitor');
}

/**
 * @return array{User, StudentEnrollment}
 */
function concurrencyInvoiceContext(): array
{
    $school = School::create(['name' => 'Concurrency School', 'code' => 'CC']);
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
        'student_id' => 'CC-STU-001',
        'admission_number' => 'CC-ADM-001',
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

it('runs the suite on MySQL with the Lagos session timezone', function () {
    expect(DB::connection()->getDriverName())->toBe('mysql')
        ->and(DB::selectOne('select @@session.time_zone as time_zone')->time_zone)->toBe('+01:00');
});

it('stores money as exact decimals rather than floating point', function () {
    DB::statement('create temporary table decimal_probe (amount decimal(12, 2) not null)');
    DB::table('decimal_probe')->insert(['amount' => '9999999999.99']);
    DB::statement('update decimal_probe set amount = amount + 0.01 - 0.01');

    expect(DB::table('decimal_probe')->value('amount'))->toBe('9999999999.99');
});

it('waits for the enrollment row lock before generating an invoice', function () {
    [$admin, $enrollment] = concurrencyInvoiceContext();
    $competitor = concurrencyCompetitor();
    $competitor->beginTransaction();
    $competitor->table('student_enrollments')->where('id', $enrollment->id)->lockForUpdate()->first();
    DB::statement('set session innodb_lock_wait_timeout = 1');

    $blockedQuery = null;

    try {
        app(InvoiceGenerationService::class)->generate($admin, $enrollment);
    } catch (QueryException $exception) {
        $blockedQuery = $exception;
    } finally {
        $competitor->rollBack();
        DB::purge('mysql_competitor');
    }

    expect($blockedQuery)->toBeInstanceOf(QueryException::class)
        ->and($blockedQuery->getMessage())->toContain('Lock wait timeout exceeded')
        ->and($blockedQuery->getSql())->toContain('from `student_enrollments`')
        ->and($blockedQuery->getSql())->toContain('for update')
        ->and(Invoice::query()->count())->toBe(0);

    expect(app(InvoiceGenerationService::class)->generate($admin, $enrollment)->total_amount)->toBe('1000.00')
        ->and(Invoice::query()->count())->toBe(1);
});
