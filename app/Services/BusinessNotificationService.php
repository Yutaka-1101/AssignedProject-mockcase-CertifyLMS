<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Models\ChatMessage;
use App\Models\Meeting;
use App\Models\QaReply;
use App\Models\User;
use App\Notifications\BusinessEventNotification;
use Throwable;

/** 業務イベントごとの通知先を決め、受講中の受講生・コーチへ通知する。 */
final class BusinessNotificationService
{
    public function chatMessageReceived(ChatMessage $message): void
    {
        $message->loadMissing(['sender', 'chatRoom.members.user']);
        $room = $message->chatRoom;

        foreach ($room->members as $member) {
            $recipient = $member->user;
            if ($recipient === null || $recipient->id === $message->sender_user_id) {
                continue;
            }

            $this->sendIfEligible(
                $recipient,
                new BusinessEventNotification(
                    notificationType: 'chat_message_received',
                    title: '新しいチャットメッセージ',
                    message: $message->sender?->name.'さんからメッセージが届きました。',
                    targetUrl: route('chat.show', $room, false),
                ),
            );
        }
    }

    public function qaReplyReceived(QaReply $reply): void
    {
        $reply->loadMissing('qaThread.user');
        $thread = $reply->qaThread;
        $recipient = $thread?->user;

        if ($recipient === null || $recipient->id === $reply->user_id) {
            return;
        }

        $this->sendIfEligible(
            $recipient,
            new BusinessEventNotification(
                notificationType: 'qa_reply_received',
                title: '質問掲示板に回答が届きました',
                message: '「'.$thread->title.'」に回答が投稿されました。',
                targetUrl: route('qa-board.show', $thread, false),
            ),
        );
    }

    public function meetingReserved(Meeting $meeting): void
    {
        $meeting->loadMissing('coach');
        $coach = $meeting->coach;

        if ($coach === null) {
            return;
        }

        $this->sendIfEligible(
            $coach,
            new BusinessEventNotification(
                notificationType: 'meeting_reserved',
                title: '面談が予約されました',
                message: $meeting->scheduled_at->format('Y/m/d H:i').'の面談が予約されました。',
                targetUrl: route('coach.meetings.index', [], false),
            ),
        );
    }

    public function meetingCanceled(Meeting $meeting): void
    {
        $meeting->loadMissing(['student', 'coach']);

        $recipient = match ($meeting->canceled_by_user_id) {
            $meeting->student_id => $meeting->coach,
            $meeting->coach_id => $meeting->student,
            default => null,
        };

        if ($recipient === null) {
            return;
        }

        $targetRoute = $recipient->role === UserRole::Coach
            ? 'coach.meetings.index'
            : 'meetings.index';

        $this->sendIfEligible(
            $recipient,
            new BusinessEventNotification(
                notificationType: 'meeting_canceled',
                title: '面談がキャンセルされました',
                message: $meeting->scheduled_at->format('Y/m/d H:i').'の面談がキャンセルされました。',
                targetUrl: route($targetRoute, [], false),
            ),
        );
    }

    private function sendIfEligible(User $recipient, BusinessEventNotification $notification): void
    {
        if (! in_array($recipient->role, [UserRole::Student, UserRole::Coach], true)
            || $recipient->status !== UserStatus::InProgress) {
            return;
        }

        $recipient->notifyNow($notification, ['database']);

        // メール障害で業務操作や後続の受信者への通知を中断しない。
        try {
            $recipient->notifyNow($notification, ['mail']);
        } catch (Throwable $e) {
            report($e);
        }
    }
}
