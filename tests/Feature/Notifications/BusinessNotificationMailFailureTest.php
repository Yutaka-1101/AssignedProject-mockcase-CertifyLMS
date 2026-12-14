<?php

declare(strict_types=1);

namespace Tests\Feature\Notifications;

use App\Enums\MeetingQuotaTransactionType;
use App\Enums\MeetingStatus;
use App\Events\ChatMessageSent;
use App\Models\Certification;
use App\Models\ChatMember;
use App\Models\ChatRoom;
use App\Models\CoachAvailability;
use App\Models\Enrollment;
use App\Models\Meeting;
use App\Models\QaThread;
use App\Models\User;
use App\Notifications\BusinessEventNotification;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\Channels\MailChannel;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\TestCase;

class BusinessNotificationMailFailureTest extends TestCase
{
    use RefreshDatabase;

    public function test_chat_message_is_saved_and_redirects_when_mail_fails(): void
    {
        Event::fake([ChatMessageSent::class]);
        [$student, $coach, $enrollment] = $this->createContext();
        $room = ChatRoom::factory()->for($enrollment)->create();
        foreach ([$student, $coach] as $member) {
            ChatMember::factory()->create(['chat_room_id' => $room->id, 'user_id' => $member->id]);
        }
        $targetUrl = route('chat.show', $room, false);
        $this->expectReportedMailFailure($coach, 'chat_message_received', $targetUrl);

        $this->actingAs($student)
            ->post(route('chat.storeMessage', $room), ['body' => 'メール障害中のメッセージ'])
            ->assertRedirect(route('chat.show', $room))
            ->assertSessionHas('success');

        $this->assertDatabaseHas('chat_messages', [
            'chat_room_id' => $room->id,
            'sender_user_id' => $student->id,
            'body' => 'メール障害中のメッセージ',
        ]);
        $this->assertSame(0, $student->notifications()->count());
        Event::assertDispatched(ChatMessageSent::class);
    }

    public function test_qa_reply_is_saved_and_redirects_when_mail_fails(): void
    {
        [$student, $coach, $enrollment] = $this->createContext();
        $thread = QaThread::factory()->create([
            'user_id' => $student->id,
            'certification_id' => $enrollment->certification_id,
        ]);
        $this->expectReportedMailFailure($student, 'qa_reply_received', route('qa-board.show', $thread, false));

        $this->actingAs($coach)
            ->post(route('qa-board.replies.store', $thread), ['body' => 'メール障害中の回答'])
            ->assertRedirect(route('qa-board.show', $thread));

        $this->assertDatabaseHas('qa_replies', [
            'qa_thread_id' => $thread->id,
            'user_id' => $coach->id,
            'body' => 'メール障害中の回答',
        ]);
        $this->assertSame(0, $coach->notifications()->count());
    }

    public function test_meeting_reservation_is_saved_and_redirects_when_mail_fails(): void
    {
        [$student, $coach, $enrollment] = $this->createContext();
        CoachAvailability::factory()->forCoach($coach)->onDay(1)->timeRange('09:00:00', '18:00:00')->create();
        $scheduledAt = now()->startOfDay()->next(Carbon::MONDAY)->setTime(10, 0);
        $this->expectReportedMailFailure($coach, 'meeting_reserved', route('coach.meetings.index', [], false));

        $response = $this->actingAs($student)->post(route('meetings.store', $enrollment), [
            'scheduled_at' => $scheduledAt->format('Y-m-d\TH:i:s'),
            'topic' => 'メール障害中の予約',
        ]);

        $meeting = Meeting::query()->where('enrollment_id', $enrollment->id)->sole();
        $response->assertRedirect(route('meetings.show', $meeting))->assertSessionHas('success');
        $this->assertSame(MeetingStatus::Reserved, $meeting->status);
        $this->assertSame($coach->id, $meeting->coach_id);
        $this->assertSame($student->id, $meeting->student_id);
        $this->assertTrue($meeting->scheduled_at->equalTo($scheduledAt));
        $this->assertSame('メール障害中の予約', $meeting->topic);
        $this->assertDatabaseHas('meeting_quota_transactions', [
            'user_id' => $student->id,
            'related_meeting_id' => $meeting->id,
            'type' => MeetingQuotaTransactionType::Consumed->value,
            'amount' => -1,
        ]);
        $this->assertSame(0, $student->notifications()->count());
    }

    public function test_meeting_cancellation_is_saved_and_redirects_when_mail_fails(): void
    {
        [$student, $coach] = $this->createContext();
        $meeting = Meeting::factory()->reserved()->forCoach($coach)->forStudent($student)->create([
            'scheduled_at' => now()->addDays(3)->startOfHour(),
        ]);
        $this->expectReportedMailFailure($coach, 'meeting_canceled', route('coach.meetings.index', [], false));

        $this->actingAs($student)->post(route('meetings.cancel', $meeting))
            ->assertRedirect(route('meetings.show', $meeting))
            ->assertSessionHas('success');

        $meeting->refresh();
        $this->assertSame(MeetingStatus::Canceled, $meeting->status);
        $this->assertSame($student->id, $meeting->canceled_by_user_id);
        $this->assertNotNull($meeting->canceled_at);
        $this->assertDatabaseHas('meeting_quota_transactions', [
            'user_id' => $student->id,
            'related_meeting_id' => $meeting->id,
            'type' => MeetingQuotaTransactionType::Refunded->value,
            'amount' => 1,
        ]);
        $this->assertSame(0, $student->notifications()->count());
    }

    /** @return array{User, User, Enrollment} */
    private function createContext(): array
    {
        $student = User::factory()->student()->inProgress()->create(['max_meetings' => 3]);
        $coach = User::factory()->coach()->inProgress()->create(['meeting_url' => 'https://meet.example.com/coach']);
        $admin = User::factory()->admin()->create();
        $certification = Certification::factory()->published()->create();
        $certification->coaches()->attach($coach->id, [
            'id' => (string) Str::ulid(),
            'assigned_by_user_id' => $admin->id,
            'assigned_at' => now(),
        ]);
        $enrollment = Enrollment::factory()->for($student, 'user')->for($certification)->learning()->create();

        return [$student, $coach, $enrollment];
    }

    private function expectReportedMailFailure(User $recipient, string $type, string $targetUrl): void
    {
        $exception = new RuntimeException('Simulated mail delivery failure');
        $this->mock(ExceptionHandler::class)
            ->shouldReceive('report')->once()->with($exception);
        $this->mock(MailChannel::class)
            ->shouldReceive('send')->once()
            ->withArgs(function ($notifiable, $notification) use ($recipient, $type, $targetUrl): bool {
                // メール送信を始める時点で、アプリ内通知の保存が完了している。
                $this->assertSame(1, $recipient->notifications()->count());
                $saved = $recipient->notifications()->sole();
                $this->assertSame(BusinessEventNotification::class, $saved->type);
                $this->assertSame($type, $saved->data['notification_type']);
                $this->assertSame($targetUrl, $saved->data['url']);

                return $notifiable->is($recipient)
                    && $notification instanceof BusinessEventNotification
                    && $notification->notificationType === $type
                    && $notification->targetUrl === $targetUrl;
            })
            ->andThrow($exception);
    }
}
