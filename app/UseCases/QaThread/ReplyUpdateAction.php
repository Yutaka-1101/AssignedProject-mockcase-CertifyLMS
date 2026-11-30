<?php

declare(strict_types=1);

namespace App\UseCases\QaThread;

use App\Models\QaReply;

final class ReplyUpdateAction
{
    /** @param array{body: string} $validated */
    public function __invoke(QaReply $reply, array $validated): QaReply
    {
        $reply->update(['body' => $validated['body']]);

        return $reply;
    }
}
