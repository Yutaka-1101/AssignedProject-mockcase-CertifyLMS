<?php

declare(strict_types=1);

namespace Tests\Feature\Http\QaThread;

use App\Enums\QaThreadStatus;
use App\Models\Certification;
use App\Models\CertificationCoachAssignment;
use App\Models\QaReply;
use App\Models\QaThread;
use App\Models\User;
use App\Notifications\BusinessEventNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ManagementAndValidationTest extends TestCase
{
    use RefreshDatabase;

    public function test_reply_notifies_only_thread_author(): void
    {
        Mail::fake();
        $student = User::factory()->student()->inProgress()->create();
        $coach = User::factory()->coach()->inProgress()->create();
        $admin = User::factory()->admin()->create();
        $certification = Certification::factory()->published()->create();
        CertificationCoachAssignment::create([
            'id' => (string) Str::ulid(),
            'certification_id' => $certification->id,
            'user_id' => $coach->id,
            'assigned_by_user_id' => $admin->id,
            'assigned_at' => now(),
        ]);
        $thread = QaThread::factory()->create([
            'user_id' => $student->id,
            'certification_id' => $certification->id,
        ]);

        $this->actingAs($coach)->post(route('qa-board.replies.store', $thread), [
            'body' => '確認しました。',
        ])->assertRedirect(route('qa-board.show', $thread));

        $this->assertDatabaseHas('notifications', [
            'notifiable_id' => $student->id,
            'type' => BusinessEventNotification::class,
        ]);
        $this->assertDatabaseMissing('notifications', [
            'notifiable_id' => $coach->id,
            'type' => BusinessEventNotification::class,
        ]);
    }

    public function test_student_can_create_update_resolve_and_unresolve_own_thread(): void
    {
        $student = User::factory()->student()->create(['name' => '受講生 太郎']);
        $certification = Certification::factory()->published()->create();

        $created = $this->actingAs($student)->post(route('qa-board.store'), [
            'certification_id' => $certification->id,
            'title' => '学習方法についての質問',
            'body' => '効率的な学習方法を教えてください。',
        ]);
        $thread = QaThread::query()->firstOrFail();
        $created->assertRedirect(route('qa-board.show', $thread));
        $this->assertSame($student->id, $thread->user_id);

        $this->patch(route('qa-board.update', $thread), [
            'title' => '学習計画についての質問に変更',
            'body' => '試験日までの学習計画の立て方を教えてください。',
        ])->assertRedirect(route('qa-board.show', $thread));
        $this->assertDatabaseHas('qa_threads', [
            'id' => $thread->id,
            'title' => '学習計画についての質問に変更',
            'body' => '試験日までの学習計画の立て方を教えてください。',
        ]);
        $this->assertSame($certification->id, $thread->fresh()->certification_id);

        $this->post(route('qa-board.resolve', $thread))->assertRedirect(route('qa-board.show', $thread));
        $this->assertSame(QaThreadStatus::Resolved, $thread->fresh()->status);
        $this->assertNotNull($thread->fresh()->resolved_at);

        $this->post(route('qa-board.unresolve', $thread))->assertRedirect(route('qa-board.show', $thread));
        $this->assertSame(QaThreadStatus::Unresolved, $thread->fresh()->status);
        $this->assertNull($thread->fresh()->resolved_at);
    }

    public function test_student_can_delete_own_thread_without_replies_regardless_of_resolution(): void
    {
        $student = User::factory()->student()->create(['name' => '受講生 太郎']);
        $certification = Certification::factory()->published()->create();
        foreach ([QaThreadStatus::Unresolved, QaThreadStatus::Resolved] as $status) {
            $thread = QaThread::factory()->create([
                'certification_id' => $certification->id,
                'user_id' => $student->id,
                'status' => $status,
                'resolved_at' => $status === QaThreadStatus::Resolved ? now() : null,
            ]);

            $this->actingAs($student)->delete(route('qa-board.destroy', $thread))
                ->assertRedirect(route('qa-board.index'));
            $this->assertDatabaseMissing('qa_threads', ['id' => $thread->id]);
        }
    }

    public function test_student_cannot_delete_own_thread_with_replies_but_admin_can(): void
    {
        $student = User::factory()->student()->create(['name' => '受講生 太郎']);
        $admin = User::factory()->admin()->create(['name' => '管理者 一郎']);
        $certification = Certification::factory()->published()->create();
        $thread = QaThread::factory()->create([
            'certification_id' => $certification->id,
            'user_id' => $student->id,
        ]);
        QaReply::factory()->create(['qa_thread_id' => $thread->id]);

        $this->actingAs($student)->delete(route('qa-board.destroy', $thread))->assertForbidden();
        $this->assertDatabaseHas('qa_threads', ['id' => $thread->id]);

        $this->actingAs($admin)->delete(route('admin.qa-board.destroy', $thread))
            ->assertRedirect(route('admin.qa-board.index'));
        $this->assertDatabaseMissing('qa_threads', ['id' => $thread->id]);
    }

    public function test_only_reply_author_can_update_reply(): void
    {
        $author = User::factory()->coach()->create(['name' => 'コーチ 花子']);
        $other = User::factory()->student()->create(['name' => '受講生 次郎']);
        $admin = User::factory()->admin()->create(['name' => '管理者 一郎']);
        $certification = Certification::factory()->published()->create();
        CertificationCoachAssignment::create([
            'id' => (string) Str::ulid(),
            'certification_id' => $certification->id,
            'user_id' => $author->id,
            'assigned_by_user_id' => $admin->id,
            'assigned_at' => now(),
        ]);
        $thread = QaThread::factory()->create(['certification_id' => $certification->id]);
        $reply = QaReply::factory()->create([
            'qa_thread_id' => $thread->id,
            'user_id' => $author->id,
            'body' => '過去問を繰り返し解くことをおすすめします。',
        ]);

        $this->actingAs($other)->patch(route('qa-board.replies.update', [$thread, $reply]), [
            'body' => '他人の回答を書き換えようとしています。',
        ])->assertForbidden();
        $this->assertDatabaseHas('qa_replies', [
            'id' => $reply->id,
            'body' => '過去問を繰り返し解くことをおすすめします。',
        ]);
        $this->actingAs($author)->patch(route('qa-board.replies.update', [$thread, $reply]), [
            'body' => '過去問を解いた後に、間違えた理由を振り返ってください。',
        ])->assertRedirect(route('qa-board.show', $thread));
        $this->assertSame('過去問を解いた後に、間違えた理由を振り返ってください。', $reply->fresh()->body);
    }

    public function test_only_reply_author_can_delete_reply(): void
    {
        $author = User::factory()->coach()->create(['name' => 'コーチ 花子']);
        $other = User::factory()->student()->create(['name' => '受講生 次郎']);
        $admin = User::factory()->admin()->create(['name' => '管理者 一郎']);
        $certification = Certification::factory()->published()->create();
        CertificationCoachAssignment::create([
            'id' => (string) Str::ulid(),
            'certification_id' => $certification->id,
            'user_id' => $author->id,
            'assigned_by_user_id' => $admin->id,
            'assigned_at' => now(),
        ]);
        $thread = QaThread::factory()->create(['certification_id' => $certification->id]);
        $reply = QaReply::factory()->create(['qa_thread_id' => $thread->id, 'user_id' => $author->id]);

        $this->actingAs($other)->delete(route('qa-board.replies.destroy', [$thread, $reply]))
            ->assertForbidden();
        $this->assertDatabaseHas('qa_replies', ['id' => $reply->id]);

        $this->actingAs($author)->delete(route('qa-board.replies.destroy', [$thread, $reply]))
            ->assertRedirect(route('qa-board.show', $thread));
        $this->assertDatabaseMissing('qa_replies', ['id' => $reply->id]);
    }

    public function test_admin_can_delete_reply(): void
    {
        $admin = User::factory()->admin()->create(['name' => '管理者 一郎']);
        $author = User::factory()->student()->create(['name' => '受講生 太郎']);
        $certification = Certification::factory()->published()->create();
        $thread = QaThread::factory()->create(['certification_id' => $certification->id]);
        $reply = QaReply::factory()->create(['qa_thread_id' => $thread->id, 'user_id' => $author->id]);

        $this->actingAs($admin)->delete(route('admin.qa-board.replies.destroy', [$thread, $reply]))
            ->assertRedirect(route('admin.qa-board.show', ['thread' => $thread]));
        $this->assertDatabaseMissing('qa_replies', ['id' => $reply->id]);
    }

    public function test_student_cannot_manage_another_students_thread(): void
    {
        $author = User::factory()->student()->create(['name' => '受講生 太郎']);
        $other = User::factory()->student()->create(['name' => '受講生 次郎']);
        $certification = Certification::factory()->published()->create();
        $thread = QaThread::factory()->create([
            'certification_id' => $certification->id,
            'user_id' => $author->id,
            'title' => '学習方法についての質問',
            'body' => '効率的な学習方法を教えてください。',
        ]);
        $resolvedThread = QaThread::factory()->create([
            'certification_id' => $certification->id,
            'user_id' => $author->id,
            'status' => QaThreadStatus::Resolved,
            'resolved_at' => now(),
        ]);
        $originalThread = $thread->fresh()->getRawOriginal();
        $originalResolvedThread = $resolvedThread->fresh()->getRawOriginal();
        $this->actingAs($other);

        $requests = [
            ['patch', route('qa-board.update', $thread), [
                'title' => '他人が変更した質問タイトル',
                'body' => '他人が変更した質問本文です。',
            ]],
            ['delete', route('qa-board.destroy', $thread), []],
            ['post', route('qa-board.resolve', $thread), []],
            ['post', route('qa-board.unresolve', $resolvedThread), []],
        ];

        foreach ($requests as [$method, $url, $payload]) {
            $this->{$method}($url, $payload)->assertForbidden();

            $this->assertDatabaseCount('qa_threads', 2);
            $this->assertDatabaseCount('qa_replies', 0);
            $this->assertSame($originalThread, $thread->fresh()->getRawOriginal());
            $this->assertSame($originalResolvedThread, $resolvedThread->fresh()->getRawOriginal());
        }
    }

    public function test_admin_cannot_create_update_or_resolve_posts(): void
    {
        $admin = User::factory()->admin()->create(['name' => '管理者 一郎']);
        $author = User::factory()->student()->create(['name' => '受講生 太郎']);
        $certification = Certification::factory()->published()->create();
        $thread = QaThread::factory()->create([
            'certification_id' => $certification->id,
            'user_id' => $author->id,
        ]);
        $resolvedThread = QaThread::factory()->create([
            'certification_id' => $certification->id,
            'user_id' => $author->id,
            'status' => QaThreadStatus::Resolved,
            'resolved_at' => now(),
        ]);
        $reply = QaReply::factory()->create([
            'qa_thread_id' => $thread->id,
            'user_id' => $author->id,
            'body' => '変更前の回答本文です。',
        ]);
        $originalThread = $thread->fresh()->getRawOriginal();
        $originalResolvedThread = $resolvedThread->fresh()->getRawOriginal();
        $originalReply = $reply->fresh()->getRawOriginal();
        $this->actingAs($admin);

        $threadPayload = [
            'certification_id' => $certification->id,
            'title' => '管理者による質問タイトル',
            'body' => '管理者による質問本文です。',
        ];
        $requests = [
            ['post', route('qa-board.store'), $threadPayload],
            ['post', route('qa-board.replies.store', $thread), ['body' => '管理者による回答です。']],
            ['patch', route('qa-board.update', $thread), $threadPayload],
            ['patch', route('qa-board.replies.update', [$thread, $reply]), ['body' => '管理者による回答の変更です。']],
            ['post', route('qa-board.resolve', $thread), []],
            ['post', route('qa-board.unresolve', $resolvedThread), []],
        ];

        foreach ($requests as [$method, $url, $payload]) {
            $this->{$method}($url, $payload)->assertForbidden();

            $this->assertDatabaseCount('qa_threads', 2);
            $this->assertDatabaseCount('qa_replies', 1);
            $this->assertSame($originalThread, $thread->fresh()->getRawOriginal());
            $this->assertSame($originalResolvedThread, $resolvedThread->fresh()->getRawOriginal());
            $this->assertSame($originalReply, $reply->fresh()->getRawOriginal());
        }
    }

    public function test_reply_operations_reject_mismatched_thread(): void
    {
        $author = User::factory()->student()->create(['name' => '受講生 太郎']);
        $admin = User::factory()->admin()->create(['name' => '管理者 一郎']);
        $certification = Certification::factory()->published()->create();
        $threadA = QaThread::factory()->create([
            'certification_id' => $certification->id,
            'user_id' => $author->id,
        ]);
        $threadB = QaThread::factory()->create([
            'certification_id' => $certification->id,
            'user_id' => $author->id,
        ]);
        $reply = QaReply::factory()->create([
            'qa_thread_id' => $threadB->id,
            'user_id' => $author->id,
            'body' => '質問Bへの回答です。',
        ]);
        $originalThreadA = $threadA->fresh()->getRawOriginal();
        $originalThreadB = $threadB->fresh()->getRawOriginal();
        $originalReply = $reply->fresh()->getRawOriginal();
        $this->actingAs($author);

        // 回答者本人を使い、所有者の認可とは別に親子関係の検証を確認する。
        $requests = [
            ['get', route('qa-board.replies.edit', [$threadA, $reply]), []],
            ['patch', route('qa-board.replies.update', [$threadA, $reply]), ['body' => '質問Aへの回答に変更します。']],
            ['delete', route('qa-board.replies.destroy', [$threadA, $reply]), []],
        ];

        foreach ($requests as [$method, $url, $payload]) {
            $this->{$method}($url, $payload)->assertNotFound();

            $this->assertDatabaseCount('qa_threads', 2);
            $this->assertDatabaseCount('qa_replies', 1);
            $this->assertSame($originalThreadA, $threadA->fresh()->getRawOriginal());
            $this->assertSame($originalThreadB, $threadB->fresh()->getRawOriginal());
            $this->assertSame($originalReply, $reply->fresh()->getRawOriginal());
        }

        $this->actingAs($admin)->delete(route('admin.qa-board.replies.destroy', [$threadA, $reply]))
            ->assertNotFound();
        $this->assertDatabaseCount('qa_threads', 2);
        $this->assertDatabaseCount('qa_replies', 1);
        $this->assertSame($originalThreadA, $threadA->fresh()->getRawOriginal());
        $this->assertSame($originalThreadB, $threadB->fresh()->getRawOriginal());
        $this->assertSame($originalReply, $reply->fresh()->getRawOriginal());
    }

    public function test_over_limit_inputs_are_rejected_without_changing_database(): void
    {
        $student = User::factory()->student()->create(['name' => '受講生 太郎']);
        $certification = Certification::factory()->published()->create();
        $thread = QaThread::factory()->create([
            'certification_id' => $certification->id,
            'user_id' => $student->id,
            'title' => '変更前の質問タイトル',
            'body' => '変更前の質問本文です。',
        ]);
        $reply = QaReply::factory()->create([
            'qa_thread_id' => $thread->id,
            'user_id' => $student->id,
            'body' => '変更前の回答本文です。',
        ]);

        $originalThread = $thread->fresh()->getRawOriginal();
        $originalReply = $reply->fresh()->getRawOriginal();

        $validThreadPayload = [
            'certification_id' => $certification->id,
            'title' => '学習方法についての質問',
            'body' => '効率的な学習方法を教えてください。',
        ];

        $this->actingAs($student);

        // 質問の投稿・更新で、タイトルと本文を個別に確認する。
        foreach (['post', 'patch'] as $method) {
            $url = $method === 'post'
                ? route('qa-board.store')
                : route('qa-board.update', $thread);

            foreach (['title' => 200, 'body' => 5000] as $field => $max) {
                $payload = $validThreadPayload;
                $payload[$field] = str_repeat('a', $max + 1);

                $this->{$method}($url, $payload)
                    ->assertRedirect()
                    ->assertSessionHasErrors([
                        $field => __('validation.max.string', [
                            'attribute' => $field === 'title' ? 'タイトル' : '本文',
                            'max' => $max,
                        ]),
                    ]);

                $this->assertDatabaseCount('qa_threads', 1);
                $this->assertDatabaseCount('qa_replies', 1);
                $this->assertSame($originalThread, $thread->fresh()->getRawOriginal());
                $this->assertSame($originalReply, $reply->fresh()->getRawOriginal());
            }
        }

        // 回答の投稿・更新で、本文を確認する。
        foreach (['post', 'patch'] as $method) {
            $url = $method === 'post'
                ? route('qa-board.replies.store', $thread)
                : route('qa-board.replies.update', [$thread, $reply]);

            $this->{$method}($url, ['body' => str_repeat('a', 5001)])
                ->assertRedirect()
                ->assertSessionHasErrors([
                    'body' => __('validation.max.string', [
                        'attribute' => '回答本文',
                        'max' => 5000,
                    ]),
                ]);

            $this->assertDatabaseCount('qa_threads', 1);
            $this->assertDatabaseCount('qa_replies', 1);
            $this->assertSame($originalThread, $thread->fresh()->getRawOriginal());
            $this->assertSame($originalReply, $reply->fresh()->getRawOriginal());
        }
    }

    /** @return array<string, array{?string}> */
    public static function blankInputs(): array
    {
        return [
            'missing' => [null],
            'empty string' => [''],
            'spaces' => ['   '],
            'tabs and newlines' => [" \t\r\n "],
            'fullwidth spaces' => ["\u{3000}\u{3000}"],
            'non-breaking space' => ["\u{00A0}"],
            'Unicode separators' => ["\u{1680}\u{2000}\u{2007}\u{2028}\u{2029}\u{202F}\u{205F}"],
            'zero-width space' => ["\u{200B}"],
            'BOM' => ["\u{FEFF}"],
            'mixed whitespace' => [" \t\u{3000}\u{00A0}\u{200B}\u{FEFF}\n"],
        ];
    }

    #[DataProvider('blankInputs')]
    public function test_blank_inputs_use_required_messages_without_changing_database(?string $input): void
    {
        app()->setLocale('ja');
        $student = User::factory()->student()->create(['name' => '受講生 太郎']);
        $certification = Certification::factory()->published()->create();
        $thread = QaThread::factory()->create([
            'certification_id' => $certification->id,
            'user_id' => $student->id,
            'title' => '変更前の質問タイトル',
            'body' => '変更前の質問本文です。',
        ]);
        $reply = QaReply::factory()->create([
            'qa_thread_id' => $thread->id,
            'user_id' => $student->id,
            'body' => '変更前の回答本文です。',
        ]);
        $originalThread = $thread->fresh()->getRawOriginal();
        $originalReply = $reply->fresh()->getRawOriginal();
        $this->actingAs($student);

        foreach (['post', 'patch'] as $method) {
            foreach (['title' => 'タイトル', 'body' => '本文'] as $field => $attribute) {
                $payload = [
                    'certification_id' => $certification->id,
                    'title' => '変更後の質問タイトル',
                    'body' => '変更後の質問本文です。',
                ];
                if ($input === null) {
                    unset($payload[$field]);
                } else {
                    $payload[$field] = $input;
                }
                $url = $method === 'post' ? route('qa-board.store') : route('qa-board.update', $thread);
                $response = $this->{$method}($url, $payload);
                $response->assertRedirect()->assertSessionHasErrors([
                    $field => __('validation.required', ['attribute' => $attribute]),
                ]);
                $this->assertSame([
                    $field => [__('validation.required', ['attribute' => $attribute])],
                ], session('errors')->getBag('default')->messages());
                $this->assertDatabaseCount('qa_threads', 1);
                $this->assertDatabaseCount('qa_replies', 1);
                $this->assertSame($originalThread, $thread->fresh()->getRawOriginal());
                $this->assertSame($originalReply, $reply->fresh()->getRawOriginal());
            }

            $payload = $input === null ? [] : ['body' => $input];
            $url = $method === 'post'
                ? route('qa-board.replies.store', $thread)
                : route('qa-board.replies.update', [$thread, $reply]);
            $response = $this->{$method}($url, $payload);
            $response->assertRedirect()->assertSessionHasErrors([
                'body' => __('validation.required', ['attribute' => '回答本文']),
            ]);
            $this->assertSame([
                'body' => [__('validation.required', ['attribute' => '回答本文'])],
            ], session('errors')->getBag('default')->messages());
            $this->assertDatabaseCount('qa_threads', 1);
            $this->assertDatabaseCount('qa_replies', 1);
            $this->assertSame($originalThread, $thread->fresh()->getRawOriginal());
            $this->assertSame($originalReply, $reply->fresh()->getRawOriginal());
        }
    }

    public function test_thread_and_reply_validation_accepts_exact_limits(): void
    {
        $student = User::factory()->student()->create(['name' => '受講生 太郎']);
        $certification = Certification::factory()->published()->create();

        $title = str_repeat('a', 200);
        $threadBody = str_repeat('b', 5000);
        $replyBody = str_repeat('c', 5000);

        $response = $this->actingAs($student)->post(route('qa-board.store'), [
            'certification_id' => $certification->id,
            'title' => $title,
            'body' => $threadBody,
        ]);

        $thread = QaThread::query()->sole();

        $response->assertSessionHasNoErrors()
            ->assertRedirect(route('qa-board.show', $thread));

        $this->assertDatabaseHas('qa_threads', [
            'id' => $thread->id,
            'user_id' => $student->id,
            'certification_id' => $certification->id,
            'title' => $title,
            'body' => $threadBody,
        ]);

        $this->post(route('qa-board.replies.store', $thread), [
            'body' => $replyBody,
        ])->assertSessionHasNoErrors()
            ->assertRedirect(route('qa-board.show', $thread));

        $this->assertDatabaseCount('qa_replies', 1);
        $this->assertDatabaseHas('qa_replies', [
            'qa_thread_id' => $thread->id,
            'user_id' => $student->id,
            'body' => $replyBody,
        ]);
    }

    public function test_student_cannot_create_thread_for_unpublished_certification(): void
    {
        $student = User::factory()->student()->create(['name' => '受講生 太郎']);
        $draft = Certification::factory()->draft()->create();

        $this->actingAs($student)->post(route('qa-board.store'), [
            'certification_id' => $draft->id,
            'title' => '資格の学習方法についての質問',
            'body' => '資格の勉強を始めるときの進め方を教えてください。',
        ])->assertForbidden();
    }
}
