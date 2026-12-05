<?php

declare(strict_types=1);

namespace Tests\Feature\UseCases\MeetingPack;

use App\Enums\MeetingPackStatus;
use App\Exceptions\MeetingPack\MeetingPackInvalidTransitionException;
use App\Exceptions\MeetingPack\MeetingPackNotDeletableException;
use App\Models\MeetingPack;
use App\Models\User;
use App\UseCases\MeetingPack\ArchiveAction;
use App\UseCases\MeetingPack\DestroyAction;
use App\UseCases\MeetingPack\PublishAction;
use App\UseCases\MeetingPack\UnarchiveAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class StaleStateGuardTest extends TestCase
{
    use RefreshDatabase;

    #[DataProvider('deletableStatuses')]
    public function test_delete_rechecks_database_status_before_deleting(MeetingPackStatus $initialStatus): void
    {
        $plan = MeetingPack::factory()->create(['status' => $initialStatus]);
        $stalePlan = $plan->fresh();
        $plan->update(['status' => MeetingPackStatus::Published]);
        $savedAttributes = $plan->fresh()->getAttributes();

        try {
            (new DestroyAction)($stalePlan);
            $this->fail('公開中に変更された面談パックの削除は拒否される必要があります。');
        } catch (MeetingPackNotDeletableException $e) {
            $this->assertSame(409, $e->getStatusCode());
        }

        $this->assertDatabaseHas('meeting_packs', [
            'id' => $plan->id,
            'status' => MeetingPackStatus::Published->value,
        ]);
        $this->assertSame($savedAttributes, $plan->fresh()->getAttributes());
    }

    public static function deletableStatuses(): array
    {
        return [
            'stale draft' => [MeetingPackStatus::Draft],
            'stale archived' => [MeetingPackStatus::Archived],
        ];
    }

    #[DataProvider('invalidCurrentStatuses')]
    public function test_transition_rechecks_database_status_before_updating(
        string $actionClass,
        MeetingPackStatus $initialStatus,
        MeetingPackStatus $currentStatus,
    ): void {
        $admin = User::factory()->admin()->create();
        $plan = MeetingPack::factory()->create(['status' => $initialStatus]);
        $stalePlan = $plan->fresh();
        $plan->update(['status' => $currentStatus]);
        $savedAttributes = $plan->fresh()->getAttributes();

        try {
            (new $actionClass)($stalePlan, $admin);
            $this->fail('現在の状態から許可されない遷移は拒否される必要があります。');
        } catch (MeetingPackInvalidTransitionException $e) {
            $this->assertSame(409, $e->getStatusCode());
        }

        $this->assertSame($savedAttributes, $plan->fresh()->getAttributes());
    }

    public static function invalidCurrentStatuses(): array
    {
        return [
            'publish after published' => [PublishAction::class, MeetingPackStatus::Draft, MeetingPackStatus::Published],
            'publish after archived' => [PublishAction::class, MeetingPackStatus::Draft, MeetingPackStatus::Archived],
            'archive after draft' => [ArchiveAction::class, MeetingPackStatus::Published, MeetingPackStatus::Draft],
            'archive after archived' => [ArchiveAction::class, MeetingPackStatus::Published, MeetingPackStatus::Archived],
            'unarchive after draft' => [UnarchiveAction::class, MeetingPackStatus::Archived, MeetingPackStatus::Draft],
            'unarchive after published' => [UnarchiveAction::class, MeetingPackStatus::Archived, MeetingPackStatus::Published],
        ];
    }
}
