const http = require('http');

const PORT = 4000;
const DELAY_MS = Number(process.env.DELAY_MS || 300);
const RATE_LIMIT_PER_SEC = Number(process.env.RATE_LIMIT_PER_SEC || 100);
const DECLINE_RATE = Number(process.env.DECLINE_RATE || 0.05);

// Simple 1-second sliding window rate limiter to simulate Stripe's 100 req/s cap
let currentSecond = Math.floor(Date.now() / 1000);
let countInSecond = 0;
let stats = { total: 0, succeeded: 0, declined: 0, rate_limited: 0 };

const server = http.createServer((req, res) => {
  res.setHeader('Content-Type', 'application/json');

  if (req.method === 'GET' && req.url === '/stats') {
    res.writeHead(200);
    return res.end(JSON.stringify({ ...stats, rate_limit_per_sec: RATE_LIMIT_PER_SEC, delay_ms: DELAY_MS }));
  }

  if (req.method === 'POST' && req.url === '/reset') {
    stats = { total: 0, succeeded: 0, declined: 0, rate_limited: 0 };
    res.writeHead(200);
    return res.end(JSON.stringify({ ok: true }));
  }

  if (req.method === 'POST' && req.url === '/v1/charges') {
    let body = '';
    req.on('data', chunk => (body += chunk));
    req.on('end', () => {
      stats.total++;
      const nowSec = Math.floor(Date.now() / 1000);
      if (nowSec !== currentSecond) {
        currentSecond = nowSec;
        countInSecond = 0;
      }
      countInSecond++;

      // 1. Enforce Stripe-like API rate limit
      if (countInSecond > RATE_LIMIT_PER_SEC) {
        stats.rate_limited++;
        res.writeHead(429);
        return res.end(JSON.stringify({ error: 'rate_limit_exceeded', message: 'Too many requests to Stripe API' }));
      }

      // 2. Simulate realistic external payment gateway network latency
      setTimeout(() => {
        if (Math.random() < DECLINE_RATE) {
          stats.declined++;
          res.writeHead(402);
          return res.end(JSON.stringify({ error: 'card_declined', message: 'Your card was declined.' }));
        }

        stats.succeeded++;
        const chargeId = 'ch_mock_' + Math.random().toString(36).slice(2, 12);
        res.writeHead(200);
        res.end(JSON.stringify({ id: chargeId, status: 'succeeded' }));
      }, DELAY_MS);
    });
    return;
  }

  res.writeHead(404);
  res.end(JSON.stringify({ error: 'not_found' }));
});

server.listen(PORT, () => {
  console.log(`MockStripe listening on :${PORT} (delay=${DELAY_MS}ms, limit=${RATE_LIMIT_PER_SEC}/s, decline=${DECLINE_RATE * 100}%)`);
});
