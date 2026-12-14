<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Database\Factories\CustomerFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Customer extends Model
{
    /** @use HasFactory<CustomerFactory> */
    use BelongsToTenant, HasFactory;

    protected $fillable = [
        'name', 'phone', 'stamps_balance', 'lifetime_stamps', 'points_balance', 'lifetime_points',
        'total_visits', 'privacy_consent_at',
    ];

    protected function casts(): array
    {
        return [
            'stamps_balance' => 'integer',
            'lifetime_stamps' => 'integer',
            'points_balance' => 'integer',
            'lifetime_points' => 'integer',
            'total_visits' => 'integer',
            'privacy_consent_at' => 'datetime',
        ];
    }

    public function loyaltyTransactions(): HasMany
    {
        return $this->hasMany(LoyaltyTransaction::class);
    }

    public function sales(): HasMany
    {
        return $this->hasMany(Sale::class);
    }
}
