<?php

declare(strict_types=1);

namespace Tests\Feature\Http\EnrollmentNote;

use App\Models\Certification;
use App\Models\CertificationCoachAssignment;
use App\Models\Enrollment;
use App\Models\EnrollmentNote;
use App\Models\User;
use App\UseCases\EnrollmentNote\StoreAction;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\ViewErrorBag;
use Tests\TestCase;

class EnrollmentNoteControllerTest extends TestCase
{
    use RefreshDatabase;

    public function test_assigned_coach_can_add_view_and_manage_only_own_notes(): void
    {
        [, $coach, $otherCoach, , $enrollment] = $this->assignedEnrollmentWithTwoCoaches();
        $ownNote = EnrollmentNote::factory()->for($enrollment)->for($coach, 'author')->create(['body' => '自分のメモ']);
        $otherNote = EnrollmentNote::factory()->for($enrollment)->for($otherCoach, 'author')->create(['body' => '他コーチのメモ']);

        $this->actingAs($coach)
            ->get(route('enrollments.show', $enrollment))
            ->assertOk()
            ->assertSee('自分のメモ')
            ->assertSee('他コーチのメモ')
            ->assertSee(route('enrollment-notes.edit', $ownNote))
            ->assertDontSee(route('enrollment-notes.edit', $otherNote));
        $this->get(route('enrollment-notes.edit', $ownNote))->assertOk();
        $this->get(route('enrollment-notes.edit', $otherNote))->assertForbidden();

        $this->from(route('enrollments.show', $enrollment))
            ->post(route('enrollments.notes.store', $enrollment), ['body' => '追加したメモ'])
            ->assertRedirect(route('enrollments.show', $enrollment));

        $createdNote = EnrollmentNote::query()->where('body', '追加したメモ')->firstOrFail();
        $this->assertSame($coach->id, $createdNote->author_id);
        $this->assertSame($enrollment->id, $createdNote->enrollment_id);

        $this->actingAs($coach)
            ->patch(route('enrollment-notes.update', $ownNote), ['body' => '更新した自分のメモ'])
            ->assertRedirect(route('enrollments.show', $enrollment));
        $this->assertDatabaseHas('enrollment_notes', [
            'id' => $ownNote->id,
            'body' => '更新した自分のメモ',
        ]);

        $this->patch(route('enrollment-notes.update', $otherNote), ['body' => '更新してはいけない'])
            ->assertForbidden();
        $this->delete(route('enrollment-notes.destroy', $otherNote))->assertForbidden();

        $this->delete(route('enrollment-notes.destroy', $ownNote))
            ->assertRedirect(route('enrollments.show', $enrollment));

        $this->assertDatabaseMissing('enrollment_notes', ['id' => $ownNote->id]);
        $this->assertDatabaseHas('enrollment_notes', ['id' => $otherNote->id, 'body' => '他コーチのメモ']);
    }

    public function test_admin_can_add_edit_and_delete_any_note(): void
    {
        [$admin, $coach, , , $enrollment] = $this->assignedEnrollmentWithTwoCoaches();
        $note = EnrollmentNote::factory()->for($enrollment)->for($coach, 'author')->create(['body' => 'コーチのメモ']);

        $this->actingAs($admin)
            ->get(route('enrollments.show', $enrollment))
            ->assertOk()
            ->assertSee('コーチのメモ')
            ->assertSee(route('enrollment-notes.edit', $note));
        $this->get(route('enrollment-notes.edit', $note))->assertOk();

        $this->from(route('enrollments.show', $enrollment))
            ->post(route('enrollments.notes.store', $enrollment), ['body' => '管理者のメモ'])
            ->assertRedirect(route('enrollments.show', $enrollment));

        $this->assertDatabaseHas('enrollment_notes', [
            'enrollment_id' => $enrollment->id,
            'author_id' => $admin->id,
            'body' => '管理者のメモ',
        ]);

        $this->patch(route('enrollment-notes.update', $note), ['body' => '管理者が更新'])
            ->assertRedirect(route('enrollments.show', $enrollment));
        $this->assertDatabaseHas('enrollment_notes', [
            'id' => $note->id,
            'body' => '管理者が更新',
        ]);
        $this->delete(route('enrollment-notes.destroy', $note))
            ->assertRedirect(route('enrollments.show', $enrollment));

        $this->assertDatabaseMissing('enrollment_notes', ['id' => $note->id]);
    }

