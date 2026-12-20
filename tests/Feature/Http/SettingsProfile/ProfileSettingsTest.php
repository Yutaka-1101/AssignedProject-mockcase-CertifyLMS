<?php

declare(strict_types=1);

namespace Tests\Feature\Http\SettingsProfile;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Mockery;
use RuntimeException;
use Tests\TestCase;

class ProfileSettingsTest extends TestCase
{
    use RefreshDatabase;

    public function test_all_roles_and_graduated_students_can_view_and_update_their_own_profile(): void
    {
        $users = [
            User::factory()->student()->inProgress()->create(),
            User::factory()->student()->graduated()->create(),
            User::factory()->coach()->inProgress()->create(),
            User::factory()->admin()->create(),
        ];

        foreach ($users as $user) {
            $this->actingAs($user)
                ->get(route('settings.profile.edit'))
                ->assertOk()
                ->assertViewIs('settings.profile')
                ->assertViewHas('user', $user);

            $this->patch(route('settings.profile.update'), [
                'name' => '更新後の氏名',
                'bio' => '更新後の自己紹介',
            ])->assertRedirect(route('settings.profile.edit', ['tab' => 'profile']));

            $this->assertSame('更新後の氏名', $user->fresh()->name);
            $this->assertSame('更新後の自己紹介', $user->fresh()->bio);
            $this->assertSame($user->email, $user->fresh()->email);
            $this->assertSame($user->role, $user->fresh()->role);
        }
    }

    public function test_profile_validation_enforces_name_and_bio_limits(): void
    {
        $user = User::factory()->student()->create([
            'name' => '変更前の氏名',
            'bio' => '変更前の自己紹介',
        ]);

        $this->actingAs($user)
            ->from(route('settings.profile.edit'))
            ->patch(route('settings.profile.update'), ['name' => '', 'bio' => str_repeat('a', 1001)])
            ->assertSessionHasErrors(['name', 'bio']);

        $this->from(route('settings.profile.edit'))
            ->patch(route('settings.profile.update'), ['name' => str_repeat('a', 51)])
            ->assertSessionHasErrors('name');

        $this->assertDatabaseHas('users', [
            'id' => $user->id,
            'name' => '変更前の氏名',
            'bio' => '変更前の自己紹介',
        ]);
    }

    public function test_profile_update_ignores_another_users_id_in_the_request(): void
    {
        $user = User::factory()->student()->create();
        $otherUser = User::factory()->student()->create(['name' => '変更されない利用者']);

        $this->actingAs($user)
            ->patch(route('settings.profile.update'), [
                'user_id' => $otherUser->id,
                'name' => '本人の更新後氏名',
                'bio' => null,
            ])->assertSessionHasNoErrors();

        $this->assertSame('本人の更新後氏名', $user->fresh()->name);
        $this->assertSame('変更されない利用者', $otherUser->fresh()->name);
    }

    public function test_coach_can_save_and_clear_optional_meeting_url(): void
    {
        $coach = User::factory()->coach()->create(['meeting_url' => 'https://meet.example.com/old']);

        $this->actingAs($coach)
            ->patch(route('settings.profile.update'), [
                'name' => $coach->name,
                'meeting_url' => 'https://meet.example.com/new',
            ])->assertSessionHasNoErrors();

        $this->assertSame('https://meet.example.com/new', $coach->fresh()->meeting_url);

        $this->patch(route('settings.profile.update'), [
            'name' => $coach->name,
            'meeting_url' => '',
        ])->assertSessionHasNoErrors();

        $this->assertNull($coach->fresh()->meeting_url);
    }

    public function test_coach_meeting_url_must_be_valid_and_within_limit_and_non_coach_cannot_submit_it(): void
    {
        $coach = User::factory()->coach()->create();
        $this->actingAs($coach)
            ->from(route('settings.profile.edit'))
            ->patch(route('settings.profile.update'), [
                'name' => $coach->name,
                'meeting_url' => 'not a url',
            ])->assertSessionHasErrors('meeting_url');

        $this->patch(route('settings.profile.update'), [
            'name' => $coach->name,
            'meeting_url' => 'https://example.com/'.str_repeat('a', 500),
        ])->assertSessionHasErrors('meeting_url');

        $student = User::factory()->student()->create();
        $this->actingAs($student)
            ->from(route('settings.profile.edit'))
            ->patch(route('settings.profile.update'), [
                'name' => $student->name,
                'meeting_url' => 'https://meet.example.com/forbidden',
            ])->assertSessionHasErrors('meeting_url');

        $this->assertNull($student->fresh()->meeting_url);
    }

