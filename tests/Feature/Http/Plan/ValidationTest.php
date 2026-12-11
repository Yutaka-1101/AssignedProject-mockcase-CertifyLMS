<?php

declare(strict_types=1);

namespace Tests\Feature\Http\Plan;

use App\Models\Plan;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ValidationTest extends TestCase
{
    use RefreshDatabase;

    public function test_store_accepts_confirmed_boundary_values_and_sort_order(): void
    {
        $admin = User::factory()->admin()->create();

        $response = $this->actingAs($admin)->post(route('admin.plans.store'), [
            'name' => str_repeat('a', 100),
            'description' => str_repeat('b', 2000),
            'duration_days' => 3650,
            'default_meeting_quota' => 1000,
            'sort_order' => 65536,
        ]);

        $plan = Plan::query()->firstOrFail();
        $response->assertRedirect(route('admin.plans.show', $plan));
        $this->assertDatabaseHas('plans', [
            'id' => $plan->id,
            'name' => str_repeat('a', 100),
            'description' => str_repeat('b', 2000),
            'duration_days' => 3650,
            'default_meeting_quota' => 1000,
            'sort_order' => 65536,
        ]);
        $this->assertSame(3650, $plan->duration_days);
        $this->assertSame(1000, $plan->default_meeting_quota);
        $this->assertSame(65536, $plan->sort_order);
    }

    public function test_store_rejects_values_outside_configured_limits(): void
    {
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin)->from(route('admin.plans.create'))
            ->post(route('admin.plans.store'), [
                'name' => str_repeat('a', 101),
                'description' => str_repeat('b', 2001),
                'duration_days' => 3651,
                'default_meeting_quota' => 1001,
                'sort_order' => -1,
            ])
            ->assertRedirect(route('admin.plans.create'))
            ->assertSessionHasErrors(['name', 'description', 'duration_days', 'default_meeting_quota', 'sort_order']);

        $this->from(route('admin.plans.create'))
            ->post(route('admin.plans.store'), [
                'name' => '下限未満プラン',
                'description' => '説明',
                'duration_days' => 0,
                'default_meeting_quota' => -1,
                'sort_order' => 0,
            ])
            ->assertRedirect(route('admin.plans.create'))
            ->assertSessionHasErrors(['duration_days', 'default_meeting_quota']);

        $this->assertDatabaseCount('plans', 0);
    }

    public function test_store_rejects_missing_required_fields_and_non_integer_values(): void
    {
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin)->from(route('admin.plans.create'))
            ->post(route('admin.plans.store'), [
                'name' => '有効なプラン名',
                'default_meeting_quota' => '12.5',
                'sort_order' => '1.5',
            ])
            ->assertRedirect(route('admin.plans.create'))
            ->assertSessionHasErrors(['duration_days', 'default_meeting_quota', 'sort_order']);

        $this->from(route('admin.plans.create'))
            ->post(route('admin.plans.store'), [
                'name' => '',
                'duration_days' => 30,
                'default_meeting_quota' => 12,
            ])
            ->assertRedirect(route('admin.plans.create'))
            ->assertSessionHasErrors(['name']);

        $this->from(route('admin.plans.create'))
            ->post(route('admin.plans.store'), [
                'name' => '有効なプラン名',
                'duration_days' => '30.5',
                'default_meeting_quota' => 12,
            ])
            ->assertRedirect(route('admin.plans.create'))
            ->assertSessionHasErrors(['duration_days']);

        $this->from(route('admin.plans.create'))
            ->post(route('admin.plans.store'), [
                'name' => '有効なプラン名',
                'duration_days' => 30,
            ])
            ->assertRedirect(route('admin.plans.create'))
            ->assertSessionHasErrors(['default_meeting_quota']);

        $this->assertDatabaseCount('plans', 0);
    }

    public function test_update_validates_same_limits_and_defaults_missing_sort_order(): void
    {
        $admin = User::factory()->admin()->create();
        $plan = Plan::factory()->create(['sort_order' => 12]);

        $response = $this->actingAs($admin)->patch(route('admin.plans.update', $plan), [
            'name' => '更新プラン',
            'description' => '更新後の説明',
            'duration_days' => 1,
            'default_meeting_quota' => 0,
            'sort_order' => 23,
        ]);
        $response->assertRedirect(route('admin.plans.show', $plan));
        $this->assertDatabaseHas('plans', [
            'id' => $plan->id,
            'name' => '更新プラン',
            'description' => '更新後の説明',
            'duration_days' => 1,
            'default_meeting_quota' => 0,
            'sort_order' => 23,
        ]);
        $this->assertSame(23, $plan->fresh()->sort_order);

        $this->patch(route('admin.plans.update', $plan), [
            'name' => '更新プラン',
            'description' => '更新後の説明',
            'duration_days' => 1,
            'default_meeting_quota' => 0,
        ])->assertRedirect(route('admin.plans.show', $plan));
        $this->assertSame(0, $plan->fresh()->sort_order);

        $beforeInvalidUpdate = $plan->fresh()->getAttributes();

        $this->from(route('admin.plans.edit', $plan))
            ->patch(route('admin.plans.update', $plan), [
                'name' => str_repeat('a', 101),
                'description' => str_repeat('b', 2001),
                'duration_days' => 0,
                'default_meeting_quota' => -1,
                'sort_order' => -1,
            ])
            ->assertRedirect(route('admin.plans.edit', $plan))
            ->assertSessionHasErrors(['name', 'description', 'duration_days', 'default_meeting_quota', 'sort_order']);

        $this->assertSame($beforeInvalidUpdate, $plan->fresh()->getAttributes());

        $this->from(route('admin.plans.edit', $plan))
            ->patch(route('admin.plans.update', $plan), [
                'name' => '',
                'description' => '説明',
            ])
            ->assertRedirect(route('admin.plans.edit', $plan))
            ->assertSessionHasErrors(['name', 'duration_days', 'default_meeting_quota']);

        $this->assertSame($beforeInvalidUpdate, $plan->fresh()->getAttributes());

        $this->from(route('admin.plans.edit', $plan))
            ->patch(route('admin.plans.update', $plan), [
                'name' => '整数以外の入力',
                'description' => '説明',
                'duration_days' => '30.5',
                'default_meeting_quota' => '12.5',
                'sort_order' => '1.5',
            ])
            ->assertRedirect(route('admin.plans.edit', $plan))
            ->assertSessionHasErrors(['duration_days', 'default_meeting_quota', 'sort_order']);

        $this->assertSame($beforeInvalidUpdate, $plan->fresh()->getAttributes());

        $this->from(route('admin.plans.edit', $plan))
            ->patch(route('admin.plans.update', $plan), [
                'name' => '上限超過の入力',
                'description' => '説明',
                'duration_days' => 3651,
                'default_meeting_quota' => 1001,
                'sort_order' => 0,
            ])
            ->assertRedirect(route('admin.plans.edit', $plan))
            ->assertSessionHasErrors(['duration_days', 'default_meeting_quota']);

        $this->assertSame($beforeInvalidUpdate, $plan->fresh()->getAttributes());
    }

    public function test_index_rejects_unknown_status_and_overlong_keyword(): void
    {
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin)->get(route('admin.plans.index', [
            'keyword' => str_repeat('k', 101),
            'status' => 'unknown',
        ]))->assertSessionHasErrors(['keyword', 'status']);
    }
}
