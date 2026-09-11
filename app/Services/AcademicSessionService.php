<?php

namespace App\Services;

use App\Models\AcademicSession;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;

class AcademicSessionService
{
    public function __construct(private readonly SchoolContext $schoolContext) {}

    public function create(User $user, array $attributes): AcademicSession
    {
        $school = $this->schoolContext->schoolFor($user);

        return DB::transaction(function () use ($attributes, $school): AcademicSession {
            $session = new AcademicSession;
            $session->fill(Arr::only($attributes, [
                'name',
                'start_date',
                'end_date',
                'is_current',
            ]));
            $session->school_id = $school->id;
            $session->save();

            return $session;
        });
    }

    public function update(User $user, AcademicSession $session, array $attributes): AcademicSession
    {
        $school = $this->schoolContext->schoolFor($user);
        $this->schoolContext->assertBelongsToSchool($session, $school);

        $session->fill(Arr::only($attributes, [
            'name',
            'start_date',
            'end_date',
            'is_current',
        ]));
        $session->school_id = $school->id;
        $session->save();

        return $session->refresh();
    }

    public function forUser(User $user): Builder
    {
        return $this->schoolContext->queryForUser($user, AcademicSession::class);
    }
}
