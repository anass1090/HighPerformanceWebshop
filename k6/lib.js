import http from 'k6/http';
import { sleep } from 'k6';
import { Trend } from 'k6/metrics';

// Version 4: an order answers 202 right away and the payment happens in the queue. These helpers measure the
// real wait, from clicking "buy" until the order is paid or failed.

// Time from clicking "buy" until the order is paid or failed, in ms.
export const orderDone = new Trend('order_done', true);

// Asks for the order's status every 200ms until it's no longer pending (at most 60 seconds).
// Records the time since `startedAt` in order_done. Returns the final status.
export function waitForOrder(baseUrl, orderId, startedAt) {
  for (let i = 0; i < 300; i++) {
    sleep(0.2);
    const res = http.get(`${baseUrl}/api/orders/${orderId}`, { tags: { name: 'order status' } });
    const status = res.status === 200 ? res.json('status') : 'pending';
    if (status !== 'pending') {
      orderDone.add(Date.now() - startedAt);
      return status;
    }
  }
  return 'pending';
}

// Waits until the queue has handled every order (no more pending), at most 2 minutes. Returns the product and how
// long it took.
export function waitForQueue(baseUrl) {
  const started = Date.now();
  let product = http.get(`${baseUrl}/api/product`).json();
  while (product.pending > 0 && Date.now() - started < 120000) {
    sleep(0.5);
    product = http.get(`${baseUrl}/api/product`).json();
  }
  return { product, seconds: ((Date.now() - started) / 1000).toFixed(1) };
}

// The end-of-test line: paid and pending orders both hold a pair, so stock + paid + pending must be the starting stock.
export function report(product, setStock, queueSeconds) {
  const taken = product.orders + (product.pending || 0);
  console.log(`Paid: ${product.orders}, pending: ${product.pending || 0}, failed: ${product.failed || 0} for ${setStock} pairs, stock left: ${product.stock}, oversold: ${Math.max(0, taken - setStock)}, pairs add up: ${product.stock + taken === setStock}, queue empty after: ${queueSeconds}s`);
}
