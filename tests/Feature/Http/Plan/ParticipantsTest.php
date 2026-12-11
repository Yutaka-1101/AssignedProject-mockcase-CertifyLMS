<?php

declare(strict_types=1);

namespace Tests\Feature\Http\Plan;

use App\Models\Plan;
use App\Models\User;
use App\Models\UserPlanLog;
use App\Services\UserWithdrawalService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ParticipantsTest extends TestCase
{
    use RefreshDatabase;

    public function test_index_counts_all_current_participants_including_withdrawn_users_but_not_history_only_users(): void
    {
        $admin = User::factory()->admin()->create();
        $plan = Plan::factory()->published()->create();
        [$students, $formerStudent, $otherPlan] = $this->createParticipants($plan);

        $response = $this->actingAs($admin)->get(route('admin.plans.index'));

        $response->assertOk()->assertViewIs('plan.management.index');
        $plans = $response->viewData('plans');
        $this->assertSame(4, $plans->firstWhere('id', $plan->id)->users_count);
        $this->assertSame(1, $plans->firstWhere('id', $otherPlan->id)->users_count);
        $this->assertSoftDeleted($students->last());
        $this->assertSame($otherPlan->id, $formerStudent->fresh()->plan_id);
        $this->assertDatabaseHas('user_plan_logs', [
            'user_id' => $formerStudent->id,
            'plan_id' => $plan->id,
        ]);
    }

    public function test_show_lists_all_current_participants_including_withdrawn_users_but_not_history_only_users(): void
    {
        $admin = User::factory()->admin()->create();
        $plan = Plan::factory()->published()->create();
        [$students, $formerStudent, $otherPlan] = $this->createParticipants($plan);

        $response = $this->actingAs($admin)->get(route('admin.plans.show', $plan));

        $response->assertOk()->assertViewIs('plan.management.show');
        $this->assertEqualsCanonicalizing(
            $students->modelKeys(),
            $response->viewData('plan')->users->modelKeys(),
        );
        foreach ($students as $student) {
            $response->assertSee($student->email)
                ->assertSee(route('admin.users.show', $student));
        }
        $response->assertDontSee($formerStudent->email)
            ->assertDontSee(route('admin.users.show', $formerStudent));
        $this->assertSoftDeleted($students->last());
        $this->assertSame($otherPlan->id, $formerStudent->fresh()->plan_id);
        $this->assertDatabaseHas('user_plan_logs', [
            'user_id' => $formerStudent->id,
            'plan_id' => $plan->id,
        ]);
    }

    private function createParticipants(Plan $plan): array
    {
        $students = User::factory()->student()->inProgress()->withPlan($plan)->count(1)->create();
        $students->push(User::factory()->student()->invited()->withPlan($plan)->create([
            'plan_started_at' => null,
            'plan_expires_at' => null,
        ]));
        $students->push(User::factory()->student()->graduated()->withPlan($plan)->create());
        $withdrawn = User::factory()->student()->inProgress()->withPlan($plan)->create();
        app(UserWithdrawalService::class)->withdraw($withdrawn);
        $students->push($withdrawn);

        $otherPlan = Plan::factory()->published()->create();
        $formerStudent = User::factory()->student()->withPlan($plan)->create();
        UserPlanLog::factory()->assigned()->for($formerStudent)->for($plan)->create();
        $formerStudent->update(['plan_id' => $otherPlan->id]);

        return [$students, $formerStudent, $otherPlan];
    }
}
