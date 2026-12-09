<?php
// app/Models/StockMovement.php
namespace App\Models;

use App\Domain\Tenant\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class StockMovement extends Model
{
    use BelongsToTenant;

    public $timestamps = false;

    protected $fillable = [
        'tenant_id', 'branch_id', 'product_id', 'product_variant_id', 'user_id',
        'type', 'before_qty', 'change_qty', 'after_qty', 'unit_cost',
        'reference_type', 'reference_id', 'notes',
    ];

    protected function casts(): array
    {
        return [
            'before_qty' => 'decimal:4',
            'change_qty' => 'decimal:4',
            'after_qty' => 'decimal:4',
            'unit_cost' => 'decimal:2',
            'created_at' => 'datetime',
        ];
    }

    public function branch(): BelongsTo { return $this->belongsTo(Branch::class); }
    public function product(): BelongsTo { return $this->belongsTo(Product::class); }
    public function variant(): BelongsTo { return $this->belongsTo(ProductVariant::class, 'product_variant_id'); }
    public function user(): BelongsTo { return $this->belongsTo(User::class); }
}