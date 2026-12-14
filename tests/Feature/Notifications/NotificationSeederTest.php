<?php

declare(strict_types=1);

namespace Tests\Feature\Notifications;

use App\Models\ChatMember;
use App\Models\ChatRoom;
use App\Models\Enrollment;
use App\Models\Meeting;
use App\Models\QaThread;
use App\Models\User;
use Database\Seeders\NotificationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class NotificationSeederTest extends TestCase
{
    use RefreshDatabase;

    public function test_seeder_creates_consistent_notifications_without_duplicates(): void
    {
        $this->travelTo(now()->startOfSecond());
        $student = User::factory()->student()->inProgress()->create(['email' => 'student@certify-lms.test']);
        $coach = User::factory()->coach()->inProgress()->create(['email' => 'coach@certify-lms.test']);
        $enrollment = Enrollment::factory()->for($student, 'user')->learning()->create();
        $room = ChatRoom::factory()->for($enrollment)->create();
        foreach ([$student, $coach] as $member) {
            ChatMember::factory()->create(['chat_room_id' => $room->id, 'user_id' => $member->id]);
        }
        QaThread::factory()->create(['user_id' => $student->id, 'certification_id' => $enrollment->certification_id]);
        Meeting::factory()->reserved()->forEnrollment($enrollment)->forCoach($coach)->create([
            'scheduled_at' => now()->addDay()->startOfHour(),
        ]);

        $this->seed(NotificationSeeder::class);

        $snapshots = [];
        foreach ([$student, $coach] as $user) {
            $notifications = $user->notifications()->reorder()->orderBy('id')->get();
            $this->assertCount(25, $notifications);
            $this->assertSame(9, $notifications->whereNotNull('read_at')->count());
            $this->assertSame(16, $notifications->whereNull('read_at')->count());
            $expectedTypes = $user->is($student)
                ? ['chat_message_received', 'qa_reply_received']
                : ['chat_message_received', 'meeting_reserved'];
            $this->assertSame($expectedTypes, $notifications->pluck('data.notification_type')->unique()->sort()->values()->all());

            foreach ($notifications as $notification) {
                $this->assertTrue($notification->created_at->lessThanOrEqualTo(now()));
                $this->assertTrue($notification->updated_at->lessThanOrEqualTo(now()));
                if ($notification->read_at === null) {
                    $this->assertTrue($notification->updated_at->equalTo($notification->created_at));
                } else {
                    $this->assertTrue($notification->created_at->lessThanOrEqualTo($notification->read_at));
                    $this->assertTrue($notification->read_at->lessThanOrEqualTo($notification->updated_at));
                    $this->assertTrue($notification->read_at->lessThanOrEqualTo(now()));
                }
            }
            $snapshots[$user->id] = $notifications->toArray();
        }

        $this->travel(1)->hours();
        $this->seed(NotificationSeeder::class);

        $this->assertDatabaseCount('notifications', 50);
        foreach ([$student, $coach] as $user) {
            $this->assertSame($snapshots[$user->id], $user->notifications()->reorder()->orderBy('id')->get()->toArray());
        }
    }
}
