<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Exceptions\Announcement\NoAnnouncementRecipientsException;
use App\Http\Requests\Announcement\StoreRequest;
use App\Models\Announcement;
use App\Models\Certification;
use App\Models\User;
use App\UseCases\Announcement\IndexAction;
use App\UseCases\Announcement\ShowAction;
use App\UseCases\Announcement\StoreAction;
use Illuminate\Http\RedirectResponse;
use Illuminate\View\View;

class AnnouncementController extends Controller
{
    public function index(IndexAction $action): View
    {
        $this->authorize('viewAny', Announcement::class);

        return view('announcement.management.index', [
            'announcements' => $action(),
        ]);
    }

    public function create(): View
    {
        $this->authorize('create', Announcement::class);

        return view('announcement.management.create', [
            'certifications' => Certification::query()->orderBy('name')->orderBy('id')->get(['id', 'name']),
            'students' => User::query()
                ->where('role', UserRole::Student->value)
                ->where('status', UserStatus::InProgress->value)
                ->orderBy('name')
                ->orderBy('id')
                ->get(['id', 'name', 'email']),
        ]);
    }

    public function store(StoreRequest $request, StoreAction $action): RedirectResponse
    {
        try {
            $result = $action($request->user(), $request->validated());
        } catch (NoAnnouncementRecipientsException) {
            return back()
                ->withInput()
                ->with('error', '配信対象の受講生がいないため、お知らせを配信できませんでした。');
        }

        $response = redirect()->route('admin.announcements.show', $result['announcement']);

        if ($result['failed_mail_count'] > 0) {
            return $response->with(
                'warning',
                'アプリ内通知を配信しましたが、メール送信に失敗した受講生がいます（'.$result['failed_mail_count'].'件）。',
            );
        }

        return $response->with('success', 'お知らせを配信しました。');
    }

    public function show(Announcement $announcement, ShowAction $action): View
    {
        $this->authorize('view', $announcement);

        return view('announcement.management.show', [
            'announcement' => $action($announcement),
        ]);
    }
}
