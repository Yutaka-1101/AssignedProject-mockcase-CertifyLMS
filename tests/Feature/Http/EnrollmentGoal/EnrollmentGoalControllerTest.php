<?php

declare(strict_types=1);

namespace Tests\Feature\Http\EnrollmentGoal;

use App\Enums\UserStatus;
use App\Models\Certification;
use App\Models\CertificationCoachAssignment;
use App\Models\Enrollment;
use App\Models\EnrollmentGoal;
use App\Models\User;
use App\UseCases\EnrollmentGoal\StoreAction;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class EnrollmentGoalControllerTest extends TestCase
{
    use RefreshDatabase;

    public function test_student_can_create_edit_achieve_unachieve_and_physically_delete_own_goal(): void
    {
        $student = User::factory()->student()->inProgress()->create();
        $enrollment = Enrollment::factory()->for($student)->create();

        $this->actingAs($student)
            ->post(route('enrollments.goals.store', $enrollment), [
                'title' => '学習目標',
                'description' => '詳細',
                'target_date' => now()->subDay()->toDateString(),
            ])
            ->assertRedirect(route('enrollments.show', $enrollment));

        $goal = EnrollmentGoal::query()->where('enrollment_id', $enrollment->id)->firstOrFail();
        $this->assertSame(now()->subDay()->toDateString(), $goal->target_date->toDateString());
        $this->assertDatabaseHas('enrollment_goals', [
            'id' => $goal->id,
            'title' => '学習目標',
            'description' => '詳細',
            'achieved_at' => null,
        ]);

        $this->get(route('enrollment-goals.edit', $goal))->assertOk();
        $this->patch(route('enrollment-goals.update', $goal), [
            'title' => '更新後の目標',
            'description' => null,
            'target_date' => now()->subDays(2)->toDateString(),
        ])->assertRedirect(route('enrollments.show', $enrollment));
        $this->assertDatabaseHas('enrollment_goals', [
            'id' => $goal->id,
            'title' => '更新後の目標',
            'description' => null,
            'target_date' => now()->subDays(2)->toDateString(),
        ]);

        $this->post(route('enrollment-goals.markAchieved', $goal))
            ->assertRedirect(route('enrollments.show', $enrollment));
        $achievedAt = $goal->fresh()->achieved_at;
        $this->assertNotNull($achievedAt);
        $this->travel(1)->seconds();
        try {
            $this->post(route('enrollment-goals.markAchieved', $goal))
                ->assertRedirect(route('enrollments.show', $enrollment));
        } finally {
            $this->travelBack();
        }
        $this->assertSame($achievedAt->toDateTimeString(), $goal->fresh()->achieved_at->toDateTimeString());

        $this->delete(route('enrollment-goals.unmarkAchieved', $goal))
            ->assertRedirect(route('enrollments.show', $enrollment));
        $this->assertNull($goal->fresh()->achieved_at);
        $this->delete(route('enrollment-goals.destroy', $goal))->assertRedirect(route('enrollments.show', $enrollment));
        $this->assertDatabaseMissing('enrollment_goals', ['id' => $goal->id]);
    }

    public function test_goal_validation_is_applied_on_create_and_update_and_accepts_optional_past_date(): void
    {
        $student = User::factory()->student()->inProgress()->create();
        $enrollment = Enrollment::factory()->for($student)->create();
        $goal = EnrollmentGoal::factory()->for($enrollment)->create();
        $this->actingAs($student);

        $this->from(route('enrollments.show', $enrollment))
            ->post(route('enrollments.goals.store', $enrollment), [
                'title' => str_repeat('a', 101),
                'description' => str_repeat('b', 1001),
                'target_date' => 'not-a-date',
            ])
            ->assertSessionHasErrors(['title', 'description', 'target_date']);
        $this->assertDatabaseCount('enrollment_goals', 1);

        $this->from(route('enrollments.show', $enrollment))
            ->post(route('enrollments.goals.store', $enrollment), [
                'title' => '',
            ])
            ->assertSessionHasErrors(['title' => 'タイトルを入力してください。']);

        $this->from(route('enrollment-goals.edit', $goal))
            ->patch(route('enrollment-goals.update', $goal), [
                'title' => '',
                'description' => str_repeat('b', 1001),
                'target_date' => 'not-a-date',
            ])
            ->assertSessionHasErrors([
                'title' => 'タイトルを入力してください。',
                'description',
                'target_date',
            ]);
        $this->assertDatabaseHas('enrollment_goals', ['id' => $goal->id, 'title' => $goal->title]);
    }

    public function test_optional_date_and_maximum_text_lengths_are_accepted(): void
    {
        $student = User::factory()->student()->inProgress()->create();
        $enrollment = Enrollment::factory()->for($student)->create();

        $this->actingAs($student)
            ->post(route('enrollments.goals.store', $enrollment), [
                'title' => str_repeat('a', 100),
                'description' => str_repeat('b', 1000),
                'target_date' => '',
            ])
            ->assertRedirect(route('enrollments.show', $enrollment));

        $this->assertDatabaseHas('enrollment_goals', [
            'enrollment_id' => $enrollment->id,
            'title' => str_repeat('a', 100),
            'description' => str_repeat('b', 1000),
            'target_date' => null,
        ]);
    }

    public function test_graduated_owner_can_view_goals_but_cannot_change_them(): void
    {
        $student = User::factory()->student()->graduated()->create();
        $enrollment = Enrollment::factory()->for($student)->create();
        $goal = EnrollmentGoal::factory()->for($enrollment)->create(['title' => '修了後も閲覧できる目標']);

        $this->actingAs($student)
            ->get(route('enrollments.show', $enrollment))
            ->assertOk()
            ->assertSee('修了後も閲覧できる目標')
            ->assertDontSee(route('enrollment-goals.edit', $goal));

        $this->post(route('enrollments.goals.store', $enrollment), ['title' => '追加不可'])->assertForbidden();
        $this->assertReadOnlyGoalAccess($student, $goal);
        $this->assertNull($goal->fresh()->achieved_at);
    }

    public function test_admin_and_assigned_coach_can_view_but_not_change_goals(): void
    {
        $admin = User::factory()->admin()->create();
        $coach = User::factory()->coach()->inProgress()->create();
        $student = User::factory()->student()->withdrawn()->create();
        $certification = Certification::factory()->published()->create();
        $enrollment = Enrollment::factory()->for($student)->for($certification)->create();
        $goal = EnrollmentGoal::factory()->for($enrollment)->create(['title' => 'スタッフ閲覧用目標']);
        CertificationCoachAssignment::create([
            'id' => (string) Str::ulid(),
            'certification_id' => $certification->id,
            'user_id' => $coach->id,
            'assigned_by_user_id' => $admin->id,
            'assigned_at' => now(),
        ]);

        foreach ([$admin, $coach] as $viewer) {
            $this->actingAs($viewer)
                ->get(route('enrollments.show', $enrollment))
                ->assertOk()
                ->assertSee('スタッフ閲覧用目標');
            $this->post(route('enrollments.goals.store', $enrollment), ['title' => '追加不可'])->assertForbidden();
            $this->assertReadOnlyGoalAccess($viewer, $goal);
        }

        $this->assertNull($goal->fresh()->achieved_at);
    }

    public function test_other_student_and_invited_or_withdrawn_owner_cannot_view_enrollment_goals(): void
    {
        $owner = User::factory()->student()->inProgress()->create();
        $enrollment = Enrollment::factory()->for($owner)->create();
        $goal = EnrollmentGoal::factory()->for($enrollment)->create();
        $otherStudent = User::factory()->student()->inProgress()->create();

        $this->actingAs($otherStudent)->get(route('enrollments.show', $enrollment))->assertForbidden();
        $this->post(route('enrollments.goals.store', $enrollment), ['title' => '追加不可'])->assertForbidden();
        $this->assertReadOnlyGoalAccess($otherStudent, $goal);

        foreach ([UserStatus::Invited, UserStatus::Withdrawn] as $status) {
            $restrictedOwner = User::factory()->student()->create(['status' => $status]);
            $restrictedEnrollment = Enrollment::factory()->for($restrictedOwner)->create();
            $restrictedGoal = EnrollmentGoal::factory()->for($restrictedEnrollment)->create();

            $this->actingAs($restrictedOwner)->get(route('enrollments.show', $restrictedEnrollment))->assertForbidden();
            $this->post(route('enrollments.goals.store', $restrictedEnrollment), ['title' => '追加不可'])->assertForbidden();
            $this->assertReadOnlyGoalAccess($restrictedOwner, $restrictedGoal);
        }
    }

    public function test_unassigned_coach_cannot_view_or_change_goals(): void
    {
        $admin = User::factory()->admin()->create();
        $assignedCoach = User::factory()->coach()->inProgress()->create();
        $unassignedCoach = User::factory()->coach()->inProgress()->create();
        $student = User::factory()->student()->inProgress()->create();
        $certification = Certification::factory()->published()->create();
        $enrollment = Enrollment::factory()->for($student)->for($certification)->create();
        $goal = EnrollmentGoal::factory()->for($enrollment)->create();
        CertificationCoachAssignment::create([
            'id' => (string) Str::ulid(),
            'certification_id' => $certification->id,
            'user_id' => $assignedCoach->id,
            'assigned_by_user_id' => $admin->id,
            'assigned_at' => now(),
        ]);

        $this->actingAs($unassignedCoach)
            ->get(route('enrollments.show', $enrollment))
            ->assertForbidden();
        $this->post(route('enrollments.goals.store', $enrollment), ['title' => '追加不可'])
            ->assertForbidden();
        $this->assertReadOnlyGoalAccess($unassignedCoach, $goal);
    }

    public function test_parent_enrollment_removal_physically_deletes_its_goals(): void
    {
        $student = User::factory()->student()->inProgress()->create();
        $enrollment = Enrollment::factory()->for($student)->create();
        $goal = EnrollmentGoal::factory()->for($enrollment)->create();

        $this->actingAs($student)
            ->delete(route('enrollments.destroy', $enrollment))
            ->assertRedirect(route('enrollments.index'));

        $this->assertSoftDeleted('enrollments', ['id' => $enrollment->id]);
        $this->assertDatabaseMissing('enrollment_goals', ['id' => $goal->id]);
    }

    public function test_deleted_enrollment_hides_goal_creation_form_and_rejects_creation(): void
    {
        $student = User::factory()->student()->inProgress()->create();
        $enrollment = Enrollment::factory()->for($student)->create();
        $formAction = 'action="' . route('enrollments.goals.store', $enrollment) . '"';

        $this->actingAs($student)
            ->get(route('enrollments.show', $enrollment))
            ->assertOk()
            ->assertSee($formAction, false);

        $enrollment->delete();

        $this->get(route('enrollments.show', $enrollment))
            ->assertOk()
            ->assertDontSee($formAction, false);

        $this->post(route('enrollments.goals.store', $enrollment), ['title' => '追加不可'])
            ->assertNotFound();
        $this->assertDatabaseCount('enrollment_goals', 0);
    }

    public function test_goal_store_rejects_a_parent_enrollment_deleted_after_it_was_loaded(): void
    {
        $student = User::factory()->student()->inProgress()->create();
        $enrollment = Enrollment::factory()->for($student)->create();
        $enrollment->delete();

        try {
            app(StoreAction::class)($enrollment, ['title' => '競合時の目標']);
            $this->fail('削除済みの受講登録には目標を追加できないはずです。');
        } catch (ModelNotFoundException) {
            $this->assertDatabaseCount('enrollment_goals', 0);
        }
    }

    public function test_goal_list_uses_specified_display_order(): void
    {
        $student = User::factory()->student()->inProgress()->create();
        $enrollment = Enrollment::factory()->for($student)->create();
        $late = EnrollmentGoal::factory()->for($enrollment)->create(['title' => '期日が遅い', 'target_date' => now()->addDays(10)]);
        $undated = EnrollmentGoal::factory()->for($enrollment)->create(['title' => '期日なし', 'target_date' => null]);
        $sameDateOlder = EnrollmentGoal::factory()->for($enrollment)->create([
            'title' => '同一期日・古い', 'target_date' => now()->addDays(2), 'created_at' => now()->subDay(),
        ]);
        $sameDateNewer = EnrollmentGoal::factory()->for($enrollment)->create([
            'title' => '同一期日・新しい', 'target_date' => now()->addDays(2), 'created_at' => now(),
        ]);
        $achievedEarly = EnrollmentGoal::factory()->for($enrollment)->achieved()->create([
            'title' => '達成済み・期日あり', 'target_date' => now()->subDay(),
        ]);
        $achievedUndated = EnrollmentGoal::factory()->for($enrollment)->achieved()->create([
            'title' => '達成済み・期日なし', 'target_date' => null,
        ]);

        $response = $this->actingAs($student)->get(route('enrollments.show', $enrollment));
        $response->assertOk();
        $response->assertViewHas('enrollment', function (Enrollment $loaded) use ($late, $undated, $sameDateOlder, $sameDateNewer, $achievedEarly, $achievedUndated) {
            return $loaded->goals->modelKeys() === [
                $sameDateNewer->id,
                $sameDateOlder->id,
                $late->id,
                $undated->id,
                $achievedEarly->id,
                $achievedUndated->id,
            ];
        });
    }

    public function test_guest_is_redirected_from_goal_routes_to_login(): void
    {
        $student = User::factory()->student()->inProgress()->create();
        $enrollment = Enrollment::factory()->for($student)->create();
        $goal = EnrollmentGoal::factory()->for($enrollment)->create();

        $this->get(route('enrollment-goals.edit', $goal))->assertRedirect(route('login'));
        $this->post(route('enrollments.goals.store', $enrollment), ['title' => 'guest'])->assertRedirect(route('login'));
        $this->patch(route('enrollment-goals.update', $goal), ['title' => 'guest'])->assertRedirect(route('login'));
        $this->delete(route('enrollment-goals.destroy', $goal))->assertRedirect(route('login'));
        $this->post(route('enrollment-goals.markAchieved', $goal))->assertRedirect(route('login'));
        $this->delete(route('enrollment-goals.unmarkAchieved', $goal))->assertRedirect(route('login'));
    }

    private function assertReadOnlyGoalAccess(User $user, EnrollmentGoal $goal): void
    {
        $this->actingAs($user);
        $this->get(route('enrollment-goals.edit', $goal))->assertForbidden();
        $this->patch(route('enrollment-goals.update', $goal), ['title' => '変更不可'])->assertForbidden();
        $this->delete(route('enrollment-goals.destroy', $goal))->assertForbidden();
        $this->post(route('enrollment-goals.markAchieved', $goal))->assertForbidden();
        $this->delete(route('enrollment-goals.unmarkAchieved', $goal))->assertForbidden();
    }
}
