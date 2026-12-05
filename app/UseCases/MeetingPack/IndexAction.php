<?php

declare(strict_types=1);

namespace App\UseCases\MeetingPack;

use App\Enums\MeetingPackStatus;
use App\Models\MeetingPack;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;

final class IndexAction
{
    public function __invoke(
        ?string $keyword = null,
        ?MeetingPackStatus $status = null,
        int $perPage = 20,
    ): LengthAwarePaginator {
        return MeetingPack::query()
            ->when($keyword !== null && $keyword !== '', fn ($query) => $query
                ->where('name', 'LIKE', '%'.$keyword.'%'))
            ->when($status !== null, fn ($query) => $query->where('status', $status->value))
            ->with(['createdBy', 'updatedBy'])
            ->ordered()
            ->paginate($perPage)
            ->withQueryString();
    }
}
