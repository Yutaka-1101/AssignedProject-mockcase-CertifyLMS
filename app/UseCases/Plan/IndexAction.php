<?php

declare(strict_types=1);

namespace App\UseCases\Plan;

use App\Enums\PlanStatus;
use App\Models\Plan;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;

final class IndexAction
{
    public function __invoke(
        ?string $keyword = null,
        ?PlanStatus $status = null,
        int $perPage = 20,
    ): LengthAwarePaginator {
        return Plan::query()
            ->when($keyword !== null && $keyword !== '', fn ($query) => $query
                ->where('name', 'LIKE', '%'.$keyword.'%'))
            ->when($status !== null, fn ($query) => $query->where('status', $status->value))
            ->withCount(['users' => fn ($query) => $query->withTrashed()])
            ->ordered()
            ->paginate($perPage)
            ->withQueryString();
    }
}
