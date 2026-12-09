<?php
// app/Models/Customer.php
namespace App\Models;

use App\Domain\Tenant\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class Customer extends Model
{
    use BelongsToTenant, SoftDeletes;

    protected $fillable = [
        'tenant_id', 'code', 'name', 'phone', 'email',
        'address', 'total_spent', 'total_transactions', 'notes',
    ];

    protected function casts(): array
    {
        return ['total_spent' => 'decimal:2', 'total_transactions' => 'integer'];
    }
}