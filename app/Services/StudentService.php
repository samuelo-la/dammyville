<?php

namespace App\Services;

use App\Models\Student;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;

class StudentService
{
    public function __construct(private readonly SchoolContext $schoolContext) {}

    public function create(User $user, array $attributes): Student
    {
        $school = $this->schoolContext->schoolFor($user);

        return DB::transaction(function () use ($attributes, $school): Student {
            $student = new Student;
            $student->fill(Arr::only($attributes, [
                'student_id',
                'admission_number',
                'first_name',
                'last_name',
                'gender',
                'date_of_birth',
            ]));
            $student->school_id = $school->id;
            $student->save();

            return $student;
        });
    }

    public function update(User $user, Student $student, array $attributes): Student
    {
        $school = $this->schoolContext->schoolFor($user);
        $this->schoolContext->assertBelongsToSchool($student, $school);

        $student->fill(Arr::only($attributes, [
            'student_id',
            'admission_number',
            'first_name',
            'last_name',
            'gender',
            'date_of_birth',
        ]));
        $student->school_id = $school->id;
        $student->save();

        return $student->refresh();
    }

    public function deactivate(User $user, Student $student): Student
    {
        $school = $this->schoolContext->schoolFor($user);
        $this->schoolContext->assertBelongsToSchool($student, $school);
        $student->status = 'inactive';
        $student->save();

        return $student->refresh();
    }

    public function forUser(User $user): Builder
    {
        return $this->schoolContext->queryForUser($user, Student::class);
    }
}
