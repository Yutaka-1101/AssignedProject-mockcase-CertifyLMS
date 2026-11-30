<?php

declare(strict_types=1);

namespace App\UseCases\QaThread;

use App\Models\QaReply;
use App\Models\QaThread;
use App\Models\User;

final class ReplyStoreAction
{
    /** @param array{body: string} $validated */
    public function __invoke(User $user, QaThread $thread, array $validated): QaReply
    {
        return QaReply::create([
            'user_id' => $user->id,
            'qa_thread_id' => $thread->id,
            'body' => $validated['body'],
        ]);
    }
}
