<?php

declare(strict_types=1);

namespace Tests\Feature\Http\MeetingPack;

use App\Models\MeetingPack;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ValidationTest extends TestCase
{
    use RefreshDatabase;

    public function test_store_accepts_confirmed_boundary_values_and_large_sort_order(): void
    {
        $admin = User::factory()->admin()->create();

        $input = [
            'name' => str_repeat('a', 100),
            'description' => str_repeat('b', 2000),
            'meeting_count' => 100,
            'price' => 1000000,
            'stripe_price_id' => str_repeat('p', 255),
            'sort_order' => 65536,
        ];

        $response = $this->actingAs($admin)->post(route('admin.meeting-packs.store'), $input);

        $plan = MeetingPack::query()->firstOrFail();
        $response->assertRedirect(route('admin.meeting-packs.show', $plan));
        $this->assertDatabaseHas('meeting_packs', ['id' => $plan->id] + $input);
    }

    public function test_store_rejects_values_outside_configured_limits(): void
    {
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin)->from(route('admin.meeting-packs.create'))
            ->post(route('admin.meeting-packs.store'), [
                'name' => str_repeat('a', 101),
                'description' => str_repeat('b', 2001),
                'meeting_count' => 101,
                'price' => 1000001,
                'stripe_price_id' => str_repeat('p', 256),
                'sort_order' => -1,
            ])
            ->assertRedirect(route('admin.meeting-packs.create'))
            ->assertSessionHasErrors([
                'name',
                'description',
                'meeting_count',
                'price',
                'stripe_price_id',
                'sort_order',
            ]);
    }

    public function test_store_rejects_missing_required_fields_and_non_integer_counts(): void
    {
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin)->from(route('admin.meeting-packs.create'))
            ->post(route('admin.meeting-packs.store'), [
                'name' => '',
                'meeting_count' => '1.5',
                'price' => '',
            ])
            ->assertRedirect(route('admin.meeting-packs.create'))
            ->assertSessionHasErrors(['name', 'meeting_count', 'price']);
    }

    public function test_update_validates_same_limits_and_defaults_missing_sort_order(): void
    {
        $admin = User::factory()->admin()->create();
        $plan = MeetingPack::factory()->create(['sort_order' => 12]);

        $this->actingAs($admin)->patch(route('admin.meeting-packs.update', $plan), [
            'name' => 'Updated pack',
            'description' => null,
            'meeting_count' => 1,
            'price' => 0,
        ])->assertRedirect(route('admin.meeting-packs.show', $plan));

        $this->assertSame(0, $plan->fresh()->sort_order);
        $savedAttributes = $plan->fresh()->getAttributes();

        $this->from(route('admin.meeting-packs.edit', $plan))
            ->patch(route('admin.meeting-packs.update', $plan), [
                'name' => str_repeat('a', 101),
                'description' => str_repeat('b', 2001),
                'meeting_count' => 0,
                'price' => -1,
                'stripe_price_id' => str_repeat('p', 256),
                'sort_order' => -1,
            ])
            ->assertRedirect(route('admin.meeting-packs.edit', $plan))
            ->assertSessionHasErrors([
                'name',
                'description',
                'meeting_count',
                'price',
                'stripe_price_id',
                'sort_order',
            ]);

        $this->assertSame($savedAttributes, $plan->fresh()->getAttributes());
    }

    public function test_index_rejects_unknown_status_and_overlong_keyword(): void
    {
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin)->get(route('admin.meeting-packs.index', [
            'keyword' => str_repeat('k', 101),
            'status' => 'unknown',
        ]))->assertSessionHasErrors(['keyword', 'status']);
    }
}
