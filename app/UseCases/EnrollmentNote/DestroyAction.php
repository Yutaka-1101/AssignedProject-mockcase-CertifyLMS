<?php

declare(strict_types=1);

namespace App\UseCases\EnrollmentNote;

use App\Models\EnrollmentNote;

final class DestroyAction
{
    public function __invoke(EnrollmentNote $note): void
    {
        // EnrollmentNote は SoftDeletes を使わないため、delete() で物理削除される。
        $note->delete();
    }
}
