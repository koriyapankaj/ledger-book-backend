<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Password;
use Laravel\Passport\AuthCode;
use Laravel\Passport\RefreshToken;
use Laravel\Passport\Token;
use Laravel\Sanctum\HasApiTokens;

class User extends Authenticatable
{
    /** @use HasFactory<\Database\Factories\UserFactory> */
    use HasApiTokens, HasFactory, Notifiable, SoftDeletes;

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'name',
        'email',
        'password',
        'google_id',
        'avatar',
        'provider',
        'currency',
        'timezone',
        'is_active',
        'last_login_at',
    ];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var list<string>
     */
    protected $hidden = [
        'password',
        'remember_token',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'last_login_at' => 'datetime',
            'is_active' => 'boolean',
        ];
    }

    // Relationships
    public function accounts(): HasMany
    {
        return $this->hasMany(Account::class);
    }

    public function categories(): HasMany
    {
        return $this->hasMany(Category::class);
    }

    public function contacts(): HasMany
    {
        return $this->hasMany(Contact::class);
    }

    public function transactions(): HasMany
    {
        return $this->hasMany(Transaction::class);
    }

    public function budgets(): HasMany
    {
        return $this->hasMany(Budget::class);
    }

    public function billAccounts(): HasMany
    {
        return $this->hasMany(BillAccount::class);
    }

    public function billEntries(): HasMany
    {
        return $this->hasMany(BillEntry::class);
    }

    // Helper Methods

    /**
     * Save a new password and end all logins, because the old password may have been stolen.
     * Unused reset links stop working too.
     */
    public function changePassword(#[\SensitiveParameter] string $password, ?int $keepTokenId = null): void
    {
        DB::transaction(function () use ($password, $keepTokenId) {
            $this->forceFill(['password' => $password, 'remember_token' => null])->save();
            $this->endAllLogins($keepTokenId);
            Password::deleteToken($this);
        });
    }

    /**
     * End every login: app tokens, browser sessions and connected AI apps.
     * The app token with the given id is kept.
     */
    public function endAllLogins(?int $keepTokenId = null): void
    {
        $this->tokens()->when($keepTokenId, fn ($tokens) => $tokens->whereKeyNot($keepTokenId))->delete();

        DB::connection(config('session.connection'))
            ->table(config('session.table'))
            ->where('user_id', $this->id)
            ->delete();

        $aiTokens = Token::where('user_id', $this->id);
        RefreshToken::whereIn('access_token_id', $aiTokens->pluck('id'))->update(['revoked' => true]);
        $aiTokens->update(['revoked' => true]);
        AuthCode::where('user_id', $this->id)->update(['revoked' => true]);
    }

    public function activeAccounts(): HasMany
    {
        return $this->accounts()->where('is_active', true);
    }

    public function getTotalAssets(): float
    {
        return $this->accounts()
            ->where('type', 'asset')
            ->where('is_active', true)
            ->where('include_in_total', true)
            ->sum('balance');
    }

    public function getTotalLiabilities(): float
    {
        return $this->accounts()
            ->where('type', 'liability')
            ->where('is_active', true)
            ->where('include_in_total', true)
            ->sum('balance');
    }

    public function getNetWorth(): float
    {
        return $this->getTotalAssets() - $this->getTotalLiabilities();
    }
}
