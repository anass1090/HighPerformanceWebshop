<?php

namespace App\Jobs;

use App\Models\Order;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/** Saga step 3: the payment went through, so the order is paid. Safe to run twice. */
class ConfirmOrder implements ShouldQueue
{
    use Queueable;

    public function __construct(public int $orderId)
    {
    }

    public function handle(): void
    {
        Order::whereKey($this->orderId)
            ->where('status', 'pending')
            ->whereNotNull('payment_ref')
            ->update(['status' => 'paid']);
    }
}