    public function test_admin_can_add_note_to_enrollment_without_assigned_coach(): void
    {
        $admin = User::factory()->admin()->create();
        $student = User::factory()->student()->inProgress()->create();
        $enrollment = Enrollment::factory()
            ->learning()
            ->for($student, 'user')
            ->for(Certification::factory())
            ->create();

        $this->actingAs($admin)
            ->post(route('enrollments.notes.store', $enrollment), ['body' => '管理者が記録したメモ'])
            ->assertRedirect(route('enrollments.show', $enrollment));

        $this->assertDatabaseHas('enrollment_notes', [
            'enrollment_id' => $enrollment->id,
            'author_id' => $admin->id,
            'body' => '管理者が記録したメモ',
        ]);
    }

    public function test_student_cannot_view_or_access_notes(): void
    {
        [, $coach, , $student, $enrollment] = $this->assignedEnrollmentWithTwoCoaches();
        $note = EnrollmentNote::factory()->for($enrollment)->for($coach, 'author')->create(['body' => '内部メモ']);

        $this->actingAs($student)
            ->get(route('enrollments.show', $enrollment))
            ->assertOk()
            ->assertDontSee('コーチメモ')
            ->assertDontSee('内部メモ');

        $this->post(route('enrollments.notes.store', $enrollment), ['body' => '不許可'])
            ->assertForbidden();
        $this->get(route('enrollment-notes.edit', $note))->assertForbidden();
        $this->patch(route('enrollment-notes.update', $note), ['body' => '不許可'])->assertForbidden();
        $this->delete(route('enrollment-notes.destroy', $note))->assertForbidden();

        $this->assertDatabaseHas('enrollment_notes', ['id' => $note->id, 'body' => '内部メモ']);
    }

    public function test_unassigned_coach_cannot_view_or_manage_notes(): void
    {
        $admin = User::factory()->admin()->create();
        $assignedCoach = User::factory()->coach()->inProgress()->create();
        $unassignedCoach = User::factory()->coach()->inProgress()->create();
        $student = User::factory()->student()->inProgress()->create();
        $certification = Certification::factory()->create();
        $this->assignCoach($certification, $assignedCoach, $admin);
        $enrollment = Enrollment::factory()->learning()->for($student, 'user')->for($certification)->create();
        $note = EnrollmentNote::factory()->for($enrollment)->for($assignedCoach, 'author')->create();

        $this->actingAs($unassignedCoach)
            ->get(route('enrollments.show', $enrollment))
            ->assertForbidden();
        $this->post(route('enrollments.notes.store', $enrollment), ['body' => '不許可'])->assertForbidden();
        $this->get(route('enrollment-notes.edit', $note))->assertForbidden();
        $this->patch(route('enrollment-notes.update', $note), ['body' => '不許可'])->assertForbidden();
        $this->delete(route('enrollment-notes.destroy', $note))->assertForbidden();
    }

    public function test_former_coach_cannot_manage_own_notes(): void
    {
        [, $coach, , , $enrollment] = $this->assignedEnrollmentWithTwoCoaches();
        $note = EnrollmentNote::factory()
            ->for($enrollment)
            ->for($coach, 'author')
            ->create(['body' => '担当中に作成したメモ']);

        $this->actingAs($coach)
            ->get(route('enrollment-notes.edit', $note))
            ->assertOk();

        CertificationCoachAssignment::query()
            ->where('certification_id', $enrollment->certification_id)
            ->where('user_id', $coach->id)
            ->whereNull('unassigned_at')
            ->update(['unassigned_at' => now()]);

        $this->get(route('enrollments.show', $enrollment))->assertForbidden();
        $this->post(route('enrollments.notes.store', $enrollment), ['body' => '追加不可'])
            ->assertForbidden();
        $this->get(route('enrollment-notes.edit', $note))->assertForbidden();
        $this->patch(route('enrollment-notes.update', $note), ['body' => '更新不可'])
            ->assertForbidden();
        $this->delete(route('enrollment-notes.destroy', $note))->assertForbidden();

        $this->assertDatabaseCount('enrollment_notes', 1);
        $this->assertDatabaseHas('enrollment_notes', [
            'id' => $note->id,
            'enrollment_id' => $enrollment->id,
            'author_id' => $coach->id,
            'body' => '担当中に作成したメモ',
        ]);
    }

