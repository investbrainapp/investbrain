<?php

declare(strict_types=1);

namespace App\Models;

use App\Traits\HasConnectedAccounts;
use App\Traits\HasProfilePhoto;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;
use Laravel\Fortify\TwoFactorAuthenticatable;
use Laravel\Passport\Contracts\OAuthenticatable;
use Laravel\Passport\HasApiTokens;
use Staudenmeir\EloquentHasManyDeep\HasManyDeep;
use Staudenmeir\EloquentHasManyDeep\HasRelationships;

class User extends Authenticatable implements MustVerifyEmail, OAuthenticatable
{
    use HasApiTokens;
    use HasConnectedAccounts;
    use HasFactory;
    use HasProfilePhoto;
    use HasRelationships;
    use HasUuids;
    use Notifiable;
    use TwoFactorAuthenticatable;

    protected static function boot()
    {
        parent::boot();

        static::deleting(function (User $user) {

            // owned portfolios go with their owner (the database cascades to their transactions,
            // holdings and daily changes); portfolios shared with the user stay with their owner
            $user->portfolios()->wherePivot('owner', true)->get()->each->delete();

            // through the model so the export files are removed too
            BackupExport::where('user_id', $user->id)->get()->each->delete();

            // notifications and chat messages point at the user by morph, so the database can't cascade them
            $user->notifications()->delete();
            AgentConversationMessage::where('participant_type', $user->getMorphClass())
                ->where('participant_id', $user->id)
                ->delete();
        });
    }

    protected $fillable = [
        'name',
        'email',
        'password',
        'options',
    ];

    protected $hidden = [
        'admin',
        'last_login_ip',
        'password',
        'remember_token',
        'two_factor_recovery_codes',
        'two_factor_secret',
    ];

    protected $appends = [
        'profile_photo_url',
    ];

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'last_login_at' => 'datetime',
            'last_seen_at' => 'datetime',
            'password' => 'hashed',
            'admin' => 'boolean',
            'options' => 'json',
        ];
    }

    /**
     * Store emails in lower case, so a lookup matches however the address was typed (Postgres compares case-sensitively).
     */
    protected function email(): Attribute
    {
        return Attribute::make(
            set: fn (?string $value) => is_null($value) ? null : Str::lower(trim($value)),
        );
    }

    /**
     * The user's bell notifications, newest first.
     *
     * @return MorphMany<DatabaseNotification, $this>
     */
    public function notifications(): MorphMany
    {
        return $this->morphMany(DatabaseNotification::class, 'notifiable')->latest();
    }

    public function portfolios()
    {
        return $this->belongsToMany(Portfolio::class)->withPivot(['owner', 'full_access', 'invite_accepted_at']);
    }

    public function daily_changes()
    {
        return $this->hasManyDeep(DailyChange::class, ['portfolio_user', Portfolio::class]);
    }

    public function holdings(): HasManyDeep
    {
        return $this->hasManyDeep(Holding::class, ['portfolio_user', Portfolio::class])
            ->withMarketData()
            ->withPerformance();
    }

    public function transactions(): HasManyDeep
    {
        return $this->hasManyDeep(Transaction::class, ['portfolio_user', Portfolio::class])
            ->withMarketData()
            ->withAggregate('portfolio', 'title')
            ->withGainDollars();
    }

    public function getCurrency(): string
    {
        return Arr::get($this->options, 'display_currency') ?? config('investbrain.base_currency');
    }

    public function getLocale(): string
    {
        $available_locales = Arr::pluck(config('app.available_locales'), 'locale');

        // ignore a stored locale that isn't available, so a bad value can't break every page
        $locale = Arr::get($this->options, 'locale');

        return (in_array($locale, $available_locales, true) ? $locale : null)
            ?? request()->getPreferredLanguage($available_locales) ?? config('app.locale');
    }

    public function setOption(mixed $key, ?string $value = null): self
    {

        $options = is_array($key) ? $key : [$key => $value];

        $this->options = array_merge($this->options ?? [], $options);

        return $this;
    }
}
