<?php

declare(strict_types=1);

namespace Tests\Feature\Http\MeetingPack;

use App\Enums\MeetingPackStatus;
use App\Models\MeetingPack;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CrudTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_can_create_pack_as_draft_with_default_sort_order(): void
    {
        $admin = User::factory()->admin()->create();

        $response = $this->actingAs($admin)->post(route('admin.meeting-packs.store'), [
            'name' => 'カスタムパック',
            'description' => '説明',
            'meeting_count' => 3,
            'price' => 8000,
            'stripe_price_id' => 'price_custom_pack',
        ]);

        $plan = MeetingPack::query()->firstOrFail();
        $response->assertRedirect(route('admin.meeting-packs.show', $plan));
        $this->assertDatabaseHas('meeting_packs', [
            'id' => $plan->id,
            'name' => 'カスタムパック',
            'description' => '説明',
            'meeting_count' => 3,
            'price' => 8000,
            'stripe_price_id' => 'price_custom_pack',
        ]);
        $this->assertSame(MeetingPackStatus::Draft, $plan->status);
        $this->assertSame(0, $plan->sort_order);
        $this->assertSame($admin->id, $plan->created_by_user_id);
        $this->assertSame($admin->id, $plan->updated_by_user_id);
    }

    public function test_admin_can_update_pack_without_changing_status(): void
    {
        $admin = User::factory()->admin()->create();
        $creator = User::factory()->admin()->create();
        $plan = MeetingPack::factory()->published()->create([
            'name' => '旧パック',
            'description' => '改定前の説明',
            'meeting_count' => 2,
            'price' => 5000,
            'stripe_price_id' => 'price_old_pack',
            'sort_order' => 10,
            'created_by_user_id' => $creator->id,
            'updated_by_user_id' => $creator->id,
        ]);

        $this->actingAs($admin)->patch(route('admin.meeting-packs.update', $plan), [
            'name' => '改定パック',
            'description' => '改定後の説明',
            'meeting_count' => 4,
            'price' => 9000,
            'stripe_price_id' => 'price_updated_pack',
            'sort_order' => 20,
            'status' => MeetingPackStatus::Archived->value,
        ])->assertRedirect(route('admin.meeting-packs.show', $plan));

        $plan->refresh();
        $this->assertDatabaseHas('meeting_packs', [
            'id' => $plan->id,
            'name' => '改定パック',
            'description' => '改定後の説明',
            'meeting_count' => 4,
            'price' => 9000,
            'stripe_price_id' => 'price_updated_pack',
            'sort_order' => 20,
            'created_by_user_id' => $creator->id,
        ]);
        $this->assertSame(MeetingPackStatus::Published, $plan->status);
        $this->assertSame($admin->id, $plan->updated_by_user_id);
    }

    public function test_update_defaults_omitted_sort_order_to_zero(): void
    {
        $admin = User::factory()->admin()->create();
        $plan = MeetingPack::factory()->create(['sort_order' => 25]);

        $this->actingAs($admin)->patch(route('admin.meeting-packs.update', $plan), [
            'name' => $plan->name,
            'description' => $plan->description,
            'meeting_count' => $plan->meeting_count,
            'price' => $plan->price,
        ])->assertRedirect(route('admin.meeting-packs.show', $plan));

        $this->assertSame(0, $plan->fresh()->sort_order);
    }

    public function test_admin_can_physically_delete_draft_and_archived_packs(): void
    {
        $admin = User::factory()->admin()->create();
        $draft = MeetingPack::factory()->draft()->create();
        $archived = MeetingPack::factory()->archived()->create();

        $this->actingAs($admin)
            ->delete(route('admin.meeting-packs.destroy', $draft))
            ->assertRedirect(route('admin.meeting-packs.index'));
        $this->delete(route('admin.meeting-packs.destroy', $archived))
            ->assertRedirect(route('admin.meeting-packs.index'));

        $this->assertDatabaseMissing('meeting_packs', ['id' => $draft->id]);
        $this->assertDatabaseMissing('meeting_packs', ['id' => $archived->id]);
    }

    public function test_admin_cannot_delete_published_pack(): void
    {
        $admin = User::factory()->admin()->create();
        $plan = MeetingPack::factory()->published()->create();

        $this->actingAs($admin)
            ->deleteJson(route('admin.meeting-packs.destroy', $plan))
            ->assertStatus(409);

        $this->assertDatabaseHas('meeting_packs', ['id' => $plan->id]);
    }

    public function test_detail_shows_empty_purchase_history_state_without_payment_model(): void
    {
        $admin = User::factory()->admin()->create();
        $plan = MeetingPack::factory()->create();

        $this->actingAs($admin)
            ->get(route('admin.meeting-packs.show', $plan))
            ->assertOk()
            ->assertViewIs('meeting-pack.management.show')
            ->assertSee('この SKU の購入はまだありません。');
    }
}
