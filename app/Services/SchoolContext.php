<?php

namespace App\Services;

use App\Models\School;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;
use LogicException;

class SchoolContext
{
    private const SCHOOL_STATUS_ACTIVE = 'active';

    public function currentSchool(): School
    {
        $schoolId = config('school.id');

        if (! is_int($schoolId) && ! (is_string($schoolId) && ctype_digit($schoolId))) {
            throw new LogicException('The SCHOOL_ID configuration must identify the active school.');
        }

        return School::query()->whereKey((int) $schoolId)->firstOrFail();
    }

    public function schoolFor(User $user): School
    {
        if ($user->school_id === null) {
            throw new AuthorizationException('The user is not assigned to a school.');
        }

        if ($user->status !== User::STATUS_ACTIVE) {
            throw new AuthorizationException('The user account is not active.');
        }

        $school = $user->school()->firstOrFail();

        if ($school->status !== self::SCHOOL_STATUS_ACTIVE) {
            throw new AuthorizationException('The school is not active.');
        }

        return $school;
    }

    /**
     * @param  class-string<Model>  $modelClass
     */
    public function queryForUser(User $user, string $modelClass): Builder
    {
        return $modelClass::query()->where('school_id', $this->schoolFor($user)->id);
    }

    public function assertBelongsToSchool(Model $model, School $school): void
    {
        if ((int) $model->getAttribute('school_id') !== $school->id) {
            throw ValidationException::withMessages([
                'school_id' => 'The record must belong to the selected school.',
            ]);
        }
    }

    public function assertSameSchool(School $school, Model ...$models): void
    {
        foreach ($models as $model) {
            $this->assertBelongsToSchool($model, $school);
        }
    }
}
