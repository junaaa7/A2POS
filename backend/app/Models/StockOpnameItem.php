<?php
// app/Models/StockOpnameItem.php
namespace App\Models;

use App\Domain\Tenant\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class StockOpnameItem extends Model
{
    use BelongsToTenant;

    protected $fillable = [
        'tenant_id', 'stock_opname_id', 'product_id', 'product_variant_id',
        'system_qty', 'physical_qty', 'difference_qty', 'notes',
    ];

    protected function casts(): array
    {
        return [
            'system_qty' => 'decimal:4',
            'physical_qty' => 'decimal:4',
            'difference_qty' => 'decimal:4',
        ];
    }

    public function product(): BelongsTo { return $this->belongsTo(Product::class); }
    public function variant(): BelongsTo { return $this->belongsTo(ProductVariant::class, 'product_variant_id'); }
}