    public function test_avatar_upload_replaces_old_file_and_delete_clears_avatar(): void
    {
        Storage::fake('public');
        $user = User::factory()->student()->create();
        $this->actingAs($user);

        $this->post(route('settings.avatar.store'), [
            'avatar' => UploadedFile::fake()->image('first.png'),
        ])->assertRedirect(route('settings.profile.edit', ['tab' => 'profile']));

        $firstUrl = $user->fresh()->avatar_url;
        $firstPath = $this->avatarStoragePath($firstUrl);
        Storage::disk('public')->assertExists($firstPath);

        $this->post(route('settings.avatar.store'), [
            'avatar' => UploadedFile::fake()->image('second.png'),
        ])->assertSessionHasNoErrors();

        $secondPath = $this->avatarStoragePath($user->fresh()->avatar_url);
        $this->assertNotSame($firstPath, $secondPath);
        Storage::disk('public')->assertMissing($firstPath);
        Storage::disk('public')->assertExists($secondPath);

        $this->delete(route('settings.avatar.destroy'))
            ->assertRedirect(route('settings.profile.edit', ['tab' => 'profile']));

        $this->assertNull($user->fresh()->avatar_url);
        Storage::disk('public')->assertMissing($secondPath);
    }

    public function test_avatar_storage_failure_preserves_existing_avatar_and_file(): void
    {
        $disk = Storage::fake('public');
        $oldPath = 'avatars/existing.png';
        $disk->put($oldPath, 'existing avatar');
        $oldUrl = $disk->url($oldPath);
        $user = User::factory()->student()->create(['avatar_url' => $oldUrl]);
        $mockDisk = Mockery::mock($disk);
        $mockDisk->shouldReceive('putFileAs')->once()->andReturn(false);
        Storage::set('public', $mockDisk);
        Log::spy();
        $transactionLevel = DB::transactionLevel();
        $this->actingAs($user)->withoutExceptionHandling();

        try {
            $this->post(route('settings.avatar.store'), [
                'avatar' => UploadedFile::fake()->image('new.png'),
            ]);
            $this->fail('画像保存失敗の例外が送出されませんでした。');
        } catch (RuntimeException $exception) {
            $this->assertSame('アイコン画像を保存できませんでした。', $exception->getMessage());
        }

        $this->assertSame($transactionLevel, DB::transactionLevel());
        $this->assertSame($oldUrl, $user->fresh()->avatar_url);
        $this->assertSame('existing avatar', $disk->get($oldPath));
        $this->assertSame([$oldPath], $disk->allFiles('avatars'));
        Log::shouldNotHaveReceived('warning');
    }

    public function test_avatar_database_update_failure_rolls_back_and_deletes_new_file(): void
    {
        $disk = Storage::fake('public');
        $oldPath = 'avatars/existing.png';
        $disk->put($oldPath, 'existing avatar');
        $oldUrl = $disk->url($oldPath);
        $user = User::factory()->student()->create(['avatar_url' => $oldUrl]);
        $file = UploadedFile::fake()->image('new.png');
        $newPath = $file->hashName('avatars');
        $originalException = new RuntimeException('DB update failed');
        $this->failAvatarDatabaseUpdate($originalException);
        $transactionLevel = DB::transactionLevel();
        $this->actingAs($user)->withoutExceptionHandling();

        try {
            $this->post(route('settings.avatar.store'), ['avatar' => $file]);
            $this->fail('DB更新失敗の例外が送出されませんでした。');
        } catch (RuntimeException $exception) {
            $this->assertSame($originalException, $exception);
        }

        $this->assertSame($transactionLevel, DB::transactionLevel());
        $this->assertSame($oldUrl, $user->fresh()->avatar_url);
        $disk->assertMissing($newPath);
        $this->assertSame('existing avatar', $disk->get($oldPath));
    }

