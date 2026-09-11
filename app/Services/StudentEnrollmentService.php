<?php

namespace App\Services;

use App\Models\AcademicSession;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Models\StudentEnrollment;
use App\Models\Term;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class StudentEnrollmentService
{
    public function __construct(private readonly SchoolContext $schoolContext) {}

    public function enroll(
        User $user,
        Student $student,
        AcademicSession $session,
        Term $term,
        SchoolClass $schoolClass,
        array $attributes = [],
    ): StudentEnrollment {
        $school = $this->schoolContext->schoolFor($user);
        $this->schoolContext->assertSameSchool($school, $student, $session, $term, $schoolClass);

        if ((int) $term->academic_session_id !== (int) $session->id) {
            throw ValidationException::withMessages([
                'term_id' => 'The term must belong to the selected academic session.',
            ]);
        }

        return DB::transaction(function () use ($school, $student, $session, $term, $schoolClass): StudentEnrollment {
            $enrollment = new StudentEnrollment;
            $enrollment->school_id = $school->id;
            $enrollment->student_id = $student->id;
            $enrollment->academic_session_id = $session->id;
            $enrollment->term_id = $term->id;
            $enrollment->class_id = $schoolClass->id;
            $enrollment->save();

            return $enrollment;
        });
    }

    public function forUser(User $user): Builder
    {
        return $this->schoolContext->queryForUser($user, StudentEnrollment::class);
    }
}
