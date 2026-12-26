<?php

declare(strict_types=1);

namespace App\UseCases\EnrollmentNote;

use App\Models\Enrollment;
use App\Models\User;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;

final class StoreAction
{
    public function __invoke(Enrollment $enrollment, User $author, string $body): void
    {
        DB::transaction(function () use ($enrollment, $author, $body): void {
            // 親の論理削除と同時にメモを作成しないよう、Enrollment::DestroyAction と同じ行をロックする。
            $lockedEnrollment = Enrollment::withTrashed()
                ->lockForUpdate()
                ->findOrFail($enrollment->getKey());

            if ($lockedEnrollment->trashed()) {
                throw (new ModelNotFoundException)->setModel(Enrollment::class, [$enrollment->getKey()]);
            }

            $lockedEnrollment->notes()->create([
                'author_id' => $author->id,
                'body' => $body,
            ]);
        });
    }
}
