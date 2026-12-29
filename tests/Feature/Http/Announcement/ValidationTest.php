<?php

declare(strict_types=1);

namespace Tests\Feature\Http\Announcement;

use App\Enums\AnnouncementTargetType;
use App\Models\Certification;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\Channels\MailChannel;
use Illuminate\Support\Str;
use Tests\TestCase;

class ValidationTest extends TestCase
{
    use RefreshDatabase;

    public function test_store_accepts_title_and_body_boundary_lengths(): void
    {
        $admin = User::factory()->admin()->create();
        User::factory()->student()->inProgress()->create();
        $this->mock(MailChannel::class)->shouldReceive('send')->once()->andReturnNull();

        $this->actingAs($admin)
            ->post(route('admin.announcements.store'), [
                'title' => str_repeat('題', 200),
                'body' => str_repeat('本文', 2500),
                'target_type' => AnnouncementTargetType::AllStudents->value,
                'target_certification_id' => null,
                'target_user_id' => null,
            ])
            ->assertRedirect();

        $this->assertDatabaseHas('announcements', [
            'title' => str_repeat('題', 200),
            'body' => str_repeat('本文', 2500),
        ]);
    }

    public function test_store_rejects_missing_and_overlong_title_or_body(): void
    {
        $admin = User::factory()->admin()->create();
        $payload = $this->allStudentsPayload();

        $this->actingAs($admin)
            ->from(route('admin.announcements.create'))
            ->post(route('admin.announcements.store'), array_merge($payload, [
                'title' => '',
                'body' => '',
            ]))
            ->assertSessionHasErrors(['title', 'body']);

        $this->post(route('admin.announcements.store'), array_merge($payload, [
            'title' => str_repeat('題', 201),
            'body' => str_repeat('文', 5001),
        ]))->assertSessionHasErrors(['title', 'body']);

        $this->assertDatabaseCount('announcements', 0);
    }

    public function test_target_type_and_target_ids_must_match(): void
    {
        $admin = User::factory()->admin()->create();
        $certification = Certification::factory()->create();
        $student = User::factory()->student()->inProgress()->create();
        $payload = [
            'title' => '対象の検証',
            'body' => '配信対象とIDの組み合わせを確認します。',
        ];

        $this->actingAs($admin)
            ->from(route('admin.announcements.create'))
            ->post(route('admin.announcements.store'), array_merge($payload, [
                'target_type' => 'unknown',
            ]))
            ->assertSessionHasErrors('target_type');

        $this->post(route('admin.announcements.store'), array_merge($payload, [
            'target_certification_id' => null,
            'target_user_id' => null,
        ]))->assertSessionHasErrors('target_type');

        $this->post(route('admin.announcements.store'), array_merge($payload, [
            'target_type' => AnnouncementTargetType::Certification->value,
            'target_certification_id' => null,
        ]))->assertSessionHasErrors([
            'target_certification_id' => '配信対象が資格指定の場合、対象資格を入力してください。',
        ]);

        $this->post(route('admin.announcements.store'), array_merge($payload, [
            'target_type' => AnnouncementTargetType::User->value,
            'target_user_id' => null,
        ]))->assertSessionHasErrors([
            'target_user_id' => '配信対象がユーザー指定の場合、対象受講生を入力してください。',
        ]);

        $this->post(route('admin.announcements.store'), array_merge($payload, [
            'target_type' => AnnouncementTargetType::Certification->value,
            'target_certification_id' => $certification->id,
            'target_user_id' => $student->id,
        ]))->assertSessionHasErrors([
            'target_user_id' => '配信対象が「ユーザー指定」の場合のみ、対象受講生を指定できます。',
        ]);

        $this->post(route('admin.announcements.store'), array_merge($payload, [
            'target_type' => AnnouncementTargetType::User->value,
            'target_user_id' => $student->id,
            'target_certification_id' => $certification->id,
        ]))->assertSessionHasErrors([
            'target_certification_id' => '配信対象が「資格指定」の場合のみ、対象資格を指定できます。',
        ]);

        $this->post(route('admin.announcements.store'), array_merge($payload, [
            'target_type' => AnnouncementTargetType::AllStudents->value,
            'target_certification_id' => $certification->id,
            'target_user_id' => null,
        ]))->assertSessionHasErrors([
            'target_certification_id' => '配信対象が「資格指定」の場合のみ、対象資格を指定できます。',
        ]);

        $this->post(route('admin.announcements.store'), array_merge($payload, [
            'target_type' => AnnouncementTargetType::AllStudents->value,
            'target_certification_id' => null,
            'target_user_id' => $student->id,
        ]))->assertSessionHasErrors([
            'target_user_id' => '配信対象が「ユーザー指定」の場合のみ、対象受講生を指定できます。',
        ]);

        $this->post(route('admin.announcements.store'), array_merge($payload, [
            'target_type' => AnnouncementTargetType::Certification->value,
            'target_certification_id' => (string) Str::ulid(),
            'target_user_id' => null,
        ]))->assertSessionHasErrors('target_certification_id');

        $this->assertDatabaseCount('announcements', 0);
    }