    public function test_old_avatar_deletion_failure_logs_warning_and_preserves_updated_avatar(): void
    {
        $disk = Storage::fake('public');
        $oldPath = 'avatars/existing.png';
        $disk->put($oldPath, 'existing avatar');
        $user = User::factory()->student()->create(['avatar_url' => $disk->url($oldPath)]);
        $file = UploadedFile::fake()->image('new.png');
        $newPath = $file->hashName('avatars');
        $mockDisk = Mockery::mock($disk);
        $mockDisk->shouldReceive('delete')->once()->with($oldPath)->andReturn(false);
        Storage::set('public', $mockDisk);
        Log::spy();

        $this->actingAs($user)
            ->post(route('settings.avatar.store'), ['avatar' => $file])
            ->assertRedirect(route('settings.profile.edit', ['tab' => 'profile']))
            ->assertSessionHasNoErrors();

        $this->assertSame($disk->url($newPath), $user->fresh()->avatar_url);
        $disk->assertExists([$oldPath, $newPath]);
        Log::shouldHaveReceived('warning')->once()->with(
            'アバター画像の削除に失敗しました。',
            ['path' => $oldPath],
        );
    }

    public function test_avatar_deletion_failure_logs_warning_and_preserves_cleared_avatar(): void
    {
        $disk = Storage::fake('public');
        $oldPath = 'avatars/existing.png';
        $disk->put($oldPath, 'existing avatar');
        $user = User::factory()->student()->create(['avatar_url' => $disk->url($oldPath)]);
        $mockDisk = Mockery::mock($disk);
        $mockDisk->shouldReceive('delete')->once()->with($oldPath)->andReturn(false);
        Storage::set('public', $mockDisk);
        Log::spy();

        $this->actingAs($user)
            ->delete(route('settings.avatar.destroy'))
            ->assertRedirect(route('settings.profile.edit', ['tab' => 'profile']))
            ->assertSessionHasNoErrors();

        $this->assertNull($user->fresh()->avatar_url);
        $disk->assertExists($oldPath);
        Log::shouldHaveReceived('warning')->once()->with(
            'アバター画像の削除に失敗しました。',
            ['path' => $oldPath],
        );
    }

    public function test_failed_avatar_cleanup_logs_warning_and_rethrows_original_database_exception(): void
    {
        $disk = Storage::fake('public');
        $oldPath = 'avatars/existing.png';
        $disk->put($oldPath, 'existing avatar');
        $oldUrl = $disk->url($oldPath);
        $user = User::factory()->student()->create(['avatar_url' => $oldUrl]);
        $file = UploadedFile::fake()->image('new.png');
        $newPath = $file->hashName('avatars');
        $mockDisk = Mockery::mock($disk);
        $mockDisk->shouldReceive('delete')->once()->with($newPath)->andReturn(false);
        Storage::set('public', $mockDisk);
        Log::spy();
        $originalException = new RuntimeException('DB update failed');
        $this->failAvatarDatabaseUpdate($originalException);
        $transactionLevel = DB::transactionLevel();
        $this->actingAs($user)->withoutExceptionHandling();

        try {
            $this->post(route('settings.avatar.store'), ['avatar' => $file]);
            $this->fail('元のDB更新例外が再送出されませんでした。');
        } catch (RuntimeException $exception) {
            $this->assertSame($originalException, $exception);
        }

        $this->assertSame($transactionLevel, DB::transactionLevel());
        $this->assertSame($oldUrl, $user->fresh()->avatar_url);
        $this->assertSame('existing avatar', $disk->get($oldPath));
        $disk->assertExists($newPath);
        Log::shouldHaveReceived('warning')->once()->with(
            '更新失敗後のアバター画像の削除に失敗しました。',
            ['path' => $newPath, 'user_id' => $user->getKey()],
        );
    }

    public function test_avatar_upload_rejects_unsupported_type_and_files_over_two_megabytes(): void
    {
        Storage::fake('public');
        $user = User::factory()->student()->create();
        $this->actingAs($user);

        $this->from(route('settings.profile.edit'))
            ->post(route('settings.avatar.store'), [
                'avatar' => UploadedFile::fake()->create('avatar.svg', 10, 'image/svg+xml'),
            ])->assertSessionHasErrors('avatar');

        $this->from(route('settings.profile.edit'))
            ->post(route('settings.avatar.store'), [
                'avatar' => UploadedFile::fake()->image('large.png')->size(2049),
            ])->assertSessionHasErrors('avatar');

        $this->from(route('settings.profile.edit'))
            ->post(route('settings.avatar.store'), [])
            ->assertSessionHasErrors('avatar');

        $this->assertNull($user->fresh()->avatar_url);
        Storage::disk('public')->assertDirectoryEmpty('avatars');
    }

