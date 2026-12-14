<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Database\Factories\UserFactory;
use Filament\Models\Contracts\FilamentUser;
use Filament\Panel;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\HasApiTokens;

class User extends Authenticatable implements FilamentUser, MustVerifyEmail
{
    /** @use HasFactory<UserFactory> */
    use BelongsToTenant, HasApiTokens, HasFactory, Notifiable;

    private ?int $activeTenantId = null;

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'name',
        'email',
        'password',
        'tenant_id',
        'role',
        'pin_hash',
        'pos_pin_hash',
        'pos_pin_salt',
        'pos_pin_offline_hash',
        'is_active',
        'commission_rate',
    ];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var list<string>
     */
    protected $hidden = [
        'password',
        'remember_token',
        'pin_hash',
        'pos_pin_hash',
        'pos_pin_salt',
        'pos_pin_offline_hash',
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
            'is_active' => 'boolean',
            'commission_rate' => 'decimal:2',
        ];
    }

    public function getTenantIdAttribute(mixed $value): mixed
    {
        return $this->activeTenantId ?? $value;
    }

    public function setActiveTenantId(int $tenantId): void
    {
        $this->activeTenantId = $tenantId;
    }

    public function homeTenantId(): ?int
    {
        $tenantId = $this->getRawOriginal('tenant_id');

        return $tenantId === null ? null : (int) $tenantId;
    }

    public function canAccessPanel(Panel $panel): bool
    {
        return $this->role === 'platform_admin' && $this->is_active;
    }

    protected static function booted(): void
    {
        static::deleting(function (User $user): void {
            if ($user->role !== 'tenant_admin' || ! $user->tenant_id) {
                return;
            }

            $anotherAdminExists = static::withoutGlobalScopes()
                ->where('tenant_id', $user->tenant_id)
                ->where('role', 'tenant_admin')
                ->where('is_active', true)
                ->whereKeyNot($user->getKey())
                ->exists();

            if (! $anotherAdminExists) {
                throw ValidationException::withMessages([
                    'password' => ['Transfer workspace administration or request workspace deletion before removing the last admin.'],
                ]);
            }
        });
    }

    public function shifts()
    {
        return $this->hasMany(Shift::class, 'cashier_id');
    }

    public function stores(): BelongsToMany
    {
        return $this->belongsToMany(Store::class, 'store_user')
            ->withPivot('tenant_id')
            ->withTimestamps();
    }
}
