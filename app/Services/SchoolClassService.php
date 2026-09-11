<?php

namespace App\Services;

use App\Models\SchoolClass;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;

class SchoolClassService
{
    public function __construct(private readonly SchoolContext $schoolContext) {}

    public function create(User $user, array $attributes): SchoolClass
    {
        $school = $this->schoolContext->schoolFor($user);

        return DB::transaction(function () use ($attributes, $school): SchoolClass {
            $schoolClass = new SchoolClass;
            $schoolClass->fill(Arr::only($attributes, ['name']));
            $schoolClass->school_id = $school->id;
            $schoolClass->save();

            return $schoolClass;
        });
    }

    public function update(User $user, SchoolClass $schoolClass, array $attributes): SchoolClass
    {
        $school = $this->schoolContext->schoolFor($user);
        $this->schoolContext->assertBelongsToSchool($schoolClass, $school);

        $schoolClass->fill(Arr::only($attributes, ['name']));
        $schoolClass->school_id = $school->id;
        $schoolClass->save();

        return $schoolClass->refresh();
    }

    public function forUser(User $user): Builder
    {
        return $this->schoolContext->queryForUser($user, SchoolClass::class);
    }
}
