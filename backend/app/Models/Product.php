<?php

namespace App\Models;

use App\Domain\Tenant\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Str;

class Product extends Model
{
    use BelongsToTenant, SoftDeletes;

    protected $attributes = ['is_active' => true, 'track_stock' => true, 'type' => 'standard'];

    protected $fillable = [
        'uuid', 'tenant_id', 'category_id', 'base_unit_id', 'type', 'sku', 'barcode',
        'name', 'description', 'image_path', 'cost_price', 'sell_price', 'track_stock',
        'min_stock', 'is_active',
    ];

    protected static function booted(): void
    {
        static::creating(fn (Product $p) => $p->uuid ??= (string) Str::uuid());
    }

    protected function casts(): array
    {
        return [
            'cost_price' => 'decimal:2',
            'sell_price' => 'decimal:2',
            'min_stock' => 'decimal:4',
            'track_stock' => 'boolean',
            'is_active' => 'boolean',
        ];
    }

    public function category(): BelongsTo { return $this->belongsTo(Category::class); }
    public function baseUnit(): BelongsTo { return $this->belongsTo(Unit::class, 'base_unit_id'); }
    public function variants(): HasMany { return $this->hasMany(ProductVariant::class); }
    public function productUnits(): HasMany { return $this->hasMany(ProductUnit::class); }
    public function priceTiers(): HasMany { return $this->hasMany(ProductPriceTier::class)->orderBy('min_qty'); }
    public function stocks(): HasMany { return $this->hasMany(Stock::class); }
    public function modifiers(): HasMany { return $this->hasMany(ProductModifier::class); }
}