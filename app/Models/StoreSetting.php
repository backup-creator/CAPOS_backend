<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use App\Support\StoreArchetypes;
use Illuminate\Database\Eloquent\Model;

class StoreSetting extends Model
{
    use BelongsToTenant;

    public const CREATED_AT = null;

    protected $fillable = [
        'store_name', 'store_address', 'contact_number', 'store_mode', 'enabled_modules', 'receipt_footer', 'payment_config',
        'receipt_header_note', 'receipt_address', 'receipt_contact', 'receipt_tin', 'receipt_footer_note', 'receipt_paper_width',
        'allow_negative_stock', 'require_pin_for_line_void', 'vat_registered', 'vat_rate', 'theme_key',
    ];

    protected function casts(): array
    {
        return [
            'payment_config' => 'array',
            'enabled_modules' => 'array',
            'allow_negative_stock' => 'boolean',
            'require_pin_for_line_void' => 'boolean',
            'vat_registered' => 'boolean',
            'vat_rate' => 'decimal:2',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (StoreSetting $settings): void {
            if ($settings->allow_negative_stock === null) {
                $settings->allow_negative_stock = StoreArchetypes::defaultAllowNegativeStock(
                    $settings->store_mode ?? 'retail',
                );
            }
        });
    }
}
