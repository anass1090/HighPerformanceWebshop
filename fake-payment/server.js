// Stands in for a payment provider like Stripe: every charge takes DELAY_MS to answer.
// That wait is what makes checkout slow under load, which is the bottleneck this project measures.
// FAIL_RATE (0 to 1, default 0) refuses that share of the payments with a 402, like a declined card.
const http = require('http');

const DELAY_MS = Number(process.env.DELAY_MS || 300);
const FAIL_RATE = Number(process.env.FAIL_RATE || 0);

http.createServer((req, res) => {
  if (req.method !== 'POST' || req.url !== '/charge') {
    res.writeHead(404);
    return res.end();
  }

  req.resume();
  req.on('end', () => setTimeout(() => {
    if (Math.random() < FAIL_RATE) {
      res.writeHead(402, { 'Content-Type': 'application/json' });
      return res.end(JSON.stringify({ error: 'card_declined' }));
    }
    res.writeHead(200, { 'Content-Type': 'application/json' });
    res.end(JSON.stringify({ id: 'ch_' + Math.random().toString(36).slice(2, 12) }));
  }, DELAY_MS));
}).listen(4000, () => console.log(`Fake payment provider on :4000 (${DELAY_MS}ms per charge, ${FAIL_RATE * 100}% declined)`));
