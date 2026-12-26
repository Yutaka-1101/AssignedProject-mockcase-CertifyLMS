<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Enums\UserRole;
use App\Models\Enrollment;
use App\Models\EnrollmentNote;
use App\Models\User;
use Illuminate\Database\Seeder;

class EnrollmentNoteSeeder extends Seeder
{
    public function run(): void
    {
        $admin = User::query()->where('role', UserRole::Admin->value)->orderBy('created_at')->first();
        if ($admin === null) {
            $this->command?->warn('EnrollmentNoteSeeder: 管理者 User が存在しません。');

            return;
        }

        $enrollments = Enrollment::query()
            ->with('certification.coaches')
            ->orderBy('created_at')
            ->get();

        foreach ($enrollments as $enrollment) {
            $coaches = $enrollment->certification?->coaches ?? collect();
            if ($coaches->isEmpty()) {
                continue;
            }

            EnrollmentNote::query()->firstOrCreate([
                'enrollment_id' => $enrollment->id,
                'author_id' => $admin->id,
                'body' => '管理者による開発用メモ: 学習状況を定期的に確認してください。',
            ]);

            foreach ($coaches as $coach) {
                EnrollmentNote::query()->firstOrCreate([
                    'enrollment_id' => $enrollment->id,
                    'author_id' => $coach->id,
                    'body' => $coach->name.'による開発用メモ: 次回のフォローで進捗を確認します。',
                ]);
            }
        }
    }
}
