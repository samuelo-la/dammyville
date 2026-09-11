<?php

namespace App\Services;

use App\Models\FeeType;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;

class FeeTypeService
{
    public function __construct(private readonly SchoolContext $schoolContext) {}

    public function create(User $user, array $attributes): FeeType
    {
        $school = $this->schoolContext->schoolFor($user);

        return DB::transaction(function () use ($attributes, $school): FeeType {
            $feeType = new FeeType;
            $feeType->fill(Arr::only($attributes, ['name', 'code', 'description', 'is_active']));
            $feeType->school_id = $school->id;
            $feeType->save();

            return $feeType;
        });
    }

    public function update(User $user, FeeType $feeType, array $attributes): FeeType
    {
        $school = $this->schoolContext->schoolFor($user);
        $this->schoolContext->assertBelongsToSchool($feeType, $school);
        $feeType->fill(Arr::only($attributes, ['name', 'code', 'description', 'is_active']));
        $feeType->school_id = $school->id;
        $feeType->save();

        return $feeType->refresh();
    }

    public function forUser(User $user): Builder
    {
        return $this->schoolContext->queryForUser($user, FeeType::class);
    }
}
