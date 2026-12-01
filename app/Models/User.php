<?php

namespace App\Models;

use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Foundation\Auth\User as Authenticatable;

class User extends Authenticatable implements MustVerifyEmail
{
    use HasFactory;
    use HttpReadModel;

    protected $table = 'campus_private.users';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = ['id', 'email', 'password', 'email_verified_at'];

    protected $hidden = ['password', 'remember_token'];

    protected function casts(): array
    {
        return ['email_verified_at' => 'immutable_datetime'];
    }

    public function profile(): BelongsTo
    {
        return $this->belongsTo(Profile::class, 'id');
    }

    public function isAdmin(): bool
    {
        return $this->profile?->role === 'admin';
    }

    public function hasVerifiedEmail(): bool
    {
        return $this->email_verified_at !== null;
    }
}
