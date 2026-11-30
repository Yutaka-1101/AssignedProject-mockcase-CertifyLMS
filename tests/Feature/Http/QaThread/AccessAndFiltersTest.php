<?php

declare(strict_types=1);

namespace Tests\Feature\Http\QaThread;

use App\Enums\CertificationStatus;
use App\Models\Certification;
use App\Models\CertificationCoachAssignment;
use App\Models\QaReply;
use App\Models\QaThread;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class AccessAndFiltersTest extends TestCase
{
    use RefreshDatabase;

    public function test_student_sees_only_threads_for_published_certifications(): void
    {
        $student = User::factory()->student()->create(['name' => '受講生 太郎']);
        $published = Certification::factory()->published()->create();
        $draft = Certification::factory()->draft()->create();
        $archived = Certification::factory()->archived()->create();
        $visible = QaThread::factory()->create([
            'certification_id' => $published->id,
            'title' => '公開済み資格に関する質問',
        ]);
        QaThread::factory()->create(['certification_id' => $draft->id, 'title' => '下書き資格に関する質問']);
        QaThread::factory()->create(['certification_id' => $archived->id, 'title' => '公開停止中の資格に関する質問']);

        $response = $this->actingAs($student)->get(route('qa-board.index'));

        $response->assertOk()->assertSee('公開済み資格に関する質問')
            ->assertDontSee('下書き資格に関する質問')->assertDontSee('公開停止中の資格に関する質問');
        $this->assertSame([$visible->id], $response->viewData('threads')->getCollection()->modelKeys());
    }

    public function test_coach_sees_only_threads_for_assigned_published_certifications(): void
    {
        $admin = User::factory()->admin()->create(['name' => '管理者 一郎']);
        $coach = User::factory()->coach()->create(['name' => 'コーチ 花子']);
        $assigned = Certification::factory()->published()->create();
        $unassigned = Certification::factory()->published()->create();
        $draft = Certification::factory()->draft()->create();
        $this->assignCoach($coach, $assigned, $admin);
        $visible = QaThread::factory()->create(['certification_id' => $assigned->id, 'title' => '担当資格に関する質問']);
        QaThread::factory()->create(['certification_id' => $unassigned->id, 'title' => '担当外資格に関する質問']);
        QaThread::factory()->create(['certification_id' => $draft->id, 'title' => '下書き資格に関する質問']);

        $response = $this->actingAs($coach)->get(route('qa-board.index'));

        $response->assertOk()->assertSee('担当資格に関する質問')
            ->assertDontSee('担当外資格に関する質問')->assertDontSee('下書き資格に関する質問');
        $this->assertSame([$visible->id], $response->viewData('threads')->getCollection()->modelKeys());
    }

    public function test_admin_can_view_threads_for_unpublished_certifications(): void
    {
        $admin = User::factory()->admin()->create(['name' => '管理者 一郎']);
        $draft = Certification::factory()->draft()->create();
        $archived = Certification::factory()->archived()->create();
        QaThread::factory()->create(['certification_id' => $draft->id, 'title' => '下書き資格に関する質問']);
        QaThread::factory()->create(['certification_id' => $archived->id, 'title' => '公開停止中の資格に関する質問']);

        $response = $this->actingAs($admin)->get(route('admin.qa-board.index'));

        $response->assertOk()->assertSee('下書き資格に関する質問')->assertSee('公開停止中の資格に関する質問');
    }

    public function test_index_filters_by_certification_status_and_partial_keyword(): void
    {
        $student = User::factory()->student()->create(['name' => '受講生 太郎']);
        $first = Certification::factory()->published()->create();
        $second = Certification::factory()->published()->create();
        $match = QaThread::factory()->create([
            'certification_id' => $first->id,
            'title' => 'Laravelのルーティングについての質問',
            'body' => '処理の流れを教えてください。',
            'status' => 'resolved',
        ]);
        QaThread::factory()->create([
            'certification_id' => $first->id,
            'title' => 'ルーティングについての未解決の質問',
            'body' => '処理の流れを教えてください。',
            'status' => 'unresolved',
        ]);
        QaThread::factory()->create([
            'certification_id' => $second->id,
            'title' => '別資格のルーティングについての質問',
            'body' => '処理の流れを教えてください。',
            'status' => 'resolved',
        ]);
        QaThread::factory()->create([
            'certification_id' => $first->id,
            'title' => 'データベースについての質問',
            'body' => 'テーブルの関係を教えてください。',
            'status' => 'resolved',
        ]);

        $response = $this->actingAs($student)->get(route('qa-board.index', [
            'certification_id' => $first->id,
            'status' => 'resolved',
            'keyword' => 'ルーティング',
        ]));

        $response->assertOk()->assertSee('Laravelのルーティングについての質問')
            ->assertDontSee('ルーティングについての未解決の質問')
            ->assertDontSee('別資格のルーティングについての質問')
            ->assertDontSee('データベースについての質問');
        $this->assertSame([$match->id], $response->viewData('threads')->getCollection()->modelKeys());
    }

    public function test_keyword_zero_matches_titles_and_bodies(): void
    {
        $student = User::factory()->student()->create(['name' => '受講生 太郎']);
        $certification = Certification::factory()->published()->create();

        $titleMatch = QaThread::factory()->create([
            'certification_id' => $certification->id,
            'title' => '0点になる原因についての質問',
            'body' => '採点結果の確認方法を教えてください。',
        ]);

        $bodyMatch = QaThread::factory()->create([
            'certification_id' => $certification->id,
            'title' => '模試の点数についての質問',
            'body' => '点数が0点になりました。原因を教えてください。',
        ]);

        QaThread::factory()->create([
            'certification_id' => $certification->id,
            'title' => '学習計画についての質問',
            'body' => '効率的な勉強方法を教えてください。',
        ]);

        $response = $this->actingAs($student)->get(route('qa-board.index', [
            'keyword' => '0',
        ]));

        $response->assertOk()
            ->assertSee('0点になる原因についての質問')
            ->assertSee('模試の点数についての質問')
            ->assertDontSee('学習計画についての質問');

        $this->assertEqualsCanonicalizing(
            [$titleMatch->id, $bodyMatch->id],
            $response->viewData('threads')->getCollection()->modelKeys()
        );
    }

    public function test_graduated_student_cannot_use_board(): void
    {
        $student = User::factory()->student()->graduated()->create(['name' => '受講生 太郎']);

        $this->actingAs($student)->get(route('qa-board.index'))->assertForbidden();
    }

    public function test_thread_details_load_replies_and_authors(): void
    {
        $student = User::factory()->student()->create(['name' => '受講生 次郎']);
        $author = User::factory()->student()->create(['name' => '受講生 太郎']);
        $replyAuthor = User::factory()->coach()->create(['name' => 'コーチ 花子']);
        $certification = Certification::factory()->published()->create();
        $this->assignCoach($replyAuthor, $certification);
        $thread = QaThread::factory()->create([
            'certification_id' => $certification->id,
            'user_id' => $author->id,
            'title' => '回答付きの質問',
        ]);
        QaReply::factory()->create([
            'qa_thread_id' => $thread->id,
            'user_id' => $replyAuthor->id,
            'body' => '過去問を繰り返し解くことをおすすめします。',
        ]);

        $this->actingAs($student)->get(route('qa-board.show', $thread))
            ->assertOk()->assertSee('受講生 太郎')->assertSee('コーチ 花子')->assertSee('過去問を繰り返し解くことをおすすめします。');
    }

    public function test_student_cannot_open_unpublished_thread_details_directly(): void
    {
        $student = User::factory()->student()->create(['name' => '受講生 太郎']);
        $draft = Certification::factory()->draft()->create();
        $thread = QaThread::factory()->create(['certification_id' => $draft->id]);

        $this->actingAs($student)->get(route('qa-board.show', $thread))->assertForbidden();
    }

    public function test_archiving_certification_hides_existing_thread_from_students_and_coach_but_not_admin(): void
    {
        $author = User::factory()->student()->create(['name' => '受講生 太郎']);
        $otherStudent = User::factory()->student()->create(['name' => '受講生 次郎']);
        $coach = User::factory()->coach()->create(['name' => 'コーチ 花子']);
        $admin = User::factory()->admin()->create(['name' => '管理者 一郎']);
        $certification = Certification::factory()->published()->create();
        $this->assignCoach($coach, $certification, $admin);

        // 公開中の資格に、画面からの送信と同じ方法で質問を投稿する。
        $response = $this->actingAs($author)->post(route('qa-board.store'), [
            'certification_id' => $certification->id,
            'title' => '試験に向けた学習計画の質問',
            'body' => '試験日までに過去問を何回解けばよいですか。',
        ]);
        $thread = QaThread::query()->sole();
        $response->assertRedirect(route('qa-board.show', $thread));
        $this->assertSame($author->id, $thread->user_id);
        $this->assertSame($certification->id, $thread->certification_id);
        $originalThread = $thread->getRawOriginal();

        foreach ([$author, $otherStudent, $coach] as $viewer) {
            $this->actingAs($viewer)->get(route('qa-board.index'))
                ->assertOk()->assertSee($thread->title);
            $this->get(route('qa-board.show', $thread))
                ->assertOk()->assertSee($thread->title)->assertSee($thread->body);
        }

        // 質問を残したまま、紐づく資格を公開停止にする。
        $certification->update([
            'status' => CertificationStatus::Archived,
            'archived_at' => now(),
        ]);

        foreach ([$author, $otherStudent, $coach] as $viewer) {
            $response = $this->actingAs($viewer)->get(route('qa-board.index'));
            $response->assertOk()->assertDontSee($thread->title);
            $this->assertSame([], $response->viewData('threads')->getCollection()->modelKeys());
            $this->get(route('qa-board.show', $thread))->assertForbidden();
        }

        $this->assertDatabaseCount('qa_threads', 1);
        $this->assertSame($originalThread, $thread->fresh()->getRawOriginal());
        $this->actingAs($admin)->get(route('admin.qa-board.index'))
            ->assertOk()->assertSee($thread->title);
        $this->get(route('admin.qa-board.show', $thread))
            ->assertOk()->assertSee($thread->title)->assertSee($thread->body);
    }

    public function test_coach_cannot_reply_to_unassigned_certification(): void
    {
        $coach = User::factory()->coach()->create(['name' => 'コーチ 花子']);
        $certification = Certification::factory()->published()->create();
        $thread = QaThread::factory()->create(['certification_id' => $certification->id]);
        $originalThread = $thread->fresh()->getRawOriginal();

        $this->actingAs($coach)->post(route('qa-board.replies.store', $thread), [
            'body' => '過去問を繰り返し解くことをおすすめします。',
        ])->assertForbidden();

        $this->assertDatabaseCount('qa_replies', 0);
        $this->assertSame($originalThread, $thread->fresh()->getRawOriginal());
    }

    public function test_unassigned_coach_cannot_update_or_delete_own_reply(): void
    {
        $coach = User::factory()->coach()->create(['name' => 'コーチ 花子']);
        $certification = Certification::factory()->published()->create();
        $this->assignCoach($coach, $certification);
        $thread = QaThread::factory()->create(['certification_id' => $certification->id]);
        $reply = QaReply::factory()->create([
            'qa_thread_id' => $thread->id,
            'user_id' => $coach->id,
            'body' => '担当中に投稿した回答です。',
        ]);

        // 担当中は本人の回答編集画面を開ける。
        $this->actingAs($coach)->get(route('qa-board.replies.edit', [$thread, $reply]))->assertOk();
        $certification->coaches()->updateExistingPivot($coach->id, ['unassigned_at' => now()]);
        $originalReply = $reply->fresh()->getRawOriginal();
        $originalThread = $thread->fresh()->getRawOriginal();

        foreach (['patch', 'delete'] as $method) {
            $route = $method === 'patch' ? 'qa-board.replies.update' : 'qa-board.replies.destroy';
            $payload = $method === 'patch' ? ['body' => '担当解除後に変更した回答です。'] : [];

            $this->{$method}(route($route, [$thread, $reply]), $payload)->assertForbidden();

            $this->assertDatabaseCount('qa_replies', 1);
            $this->assertSame($originalReply, $reply->fresh()->getRawOriginal());
            $this->assertSame($originalThread, $thread->fresh()->getRawOriginal());
        }
    }

    private function assignCoach(User $coach, Certification $certification, ?User $admin = null): void
    {
        $admin ??= User::factory()->admin()->create(['name' => '管理者 一郎']);

        CertificationCoachAssignment::create([
            'id' => (string) Str::ulid(),
            'certification_id' => $certification->id,
            'user_id' => $coach->id,
            'assigned_by_user_id' => $admin->id,
            'assigned_at' => now(),
        ]);
    }
}
