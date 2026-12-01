<?php

namespace App\Http\Controllers;

use App\Models\Order;
use App\Models\Product;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

class DropController extends Controller
{
    private function stripeUrl(): string
    {
        return rtrim(env('MOCK_STRIPE_URL', 'http://mock-stripe:4000'), '/');
    }

    /**
     * GET /api/drops/{id}
     * V1 Baseline: hits PostgreSQL directly on every single request (no caching).
     */
    public function show(int $id): JsonResponse
    {
        $product = Product::findOrFail($id);
        $paidOrders = Order::where('product_id', $id)->where('status', 'paid')->count();
        $failedOrders = Order::where('product_id', $id)->where('status', 'failed')->count();

        $stripeStats = null;
        try {
            $stripeStats = Http::timeout(2)->get($this->stripeUrl().'/stats')->json();
        } catch (\Throwable) {
            // Ignore if MockStripe is temporarily unreachable
        }

        return response()->json([
            'id' => $product->id,
            'name' => $product->name,
            'price_cents' => $product->price_cents,
            'initial_stock' => $product->initial_stock,
            'stock' => $product->stock,
            'paid_orders' => $paidOrders,
            'failed_orders' => $failedOrders,
            'oversold_count' => max(0, $paidOrders - $product->initial_stock),
            'mock_stripe' => $stripeStats,
        ]);
    }

    /**
     * POST /api/drops/{id}/buy?mode=naive|locked
     * V1 Baseline: Synchronous payment + DB write.
     */
    public function buy(Request $request, int $id): JsonResponse
    {
        $data = $request->validate([
            'guest_email' => 'nullable|email',
            'card_fingerprint' => 'nullable|string|max:100',
            'idempotency_key' => 'nullable|string|max:100',
        ]);

        $fallbackId = bin2hex(random_bytes(4));
        $data['guest_email'] = $data['guest_email'] ?? "guest_{$fallbackId}@example.com";
        $data['card_fingerprint'] = $data['card_fingerprint'] ?? "fp_{$fallbackId}";

        $mode = $request->query('mode', 'naive');

        if ($mode === 'locked') {
            return $this->buyLocked($id, $data);
        }

        return $this->buyNaive($id, $data);
    }

    /**
     * Experiment 1A: Naive checkout (no DB row lock).
     * Under concurrency, multiple requests pass `stock <= 0` simultaneously -> overselling!
     */
    private function buyNaive(int $id, array $data): JsonResponse
    {
        $product = Product::findOrFail($id);

        if ($product->stock <= 0) {
            return response()->json(['message' => 'Sold out!'], 409);
        }

        // Synchronous external payment call (~300ms) BEFORE decrementing stock
        $payment = Http::timeout(10)->post($this->stripeUrl().'/v1/charges', [
            'amount' => $product->price_cents,
            'card_fingerprint' => $data['card_fingerprint'],
        ]);

        if ($payment->status() === 429) {
            return response()->json(['message' => 'Payment gateway rate-limited (429)'], 429);
        }

        if ($payment->failed()) {
            Order::create([
                'product_id' => $product->id,
                'guest_email' => $data['guest_email'],
                'card_fingerprint' => $data['card_fingerprint'],
                'idempotency_key' => $data['idempotency_key'] ?? null,
                'status' => 'failed',
                'amount_cents' => $product->price_cents,
            ]);

            return response()->json(['message' => 'Card declined by Stripe (402)'], 402);
        }

        $product->decrement('stock');

        $order = Order::create([
            'product_id' => $product->id,
            'guest_email' => $data['guest_email'],
            'card_fingerprint' => $data['card_fingerprint'],
            'idempotency_key' => $data['idempotency_key'] ?? null,
            'status' => 'paid',
            'payment_ref' => $payment->json('id'),
            'amount_cents' => $product->price_cents,
        ]);

        return response()->json([
            'message' => 'Order confirmed!',
            'order_id' => $order->id,
            'payment_ref' => $order->payment_ref,
        ], 201);
    }

    /**
     * Experiment 1B: Pessimistic SQL lock (`SELECT ... FOR UPDATE`).
     * Fixes overselling, but holding a DB lock during a 300ms HTTP call crushes throughput to ~3 RPS!
     */
    private function buyLocked(int $id, array $data): JsonResponse
    {
        return DB::transaction(function () use ($id, $data) {
            $product = Product::where('id', $id)->lockForUpdate()->firstOrFail();

            if ($product->stock <= 0) {
                return response()->json(['message' => 'Sold out!'], 409);
            }

            $payment = Http::timeout(10)->post($this->stripeUrl().'/v1/charges', [
                'amount' => $product->price_cents,
                'card_fingerprint' => $data['card_fingerprint'],
            ]);

            if ($payment->status() === 429) {
                return response()->json(['message' => 'Payment gateway rate-limited (429)'], 429);
            }

            if ($payment->failed()) {
                Order::create([
                    'product_id' => $product->id,
                    'guest_email' => $data['guest_email'],
                    'card_fingerprint' => $data['card_fingerprint'],
                    'idempotency_key' => $data['idempotency_key'] ?? null,
                    'status' => 'failed',
                    'amount_cents' => $product->price_cents,
                ]);

                return response()->json(['message' => 'Card declined by Stripe (402)'], 402);
            }

            $product->decrement('stock');

            $order = Order::create([
                'product_id' => $product->id,
                'guest_email' => $data['guest_email'],
                'card_fingerprint' => $data['card_fingerprint'],
                'idempotency_key' => $data['idempotency_key'] ?? null,
                'status' => 'paid',
                'payment_ref' => $payment->json('id'),
                'amount_cents' => $product->price_cents,
            ]);

            return response()->json([
                'message' => 'Order confirmed (SQL locked)!',
                'order_id' => $order->id,
                'payment_ref' => $order->payment_ref,
            ], 201);
        });
    }

    /**
     * POST /api/drops/{id}/reset
     * Resets stock and clears orders between benchmark runs.
     */
    public function reset(Request $request, int $id): JsonResponse
    {
        $stock = (int) $request->input('stock', 1000);

        $product = Product::findOrFail($id);
        Order::where('product_id', $id)->delete();
        $product->update([
            'initial_stock' => $stock,
            'stock' => $stock,
        ]);

        try {
            Http::timeout(2)->post($this->stripeUrl().'/reset');
        } catch (\Throwable) {
            // Ignore if MockStripe is temporarily unreachable
        }

        return response()->json([
            'message' => "Reset drop #{$id} to {$stock} stock.",
            'stock' => $stock,
        ]);
    }
}