    public function test_user_target_must_be_an_existing_in_progress_student(): void
    {
        $admin = User::factory()->admin()->create();
        $coach = User::factory()->coach()->inProgress()->create();
        $invitedStudent = User::factory()->student()->invited()->create();
        $graduatedStudent = User::factory()->student()->graduated()->create();
        $deletedStudent = User::factory()->student()->inProgress()->create();
        $deletedStudent->delete();
        $payload = [
            'title' => '対象ユーザーの検証',
            'body' => '受講中の受講生だけを選べます。',
            'target_type' => AnnouncementTargetType::User->value,
            'target_certification_id' => null,
        ];

        $this->actingAs($admin)
            ->from(route('admin.announcements.create'))
            ->post(route('admin.announcements.store'), array_merge($payload, [
                'target_user_id' => $coach->id,
            ]))
            ->assertSessionHasErrors('target_user_id');

        $this->post(route('admin.announcements.store'), array_merge($payload, [
            'target_user_id' => $graduatedStudent->id,
        ]))->assertSessionHasErrors('target_user_id');

        $this->post(route('admin.announcements.store'), array_merge($payload, [
            'target_user_id' => $invitedStudent->id,
        ]))->assertSessionHasErrors('target_user_id');

        $this->post(route('admin.announcements.store'), array_merge($payload, [
            'target_user_id' => $deletedStudent->id,
        ]))->assertSessionHasErrors('target_user_id');

        $this->post(route('admin.announcements.store'), array_merge($payload, [
            'target_user_id' => '01invalid-user-id',
        ]))->assertSessionHasErrors('target_user_id');

        $this->assertDatabaseCount('announcements', 0);
    }

    public function test_store_rejects_array_target_ids_without_dispatching(): void
    {
        $admin = User::factory()->admin()->create();
        $certification = Certification::factory()->create();
        $students = User::factory()->student()->inProgress()->count(2)->create();
        $this->mock(MailChannel::class)->shouldNotReceive('send');

        foreach ([
            [AnnouncementTargetType::Certification, 'target_certification_id', [$certification->id]],
            [AnnouncementTargetType::User, 'target_user_id', $students->pluck('id')->all()],
        ] as [$targetType, $field, $ids]) {
            $this->actingAs($admin)
                ->postJson(route('admin.announcements.store'), array_merge($this->allStudentsPayload(), [
                    'target_type' => $targetType->value,
                    $field => $ids,
                ]))
                ->assertUnprocessable()
                ->assertJsonValidationErrors($field);

            $this->assertDatabaseCount('announcements', 0);
            $this->assertDatabaseCount('notifications', 0);
        }
    }

    /** @return array{title: string, body: string, target_type: string, target_certification_id: null, target_user_id: null} */
    private function allStudentsPayload(): array
    {
        return [
            'title' => 'お知らせ',
            'body' => 'お知らせ本文',
            'target_type' => AnnouncementTargetType::AllStudents->value,
            'target_certification_id' => null,
            'target_user_id' => null,
        ];
    }
}
