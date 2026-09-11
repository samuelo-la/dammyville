<?php

namespace App\Services;

use App\Models\AcademicSession;
use App\Models\FeeStructure;
use App\Models\FeeType;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Term;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class FeeStructureService
{
    public function __construct(private readonly SchoolContext $schoolContext) {}

    public function create(
        User $user,
        SchoolClass $schoolClass,
        AcademicSession $session,
        Term $term,
        FeeType $feeType,
        array $attributes,
    ): FeeStructure {
        $school = $this->schoolContext->schoolFor($user);
        $this->validateRelationships($school, $schoolClass, $session, $term, $feeType, $attributes);

        return DB::transaction(function () use ($attributes, $school, $schoolClass, $session, $term, $feeType): FeeStructure {
            $feeStructure = new FeeStructure;
            $feeStructure->fill(Arr::only($attributes, ['amount', 'is_required']));
            $feeStructure->school_id = $school->id;
            $feeStructure->class_id = $schoolClass->id;
            $feeStructure->academic_session_id = $session->id;
            $feeStructure->term_id = $term->id;
            $feeStructure->fee_type_id = $feeType->id;
            $feeStructure->save();

            return $feeStructure;
        });
    }

    public function update(
        User $user,
        FeeStructure $feeStructure,
        SchoolClass $schoolClass,
        AcademicSession $session,
        Term $term,
        FeeType $feeType,
        array $attributes,
    ): FeeStructure {
        $school = $this->schoolContext->schoolFor($user);
        $this->schoolContext->assertBelongsToSchool($feeStructure, $school);
        $this->validateRelationships($school, $schoolClass, $session, $term, $feeType, $attributes);

        $feeStructure->fill(Arr::only($attributes, ['amount', 'is_required']));
        $feeStructure->school_id = $school->id;
        $feeStructure->class_id = $schoolClass->id;
        $feeStructure->academic_session_id = $session->id;
        $feeStructure->term_id = $term->id;
        $feeStructure->fee_type_id = $feeType->id;
        $feeStructure->save();

        return $feeStructure->refresh();
    }

    public function forUser(User $user): Builder
    {
        return $this->schoolContext->queryForUser($user, FeeStructure::class);
    }

    private function validateRelationships(
        School $school,
        SchoolClass $schoolClass,
        AcademicSession $session,
        Term $term,
        FeeType $feeType,
        array $attributes,
    ): void {
        $this->schoolContext->assertSameSchool($school, $schoolClass, $session, $term, $feeType);

        if (! is_string($attributes['amount'] ?? null) && ! is_int($attributes['amount'] ?? null)) {
            throw ValidationException::withMessages([
                'amount' => 'The fee amount must be a non-negative number.',
            ]);
        }

        if (! preg_match('/^\d+(?:\.\d{1,2})?$/', (string) $attributes['amount'])) {
            throw ValidationException::withMessages([
                'amount' => 'The fee amount must be a non-negative number with up to two decimals.',
            ]);
        }

        if ((int) $term->academic_session_id !== (int) $session->id) {
            throw ValidationException::withMessages([
                'term_id' => 'The term must belong to the selected academic session.',
            ]);
        }
    }
}
