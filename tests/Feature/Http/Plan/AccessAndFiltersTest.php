<?php

declare(strict_types=1);

namespace Tests\Feature\Http\Plan;

use App\Enums\PlanStatus;
use App\Models\Plan;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AccessAndFiltersTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_can_view_index_and_filter_by_keyword_and_status(): void
    {
        $admin = User::factory()->admin()->create();
        Plan::factory()->published()->create(['name' => '公開 30 日プラン']);
        Plan::factory()->published()->create(['name' => '公開 90 日プラン']);
        Plan::factory()->draft()->create(['name' => '下書き 30 日プラン']);
        Plan::factory()->archived()->create(['name' => '旧 30 日プラン']);

        $response = $this->actingAs($admin)->get(route('admin.plans.index', [
            'keyword' => '30 日',
            'status' => PlanStatus::Published->value,
        ]));

        $response->assertOk()
            ->assertViewIs('plan.management.index')
            ->assertSee('公開 30 日プラン')
            ->assertDontSee('公開 90 日プラン')
            ->assertDontSee('下書き 30 日プラン')
            ->assertDontSee('旧 30 日プラン');
        $this->assertSame(1, $response->viewData('plans')->total());
    }

    public function test_index_paginates_plans_and_includes_associated_user_count(): void
    {
        $admin = User::factory()->admin()->create();
        $plan = Plan::factory()->create(['sort_order' => 0]);
        $otherPlans = Plan::factory()->count(20)->sequence(
            fn ($sequence) => ['sort_order' => $sequence->index + 1],
        )->create();
        User::factory()->student()->withPlan($plan)->create();

        $response = $this->actingAs($admin)->get(route('admin.plans.index'));

        $response->assertOk();
        $this->assertSame(20, $response->viewData('plans')->perPage());
        $this->assertSame(21, $response->viewData('plans')->total());
        $this->assertCount(20, $response->viewData('plans'));
        $this->assertSame($plan->id, $response->viewData('plans')->first()->id);
        $this->assertSame(1, $response->viewData('plans')->firstWhere('id', $plan->id)->users_count);

        $secondPage = $this->get(route('admin.plans.index', ['page' => 2]));

        $secondPage->assertOk();
        $this->assertSame(2, $secondPage->viewData('plans')->currentPage());
        $this->assertSame(21, $secondPage->viewData('plans')->total());
        $this->assertSame([$otherPlans->last()->id], $secondPage->viewData('plans')->pluck('id')->all());
    }

    public function test_student_and_coach_cannot_access_management_routes(): void
    {
        $plan = Plan::factory()->create();
        $routes = [
            ['GET', route('admin.plans.index')],
            ['GET', route('admin.plans.create')],
            ['GET', route('admin.plans.show', $plan)],
            ['GET', route('admin.plans.edit', $plan)],
            ['POST', route('admin.plans.store')],
            ['PATCH', route('admin.plans.update', $plan)],
            ['DELETE', route('admin.plans.destroy', $plan)],
            ['POST', route('admin.plans.publish', $plan)],
            ['POST', route('admin.plans.archive', $plan)],
            ['POST', route('admin.plans.unarchive', $plan)],
        ];

        foreach ([User::factory()->student()->create(), User::factory()->coach()->create()] as $user) {
            foreach ($routes as [$method, $url]) {
                $this->actingAs($user)->call($method, $url)->assertForbidden();
            }
        }
    }

    public function test_guest_is_redirected_to_login(): void
    {
        $this->get(route('admin.plans.index'))->assertRedirect(route('login'));
    }
}
