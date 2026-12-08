// Stands in for a payment provider like Stripe: every charge takes DELAY_MS to answer.
// That wait is what makes checkout slow under load, which is the bottleneck this project measures.
// FAIL_RATE (0 to 1, default 0) refuses that share of the payments with a 402, like a declined card.
// Like Stripe, a request with an Idempotency-Key that was seen before gets the same answer again instead of a new
// charge, so the shop can safely retry.
const http = require('http');

const DELAY_MS = Number(process.env.DELAY_MS || 300);
const FAIL_RATE = Number(process.env.FAIL_RATE || 0);
const answers = new Map(); // Idempotency-Key -> [status, body]

http.createServer((req, res) => {
  if (req.method !== 'POST' || req.url !== '/charge') {
    res.writeHead(404);
    return res.end();
  }

  const key = req.headers['idempotency-key'];

  req.resume();
  req.on('end', () => setTimeout(() => {
    if (!key || !answers.has(key)) {
      const answer = Math.random() < FAIL_RATE
        ? [402, { error: 'card_declined' }]
        : [200, { id: 'ch_' + Math.random().toString(36).slice(2, 12) }];
      if (key) answers.set(key, answer);
      if (!key) return send(res, answer);
    }
    send(res, answers.get(key));
  }, DELAY_MS));
}).listen(4000, () => console.log(`Fake payment provider on :4000 (${DELAY_MS}ms per charge, ${FAIL_RATE * 100}% declined)`));

function send(res, [status, body]) {
  res.writeHead(status, { 'Content-Type': 'application/json' });
  res.end(JSON.stringify(body));
}
