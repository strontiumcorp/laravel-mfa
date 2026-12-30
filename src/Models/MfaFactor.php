<?php

namespace StrontiumCorp\LaravelMfa\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\MassPrunable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use StrontiumCorp\LaravelMfa\Casts\Encrypted;
use StrontiumCorp\LaravelMfa\Contracts\MultiFactorAuthenticatable;
use StrontiumCorp\LaravelMfa\Enums\FactorType;
use StrontiumCorp\LaravelMfa\Mfa;
use StrontiumCorp\LaravelMfa\Support\Mask;
use StrontiumCorp\LaravelMfa\Support\PendingEnrollments;

/**
 * @property int $id
 * @property int|string $user_id
 * @property FactorType $type
 * @property string|null $label
 * @property string|null $secret
 * @property string|null $destination
 * @property int|null $last_totp_timestep
 * @property Carbon|null $confirmed_at
 * @property Carbon|null $last_used_at
 * @property Carbon|null $created_at
 * @property-read (Model&MultiFactorAuthenticatable)|null $user
 */
class MfaFactor extends Model
{
    use MassPrunable;

    protected $guarded = ['id'];

    protected $hidden = ['secret', 'destination', 'last_totp_timestep'];

    public function getTable(): string
    {
        return config('mfa.tables.factors');
    }

    protected static function booted(): void
    {
        $forget = static fn (self $factor) => app(Mfa::class)
            ->refreshCachedStateFor($factor->user_id);

        static::saved($forget);
        static::deleted($forget);
    }

    protected function casts(): array
    {
        return [
            'type' => FactorType::class,
            'secret' => Encrypted::class,
            'destination' => Encrypted::class,
            'last_totp_timestep' => 'integer',
            'confirmed_at' => 'datetime',
            'last_used_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Model, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(Mfa::userModel(), 'user_id');
    }

    /** @return HasMany<MfaOtpCode, $this> */
    public function otpCodes(): HasMany
    {
        return $this->hasMany(MfaOtpCode::class, 'factor_id');
    }

    public function isConfirmed(): bool
    {
        return $this->confirmed_at !== null;
    }

    /** @param Builder<self> $query */
    public function scopeConfirmed(Builder $query): void
    {
        $query->whereNotNull('confirmed_at');
    }

    /**
     * Safe representation for the UI and logs — never includes secrets.
     *
     * @return array<string, mixed>
     */
    public function toPublicArray(): array
    {
        return [
            'id' => $this->id,
            'type' => $this->type->value,
            'type_label' => $this->type->label(),
            'label' => $this->label,
            'destination' => Mask::destination($this->type, $this->destination),
            'confirmed' => $this->isConfirmed(),
            'confirmed_at' => $this->confirmed_at?->toIso8601String(),
            'last_used_at' => $this->last_used_at?->toIso8601String(),
        ];
    }

    /**
     * Setups never finished (abandoned, or a first method whose recovery
     * codes were never saved): a day after they started, or once a longer
     * enrollment window (mfa.enrollment.ttl) is over. Confirmed factors are
     * never pruned.
     *
     * @return Builder<static>
     */
    public function prunable(): Builder
    {
        return static::query()->whereNull('confirmed_at')
            ->where('created_at', '<=', now()->subMinutes(max(1440, 2 * PendingEnrollments::ttlMinutes())));
    }
}
