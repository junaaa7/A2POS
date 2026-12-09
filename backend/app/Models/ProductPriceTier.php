<?php
// app/Models/ProductPriceTier.php
namespace App\Models;

use App\Domain\Tenant\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

class ProductPriceTier extends Model
{
    use BelongsToTenant;

    protected $fillable = ['tenant_id', 'product_id', 'min_qty', 'unit_price'];

    protected function casts(): array
    {
        return ['min_qty' => 'decimal:4', 'unit_price' => 'decimal:2'];
    }
}