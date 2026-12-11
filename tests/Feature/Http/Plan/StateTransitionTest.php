<?php

declare(strict_types=1);

namespace Tests\Feature\Http\Plan;

use App\Enums\PlanStatus;
use App\Models\Plan;
use App\Models\User;
use App\Models\UserPlanLog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class StateTransitionTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_can_follow_draft_published_archived_draft_lifecycle(): void
    {
        $firstAdmin = User::factory()->admin()->create();
        $secondAdmin = User::factory()->admin()->create();
        $plan = Plan::factory()->draft()->create();

        $this->actingAs($firstAdmin)
            ->post(route('admin.plans.publish', $plan))
            ->assertRedirect(route('admin.plans.show', $plan));
        $this->assertSame(PlanStatus::Published, $plan->fresh()->status);
        $this->assertSame($firstAdmin->id, $plan->fresh()->updated_by_user_id);

        $this->actingAs($secondAdmin)
            ->post(route('admin.plans.archive', $plan))
            ->assertRedirect(route('admin.plans.show', $plan));
        $this->assertSame(PlanStatus::Archived, $plan->fresh()->status);
        $this->assertSame($secondAdmin->id, $plan->fresh()->updated_by_user_id);

        $this->actingAs($firstAdmin)
            ->post(route('admin.plans.unarchive', $plan))
            ->assertRedirect(route('admin.plans.show', $plan));
        $this->assertSame(PlanStatus::Draft, $plan->fresh()->status);
        $this->assertSame($firstAdmin->id, $plan->fresh()->updated_by_user_id);

        $this->actingAs($secondAdmin)
            ->post(route('admin.plans.publish', $plan))
            ->assertRedirect(route('admin.plans.show', $plan));
        $this->assertSame(PlanStatus::Published, $plan->fresh()->status);
        $this->assertSame($secondAdmin->id, $plan->fresh()->updated_by_user_id);
    }

    public function test_invalid_transitions_are_rejected_without_changing_status(): void
    {
        $admin = User::factory()->admin()->create();
        $draft = Plan::factory()->draft()->create();
        $published = Plan::factory()->published()->create();
        $archived = Plan::factory()->archived()->create();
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
            $this->from(route('admin.plans.show', $plan))
                ->post(route('admin.plans.'.$transition, $plan))
                ->assertRedirect(route('admin.plans.show', $plan))
                ->assertSessionHas('error');
        }

        $this->assertSame(PlanStatus::Draft, $draft->fresh()->status);
        $this->assertSame(PlanStatus::Published, $published->fresh()->status);
        $this->assertSame(PlanStatus::Archived, $archived->fresh()->status);
    }

    public function test_archiving_removes_plan_options_and_preserves_existing_student_and_history(): void
    {
        $admin = User::factory()->admin()->create();
        $plan = Plan::factory()->published()->create(['sort_order' => 0]);
        $availablePlan = Plan::factory()->published()->create(['sort_order' => 1]);
        Plan::factory()->draft()->create();
        $student = User::factory()->student()->inProgress()->withPlan($plan)->create();
        $log = UserPlanLog::factory()->assigned()->for($student)->for($plan)->create([
            'plan_started_at' => $student->plan_started_at,
            'plan_expires_at' => $student->plan_expires_at,
            'meeting_quota_initial' => $student->max_meetings,
        ]);
        $studentBefore = $student->fresh()->getAttributes();
        $logBefore = $log->fresh()->getAttributes();

        $this->actingAs($admin);
        $this->get(route('admin.users.index'))
            ->assertOk()->assertSee('value="'.$plan->id.'"', false);
        $this->get(route('admin.users.show', $student))
            ->assertOk()->assertSee('value="'.$plan->id.'"', false);

        $this->post(route('admin.plans.archive', $plan))
            ->assertRedirect(route('admin.plans.show', $plan));
        $this->assertSame(PlanStatus::Archived, $plan->fresh()->status);

        $invitationPage = $this->get(route('admin.users.index'));
        $invitationPage->assertOk()
            ->assertDontSee('value="'.$plan->id.'"', false)
            ->assertSee('value="'.$availablePlan->id.'"', false);
        $this->assertSame([$availablePlan->id], $invitationPage->viewData('inviteFormPlans')->pluck('id')->all());

        $extensionPage = $this->get(route('admin.users.show', $student));
        $extensionPage->assertOk()
            ->assertDontSee('value="'.$plan->id.'"', false)
            ->assertSee('value="'.$availablePlan->id.'"', false)
            ->assertSee($plan->name);
        $this->assertSame([$availablePlan->id], $extensionPage->viewData('plans')->pluck('id')->all());
        $this->assertTrue($extensionPage->viewData('user')->plan->is($plan));

        $this->get(route('admin.plans.show', $plan))
            ->assertOk()->assertSee($student->email);

        $this->postJson(route('admin.invitations.store'), [
            'email' => 'archived-plan@example.test',
            'role' => 'student',
            'plan_id' => $plan->id,
        ])->assertUnprocessable()->assertJsonValidationErrors('plan_id');
        $this->postJson(route('admin.users.extendCourse', $student), [
            'plan_id' => $plan->id,
        ])->assertUnprocessable()->assertJsonValidationErrors('plan_id');

        $this->assertSame($studentBefore, $student->fresh()->getAttributes());
        $this->assertSame($logBefore, $log->fresh()->getAttributes());
        $this->assertSame(1, $plan->userPlanLogs()->count());
        $this->assertDatabaseMissing('users', ['email' => 'archived-plan@example.test']);
    }
}
