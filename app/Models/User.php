<?php

namespace App\Models;

use Laravel\Sanctum\HasApiTokens;
use Illuminate\Notifications\Notifiable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;

class User extends Authenticatable
{
    use HasApiTokens, HasFactory, Notifiable;

    /**
     * The attributes that are mass assignable.
     *
     * @var array<int, string>
     */
    protected $fillable = [
        'name',
        'email',
        'password',
    ];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var array<int, string>
     */
    protected $hidden = [
        'password',
        'remember_token',
    ];

    /**
     * The attributes that should be cast.
     *
     * @var array<string, string>
     */
    protected $casts = [
        'email_verified_at' => 'datetime',
        'preferences' => 'array',
    ];

    /**
     * Hide a suggestion until next month.
     */
    public function dismissForThisMonth(string $key): void
    {
        $preferences = $this->preferences ?? [];
        $preferences['dismissed'][$key] = now()->format('Y-m');

        $this->forceFill(['preferences' => $preferences])->save();
    }

    /**
     * The account a transaction was last added to by hand, which Add by hand starts on next time.
     * Merged into the preferences, never replacing what else they hold.
     */
    public function rememberLastAccount(int $accountId): void
    {
        $preferences = $this->preferences ?? [];

        if (($preferences['last_account_id'] ?? null) === $accountId) {
            return;
        }

        $preferences['last_account_id'] = $accountId;

        $this->forceFill(['preferences' => $preferences])->save();
    }

    public function lastAccountId(): ?int
    {
        $id = $this->preferences['last_account_id'] ?? null;

        return is_numeric($id) ? (int) $id : null;
    }

    public function dismissedThisMonth(string $key): bool
    {
        return ($this->preferences['dismissed'][$key] ?? null) === now()->format('Y-m');
    }
}
