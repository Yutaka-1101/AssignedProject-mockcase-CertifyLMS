<?php

declare(strict_types=1);

namespace Tests\Feature\Http\MeetingPack;

use App\Enums\MeetingPackStatus;
use App\Models\MeetingPack;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AccessAndFiltersTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_can_view_index_and_filter_by_keyword_and_status(): void
    {
        $admin = User::factory()->admin()->create();
        MeetingPack::factory()->published()->create(['name' => '公開 1 回パック']);
        MeetingPack::factory()->published()->create(['name' => '公開 5 回パック']);
        MeetingPack::factory()->draft()->create(['name' => '下書き 5 回パック']);
        MeetingPack::factory()->archived()->create(['name' => '旧 1 回パック']);

        $response = $this->actingAs($admin)->get(route('admin.meeting-packs.index', [
            'keyword' => '1 回',
            'status' => MeetingPackStatus::Published->value,
        ]));

        $response->assertOk()
            ->assertViewIs('meeting-pack.management.index')
            ->assertSee('公開 1 回パック')
            ->assertDontSee('公開 5 回パック')
            ->assertDontSee('下書き 5 回パック')
            ->assertDontSee('旧 1 回パック');
        $this->assertSame(1, $response->viewData('plans')->total());
    }

    public function test_index_paginates_meeting_packs(): void
    {
        $admin = User::factory()->admin()->create();
        MeetingPack::factory()->count(21)->create();

        $response = $this->actingAs($admin)->get(route('admin.meeting-packs.index'));

        $response->assertOk();
        $this->assertSame(20, $response->viewData('plans')->perPage());
        $this->assertSame(21, $response->viewData('plans')->total());
    }

    public function test_student_and_coach_cannot_access_management_routes(): void
    {
        $plan = MeetingPack::factory()->create();
        $routes = [
            ['GET', route('admin.meeting-packs.index')],
            ['GET', route('admin.meeting-packs.create')],
            ['GET', route('admin.meeting-packs.show', $plan)],
            ['GET', route('admin.meeting-packs.edit', $plan)],
            ['POST', route('admin.meeting-packs.store')],
            ['PATCH', route('admin.meeting-packs.update', $plan)],
            ['DELETE', route('admin.meeting-packs.destroy', $plan)],
            ['POST', route('admin.meeting-packs.publish', $plan)],
            ['POST', route('admin.meeting-packs.archive', $plan)],
            ['POST', route('admin.meeting-packs.unarchive', $plan)],
        ];

        foreach ([User::factory()->student()->create(), User::factory()->coach()->create()] as $user) {
            foreach ($routes as [$method, $url]) {
                $this->actingAs($user)->call($method, $url)->assertForbidden();
            }
        }
    }

    public function test_guest_is_redirected_to_login(): void
    {
        $this->get(route('admin.meeting-packs.index'))->assertRedirect(route('login'));
    }
}
