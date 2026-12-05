<?php

declare(strict_types=1);

namespace App\UseCases\MeetingPack;

use App\Enums\MeetingPackStatus;
use App\Exceptions\MeetingPack\MeetingPackNotDeletableException;
use App\Models\MeetingPack;
use Illuminate\Support\Facades\DB;

final class DestroyAction
{
    public function __invoke(MeetingPack $plan): void
    {
        DB::transaction(function () use ($plan): void {
            $plan = MeetingPack::query()->lockForUpdate()->findOrFail($plan->id);

            if ($plan->status === MeetingPackStatus::Published) {
                throw new MeetingPackNotDeletableException;
            }

            $plan->delete();
        });
    }
}
