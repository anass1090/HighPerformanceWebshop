<?php

namespace App\Http\Controllers;

use App\Models\Product;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;

class ShopController extends Controller
{
    /** GET /api/product */
    public function show(): JsonResponse
    {
        $product = Product::firstOrFail();

        return response()->json([
            'name' => $product->name,
            'price_cents' => $product->price_cents,
            'stock' => $product->stock,
            'orders' => $product->orders()->count(),
        ]);
    }

    /**
     * POST /api/order
     *
     * Reads the stock, charges the payment provider, then takes one off the stock. Nothing stops two buyers from
     * reading the same stock at the same time, so under load both can pay for the last pair: the shop oversells
     * and the stock goes below zero.
     */
    public function order(): JsonResponse
    {
        $product = Product::firstOrFail();

        if ($product->stock <= 0) {
            return response()->json(['message' => 'Sold out'], 409);
        }

        $payment = Http::timeout(10)->post(config('services.payment.url').'/charge', [
            'amount' => $product->price_cents,
        ]);

        if ($payment->failed()) {
            return response()->json(['message' => 'Payment failed'], 502);
        }

        $product->decrement('stock');
        $order = $product->orders()->create([
            'amount_cents' => $product->price_cents,
            'payment_ref' => $payment->json('id'),
        ]);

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
