<?php

declare(strict_types=1);

namespace App\UseCases\Plan;

use App\Enums\PlanStatus;
use App\Exceptions\Plan\PlanInvalidTransitionException;
use App\Models\Plan;
use App\Models\User;
use Illuminate\Support\Facades\DB;

final class UnarchiveAction
{
    public function __invoke(Plan $plan, User $admin): Plan
    {
        return DB::transaction(function () use ($plan, $admin): Plan {
            $plan = Plan::query()->lockForUpdate()->findOrFail($plan->id);

            if ($plan->status !== PlanStatus::Archived) {
                throw PlanInvalidTransitionException::forUnarchive();
            }

            $plan->update([
                'status' => PlanStatus::Draft->value,
                'updated_by_user_id' => $admin->id,
            ]);

            return $plan->fresh();
        });
    }
}
