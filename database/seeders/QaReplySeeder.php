<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Models\Certification;
use App\Models\QaReply;
use App\Models\QaThread;
use App\Models\User;
use Illuminate\Database\Seeder;

class QaReplySeeder extends Seeder
{
    public function run(): void
    {
        $student = User::query()
            ->where('email', 'student@certify-lms.test')
            ->firstOrFail();

        foreach (Certification::query()->published()->orderBy('id')->get() as $certification) {
            $coach = $certification->coaches()->first() ?? $student;

            $unresolvedThread = $this->seededThread($certification, $student, '未解決の質問（回答あり）');
            if ($unresolvedThread !== null) {
                $this->createReplyOnce(
                    $unresolvedThread,
                    $coach,
                    'まずは問題文で問われている内容を整理し、関連する用語や手順を一つずつ確認してみてください。',
                    $unresolvedThread->created_at->copy()->addHour(),
                );
                $this->createReplyOnce(
                    $unresolvedThread,
                    $student,
                    '確認する順番が分かりました。教えていただきありがとうございます。',
                    $unresolvedThread->created_at->copy()->addHours(2),
                );
            }

            $resolvedThread = $this->seededThread($certification, $student, '解決済みの質問（回答あり）');
            if ($resolvedThread !== null) {
                $this->createReplyOnce(
                    $resolvedThread,
                    $coach,
                    '基本事項を確認したうえで、公式の練習問題を解き、間違えた理由を振り返る方法がおすすめです。',
                    $resolvedThread->created_at->copy()->addHour(),
                );
            }
        }
    }

    private function seededThread(Certification $certification, User $student, string $suffix): ?QaThread
    {
        return QaThread::query()
            ->where('certification_id', $certification->id)
            ->where('user_id', $student->id)
            ->where('title', $certification->name.'：'.$suffix)
            ->first();
    }

    private function createReplyOnce(QaThread $thread, User $user, string $body, mixed $createdAt): void
    {
        QaReply::query()->firstOrCreate(
            [
                'qa_thread_id' => $thread->id,
                'user_id' => $user->id,
                'body' => $body,
            ],
            [
                'created_at' => $createdAt,
                'updated_at' => $createdAt,
            ],
        );
    }
}
