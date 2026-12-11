<?php

declare(strict_types=1);

namespace App\Exceptions\Plan;

use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/** 下書きで受講者・履歴から参照されていないプラン以外を削除しようとした場合の例外。 */
final class PlanNotDeletableException extends ConflictHttpException
{
    public function __construct(?\Throwable $previous = null)
    {
        parent::__construct('下書きかつ受講者・プラン履歴に紐づいていないプランのみ削除できます。', $previous);
    }
}
