import http from 'k6/http';
import { check } from 'k6';

const BASE_URL = __ENV.BASE_URL || 'https://shop.anass.test';

const SET_STOCK = 100;
const BUYERS = 50;
const TRIES_PER_BUYER = 4;

export const options = {
  insecureSkipTLSVerify: true,
  summaryTrendStats: ['avg', 'med', 'p(90)', 'p(95)', 'p(99)', 'max'],
  scenarios: {
    checkout: { executor: 'per-vu-iterations', vus: BUYERS, iterations: TRIES_PER_BUYER, maxDuration: '2m' },
  },
};

http.setResponseCallback(http.expectedStatuses(200, 201, 409));

export function setup() {
  http.post(`${BASE_URL}/api/reset`, JSON.stringify({ stock: SET_STOCK }), {
    headers: { 'Content-Type': 'application/json' },
  });
}

export default function () {
  const res = http.post(`${BASE_URL}/api/order`, null, {
    headers: { Accept: 'application/json' },
    timeout: '60s',
  });

  check(res, {
    'ordered or sold out': (r) => r.status === 201 || r.status === 409,
  });
}

export function teardown() {
  const product = http.get(`${BASE_URL}/api/product`).json();
  console.log(`Orders: ${product.orders} for ${SET_STOCK} pairs, stock left: ${product.stock}, oversold: ${Math.max(0, product.orders - SET_STOCK)}`);
}
