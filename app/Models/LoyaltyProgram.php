<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Database\Factories\LoyaltyProgramFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class LoyaltyProgram extends Model
{
    /** @use HasFactory<LoyaltyProgramFactory> */
    use BelongsToTenant, HasFactory;

    protected $fillable = [
        'is_enabled', 'program_name', 'program_type', 'stamps_required', 'reward_type', 'reward_value',
        'spend_per_point', 'point_value_php', 'qualifying_category_ids',
    ];

    protected function casts(): array
    {
        return [
            'is_enabled' => 'boolean',
            'stamps_required' => 'integer',
            'reward_value' => 'decimal:2',
            'spend_per_point' => 'decimal:2',
            'point_value_php' => 'decimal:2',
            'qualifying_category_ids' => 'array',
        ];
    }
}
