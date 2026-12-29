<?php

declare(strict_types=1);

namespace App\UseCases\Announcement;

use App\Enums\AnnouncementTargetType;
use App\Enums\EnrollmentStatus;
use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Exceptions\Announcement\NoAnnouncementRecipientsException;
use App\Models\Announcement;
use App\Models\Enrollment;
use App\Models\User;
use App\Notifications\BusinessEventNotification;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Throwable;

final class StoreAction
{
    /**
     * @param array{title: string, body: string, target_type: string, target_certification_id?: ?string, target_user_id?: ?string} $validated
     *
     * @return array{announcement: Announcement, failed_mail_count: int}
     */
    public function __invoke(User $admin, array $validated): array
    {
        $targetType = AnnouncementTargetType::from($validated['target_type']);
        /** @var array{announcement: Announcement, recipients: Collection<int, User>} $dispatch */
        $dispatch = DB::transaction(function () use ($admin, $validated, $targetType): array {
            $recipients = $this->resolveRecipients($targetType, $validated);

            if ($recipients->isEmpty()) {
                throw new NoAnnouncementRecipientsException;
            }

            $announcement = Announcement::query()->create([
                'title' => $validated['title'],
                'body' => $validated['body'],
                'target_type' => $targetType,
                'target_certification_id' => $targetType === AnnouncementTargetType::Certification
                    ? $validated['target_certification_id']
                    : null,
                'target_user_id' => $targetType === AnnouncementTargetType::User
                    ? $validated['target_user_id']
                    : null,
                'dispatched_count' => $recipients->count(),
                'dispatched_at' => now(),
                'created_by_user_id' => $admin->id,
            ]);

            foreach ($recipients as $recipient) {
                $recipient->notifyNow($this->notification($validated), ['database']);
            }

            return ['announcement' => $announcement, 'recipients' => $recipients];
        });

        $announcement = $dispatch['announcement'];
        $recipients = $dispatch['recipients'];
        $failedMailCount = 0;

        // 外部メール送信はDBトランザクションの外で行う。失敗してもアプリ内通知と他の受信者への配信は維持する。
        foreach ($recipients as $recipient) {
            try {
                $recipient->notifyNow($this->notification($validated), ['mail']);
            } catch (Throwable $exception) {
                $failedMailCount++;
                report($exception);
            }
        }

        return ['announcement' => $announcement, 'failed_mail_count' => $failedMailCount];
    }

    /** @param array{target_certification_id?: ?string, target_user_id?: ?string} $validated
     * @return Collection<int, User>
     */
    private function resolveRecipients(AnnouncementTargetType $targetType, array $validated): Collection
    {
        $query = User::query()
            ->where('role', UserRole::Student->value)
            ->where('status', UserStatus::InProgress->value)
            ->orderBy('id');

        if ($targetType === AnnouncementTargetType::Certification) {
            // 受講登録の状態が同時に変わらないよう、対象登録を先にロックして判定する。
            $studentIds = Enrollment::query()
                ->where('certification_id', $validated['target_certification_id'])
                ->where('status', EnrollmentStatus::Learning->value)
                ->orderBy('id')
                ->lockForUpdate()
                ->pluck('user_id')
                ->unique();
            $query->whereIn('id', $studentIds);
        } elseif ($targetType === AnnouncementTargetType::User) {
            $query->whereKey($validated['target_user_id']);
        }

        return $query->lockForUpdate()->get();
    }

    /** @param array{title: string, body: string} $validated */
    private function notification(array $validated): BusinessEventNotification
    {
        return new BusinessEventNotification(
            notificationType: 'admin_announcement',
            title: $validated['title'],
            message: $validated['body'],
            targetUrl: route('notifications.index', [], false),
        );
    }
}
