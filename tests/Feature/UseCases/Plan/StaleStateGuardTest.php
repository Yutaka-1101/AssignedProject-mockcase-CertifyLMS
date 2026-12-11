<?php

declare(strict_types=1);

namespace Tests\Feature\UseCases\Plan;

use App\Enums\PlanStatus;
use App\Exceptions\Plan\PlanInvalidTransitionException;
use App\Models\Plan;
use App\Models\User;
use App\UseCases\Plan\ArchiveAction;
use App\UseCases\Plan\DestroyAction;
use App\UseCases\Plan\PublishAction;
use App\UseCases\Plan\UnarchiveAction;
use App\UseCases\Plan\UpdateAction;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class StaleStateGuardTest extends TestCase
{
    use RefreshDatabase;

    #[DataProvider('invalidCurrentStatuses')]
    public function test_transition_rechecks_database_status_before_updating(
        string $actionClass,
        PlanStatus $initialStatus,
        PlanStatus $currentStatus,
    ): void {
        $admin = User::factory()->admin()->create();
        $otherAdmin = User::factory()->admin()->create();
        $plan = Plan::factory()->create(['status' => $initialStatus]);
        $stalePlan = $plan->fresh();

        // 別リクエストが、モデル取得後から Action 実行前までに状態を変更した状況を再現する。
        $plan->update([
            'status' => $currentStatus,
            'updated_by_user_id' => $otherAdmin->id,
        ]);
        $savedAttributes = $plan->fresh()->getAttributes();

        try {
            app($actionClass)($stalePlan, $admin);
            $this->fail('現在の状態から許可されない遷移は拒否される必要があります。');
        } catch (PlanInvalidTransitionException $e) {
            $this->assertSame(409, $e->getStatusCode());
        }

        $this->assertSame($savedAttributes, $plan->fresh()->getAttributes());
    }

    public function test_update_rejects_plan_deleted_after_model_was_loaded(): void
    {
        $admin = User::factory()->admin()->create();
        $plan = Plan::factory()->draft()->create();
        $stalePlan = $plan->fresh();

        app(DestroyAction::class)($plan);

        try {
            app(UpdateAction::class)($stalePlan, $admin, [
                'name' => '削除後の更新',
                'duration_days' => 30,
                'default_meeting_quota' => 1,
            ]);
            $this->fail('取得後に削除されたプランの更新は拒否される必要があります。');
        } catch (ModelNotFoundException $e) {
            $this->assertSame(Plan::class, $e->getModel());
            $this->assertSame([$plan->id], $e->getIds());
        }

        $this->assertDatabaseMissing('plans', ['id' => $plan->id]);
    }

    public static function invalidCurrentStatuses(): array
    {
        return [
            'publish after published' => [PublishAction::class, PlanStatus::Draft, PlanStatus::Published],
            'publish after archived' => [PublishAction::class, PlanStatus::Draft, PlanStatus::Archived],
            'archive after draft' => [ArchiveAction::class, PlanStatus::Published, PlanStatus::Draft],
            'archive after archived' => [ArchiveAction::class, PlanStatus::Published, PlanStatus::Archived],
            'unarchive after draft' => [UnarchiveAction::class, PlanStatus::Archived, PlanStatus::Draft],
            'unarchive after published' => [UnarchiveAction::class, PlanStatus::Archived, PlanStatus::Published],
        ];
    }
}