    public function test_note_body_is_required_and_limited_to_2000_characters_for_store_and_update(): void
    {
        [, $coach, , , $enrollment] = $this->assignedEnrollmentWithTwoCoaches();
        $note = EnrollmentNote::factory()->for($enrollment)->for($coach, 'author')->create(['body' => '元の本文']);

        $this->actingAs($coach)
            ->from(route('enrollments.show', $enrollment))
            ->post(route('enrollments.notes.store', $enrollment), ['body' => ''])
            ->assertSessionHasErrors('body');

        $this->post(route('enrollments.notes.store', $enrollment), ['body' => str_repeat('あ', 2001)])
            ->assertSessionHasErrors('body');
        $this->assertDatabaseMissing('enrollment_notes', ['body' => str_repeat('あ', 2001)]);

        $this->from(route('enrollment-notes.edit', $note))
            ->patch(route('enrollment-notes.update', $note), ['body' => ''])
            ->assertSessionHasErrors('body');
        $this->patch(route('enrollment-notes.update', $note), ['body' => str_repeat('あ', 2001)])
            ->assertSessionHasErrors('body');

        $this->assertDatabaseHas('enrollment_notes', ['id' => $note->id, 'body' => '元の本文']);
    }

    public function test_body_accepts_2000_characters_on_store_and_update(): void
    {
        [, $coach, , , $enrollment] = $this->assignedEnrollmentWithTwoCoaches();
        $body = str_repeat('あ', 2000);

        $this->actingAs($coach)
            ->post(route('enrollments.notes.store', $enrollment), ['body' => $body])
            ->assertRedirect(route('enrollments.show', $enrollment));

        $note = EnrollmentNote::query()->where('body', $body)->firstOrFail();
        $this->patch(route('enrollment-notes.update', $note), ['body' => $body.'更新'])
            ->assertSessionHasErrors('body');
        $this->patch(route('enrollment-notes.update', $note), ['body' => str_repeat('い', 2000)])
            ->assertRedirect(route('enrollments.show', $enrollment));

        $this->assertDatabaseHas('enrollment_notes', ['id' => $note->id, 'body' => str_repeat('い', 2000)]);
    }

    public function test_notes_are_shown_newest_first(): void
    {
        [$admin, $coach, , , $enrollment] = $this->assignedEnrollmentWithTwoCoaches();
        EnrollmentNote::factory()->for($enrollment)->for($coach, 'author')->create([
            'body' => '古いメモ',
            'created_at' => now()->subMinute(),
        ]);
        EnrollmentNote::factory()->for($enrollment)->for($admin, 'author')->create([
            'body' => '新しいメモ',
            'created_at' => now(),
        ]);

        $response = $this->actingAs($admin)->get(route('enrollments.show', $enrollment));
        $response->assertOk()->assertSeeInOrder(['新しいメモ', '古いメモ']);
    }

    public function test_note_list_query_count_does_not_increase_with_note_count(): void
    {
        [$admin, $coach, , , $enrollment] = $this->assignedEnrollmentWithTwoCoaches();
        view()->share('errors', new ViewErrorBag);
        $queryCounts = [];

        foreach ([1, 5] as $noteCount) {
            EnrollmentNote::factory()
                ->count($noteCount === 1 ? 1 : 4)
                ->for($enrollment)
                ->for($coach, 'author')
                ->create(['body' => 'クエリ数を検証するメモ']);

            foreach ([$admin, $coach] as $viewer) {
                $this->actingAs($viewer);
                $parent = $enrollment->fresh()->load('certification.coaches');
                DB::flushQueryLog();
                DB::enableQueryLog();

                try {
                    $html = view('enrollment-note._list', ['enrollment' => $parent])->render();
                    $queryCounts[$viewer->id][$noteCount] = count(DB::getQueryLog());
                } finally {
                    DB::disableQueryLog();
                    DB::flushQueryLog();
                }

                $this->assertSame($noteCount, substr_count($html, 'クエリ数を検証するメモ'));
            }
        }

        foreach ([$admin, $coach] as $viewer) {
            $this->assertSame(
                $queryCounts[$viewer->id][1],
                $queryCounts[$viewer->id][5],
                $viewer->role->value.'の一覧クエリ数がメモ件数に比例して増えています。',
            );
        }
    }