    public function test_all_roles_can_change_password_through_fortify_action(): void
    {
        $users = [
            User::factory()->student()->create(['password' => Hash::make('current-password')]),
            User::factory()->student()->graduated()->create(['password' => Hash::make('current-password')]),
            User::factory()->coach()->create(['password' => Hash::make('current-password')]),
            User::factory()->admin()->create(['password' => Hash::make('current-password')]),
        ];

        foreach ($users as $user) {
            $this->actingAs($user)
                ->put(route('settings.password.update'), [
                    'current_password' => 'current-password',
                    'password' => 'new-password',
                    'password_confirmation' => 'new-password',
                ])->assertRedirect(route('settings.profile.edit', ['tab' => 'password']));

            $this->assertTrue(Hash::check('new-password', $user->fresh()->password));
        }
    }

    public function test_password_change_rejects_wrong_current_password_short_password_and_mismatch(): void
    {
        $user = User::factory()->student()->create(['password' => Hash::make('current-password')]);
        $this->actingAs($user);

        $wrongCurrentPasswordResponse = $this->from(route('settings.profile.edit', ['tab' => 'password']))
            ->put(route('settings.password.update'), [
                'current_password' => 'incorrect',
                'password' => 'new-password',
                'password_confirmation' => 'new-password',
            ])->assertSessionHasErrorsIn('updatePassword', 'current_password');

        $wrongCurrentPasswordResponse->assertSessionHas('errors', function ($errors): bool {
            return $errors->getBag('updatePassword')->first('current_password') === '現在のパスワードが正しくありません。';
        });

        $this->from(route('settings.profile.edit', ['tab' => 'password']))
            ->put(route('settings.password.update'), [
                'current_password' => 'current-password',
                'password' => 'short',
                'password_confirmation' => 'short',
            ])->assertSessionHasErrorsIn('updatePassword', 'password');

        $mismatchedPasswordResponse = $this->from(route('settings.profile.edit', ['tab' => 'password']))
            ->put(route('settings.password.update'), [
                'current_password' => 'current-password',
                'password' => 'new-password',
                'password_confirmation' => 'different-password',
            ])->assertSessionHasErrorsIn('updatePassword', 'password');

        $mismatchedPasswordResponse->assertSessionHas('errors', function ($errors): bool {
            return $errors->getBag('updatePassword')->first('password') === '新しいパスワードと確認用の入力が一致しません。';
        });

        $this->assertTrue(Hash::check('current-password', $user->fresh()->password));
    }

    public function test_password_change_rejects_null_current_and_new_passwords_with_japanese_messages(): void
    {
        $user = User::factory()->student()->create(['password' => Hash::make('current-password')]);

        $nullPasswordResponse = $this->actingAs($user)
            ->from(route('settings.profile.edit', ['tab' => 'password']))
            ->put(route('settings.password.update'), [
                'current_password' => null,
                'password' => null,
                'password_confirmation' => null,
            ])
            ->assertSessionHasErrorsIn('updatePassword', ['current_password', 'password']);

        $nullPasswordErrors = $nullPasswordResponse->getSession()->get('errors')->getBag('updatePassword');
        $this->assertSame('現在のパスワードを入力してください。', $nullPasswordErrors->first('current_password'));
        $this->assertSame('新しいパスワードを入力してください。', $nullPasswordErrors->first('password'));

        $this->assertTrue(Hash::check('current-password', $user->fresh()->password));
    }

    public function test_guests_are_redirected_from_all_profile_settings_routes(): void
    {
        $this->get(route('settings.profile.edit'))->assertRedirect('/login');
        $this->patch(route('settings.profile.update'), [])->assertRedirect('/login');
        $this->post(route('settings.avatar.store'), [])->assertRedirect('/login');
        $this->delete(route('settings.avatar.destroy'))->assertRedirect('/login');
        $this->put(route('settings.password.update'), [])->assertRedirect('/login');
    }

    private function failAvatarDatabaseUpdate(RuntimeException $exception): void
    {
        User::updated(function (User $user) use ($exception): void {
            if ($user->wasChanged('avatar_url')) {
                $this->assertDatabaseHas('users', [
                    'id' => $user->getKey(),
                    'avatar_url' => $user->avatar_url,
                ]);
                Storage::disk('public')->assertExists($this->avatarStoragePath($user->avatar_url));

                throw $exception;
            }
        });
    }

    private function avatarStoragePath(?string $url): string
    {
        $path = parse_url((string) $url, PHP_URL_PATH);
        $prefix = parse_url(Storage::disk('public')->url(''), PHP_URL_PATH);

        return substr((string) $path, strlen(rtrim((string) $prefix, '/').'/'));
    }
}
