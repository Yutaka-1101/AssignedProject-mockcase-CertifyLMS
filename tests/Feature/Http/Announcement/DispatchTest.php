<?php

declare(strict_types=1);

namespace Tests\Feature\Http\Announcement;

use App\Enums\AnnouncementTargetType;
use App\Models\Announcement;
use App\Models\Certification;
use App\Models\Enrollment;
use App\Models\User;
use App\Notifications\BusinessEventNotification;
use App\UseCases\Announcement\StoreAction;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\Channels\DatabaseChannel;
use Illuminate\Notifications\Channels\MailChannel;
use Tests\TestCase;

class DispatchTest extends TestCase
{
    use RefreshDatabase;

    public function test_all_students_notifies_only_in_progress_students_and_records_recipient_count(): void
    {
        $admin = User::factory()->admin()->create();
        $first = User::factory()->student()->inProgress()->create();
        $second = User::factory()->student()->inProgress()->create();
        $invited = User::factory()->student()->invited()->create();
        $graduated = User::factory()->student()->graduated()->create();
        $coach = User::factory()->coach()->inProgress()->create();
        $this->expectMailSends($first, $second);

        $response = $this->actingAs($admin)
            ->post(route('admin.announcements.store'), [
                'title' => 'メンテナンスのお知らせ',
                'body' => '明日はメンテナンスを行います。',
                'target_type' => AnnouncementTargetType::AllStudents->value,
                'target_certification_id' => null,
                'target_user_id' => null,
            ]);

        $announcement = Announcement::query()->sole();
        $response->assertRedirect(route('admin.announcements.show', $announcement))
            ->assertSessionHas('success', 'お知らせを配信しました。')
            ->assertSessionMissing('warning');
        $this->assertSame(2, $announcement->dispatched_count);
        $this->assertNotNull($announcement->dispatched_at);
        $this->assertSame($admin->id, $announcement->created_by_user_id);

        foreach ([$first, $second] as $recipient) {
            $notification = $recipient->notifications()->sole();
            $this->assertSame('admin_announcement', $notification->data['notification_type']);
            $this->assertSame('メンテナンスのお知らせ', $notification->data['title']);
            $this->assertSame('明日はメンテナンスを行います。', $notification->data['message']);
        }
        foreach ([$invited, $graduated, $coach, $admin] as $excluded) {
            $this->assertSame(0, $excluded->notifications()->count());
        }
    }

    public function test_certification_target_includes_only_in_progress_students_with_learning_enrollment(): void
    {
        $admin = User::factory()->admin()->create();
        $certification = Certification::factory()->create();
        $otherCertification = Certification::factory()->create();
        $learning = User::factory()->student()->inProgress()->create();
        $passed = User::factory()->student()->inProgress()->create();
        $failed = User::factory()->student()->inProgress()->create();
        $graduated = User::factory()->student()->graduated()->create();
        $otherCourse = User::factory()->student()->inProgress()->create();

        Enrollment::factory()->for($learning, 'user')->for($certification)->learning()->create();
        Enrollment::factory()->for($passed, 'user')->for($certification)->passed()->create();
        Enrollment::factory()->for($failed, 'user')->for($certification)->failed()->create();
        Enrollment::factory()->for($graduated, 'user')->for($certification)->learning()->create();
        Enrollment::factory()->for($otherCourse, 'user')->for($otherCertification)->learning()->create();
        $this->expectMailSends($learning);

        $response = $this->actingAs($admin)
            ->post(route('admin.announcements.store'), [
                'title' => '資格別のお知らせ',
                'body' => '学習中の方へのお知らせです。',
                'target_type' => AnnouncementTargetType::Certification->value,
                'target_certification_id' => $certification->id,
                'target_user_id' => null,
            ]);

        $announcement = Announcement::query()->sole();
        $response->assertRedirect(route('admin.announcements.show', $announcement));
        $this->assertSame(1, $announcement->dispatched_count);
        $this->assertSame($certification->id, $announcement->target_certification_id);
        $this->assertSame(1, $learning->notifications()->count());
        foreach ([$passed, $failed, $graduated, $otherCourse] as $excluded) {
            $this->assertSame(0, $excluded->notifications()->count());
        }
    }

