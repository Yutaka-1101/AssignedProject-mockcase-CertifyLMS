<?php

declare(strict_types=1);

namespace App\UseCases\QaThread;

use App\Enums\CertificationStatus;
use App\Enums\UserRole;
use App\Models\QaThread;
use App\Models\User;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;

final class IndexAction
{
    /** @param array{certification_id?: ?string, status?: ?string, keyword?: ?string} $filters */
    public function __invoke(User $viewer, array $filters): LengthAwarePaginator
    {
        $query = QaThread::query();

        if ($viewer->role === UserRole::Student) {
            $query->whereHas('certification', fn($certifications) => $certifications
                ->where('status', CertificationStatus::Published->value));
        } elseif ($viewer->role === UserRole::Coach) {
            $query->whereHas('certification', fn($certifications) => $certifications
                ->where('status', CertificationStatus::Published->value)
                ->whereHas('coaches', fn($coaches) => $coaches->where('users.id', $viewer->id)));
        }

        if (!empty($filters['certification_id'])) {
            $query->where('certification_id', $filters['certification_id']);
        }

        if (!empty($filters['status'])) {
            $query->where('status', $filters['status']);
        }

        $keyword = $filters['keyword'] ?? null;
        if ($keyword !== null && $keyword !== '') {
            $query->where(fn($search) => $search
                ->where('title', 'like', '%' . $keyword . '%')
                ->orWhere('body', 'like', '%' . $keyword . '%'));
        }

        return $query
            ->with(['user', 'certification'])
            ->withCount('replies')
            ->latest()
            ->paginate(10)
            ->withQueryString();
    }
}
