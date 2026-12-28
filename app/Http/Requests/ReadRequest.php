<?php

namespace App\Http\Requests;

use App\Enums\Consistency;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** Options shared by the read endpoints. */
class ReadRequest extends FormRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'consistency' => ['sometimes', Rule::enum(Consistency::class)],
            'per_page' => ['sometimes', 'integer', 'between:1,100'],
            'cursor' => ['sometimes', 'string'],
        ];
    }

    public function consistency(Consistency $default): Consistency
    {
        return $this->enum('consistency', Consistency::class) ?? $default;
    }

    public function perPage(): int
    {
        return $this->integer('per_page', 20);
    }
}
