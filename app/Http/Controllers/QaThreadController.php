<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Enums\CertificationStatus;
use App\Enums\QaThreadStatus;
use App\Enums\UserRole;
use App\Http\Requests\QaThread\IndexRequest;
use App\Http\Requests\QaThread\ReplyStoreRequest;
use App\Http\Requests\QaThread\ReplyUpdateRequest;
use App\Http\Requests\QaThread\StoreRequest;
use App\Http\Requests\QaThread\UpdateRequest;
use App\Models\Certification;
use App\Models\QaReply;
use App\Models\QaThread;
use App\Services\BusinessNotificationService;
use App\UseCases\QaThread\IndexAction;
use App\UseCases\QaThread\ReplyStoreAction;
use App\UseCases\QaThread\ReplyUpdateAction;
use App\UseCases\QaThread\StoreAction;
use App\UseCases\QaThread\UpdateAction;
use Illuminate\Http\RedirectResponse;
use Illuminate\View\View;

class QaThreadController extends Controller
{
    public function index(IndexRequest $request, IndexAction $action): View
    {
        $viewer = $request->user();
        $filters = $request->filters();
        $certifications = Certification::query()
            ->published()
            ->when(
                $viewer->role === UserRole::Coach,
                fn ($query) => $query->assignedTo($viewer),
            )
            ->orderBy('name')
            ->get();

        return view('qa-thread.index', [
            'threads' => $action($viewer, $filters),
            'filters' => $filters,
            'certifications' => $certifications,
            'publishedStatus' => CertificationStatus::Published,
        ]);
    }

    public function create(): View
    {
        $this->authorize('create', QaThread::class);

        return view('qa-thread.create', [
            'certifications' => Certification::query()->published()->orderBy('name')->get(),
        ]);
    }

    public function store(StoreRequest $request, StoreAction $action): RedirectResponse
    {
        $validated = $request->validated();
        $certification = Certification::query()->findOrFail($validated['certification_id']);
        $this->authorize('createForCertification', [QaThread::class, $certification]);

        $thread = $action($request->user(), $validated);

        return redirect()->route('qa-board.show', $thread);
    }

    public function show(QaThread $thread): View
    {
        $this->authorize('view', $thread);
        $thread->load([
            'certification',
            'user',
            'replies' => fn ($query) => $query->with('user')->orderBy('created_at'),
        ])->loadCount('replies');

        return view('qa-thread.show', ['thread' => $thread]);
    }

    public function edit(QaThread $thread): View
    {
        $this->authorize('update', $thread);
        $thread->load('certification');

        return view('qa-thread.edit', ['thread' => $thread]);
    }

    public function update(QaThread $thread, UpdateRequest $request, UpdateAction $action): RedirectResponse
    {
        $thread = $action($thread, $request->validated());

        return redirect()->route('qa-board.show', $thread);
    }

    public function storeReply(
        QaThread $thread,
        ReplyStoreRequest $request,
        ReplyStoreAction $action,
        BusinessNotificationService $notifications,
    ): RedirectResponse {
        $reply = $action($request->user(), $thread, $request->validated());
        $notifications->qaReplyReceived($reply);

        return redirect()->route('qa-board.show', $thread);
    }

    public function resolve(QaThread $thread): RedirectResponse
    {
        $this->authorize('resolve', $thread);
        $thread->update([
            'status' => QaThreadStatus::Resolved,
            'resolved_at' => now(),
        ]);

        return redirect()->route('qa-board.show', $thread);
    }

    public function unResolve(QaThread $thread): RedirectResponse
    {
        $this->authorize('unresolve', $thread);
        $thread->update([
            'status' => QaThreadStatus::Unresolved,
            'resolved_at' => null,
        ]);

        return redirect()->route('qa-board.show', $thread);
    }

    public function destroy(QaThread $thread): RedirectResponse
    {
        $this->authorize('delete', $thread);
        $thread->delete();

        return redirect()->route('qa-board.index');
    }

    public function editReply(QaThread $thread, QaReply $reply): View
    {
        abort_unless($reply->qa_thread_id === $thread->id, 404);
        $this->authorize('update', $reply);

        return view('qa-thread.reply-edit', [
            'thread' => $thread,
            'reply' => $reply,
        ]);
    }

    public function updateReply(
        QaThread $thread,
        QaReply $reply,
        ReplyUpdateRequest $request,
        ReplyUpdateAction $action,
    ): RedirectResponse {
        abort_unless($reply->qa_thread_id === $thread->id, 404);
        $action($reply, $request->validated());

        return redirect()->route('qa-board.show', $thread);
    }

    public function destroyReply(QaThread $thread, QaReply $reply): RedirectResponse
    {
        abort_unless($reply->qa_thread_id === $thread->id, 404);
        $this->authorize('delete', $reply);
        $reply->delete();

        return redirect()->route('qa-board.show', $thread);
    }

    public function adminIndex(IndexRequest $request, IndexAction $action): View
    {
        $filters = $request->filters();

        return view('qa-thread.index', [
            'threads' => $action($request->user(), $filters),
            'filters' => $filters,
            'certifications' => Certification::query()->orderBy('name')->get(),
            'publishedStatus' => CertificationStatus::Published,
        ]);
    }

    public function adminShow(QaThread $thread): View
    {
        $this->authorize('view', $thread);
        $thread->load([
            'certification',
            'user',
            'replies' => fn ($query) => $query->with('user')->orderBy('created_at'),
        ])->loadCount('replies');

        return view('qa-thread.show', ['thread' => $thread]);
    }

    public function adminDestroy(QaThread $thread): RedirectResponse
    {
        $this->authorize('delete', $thread);
        $thread->delete();

        return redirect()->route('admin.qa-board.index');
    }

    public function adminDestroyReply(QaThread $thread, QaReply $reply): RedirectResponse
    {
        abort_unless($reply->qa_thread_id === $thread->id, 404);
        $this->authorize('delete', $reply);
        $reply->delete();

        return redirect()->route('admin.qa-board.show', ['thread' => $thread]);
    }
}
