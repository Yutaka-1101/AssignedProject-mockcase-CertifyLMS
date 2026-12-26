<?php

declare(strict_types=1);

namespace App\UseCases\EnrollmentNote;

use App\Models\EnrollmentNote;

final class UpdateAction
{
    public function __invoke(EnrollmentNote $note, string $body): void
    {
        $note->update(['body' => $body]);
    }
}
