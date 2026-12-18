<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class User extends Authenticatable
{
    use HasFactory;

    public const int MFA_WINDOW = 1;

    public const array PROFILE_FIELDS = ['business', 'affiliation'];

    protected $attributes = ['active' => true, 'admin' => false, 'auth_version' => 1, 'mfa_counter' => 0];

    protected $fillable = ['name', 'email', 'login_id', 'password', 'password_setup_required', 'company_id', 'admin', 'active', 'profile'];

    protected $hidden = ['password', 'mfa_secret', 'mfa_counter', 'auth_version', 'session_epoch', 'password_reset_sent_at'];

    protected function casts(): array
    {
        return ['password' => 'hashed', 'password_setup_required' => 'boolean', 'admin' => 'boolean', 'active' => 'boolean', 'profile' => 'array', 'mfa_secret' => 'encrypted',
            'password_reset_sent_at' => 'datetime'];
    }

    protected static function booted(): void
    {
        static::creating(function (User $user): void {
            $user->session_epoch = (string) Str::uuid();
        });
        static::created(fn (User $user) => DB::table('login_names')->insert(['name' => $user->login_id, 'user_id' => $user->id]));
    }

    public function documentProfile(): ?array
    {
        return $this->profile === null ? null : Arr::only($this->profile, self::PROFILE_FIELDS);
    }

    public function identity(): array
    {
        return [...$this->only(['id', 'company_id', 'name', 'login_id', 'email', 'admin']),
            'profile' => $this->documentProfile(),
            'company' => Company::findOrFail($this->company_id)->name,
            'mfa' => (bool) $this->mfa_secret];
    }
}
