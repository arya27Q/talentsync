<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Crypt;

class PasswordResetRequest extends Model
{
    protected $fillable = [
        'user_id',
        'role_name',
        'email',
        'identifier_input',
        'reason',
        'status',
        'code_hash',
        'code_encrypted',
        'code_expires_at',
        'attempts',
        'issued_by_admin_id',
        'issued_at',
        'completed_at',
        'rejected_at',
        'admin_notes',
    ];

    protected $hidden = [
        'code_hash',
        'code_encrypted',
    ];

    protected function casts(): array
    {
        return [
            'code_expires_at' => 'datetime',
            'issued_at' => 'datetime',
            'completed_at' => 'datetime',
            'rejected_at' => 'datetime',
            'attempts' => 'integer',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function issuedByAdmin(): BelongsTo
    {
        return $this->belongsTo(User::class, 'issued_by_admin_id');
    }

    public function isCodeActive(): bool
    {
        return $this->status === 'code_issued'
            && $this->code_hash !== null
            && $this->code_expires_at !== null
            && $this->code_expires_at->isFuture();
    }

    public function decryptedActiveCode(): ?string
    {
        if (! $this->isCodeActive() || empty($this->code_encrypted)) {
            return null;
        }
        try {
            return Crypt::decryptString($this->code_encrypted);
        } catch (\Throwable) {
            return null;
        }
    }
}
