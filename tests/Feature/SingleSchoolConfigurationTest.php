<?php

use App\Models\School;
use App\Services\SchoolContext;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

it('uses the explicitly configured school instead of database record order', function () {
    $firstSchool = School::create(['name' => 'First School', 'code' => 'FIRST']);
    $configuredSchool = School::create(['name' => 'Configured School', 'code' => 'CONFIGURED']);
    config(['school.id' => $configuredSchool->id]);

    $activeSchool = app(SchoolContext::class)->currentSchool();

    expect($activeSchool->is($configuredSchool))->toBeTrue()
        ->and($activeSchool->is($firstSchool))->toBeFalse();
});

it('fails explicitly when the authoritative school is not configured', function () {
    School::create(['name' => 'Only School', 'code' => 'ONLY']);
    config(['school.id' => null]);

    expect(fn () => app(SchoolContext::class)->currentSchool())
        ->toThrow(LogicException::class);
});
