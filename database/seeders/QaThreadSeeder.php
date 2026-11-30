<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Enums\QaThreadStatus;
use App\Models\Certification;
use App\Models\QaThread;
use App\Models\User;
use Illuminate\Database\Seeder;

class QaThreadSeeder extends Seeder
{
    public function run(): void
    {
        $student = User::query()
            ->where('email', 'student@certify-lms.test')
            ->firstOrFail();

        $certifications = Certification::query()
            ->published()
            ->orderBy('id')
            ->get();

        foreach ($certifications as $certificationIndex => $certification) {
            $threads = [
                [
                    'suffix' => 'まだ回答のない質問',
                    'status' => QaThreadStatus::Unresolved,
                    'days_ago' => 1 + ($certificationIndex * 4),
                ],
                [
                    'suffix' => '未解決の質問（回答あり）',
                    'status' => QaThreadStatus::Unresolved,
                    'days_ago' => 2 + ($certificationIndex * 4),
                ],
                [
                    'suffix' => '解決済みの質問（回答なし）',
                    'status' => QaThreadStatus::Resolved,
                    'days_ago' => 3 + ($certificationIndex * 4),
                ],
                [
                    'suffix' => '解決済みの質問（回答あり）',
                    'status' => QaThreadStatus::Resolved,
                    'days_ago' => 4 + ($certificationIndex * 4),
                ],
            ];

            foreach ($threads as $threadData) {
                $createdAt = now()->subDays($threadData['days_ago']);
                $title = $certification->name.'：'.$threadData['suffix'];

                QaThread::query()->firstOrCreate(
                    [
                        'certification_id' => $certification->id,
                        'user_id' => $student->id,
                        'title' => $title,
                    ],
                    [
                        'body' => '学習を進める中で疑問が出てきました。考え方や確認すべきポイントを教えてください。',
                        'status' => $threadData['status'],
                        'resolved_at' => $threadData['status'] === QaThreadStatus::Resolved
                            ? $createdAt->copy()->addHours(3)
                            : null,
                        'created_at' => $createdAt,
                        'updated_at' => $createdAt,
                    ],
                );
            }
        }
    }
}
