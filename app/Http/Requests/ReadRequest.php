<?php

namespace App\Http\Requests;

use App\Enums\Consistency;
use Closure;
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
            'cursor' => ['sometimes', 'bail', 'string', function (string $attribute, string $value, Closure $fail): void {
                if (! $this->isCursor($value)) {
                    $fail('The cursor is invalid. Use next_cursor from the previous page.');
                }
            }],
        ];
    }

    /** Laravel ignores a cursor it cannot read, which silently restarts at page one. */
    private function isCursor(string $value): bool
    {
        $cursor = json_decode((string) base64_decode(strtr($value, '-_', '+/'), strict: true), associative: true);

        return is_array($cursor)
            && count($cursor) === 2
            && is_int($cursor['id'] ?? null) && $cursor['id'] > 0
            && ($cursor['_pointsToNextItems'] ?? null) === true;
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
