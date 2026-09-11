<?php

namespace App\Services;

use App\Models\AcademicSession;
use App\Models\Term;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;

class TermService
{
    public function __construct(private readonly SchoolContext $schoolContext) {}

    public function create(User $user, AcademicSession $session, array $attributes): Term
    {
        $school = $this->schoolContext->schoolFor($user);
        $this->schoolContext->assertBelongsToSchool($session, $school);

        return DB::transaction(function () use ($attributes, $school, $session): Term {
            $term = new Term;
            $term->fill(Arr::only($attributes, ['name', 'code', 'sort_order']));
            $term->school_id = $school->id;
            $term->academic_session_id = $session->id;
            $term->save();

            return $term;
        });
    }

    public function update(
        User $user,
        Term $term,
        AcademicSession $session,
        array $attributes,
    ): Term {
        $school = $this->schoolContext->schoolFor($user);
        $this->schoolContext->assertBelongsToSchool($term, $school);
        $this->schoolContext->assertBelongsToSchool($session, $school);

        $term->fill(Arr::only($attributes, ['name', 'code', 'sort_order']));
        $term->school_id = $school->id;
        $term->academic_session_id = $session->id;
        $term->save();

        return $term->refresh();
    }

    public function forUser(User $user): Builder
    {
        return $this->schoolContext->queryForUser($user, Term::class);
    }
}
