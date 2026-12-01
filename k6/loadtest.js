import http from 'k6/http';
import { check } from 'k6';
import { Counter } from 'k6/metrics';

// Usage:
//   docker compose --profile loadtest run --rm -e MODE=naive k6 run /scripts/v1-baseline.js
//   docker compose --profile loadtest run --rm -e MODE=locked k6 run /scripts/v1-baseline.js
const MODE = __ENV.MODE || 'naive'; // 'naive' or 'locked'
const BASE_URL = __ENV.BASE_URL || 'http://nginx';

const boughtCount = new Counter('drop_bought_201');
const soldOutCount = new Counter('drop_sold_out_409');
const paymentFailCount = new Counter('drop_payment_failed_402');
const rateLimitCount = new Counter('drop_stripe_rate_limited_429');
const serverErrCount = new Counter('drop_server_error_5xx');

export const options = {
  scenarios: {
    flash_sale: {
      executor: 'per-vu-iterations',
      vus: 100,        // 100 concurrent buyers slamming the button at once
      iterations: 2,   // 200 total buy attempts against 50 pairs of sneakers (or set stock=100)
      maxDuration: '60s',
    },
  },
};

export function setup() {
  // Reset product stock to 50 before the test starts so overselling/locking is crystal clear
  http.post(`${BASE_URL}/api/drops/1/reset`, JSON.stringify({ stock: 50 }), {
    headers: { 'Content-Type': 'application/json' },
  });
}

export default function () {
  const guestId = `${__VU}_${__ITER}`;
  const payload = JSON.stringify({
    guest_email: `guest_${guestId}@example.com`,
    card_fingerprint: `fp_${guestId}`,
    idempotency_key: `idem_${guestId}`,
  });

  const res = http.post(`${BASE_URL}/api/drops/1/buy?mode=${MODE}`, payload, {
    headers: {
      'Content-Type': 'application/json',
      Accept: 'application/json',
    },
    timeout: '15s',
  });

  if (res.status === 201) boughtCount.add(1);
  else if (res.status === 409) soldOutCount.add(1);
  else if (res.status === 402) paymentFailCount.add(1);
  else if (res.status === 429) rateLimitCount.add(1);
  else serverErrCount.add(1);

  check(res, {
    'response received (not 5xx/timeout)': (r) => r.status >= 200 && r.status < 500,
  });
}

export function teardown() {
  const res = http.get(`${BASE_URL}/api/drops/1`);
  console.log('\n=== FINAL DATABASE STATE AFTER LOAD TEST ===');
  console.log(res.body);
  console.log('============================================\n');
}
