<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Enums\AnnouncementTargetType;
use App\Enums\EnrollmentStatus;
use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Models\Announcement;
use App\Models\User;
use App\Notifications\BusinessEventNotification;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Seeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/** お知らせ配信の3対象種別と、それぞれの受講生向け通知を投入する。 */
final class AnnouncementSeeder extends Seeder
{
    public function run(): void
    {
        $admin = User::query()->where('email', 'admin@certify-lms.test')->first();
        $student = User::query()
            ->where('email', 'student@certify-lms.test')
            ->where('role', UserRole::Student->value)
            ->where('status', UserStatus::InProgress->value)
            ->first();
        $allStudents = User::query()
            ->where('role', UserRole::Student->value)
            ->where('status', UserStatus::InProgress->value)
            ->orderBy('id')
            ->get();
        $learningEnrollment = $student?->enrollments()
            ->where('status', EnrollmentStatus::Learning->value)
            ->orderBy('id')
            ->first();

        if ($admin === null || $student === null || $allStudents->isEmpty() || $learningEnrollment === null) {
            $this->command?->warn('AnnouncementSeeder: admin・受講中の固定受講生・学習中の受講登録が必要です。');

            return;
        }

        $certification = $learningEnrollment->certification;
        $certificationStudents = User::query()
            ->where('role', UserRole::Student->value)
            ->where('status', UserStatus::InProgress->value)
            ->whereHas('enrollments', fn ($query) => $query
                ->where('certification_id', $certification->id)
                ->where('status', EnrollmentStatus::Learning->value))
            ->orderBy('id')
            ->get();

        $this->seedAnnouncement(
            key: 'all-students',
            admin: $admin,
            title: '【初期データ】全受講生向けメンテナンスのお知らせ',
            body: 'システムメンテナンスを予定しています。全受講生向け配信の確認用データです。',
            targetType: AnnouncementTargetType::AllStudents,
            targetCertificationId: null,
            targetUserId: null,
            recipients: $allStudents,
            dispatchedAt: now()->subDays(3),
        );

        $this->seedAnnouncement(
            key: 'certification-'.$certification->id,
            admin: $admin,
            title: '【初期データ】'.$certification->name.'の教材更新のお知らせ',
            body: '指定資格を学習中の受講生向け配信の確認用データです。',
            targetType: AnnouncementTargetType::Certification,
            targetCertificationId: $certification->id,
            targetUserId: null,
            recipients: $certificationStudents,
            dispatchedAt: now()->subDays(2),
        );

        $this->seedAnnouncement(
            key: 'user-'.$student->id,
            admin: $admin,
            title: '【初期データ】個別フォローのお知らせ',
            body: '指定受講生1名への個別配信の確認用データです。',
            targetType: AnnouncementTargetType::User,
            targetCertificationId: null,
            targetUserId: $student->id,
            recipients: new Collection([$student]),
            dispatchedAt: now()->subDay(),
        );
    }

    /** @param Collection<int, User> $recipients */
    private function seedAnnouncement(
        string $key,
        User $admin,
        string $title,
        string $body,
        AnnouncementTargetType $targetType,
        ?string $targetCertificationId,
        ?string $targetUserId,
        Collection $recipients,
        Carbon $dispatchedAt,
    ): void {
        /** @var Announcement $announcement */
        $announcement = Announcement::query()->firstOrCreate(
            [
                'title' => $title,
                'target_type' => $targetType->value,
                'target_certification_id' => $targetCertificationId,
                'target_user_id' => $targetUserId,
            ],
            [
                'body' => $body,
                'dispatched_count' => $recipients->count(),
                'dispatched_at' => $dispatchedAt,
                'created_by_user_id' => $admin->id,
            ],
        );

        foreach ($recipients as $recipient) {
            $seedKey = $key.'-'.$recipient->id;
            $exists = $recipient->notifications()
                ->where('type', BusinessEventNotification::class)
                ->where('data->announcement_seed_key', $seedKey)
                ->exists();

            if ($exists) {
                continue;
            }

            $recipient->notifications()->create([
                'id' => (string) Str::uuid(),
                'type' => BusinessEventNotification::class,
                'data' => [
                    'notification_type' => 'admin_announcement',
                    'title' => $announcement->title,
                    'message' => $announcement->body,
                    'url' => route('notifications.index', [], false),
                    'announcement_id' => $announcement->id,
                    'announcement_seed_key' => $seedKey,
                ],
                'read_at' => null,
            ]);
        }
    }
}
