<?php

declare(strict_types=1);

namespace App\UseCases\EnrollmentGoal;

use App\Models\EnrollmentGoal;

final class UnmarkAchievedAction
{
    public function __invoke(EnrollmentGoal $goal): void
    {
        // 条件付き UPDATE により、重複送信を安全に未達成状態へ揃える。
        EnrollmentGoal::query()
            ->whereKey($goal->getKey())
            ->whereNotNull('achieved_at')
            ->update(['achieved_at' => null, 'updated_at' => now()]);
    }
}
