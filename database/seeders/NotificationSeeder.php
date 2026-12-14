<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Enums\MeetingStatus;
use App\Models\ChatRoom;
use App\Models\Meeting;
use App\Models\QaThread;
use App\Models\User;
use App\Notifications\BusinessEventNotification;
use Illuminate\Database\Seeder;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/** 固定の受講生・コーチに既読/未読と複数種別の通知を投入する。 */
final class NotificationSeeder extends Seeder
{
    public function run(): void
    {
        $student = User::query()->where('email', 'student@certify-lms.test')->first();
        $coach = User::query()->where('email', 'coach@certify-lms.test')->first();

        if ($student === null || $coach === null) {
            return;
        }

        $room = ChatRoom::query()
            ->whereHas('members', fn ($query) => $query->where('user_id', $student->id))
            ->whereHas('members', fn ($query) => $query->where('user_id', $coach->id))
            ->first();
        $thread = QaThread::query()->where('user_id', $student->id)->first();
        $reservedMeeting = Meeting::query()
            ->where('coach_id', $coach->id)
            ->where('status', MeetingStatus::Reserved->value)
            ->first();

        $studentTemplates = collect();
        if ($room !== null) {
            $studentTemplates->push([
                'type' => 'chat_message_received',
                'title' => '新しいチャットメッセージ',
                'message' => 'コーチ太郎さんからメッセージが届きました。',
                'url' => route('chat.show', $room, false),
            ]);
        }
        if ($thread !== null) {
            $studentTemplates->push([
                'type' => 'qa_reply_received',
                'title' => '質問掲示板に回答が届きました',
                'message' => '「'.$thread->title.'」に回答が投稿されました。',
                'url' => route('qa-board.show', $thread, false),
            ]);
        }

        $coachTemplates = collect();
        if ($room !== null) {
            $coachTemplates->push([
                'type' => 'chat_message_received',
                'title' => '新しいチャットメッセージ',
                'message' => '受講生花子さんからメッセージが届きました。',
                'url' => route('chat.show', $room, false),
            ]);
        }
        if ($reservedMeeting !== null) {
            $coachTemplates->push([
                'type' => 'meeting_reserved',
                'title' => '面談が予約されました',
                'message' => $reservedMeeting->scheduled_at->format('Y/m/d H:i').'の面談が予約されました。',
                'url' => route('coach.meetings.index', [], false),
            ]);
        }

        $this->seedFor($student, $studentTemplates);
        $this->seedFor($coach, $coachTemplates);
    }

    /** @param Collection<int, array{type: string, title: string, message: string, url: string}> $templates */
    private function seedFor(User $user, $templates): void
    {
        if ($templates->isEmpty()) {
            return;
        }

        $baseTime = now();

        // 25 件でページネーションも確認できるよう、種別テンプレートを繰り返す。
        for ($index = 0; $index < 25; $index++) {
            $template = $templates[$index % $templates->count()];
            $seedKey = $user->id.'-'.$index;
            $exists = $user->notifications()
                ->where('type', BusinessEventNotification::class)
                ->where('data->seed_key', $seedKey)
                ->exists();

            if ($exists) {
                continue;
            }

            $createdAt = $baseTime->copy()->subHours($index + 1);
            $readAt = $index % 3 === 0 ? $createdAt->copy()->addMinutes(30) : null;
            $updatedAt = $readAt ?? $createdAt;

            $user->notifications()->create([
                'id' => (string) Str::uuid(),
                'type' => BusinessEventNotification::class,
                'data' => [
                    'notification_type' => $template['type'],
                    'title' => $template['title'],
                    'message' => $template['message'],
                    'url' => $template['url'],
                    'seed_key' => $seedKey,
                ],
                'read_at' => $readAt,
                'created_at' => $createdAt,
                'updated_at' => $updatedAt,
            ]);
        }
    }
}
