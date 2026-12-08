<?php

namespace App\Jobs;

use App\Exceptions\PaymentDeclined;
use App\Models\Order;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Http;

/**
 * Saga step 2: charge the payment.
 *
 * A timeout or provider error throws, so the queue tries again. That's safe because the provider gets the same
 * Idempotency-Key every time and won't charge twice. A declined payment fails the job right away.
 */
class ChargePayment implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public array $backoff = [1, 5];

    public function __construct(public int $orderId)
    {
    }

    public function handle(): void
    {
        $order = Order::findOrFail($this->orderId);

        // A job can run twice. If this order is already done, there's nothing to charge.
        if ($order->status !== 'pending' || $order->payment_ref !== null) {
            return;
        }

        $payment = Http::timeout(10)
            ->withHeaders(['Idempotency-Key' => 'order-'.$order->id])
            ->post(config('services.payment.url').'/charge', [
                'amount' => $order->amount_cents,
                'order_id' => $order->id,
            ]);

        if ($payment->clientError()) {
            $this->fail(new PaymentDeclined("Payment for order {$order->id} declined"));

            return;
        }

        $payment->throw(); // provider error: try again later

        $order->update(['payment_ref' => $payment->json('id')]);
    }
}