    public function test_user_target_notifies_only_selected_in_progress_student(): void
    {
        $admin = User::factory()->admin()->create();
        $selected = User::factory()->student()->inProgress()->create();
        $other = User::factory()->student()->inProgress()->create();
        $this->expectMailSends($selected);

        $response = $this->actingAs($admin)
            ->post(route('admin.announcements.store'), [
                'title' => '個別のお知らせ',
                'body' => '個別連絡です。',
                'target_type' => AnnouncementTargetType::User->value,
                'target_certification_id' => null,
                'target_user_id' => $selected->id,
            ]);

        $announcement = Announcement::query()->sole();
        $response->assertRedirect(route('admin.announcements.show', $announcement));
        $this->assertSame(1, $announcement->dispatched_count);
        $this->assertSame($selected->id, $announcement->target_user_id);
        $this->assertSame(1, $selected->notifications()->count());
        $this->assertSame(0, $other->notifications()->count());
    }

    public function test_certification_target_with_no_eligible_students_stops_dispatch(): void
    {
        $admin = User::factory()->admin()->create();
        $certification = Certification::factory()->create();
        $student = User::factory()->student()->inProgress()->create();
        Enrollment::factory()->for($student, 'user')->for($certification)->passed()->create();
        $this->mock(MailChannel::class)->shouldNotReceive('send');

        $this->actingAs($admin)
            ->from(route('admin.announcements.create'))
            ->post(route('admin.announcements.store'), [
                'title' => '対象者なしの資格別配信',
                'body' => '学習中の受講生がいない資格への配信を確認します。',
                'target_type' => AnnouncementTargetType::Certification->value,
                'target_certification_id' => $certification->id,
                'target_user_id' => null,
            ])
            ->assertRedirect(route('admin.announcements.create'))
            ->assertSessionHas('error', '配信対象の受講生がいないため、お知らせを配信できませんでした。');

        $this->assertDatabaseCount('announcements', 0);
        $this->assertDatabaseCount('notifications', 0);
    }

    public function test_no_recipients_stops_dispatch_without_saving_history_or_notifications(): void
    {
        $admin = User::factory()->admin()->create();
        $this->mock(MailChannel::class)->shouldNotReceive('send');

        $this->actingAs($admin)
            ->from(route('admin.announcements.create'))
            ->post(route('admin.announcements.store'), [
                'title' => '対象者なし',
                'body' => '受信者がいない場合の確認です。',
                'target_type' => AnnouncementTargetType::AllStudents->value,
                'target_certification_id' => null,
                'target_user_id' => null,
            ])
            ->assertRedirect(route('admin.announcements.create'))
            ->assertSessionHas('error', '配信対象の受講生がいないため、お知らせを配信できませんでした。');

        $this->assertDatabaseCount('announcements', 0);
        $this->assertDatabaseCount('notifications', 0);
    }

    public function test_database_notification_failure_rolls_back_announcement_and_does_not_send_email(): void
    {
        $admin = User::factory()->admin()->create();
        User::factory()->student()->inProgress()->count(2)->create();
        $exception = new \RuntimeException('Simulated notification database failure');
        $realDatabaseChannel = new DatabaseChannel;
        $databaseSendCount = 0;
        $this->mock(DatabaseChannel::class)
            ->shouldReceive('send')
            ->twice()
            ->andReturnUsing(function ($notifiable, $notification) use (&$databaseSendCount, $exception, $realDatabaseChannel) {
                $databaseSendCount++;

                if ($databaseSendCount === 2) {
                    throw $exception;
                }

                return $realDatabaseChannel->send($notifiable, $notification);
            });
        $this->mock(MailChannel::class)->shouldNotReceive('send');

        try {
            app(StoreAction::class)($admin, [
                'title' => 'DBエラー',
                'body' => 'DB保存失敗の確認です。',
                'target_type' => AnnouncementTargetType::AllStudents->value,
            ]);
            $this->fail('通知のDB保存失敗時は配信全体がロールバックされるはずです。');
        } catch (\RuntimeException $caught) {
            $this->assertSame($exception, $caught);
        }

        $this->assertSame(2, $databaseSendCount);
        $this->assertDatabaseCount('announcements', 0);
        $this->assertDatabaseCount('notifications', 0);
    }

