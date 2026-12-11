<?php

declare(strict_types=1);

namespace App\UseCases\Plan;

use App\Enums\PlanStatus;
use App\Exceptions\Plan\PlanNotDeletableException;
use App\Models\Plan;
use Illuminate\Support\Facades\DB;

final class DestroyAction
{
    public function __invoke(Plan $plan): void
    {
        DB::transaction(function () use ($plan): void {
            $plan = Plan::query()->lockForUpdate()->findOrFail($plan->id);

            if (
                $plan->status !== PlanStatus::Draft
                || $plan->users()->withTrashed()->exists()
                || $plan->userPlanLogs()->exists()
            ) {
                throw new PlanNotDeletableException;
            }

            $plan->delete();
        });
    }
}
