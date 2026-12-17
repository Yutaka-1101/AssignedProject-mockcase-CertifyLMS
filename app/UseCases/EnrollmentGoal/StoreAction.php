<?php

declare(strict_types=1);

namespace App\UseCases\EnrollmentGoal;

use App\Models\Enrollment;
use App\Models\EnrollmentGoal;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;

final class StoreAction
{
    /** @param array{title: string, description?: ?string, target_date?: ?string} $attributes */
    public function __invoke(Enrollment $enrollment, array $attributes): EnrollmentGoal
    {
        return DB::transaction(function () use ($enrollment, $attributes): EnrollmentGoal {
            // 受講登録解除と同時に目標を追加して孤児データが残る競合を防ぐ。
            $lockedEnrollment = Enrollment::withTrashed()
                ->lockForUpdate()
                ->findOrFail($enrollment->getKey());

            if ($lockedEnrollment->trashed()) {
                throw (new ModelNotFoundException)->setModel(Enrollment::class, [$enrollment->getKey()]);
            }

            return $lockedEnrollment->goals()->create($attributes);
        });
    }
}
