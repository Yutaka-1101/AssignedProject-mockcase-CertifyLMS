<?php

declare(strict_types=1);

namespace App\Http\Requests\QaThread;

use App\Enums\QaThreadStatus;
use App\Enums\UserRole;
use App\Enums\UserStatus;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class IndexRequest extends FormRequest
{
    public function authorize(): bool
    {
        $user = $this->user();

        if ($user === null) {
            return false;
        }

        if ($user->role === UserRole::Admin) {
            return true;
        }

        return $user->status === UserStatus::InProgress
            && in_array($user->role, [UserRole::Student, UserRole::Coach], true);
    }

    /** @return array<string, array<int, mixed>> */
    public function rules(): array
    {
        return [
            'certification_id' => ['nullable', 'ulid', 'exists:certifications,id'],
            'status' => [
                'nullable',
                'string',
                Rule::in(array_map(
                    static fn(QaThreadStatus $status): string => $status->value,
                    QaThreadStatus::cases(),
                )),
            ],
            'keyword' => ['nullable', 'string', 'max:100'],
        ];
    }

    /** @return array<string, string|null> */
    public function filters(): array
    {
        return [
            'certification_id' => $this->validated('certification_id'),
            'status' => $this->validated('status'),
            'keyword' => $this->validated('keyword'),
        ];
    }

    /** @return array<string, string> */
    public function attributes(): array
    {
        return [
            'certification_id' => '資格',
            'status' => '解決状態',
            'keyword' => 'キーワード',
        ];
    }
}
