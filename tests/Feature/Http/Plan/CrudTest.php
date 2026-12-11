<?php

declare(strict_types=1);

namespace Tests\Feature\Http\Plan;

use App\Enums\PlanStatus;
use App\Models\Plan;
use App\Models\User;
use App\Models\UserPlanLog;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CrudTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_can_create_plan_as_draft_with_default_sort_order(): void
    {
        $admin = User::factory()->admin()->create();

        $response = $this->actingAs($admin)->post(route('admin.plans.store'), [
            'name' => '標準プラン',
            'description' => '説明',
            'duration_days' => 90,
            'default_meeting_quota' => 12,
        ]);

        $plan = Plan::query()->firstOrFail();
        $response->assertRedirect(route('admin.plans.show', $plan));
        $this->assertDatabaseHas('plans', [
            'id' => $plan->id,
            'name' => '標準プラン',
            'description' => '説明',
            'duration_days' => 90,
            'default_meeting_quota' => 12,
            'status' => PlanStatus::Draft->value,
            'sort_order' => 0,
            'created_by_user_id' => $admin->id,
            'updated_by_user_id' => $admin->id,
        ]);
        $this->assertSame(PlanStatus::Draft, $plan->status);
        $this->assertSame(0, $plan->sort_order);
        $this->assertSame($admin->id, $plan->created_by_user_id);
        $this->assertSame($admin->id, $plan->updated_by_user_id);
    }

    public function test_admin_can_update_plan_without_changing_status(): void
    {
        $admin = User::factory()->admin()->create();
        $creator = User::factory()->admin()->create();
        $plan = Plan::factory()->published()->create([
            'created_by_user_id' => $creator->id,
            'updated_by_user_id' => $creator->id,
        ]);

        $this->actingAs($admin)->patch(route('admin.plans.update', $plan), [
            'name' => '更新プラン',
            'description' => '更新後の説明',
            'duration_days' => 120,
            'default_meeting_quota' => 16,
            'sort_order' => 5,
            'status' => PlanStatus::Archived->value,
        ])->assertRedirect(route('admin.plans.show', $plan));

        $plan->refresh();
        $this->assertSame('更新プラン', $plan->name);
        $this->assertSame('更新後の説明', $plan->description);
        $this->assertSame(120, $plan->duration_days);
        $this->assertSame(16, $plan->default_meeting_quota);
        $this->assertSame(5, $plan->sort_order);
        $this->assertSame(PlanStatus::Published, $plan->status);
        $this->assertSame($creator->id, $plan->created_by_user_id);
        $this->assertSame($admin->id, $plan->updated_by_user_id);
        $this->assertDatabaseHas('plans', [
            'id' => $plan->id,
            'name' => '更新プラン',
            'description' => '更新後の説明',
            'duration_days' => 120,
            'default_meeting_quota' => 16,
            'sort_order' => 5,
            'status' => PlanStatus::Published->value,
            'created_by_user_id' => $creator->id,
            'updated_by_user_id' => $admin->id,
        ]);
    }

    public function test_admin_can_view_plan_with_associated_users_and_metadata(): void
    {
        $creator = User::factory()->admin()->create(['name' => '作成者名']);
        $updater = User::factory()->admin()->create(['name' => '更新者名']);
        $plan = Plan::factory()->create([
            'name' => '表示確認プラン',
            'description' => '詳細画面に表示する説明',
            'duration_days' => 90,
            'default_meeting_quota' => 12,
            'status' => PlanStatus::Published->value,
            'created_by_user_id' => $creator->id,
            'updated_by_user_id' => $updater->id,
            'created_at' => '2026-01-02 03:04:05',
            'updated_at' => '2026-01-03 04:05:06',
        ]);
        $student = User::factory()->student()
            ->withPlan($plan, Carbon::parse('2026-01-01 00:00:00'))
            ->create([
                'name' => '受講者名',
                'email' => 'student@example.test',
            ]);

        $this->actingAs($creator)
            ->get(route('admin.plans.show', $plan))
            ->assertOk()
            ->assertViewIs('plan.management.show')
            ->assertSee('表示確認プラン')
            ->assertSee('詳細画面に表示する説明')
            ->assertSee('公開中')
            ->assertSee('90')
            ->assertSee('12')
            ->assertSee('受講者名')
            ->assertSee('student@example.test')
            ->assertSee('2026-04-01')
            ->assertSee('作成者名')
            ->assertSee('更新者名')
            ->assertSee('2026-01-02 03:04')
            ->assertSee('2026-01-03 04:05');

        $this->assertTrue($plan->fresh()->users->contains('id', $student->id));
        $this->assertSame(12, $student->max_meetings);
    }

    public function test_admin_can_delete_only_draft_plans_without_user_or_history_references(): void
    {
        $admin = User::factory()->admin()->create();
        $draft = Plan::factory()->draft()->create();
        $userReferenced = Plan::factory()->draft()->create();
        User::factory()->student()->withPlan($userReferenced)->create();
        $softDeletedUserReferenced = Plan::factory()->draft()->create();
        User::factory()->student()->withPlan($softDeletedUserReferenced)->create()->delete();
        $historyReferenced = Plan::factory()->draft()->create();
        UserPlanLog::factory()->create(['plan_id' => $historyReferenced->id]);
        $published = Plan::factory()->published()->create();
        $archived = Plan::factory()->archived()->create();

        $this->actingAs($admin)
            ->delete(route('admin.plans.destroy', $draft))
            ->assertRedirect(route('admin.plans.index'));

        foreach ([$userReferenced, $softDeletedUserReferenced, $historyReferenced, $published, $archived] as $blockedPlan) {
            $this->from(route('admin.plans.show', $blockedPlan))
                ->delete(route('admin.plans.destroy', $blockedPlan))
                ->assertRedirect(route('admin.plans.show', $blockedPlan))
                ->assertSessionHas('error');
        }

        $this->assertDatabaseMissing('plans', ['id' => $draft->id]);
        foreach ([$userReferenced, $softDeletedUserReferenced, $historyReferenced, $published, $archived] as $blockedPlan) {
            $this->assertDatabaseHas('plans', ['id' => $blockedPlan->id]);
        }
    }
}
