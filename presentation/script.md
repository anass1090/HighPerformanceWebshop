# Voice-over script

One section per slide. The number after `##` matches `<section id="sN">` in slides.html.
Edit the text and rebuild; only changed slides get new audio.

`{spoken|shown}`: the voice says the first part, the subtitles show the second.
Example: `{three hundred and eighty|380}`.

## 1

{One hundred|100} pairs of sneakers. {Ten thousand|10,000} people. One buy button. What could possibly go wrong? Turns out: a lot. This is my high-performance webshop. Over four versions, I broke it, measured it, and fixed it.

## 2

Here's the arena. A Laravel shop with a Postgres database, and a fake payment provider that takes {three hundred milliseconds|300 ms} to charge a card. Then k6 sends in the crowd: fifty buyers fighting over the last pairs, visitors who just browse, a spike from zero to thousands in ten seconds, and a payment provider having a really bad day. Every version faces the exact same tests.

## 3

But first, what does "good" even mean? I built a quality model on {ISO twenty-five oh ten|ISO 25010} and picked the qualities that crack under pressure. Three rules matter most. Never sell a pair you don't have. {Ninety-nine percent|99%} of visitors get an answer within a second. And handle at least a thousand requests per second.

## 4

Version one broke all three. It sold pairs that didn't exist, up to four extra in almost every test. Why? It checked the stock, charged the card, and only then took a pair off, so two buyers could grab the same last pair. It maxed out at {three hundred and eighty|380} requests per second. At {ten thousand|10,000} visitors, almost six thousand never heard back. And when payments got slow, even people just looking waited three seconds.

## 5

So, lesson one: be correct before you're fast, because a faster shop just oversells faster. Version two grabs a pair in one single {S Q L|SQL} statement: take one, but only if there's one left. Nothing left? Sold out, and nobody gets charged. Orders start as pending, and a declined payment puts the pair back on the shelf. Oversold since then: zero. In every single test.

## 6

Version three went after speed. {PHP F P M|PHP-FPM} rebuilds the whole app for every request, and opens a new database connection every time. Laravel Octane boots once and stays awake. Same five workers, {two thousand five hundred|2,500} visitors: from {three hundred and forty-two|342} requests per second to almost {nineteen hundred|1,900}. Give it eighteen workers, and it hits {twenty-seven hundred|2,700}.

## 7

One problem left: every buyer held a worker hostage while waiting for the payment. Version four sets them free. The buy button reserves a pair and answers in {thirteen milliseconds|13 ms}, and the payment happens in a queue run by Laravel Horizon. Slow payments? Browsing now takes {five milliseconds|5 ms} instead of three seconds. And an idempotency key makes sure nobody gets charged twice.

## 8

The scoreboard. Oversold: zero since version two. Speed: from {three hundred and eighty|380} to over {eighteen hundred|1,800} requests per second, and {twenty-seven hundred|2,700} with more workers. {Ninety-nine percent|99%} within a second: yes with eighteen workers, right on the edge with five. And at {five thousand|5,000} visitors, everyone gets an answer. Version one left over five hundred people hanging.

## 9

Three things I'm taking with me. One: measure, don't guess. I was sure Laravel starting up was the slow part. It was the database connections. Two: errors lie. An overloaded shop doesn't crash, it just goes quiet, so watch the {P ninety-nine|p99}. Three: correct first, fast second.

## 10

The web workers are still the bottleneck, while most of the laptop sits idle. Version five runs the order steps in Temporal, with an undo for every step, so a crashing worker can't leave a broken order behind. Version six moves to Kubernetes with {KEDA|KEDA}: scale up when the drop hits, and back down when it's over. Thanks for watching!
