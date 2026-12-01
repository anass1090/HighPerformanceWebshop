// Stands in for a payment provider like Stripe: every charge takes DELAY_MS to answer and always succeeds.
// That wait is what makes checkout slow under load, which is the bottleneck this project measures.
const http = require('http');

const DELAY_MS = Number(process.env.DELAY_MS || 300);

http.createServer((req, res) => {
  if (req.method !== 'POST' || req.url !== '/charge') {
    res.writeHead(404);
    return res.end();
  }

  req.resume();
  req.on('end', () => setTimeout(() => {
    res.writeHead(200, { 'Content-Type': 'application/json' });
    res.end(JSON.stringify({ id: 'ch_' + Math.random().toString(36).slice(2, 12) }));
  }, DELAY_MS));
}).listen(4000, () => console.log(`Fake payment provider on :4000 (${DELAY_MS}ms per charge)`));
