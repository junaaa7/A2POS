<?php
// app/Models/ProductVariant.php
namespace App\Models;

use App\Domain\Tenant\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

class ProductVariant extends Model
{
    use BelongsToTenant, SoftDeletes;

    protected $attributes = ['is_active' => true];
    protected $fillable = [
        'tenant_id', 'product_id', 'sku', 'barcode', 'name',
        'attributes', 'cost_price', 'sell_price', 'min_stock', 'is_active',
    ];

    protected function casts(): array
    {
        return [
            'attributes' => 'array',
            'cost_price' => 'decimal:2',
            'sell_price' => 'decimal:2',
            'min_stock' => 'decimal:4',
            'is_active' => 'boolean',
        ];
    }

    public function product(): BelongsTo { return $this->belongsTo(Product::class); }
}