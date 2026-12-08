<?php

namespace App\Http\Controllers;

use App\Models\Order;
use App\Models\Product;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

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
     * 1. Reserve a pair and save a pending order, together. The stock check and taking one off are a single UPDATE,
     *    so two buyers can never get the same last pair.
     * 2. Charge the payment provider, outside the transaction, so nobody waits behind someone else's payment.
     * 3. Paid: mark the order paid. Refused: mark it failed and give the pair back. No answer: leave it pending and
     *    keep the pair, because the provider might have charged.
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

        try {
            $payment = Http::timeout(10)->post(config('services.payment.url').'/charge', [
                'amount' => $order->amount_cents,
                'order_id' => $order->id,
            ]);
        } catch (ConnectionException) {
            // Timed out or no connection: we don't know whether the provider charged. Giving the pair back could sell
            // it twice, so the order stays pending until someone checks it with the provider.
            return response()->json([
                'message' => 'We could not confirm your payment yet. Your order is pending.',
                'order_id' => $order->id,
            ], 504);
        }

        if ($payment->clientError()) {
            // The provider refused the payment, so nothing was charged: give the pair back.
            DB::transaction(function () use ($order, $product) {
                $order->update(['status' => 'failed']);
                Product::whereKey($product->id)->increment('stock');
            });

            return response()->json(['message' => 'Payment failed', 'order_id' => $order->id], 402);
        }

        if ($payment->failed()) {
            // The provider itself had an error: like a timeout, we don't know if it charged.
            return response()->json([
                'message' => 'We could not confirm your payment yet. Your order is pending.',
                'order_id' => $order->id,
            ], 502);
        }

        $order->update(['status' => 'paid', 'payment_ref' => $payment->json('id')]);

        return response()->json(['message' => 'Order placed', 'order_id' => $order->id], 201);
    }

    /** POST /api/reset — deletes all orders and sets the stock, to start a load test from a known state. */
    public function reset(Request $request): JsonResponse
    {
        $stock = (int) $request->input('stock', 100);

        $product = Product::firstOrFail();
        $product->orders()->delete();
        $product->update(['stock' => $stock]);

        return response()->json(['stock' => $stock]);
    }
}
