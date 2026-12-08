<?php

namespace App\Jobs;

use App\Models\Order;
use App\Models\Product;
use Illuminate\Support\Facades\DB;

/**
 * Undo for saga step 1: the order failed, so it becomes "failed" and its pair goes back in stock.
 * Only a pending order is released, so running this twice can't give a pair back twice.
 */
class ReleaseOrder
{
    public static function run(int $orderId): void
    {
        DB::transaction(function () use ($orderId) {
            $order = Order::find($orderId);

            $released = Order::whereKey($orderId)
                ->where('status', 'pending')
                ->update(['status' => 'failed']);

            if ($released && $order) {
                Product::whereKey($order->product_id)->increment('stock');
            }
        });
    }
}
