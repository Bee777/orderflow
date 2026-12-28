<?php

namespace App\Models;

use App\Enums\Role;
use Illuminate\Foundation\Auth\User as Authenticatable;

/**
 * @property int $id
 * @property string $name
 * @property Role $role
 * @property string $api_token_hash
 */
class User extends Authenticatable
{
    protected $fillable = ['name', 'role', 'api_token_hash'];

    protected $hidden = ['api_token_hash'];

    protected $casts = ['role' => Role::class];

    /** Tokens are long random strings, so a fast unsalted hash is enough. */
    public static function hashToken(string $token): string
    {
        return hash('sha256', $token);
    }

    public function isStaff(): bool
    {
        return $this->role === Role::Staff;
    }
}
