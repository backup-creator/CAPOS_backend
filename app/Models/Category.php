<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class Category extends Model
{
    use BelongsToTenant, SoftDeletes;

    public const DEFAULT_COLOR = '#64748b';

    protected $attributes = ['color' => self::DEFAULT_COLOR];

    protected $fillable = ['name', 'slug', 'sort_order', 'is_active', 'color'];

    protected function casts(): array
    {
        return ['is_active' => 'boolean'];
    }

    public function products()
    {
        return $this->hasMany(Product::class);
    }
}
