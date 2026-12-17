<?php

declare(strict_types=1);

namespace App\UseCases\EnrollmentGoal;

use App\Models\EnrollmentGoal;

final class UpdateAction
{
    /** @param array{title: string, description?: ?string, target_date?: ?string} $attributes */
    public function __invoke(EnrollmentGoal $goal, array $attributes): void
    {
        $goal->update($attributes);
    }
}
