<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Order extends Model
{
    use HasUuids;

    protected $fillable = [
        'product_id',
        'guest_email',
        'card_fingerprint',
        'idempotency_key',
        'status',
        'payment_ref',
        'amount_cents',
    ];

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }
}
