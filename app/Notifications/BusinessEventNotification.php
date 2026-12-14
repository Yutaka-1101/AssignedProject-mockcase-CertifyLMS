<?php

declare(strict_types=1);

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * 業務イベント通知。アプリ内通知とメールで共通のタイトル・本文・遷移先を保持する。
 */
final class BusinessEventNotification extends Notification
{
    use Queueable;

    public function __construct(
        public readonly string $notificationType,
        public readonly string $title,
        public readonly string $message,
        public readonly string $targetUrl,
    ) {}

    /** @return array<int, string> */
    public function via(object $notifiable): array
    {
        return ['database', 'mail'];
    }

    /** @return array{notification_type: string, title: string, message: string, url: string} */
    public function toDatabase(object $notifiable): array
    {
        return [
            'notification_type' => $this->notificationType,
            'title' => $this->title,
            'message' => $this->message,
            'url' => $this->targetUrl,
        ];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject($this->title)
            ->greeting($this->title)
            ->line($this->message)
            ->action('通知を確認する', url($this->targetUrl))
            ->salutation('Certify LMS');
    }
}
