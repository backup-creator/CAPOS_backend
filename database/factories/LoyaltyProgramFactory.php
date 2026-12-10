<?php

namespace Database\Factories;

use App\Models\LoyaltyProgram;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<LoyaltyProgram>
 */
class LoyaltyProgramFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'is_enabled' => false,
            'program_name' => 'Cafe Stamp Card',
            'stamps_required' => 10,
            'reward_type' => 'fixed_discount',
            'reward_value' => 120,
            'qualifying_category_ids' => null,
        ];
    }
}