    public function test_soft_deleted_enrollment_keeps_notes_but_hides_them_and_rejects_direct_actions(): void
    {
        [$admin, $coach, , $student, $enrollment] = $this->assignedEnrollmentWithTwoCoaches();
        $note = EnrollmentNote::factory()->for($enrollment)->for($coach, 'author')->create(['body' => '保持するメモ']);

        $this->actingAs($student)
            ->delete(route('enrollments.destroy', $enrollment))
            ->assertRedirect(route('enrollments.index'));

        $this->actingAs($admin)
            ->get(route('enrollments.show', $enrollment))
            ->assertOk()
            ->assertDontSee('コーチメモ')
            ->assertDontSee('保持するメモ');
        $this->get(route('enrollment-notes.edit', $note))->assertForbidden();
        $this->patch(route('enrollment-notes.update', $note), ['body' => '更新不可'])->assertForbidden();
        $this->delete(route('enrollment-notes.destroy', $note))->assertForbidden();

        $this->assertSoftDeleted('enrollments', ['id' => $enrollment->id]);
        $this->assertDatabaseHas('enrollment_notes', ['id' => $note->id, 'body' => '保持するメモ']);
    }

    public function test_physically_deleting_enrollment_cascades_notes(): void
    {
        [, $coach, , , $enrollment] = $this->assignedEnrollmentWithTwoCoaches();
        $note = EnrollmentNote::factory()->for($enrollment)->for($coach, 'author')->create();

        $enrollment->forceDelete();

        $this->assertDatabaseMissing('enrollment_notes', ['id' => $note->id]);
    }

    public function test_store_rejects_parent_enrollment_that_was_soft_deleted_after_binding(): void
    {
        [, $coach, , , $enrollment] = $this->assignedEnrollmentWithTwoCoaches();
        $enrollment->delete();

        try {
            app(StoreAction::class)($enrollment, $coach, '削除後には作れない');
            $this->fail('論理削除済みの受講登録にはメモを追加できないはずです。');
        } catch (ModelNotFoundException) {
            $this->assertDatabaseCount('enrollment_notes', 0);
        }
    }

    public function test_guest_is_redirected_from_all_note_routes_to_login(): void
    {
        [, $coach, , , $enrollment] = $this->assignedEnrollmentWithTwoCoaches();
        $note = EnrollmentNote::factory()->for($enrollment)->for($coach, 'author')->create();

        $this->get(route('enrollments.show', $enrollment))->assertRedirect(route('login'));
        $this->post(route('enrollments.notes.store', $enrollment), ['body' => '未認証'])->assertRedirect(route('login'));
        $this->get(route('enrollment-notes.edit', $note))->assertRedirect(route('login'));
        $this->patch(route('enrollment-notes.update', $note), ['body' => '未認証'])->assertRedirect(route('login'));
        $this->delete(route('enrollment-notes.destroy', $note))->assertRedirect(route('login'));
    }

    private function assignedEnrollmentWithTwoCoaches(): array
    {
        $admin = User::factory()->admin()->create();
        $coach = User::factory()->coach()->inProgress()->create();
        $otherCoach = User::factory()->coach()->inProgress()->create();
        $student = User::factory()->student()->inProgress()->create();
        $certification = Certification::factory()->create();
        $this->assignCoach($certification, $coach, $admin);
        $this->assignCoach($certification, $otherCoach, $admin);
        $enrollment = Enrollment::factory()->learning()->for($student, 'user')->for($certification)->create();

        return [$admin, $coach, $otherCoach, $student, $enrollment];
    }

    private function assignCoach(Certification $certification, User $coach, User $admin): void
    {
        CertificationCoachAssignment::factory()->create([
            'certification_id' => $certification->id,
            'user_id' => $coach->id,
            'assigned_by_user_id' => $admin->id,
        ]);
    }
}
