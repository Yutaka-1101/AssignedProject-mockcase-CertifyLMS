<?php

declare(strict_types=1);

namespace Tests\Feature\Http\MeetingPack;

use App\Enums\MeetingPackStatus;
use App\Models\MeetingPack;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class StateTransitionTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_can_follow_draft_published_archived_draft_lifecycle(): void
    {
        $admin = User::factory()->admin()->create();
        $otherAdmin = User::factory()->admin()->create();
        $plan = MeetingPack::factory()->draft()->create([
            'created_by_user_id' => $otherAdmin->id,
            'updated_by_user_id' => $otherAdmin->id,
        ]);

        $this->actingAs($admin)
            ->post(route('admin.meeting-packs.publish', $plan))
            ->assertRedirect(route('admin.meeting-packs.show', $plan));
        $this->assertSame(MeetingPackStatus::Published, $plan->fresh()->status);
        $this->assertSame($admin->id, $plan->fresh()->updated_by_user_id);

        $this->actingAs($otherAdmin)->post(route('admin.meeting-packs.archive', $plan))
            ->assertRedirect(route('admin.meeting-packs.show', $plan));
        $this->assertSame(MeetingPackStatus::Archived, $plan->fresh()->status);
        $this->assertSame($otherAdmin->id, $plan->fresh()->updated_by_user_id);

        $this->actingAs($admin)->post(route('admin.meeting-packs.unarchive', $plan))
            ->assertRedirect(route('admin.meeting-packs.show', $plan));
        $this->assertSame(MeetingPackStatus::Draft, $plan->fresh()->status);
        $this->assertSame($admin->id, $plan->fresh()->updated_by_user_id);

        $this->actingAs($otherAdmin)->post(route('admin.meeting-packs.publish', $plan))
            ->assertRedirect(route('admin.meeting-packs.show', $plan));
        $this->assertSame(MeetingPackStatus::Published, $plan->fresh()->status);
        $this->assertSame($otherAdmin->id, $plan->fresh()->updated_by_user_id);
    }

    public function test_invalid_transitions_are_rejected_without_changing_status(): void
    {
        $admin = User::factory()->admin()->create();
        $draft = MeetingPack::factory()->draft()->create();
        $published = MeetingPack::factory()->published()->create();
        $archived = MeetingPack::factory()->archived()->create();

        $attempts = [
            [$draft, 'archive'],
            [$draft, 'unarchive'],
            [$published, 'publish'],
            [$published, 'unarchive'],
            [$archived, 'publish'],
            [$archived, 'archive'],
        ];

        $this->actingAs($admin);
        foreach ($attempts as [$plan, $transition]) {
            $this->from(route('admin.meeting-packs.show', $plan))
                ->post(route('admin.meeting-packs.'.$transition, $plan))
                ->assertRedirect(route('admin.meeting-packs.show', $plan))
                ->assertSessionHas('error');
        }

        $this->assertSame(MeetingPackStatus::Draft, $draft->fresh()->status);
        $this->assertSame(MeetingPackStatus::Published, $published->fresh()->status);
        $this->assertSame(MeetingPackStatus::Archived, $archived->fresh()->status);
    }
}
