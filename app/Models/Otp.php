<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Otp extends Model
{
    use HasUlids;

    protected $fillable = [
        'identifier',
        'token',
        'expires_at',
        'purpose', 'user_id', 'context_hash', 'target', 'auth_version', 'attempts', 'consumed_at',
    ];

    protected $hidden = ['token', 'context_hash'];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    protected function casts(): array
    {
        return [
            'expires_at' => 'datetime',
            'consumed_at' => 'datetime',
            'attempts' => 'integer',
            'auth_version' => 'integer',
        ];
    }
}
