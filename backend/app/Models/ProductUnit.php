<?php
// app/Models/ProductUnit.php
namespace App\Models;

use App\Domain\Tenant\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ProductUnit extends Model
{
    use BelongsToTenant;

    protected $fillable = ['tenant_id', 'product_id', 'unit_id', 'conversion_factor', 'barcode', 'sell_price'];

    protected function casts(): array
    {
        return ['conversion_factor' => 'decimal:4', 'sell_price' => 'decimal:2'];
    }

    public function product(): BelongsTo { return $this->belongsTo(Product::class); }
    public function unit(): BelongsTo { return $this->belongsTo(Unit::class); }
}