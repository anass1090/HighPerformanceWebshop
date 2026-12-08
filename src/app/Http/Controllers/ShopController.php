<?php

namespace App\Http\Controllers;

use App\Exceptions\PaymentDeclined;
use App\Jobs\ChargePayment;
use App\Jobs\ConfirmOrder;
use App\Jobs\ReleaseOrder;
use App\Models\Order;
use App\Models\Product;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Throwable;

class ShopController extends Controller
{
    /** GET /api/product */
    public function show(): JsonResponse
    {
        $product = Product::firstOrFail();

        // One query for all statuses, so looking costs the same 2 queries as in version 1.
        $counts = $product->orders()
            ->selectRaw('status, count(*) as total')
            ->groupBy('status')
            ->pluck('total', 'status');

        return response()->json([
            'name' => $product->name,
            'price_cents' => $product->price_cents,
            'stock' => $product->stock,
            'orders' => (int) ($counts['paid'] ?? 0),
            'pending' => (int) ($counts['pending'] ?? 0),
            'failed' => (int) ($counts['failed'] ?? 0),
        ]);
    }

    /**
     * POST /api/order
     *
     * Saga step 1: reserve a pair and save a pending order, in one transaction. The stock check and taking one off
     * are a single UPDATE, so two buyers can never get the same last pair. The payment happens later in the queue
     * (ChargePayment, then ConfirmOrder), so this request doesn't wait for it. If the payment is declined, the
     * chain's catch gives the pair back.
     */
    public function order(): JsonResponse
    {
        $product = Product::firstOrFail();

        // Shortcut: once it's sold out, don't start a transaction at all. This read can be out of date, so it only
        // ever says "sold out"; when it says there's stock, the UPDATE below decides.
        if ($product->stock <= 0) {
            return response()->json(['message' => 'Sold out'], 409);
        }

        $order = DB::transaction(function () use ($product): ?Order {
            $reserved = Product::whereKey($product->id)
                ->where('stock', '>', 0)
                ->decrement('stock');

            if ($reserved === 0) {
                return null;
            }

            return $product->orders()->create([
                'amount_cents' => $product->price_cents,
                'status' => 'pending',
            ]);
        });

        if ($order === null) {
            return response()->json(['message' => 'Sold out'], 409);
        }

        $orderId = $order->id;

        try {
            Bus::chain([
                new ChargePayment($orderId),
                new ConfirmOrder($orderId),
            ])->onQueue('payments')->catch(function (Throwable $e) use ($orderId) {
                // Declined: nothing was charged, so undo the reservation. Any other failure means we don't know
                // whether the provider charged, so the order stays pending and keeps its pair.
                if ($e instanceof PaymentDeclined) {
                    ReleaseOrder::run($orderId);
                }
            })->dispatch();
        } catch (Throwable $e) {
            // The queue is down: nobody will charge this order, so give the pair back.
            ReleaseOrder::run($orderId);
            report($e);

            return response()->json(['message' => 'Could not place the order, try again'], 503);
        }

        return response()->json([
            'message' => 'Order received',
            'order_id' => $orderId,
            'status' => 'pending',
        ], 202);
    }

    /** GET /api/orders/{id}: the page asks this until the order is paid or failed. */
    public function orderStatus(int $id): JsonResponse
    {
        $order = Order::findOrFail($id);

        return response()->json(['order_id' => $order->id, 'status' => $order->status]);
    }

    /** POST /api/reset — deletes all orders and sets the stock, to start a load test from a known state. */
    public function reset(Request $request): JsonResponse
    {
        $stock = (int) $request->input('stock', 100);

        // Jobs from the last test would otherwise run against the new orders.
        Queue::connection('redis')->clear('payments');

        $product = Product::firstOrFail();
        $product->orders()->delete();
        $product->update(['stock' => $stock]);

        return response()->json(['stock' => $stock]);
    }
}
