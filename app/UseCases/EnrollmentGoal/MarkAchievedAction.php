<?php

declare(strict_types=1);

namespace App\UseCases\EnrollmentGoal;

use App\Models\EnrollmentGoal;

final class MarkAchievedAction
{
    public function __invoke(EnrollmentGoal $goal): void
    {
        $now = now();

        // 条件付き UPDATE により、重複送信で最初の達成日時を上書きしない。
        EnrollmentGoal::query()
            ->whereKey($goal->getKey())
            ->whereNull('achieved_at')
            ->update(['achieved_at' => $now, 'updated_at' => $now]);
    }
}