    public function test_mail_failure_does_not_remove_database_notifications_or_stop_later_recipients(): void
    {
        $admin = User::factory()->admin()->create();
        $first = User::factory()->student()->inProgress()->create();
        $second = User::factory()->student()->inProgress()->create();
        $exception = new \RuntimeException('Simulated announcement mail failure');
        $mailSendCount = 0;
        $attemptedRecipientIds = [];
        $this->mock(ExceptionHandler::class)->shouldReceive('report')->once()->with($exception);
        $mailChannel = $this->mock(MailChannel::class);
        $mailChannel->shouldReceive('send')->twice()->andReturnUsing(function ($recipient) use (&$mailSendCount, &$attemptedRecipientIds, $exception) {
            $mailSendCount++;
            $attemptedRecipientIds[] = $recipient->id;
            if ($mailSendCount === 1) {
                throw $exception;
            }

            return null;
        });

        $response = $this->actingAs($admin)
            ->post(route('admin.announcements.store'), [
                'title' => 'メール障害時のお知らせ',
                'body' => 'メール送信失敗時もアプリ内通知を残します。',
                'target_type' => AnnouncementTargetType::AllStudents->value,
                'target_certification_id' => null,
                'target_user_id' => null,
            ]);

        $announcement = Announcement::query()->sole();
        $response->assertRedirect(route('admin.announcements.show', $announcement))
            ->assertSessionHas('warning', 'アプリ内通知を配信しましたが、メール送信に失敗した受講生がいます（1件）。')
            ->assertSessionMissing('success');

        $this->assertSame(2, $mailSendCount);
        $this->assertEqualsCanonicalizing([$first->id, $second->id], $attemptedRecipientIds);
        $this->assertSame(1, $first->notifications()->count());
        $this->assertSame(1, $second->notifications()->count());
        $this->assertSame(2, $announcement->dispatched_count);
    }

    public function test_all_mail_failures_show_warning_and_preserve_history_and_database_notifications(): void
    {
        $admin = User::factory()->admin()->create();
        $recipients = User::factory()->student()->inProgress()->count(2)->create();
        $exception = new \RuntimeException('Simulated all announcement mails failing');
        $this->mock(ExceptionHandler::class)->shouldReceive('report')->twice()->with($exception);
        $mailChannel = $this->mock(MailChannel::class);
        foreach ($recipients as $expectedRecipient) {
            $mailChannel->shouldReceive('send')
                ->once()
                ->withArgs(fn ($recipient, $notification): bool => $recipient instanceof User
                    && $recipient->is($expectedRecipient)
                    && $notification instanceof BusinessEventNotification
                    && $notification->notificationType === 'admin_announcement')
                ->andThrow($exception);
        }

        $response = $this->actingAs($admin)
            ->post(route('admin.announcements.store'), [
                'title' => 'メール全件失敗のお知らせ',
                'body' => 'メールが全件失敗してもアプリ内通知は配信済みです。',
                'target_type' => AnnouncementTargetType::AllStudents->value,
            ]);

        $announcement = Announcement::query()->sole();
        $response->assertRedirect(route('admin.announcements.show', $announcement))
            ->assertSessionHas('warning', 'アプリ内通知を配信しましたが、メール送信に失敗した受講生がいます（2件）。')
            ->assertSessionMissing('success');
        $this->assertSame(2, $announcement->dispatched_count);
        $this->assertDatabaseCount('notifications', 2);
        foreach ($recipients as $recipient) {
            $this->assertSame(1, $recipient->notifications()->count());
        }

        $this->get(route('admin.announcements.show', $announcement))
            ->assertOk()
            ->assertSee('アプリ内通知を配信しましたが、メール送信に失敗した受講生がいます（2件）。');
    }

    private function expectMailSends(User ...$recipients): void
    {
        $mailChannel = $this->mock(MailChannel::class);
        foreach ($recipients as $expectedRecipient) {
            $mailChannel->shouldReceive('send')
                ->once()
                ->withArgs(fn ($recipient, $notification): bool => $recipient instanceof User
                    && $recipient->is($expectedRecipient)
                    && $notification instanceof BusinessEventNotification
                    && $notification->notificationType === 'admin_announcement')
                ->andReturnNull();
        }
    }
}
