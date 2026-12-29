<?php

declare(strict_types=1);

namespace Tests\Feature\Http\Announcement;

use App\Models\Announcement;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AccessAndHistoryTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_can_view_announcement_index_create_and_detail(): void
    {
        $admin = User::factory()->admin()->create();
        $announcement = Announcement::factory()->create(['title' => '運営からのお知らせ']);

        $this->actingAs($admin)
            ->get(route('admin.announcements.index'))
            ->assertOk()
            ->assertViewIs('announcement.management.index')
            ->assertSee('運営からのお知らせ');

        $this->get(route('admin.announcements.create'))
            ->assertOk()
            ->assertViewIs('announcement.management.create');

        $this->get(route('admin.announcements.show', $announcement))
            ->assertOk()
            ->assertViewIs('announcement.management.show')
            ->assertSee('運営からのお知らせ');
    }

    public function test_announcement_history_is_paginated(): void
    {
        $admin = User::factory()->admin()->create();
        Announcement::factory()->count(21)->create();

        $response = $this->actingAs($admin)->get(route('admin.announcements.index'));

        $response->assertOk();
        $this->assertSame(20, $response->viewData('announcements')->perPage());
        $this->assertSame(21, $response->viewData('announcements')->total());
        $this->assertCount(20, $response->viewData('announcements'));

        $secondPageResponse = $this->get(route('admin.announcements.index', ['page' => 2]));

        $secondPageResponse->assertOk();

        $secondPage = $secondPageResponse->viewData('announcements');

        $this->assertSame(2, $secondPage->currentPage());
        $this->assertSame(21, $secondPage->total());
        $this->assertCount(1, $secondPage);
    }

    public function test_announcement_history_is_sorted_by_dispatch_time(): void
    {
        $admin = User::factory()->admin()->create();
        $newest = Announcement::factory()->create([
            'created_by_user_id' => $admin->id,
            'dispatched_at' => now()->subHour(),
        ]);
        $oldest = Announcement::factory()->create([
            'created_by_user_id' => $admin->id,
            'dispatched_at' => now()->subDays(2),
        ]);
        $middle = Announcement::factory()->create([
            'id' => '01ARZ3NDEKTSV4RRFFQ69G5FAW',
            'created_by_user_id' => $admin->id,
            'dispatched_at' => now()->subDay(),
        ]);
        $middleWithLowerId = Announcement::factory()->create([
            'id' => '01ARZ3NDEKTSV4RRFFQ69G5FAV',
            'created_by_user_id' => $admin->id,
            'dispatched_at' => $middle->dispatched_at,
        ]);

        $response = $this->actingAs($admin)->get(route('admin.announcements.index'));

        $response->assertOk();
        $this->assertSame(
            [$newest->id, $middle->id, $middleWithLowerId->id, $oldest->id],
            $response->viewData('announcements')->pluck('id')->all(),
        );
    }

    public function test_student_and_coach_cannot_access_announcement_management(): void
    {
        $announcement = Announcement::factory()->create();
        $routes = [
            ['GET', route('admin.announcements.index')],
            ['GET', route('admin.announcements.create')],
            ['POST', route('admin.announcements.store')],
            ['GET', route('admin.announcements.show', $announcement)],
        ];

        foreach ([User::factory()->student()->inProgress()->create(), User::factory()->coach()->inProgress()->create()] as $user) {
            foreach ($routes as [$method, $url]) {
                $this->actingAs($user)->call($method, $url)->assertForbidden();
            }
        }
    }

    public function test_guest_is_redirected_from_announcement_management_to_login(): void
    {
        $announcement = Announcement::factory()->create();

        $this->get(route('admin.announcements.index'))->assertRedirect(route('login'));
        $this->get(route('admin.announcements.create'))->assertRedirect(route('login'));
        $this->post(route('admin.announcements.store'))->assertRedirect(route('login'));
        $this->get(route('admin.announcements.show', $announcement))->assertRedirect(route('login'));
    }
}
