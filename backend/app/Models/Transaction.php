<?php

namespace App\Models;

use App\Domain\Tenant\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

class Transaction extends Model
{
    use BelongsToTenant;

    protected $fillable = [
        'uuid',
        'public_order_token',
        'tenant_id',
        'store_id',
        'branch_id',
        'cashier_id',
        'customer_id',
        'customer_name',
        'cash_session_id',
        'invoice_number',
        'status',
        'order_type',
        'dining_table_id',
        'kitchen_status',
        'payment_choice',
        'payment_verification_status',
        'payment_proof_path',
        'payment_sender_name',
        'payment_verified_by',
        'payment_verified_at',
        'payment_rejection_reason',
        'subtotal',
        'item_discount_total',
        'discount_type',
        'discount_value',
        'discount_amount',
        'tax_label',
        'tax_rate',
        'tax_inclusive',
        'tax_amount',
        'grand_total',
        'paid_amount',
        'change_amount',
        'notes',
        'voided_by',
        'voided_at',
        'void_reason',
        'completed_at',
        'synced_at',
    ];

    protected static function booted(): void
    {
        static::creating(function (Transaction $transaction) {
            $transaction->uuid ??= (string) Str::uuid();
        });
    }

    public static function generateUniquePublicOrderToken(): string
    {
        do {
            $token = bin2hex(random_bytes(20)); // 40 karakter hex acak (160-bit entropy)
        } while (self::withoutGlobalScope('tenant')->where('public_order_token', $token)->exists());

        return $token;
    }

    public function getPaymentProofUrlAttribute(): ?string
    {
        if (empty($this->payment_proof_path)) {
            return null;
        }

        if (str_starts_with($this->payment_proof_path, 'http://') || str_starts_with($this->payment_proof_path, 'https://')) {
            return $this->payment_proof_path;
        }

        return '/storage/' . ltrim($this->payment_proof_path, '/');
    }

    protected function casts(): array
    {
        return [
            'subtotal' => 'decimal:2',
            'item_discount_total' => 'decimal:2',
            'discount_value' => 'decimal:2',
            'discount_amount' => 'decimal:2',
            'tax_rate' => 'decimal:2',
            'tax_inclusive' => 'boolean',
            'tax_amount' => 'decimal:2',
            'grand_total' => 'decimal:2',
            'paid_amount' => 'decimal:2',
            'change_amount' => 'decimal:2',
            'voided_at' => 'datetime',
            'completed_at' => 'datetime',
            'synced_at' => 'datetime',
            'payment_verified_at' => 'datetime',
        ];
    }

    public function items(): HasMany
    {
        return $this->hasMany(TransactionItem::class);
    }

    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class);
    }

    public function cashier(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cashier_id');
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function store(): BelongsTo
    {
        return $this->belongsTo(Store::class);
    }

    public function voidedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'voided_by');
    }

    public function paymentVerifiedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'payment_verified_by');
    }

    public function cashSession(): BelongsTo
    {
        return $this->belongsTo(CashSession::class);
    }

    public function returns(): HasMany
    {
        return $this->hasMany(SalesReturn::class);
    }

    public function diningTable(): BelongsTo
    {
        return $this->belongsTo(DiningTable::class);
    }

    public function kitchenTickets(): HasMany
    {
        return $this->hasMany(KitchenTicket::class);
    }

    public function serviceAssignments(): HasMany
    {
        return $this->hasMany(ServiceAssignment::class);
    }
}
