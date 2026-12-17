# Quality model

What quality means for this shop, based on ISO/IEC 25010 (2023): which qualities matter, how I measure them, the
target, and where each version stands.

## Which qualities and why

The shop has one product and thousands of buyers at once (a flash sale), so the qualities that matter are the ones
that break under load.

| ISO 25010 characteristic | Sub-characteristic     | Why it matters here                                      |
|--------------------------|------------------------|----------------------------------------------------------|
| Functional suitability   | Functional correctness | Selling a pair that doesn't exist costs money and trust  |
| Performance efficiency   | Time behaviour         | A buyer who waits too long leaves, or clicks again       |
| Performance efficiency   | Capacity               | A drop brings thousands of visitors in seconds           |
| Performance efficiency   | Resource utilisation   | More hardware only helps if the shop actually uses it    |
| Reliability              | Fault tolerance        | The payment provider can be slow or decline payments     |
| Reliability              | Recoverability         | A worker can crash in the middle of an order             |
| Flexibility              | Scalability            | The load is very high for minutes, then low again        |

**Left out:** security (no accounts, fake payments), maintainability (the code is small, but it has no automated
tests yet, see the gaps), interaction capability (one page, one button), compatibility and safety (not relevant).

## Metrics and targets

Target 1 was set from the start. The others I set after version 4, based on what a flash sale needs.

| #  | Quality                | Metric                                            | Test                     | Target         |
|----|------------------------|---------------------------------------------------|--------------------------|----------------|
| 1  | Functional correctness | Pairs sold above the stock (oversold)             | checkout.js, spike.js    | 0 in every run |
| 2  | Time behaviour         | p99 response time at 2,500 visitors               | spike.js                 | Under 1 s      |
| 3  | Time behaviour         | Median for lookers while payments take 2 s        | slow-payment.js          | Under 100 ms   |
| 4  | Capacity               | Requests per second at 2,500 visitors             | spike.js                 | At least 1,000 |
| 5  | Capacity               | Failed requests at 5,000 visitors                 | spike.js                 | Under 1%       |
| 6  | Resource utilisation   | CPU per container during a spike                  | spike.js + docker stats  | Measured only  |
| 7  | Fault tolerance        | Declined payments whose pair goes back in stock   | checkout.js, 20% decline | 100%           |
| 8  | Fault tolerance        | Buyers charged twice after a retry                | Not tested yet           | 0              |
| 9  | Recoverability         | Broken orders after stopping a worker             | Version 5                | 0              |
| 10 | Scalability            | Time until paid during a burst, scaling vs. fixed | checkout.js              | Measured only  |

## Results per version

v1 ran on my PC, v2 to v4 on my laptop. Details are in the RESULTS files. ✓ = met, ✗ = not met, – = not measured.
"(18)" means with 18 web workers instead of 5.

| #  | Metric              | v1                         | v2       | v3                      | v4                                  |
|----|---------------------|----------------------------|----------|-------------------------|-------------------------------------|
| 1  | Oversold            | 0–4 ✗                      | 0 ✓      | 0 ✓                     | 0 ✓                                 |
| 2  | p99                 | 6.17 s ✗                   | 6.32 s ✗ | 2.73 s ✗, 494 ms ✓ (18) | 0.94–1.02 s (edge), 398–516 ms ✓ (18) |
| 3  | Lookers' median     | 3.08 s ✗                   | –        | 3.03 s ✗                | 5 ms ✓                              |
| 4  | Requests/s          | 382 ✗                      | 342 ✗    | 1,876 ✓                 | 1,817–1,910 ✓, ~2,700 (18)          |
| 5  | Failed at 5,000     | 0.06%, 523 got no answer ✗ | –        | 0% ✓                    | 0.003% ✓, everyone got an answer    |
| 6  | CPU                 | PHP 368%, database 195%    | –        | –                       | app 373%, database 66%              |
| 7  | Declined pairs back | –                          | 100% ✓   | –                       | 100% ✓                              |
| 8  | Charged twice       | possible                   | possible | possible                | prevented in code, not tested       |
| 9  | Broken orders       | –                          | –        | –                       | –                                   |
| 10 | Until paid (median) | –                          | –        | 1.56 s                  | 1.88 s scaling, 0.84 s fixed        |

## What this shows

- **Correctness first worked:** 0 oversold since version 2, and it stayed 0 while the shop got faster.
- **Version 3 (Octane) was the big step in speed.** Version 4 stopped lookers waiting behind slow payments.
- **Errors alone aren't enough:** v1 had only 0.06% errors, but 523 visitors never got an answer, so I count those too.
- **The web workers are still the limit:** the app uses almost 5 CPU threads while most of the laptop is idle. That's
  why 18 workers give about 50% more requests per second, and why p99 with 5 workers sits right at the 1 s edge.

## Gaps

| Gap                                    | Where it's handled                                   |
|----------------------------------------|------------------------------------------------------|
| Target 8 (charged twice) not tested    | A test that times out a payment and retries          |
| Target 9 (recoverability) not measured | Version 5 (Temporal): stop a worker during orders    |
| Scaling up takes time                  | Version 6 (Kubernetes + KEDA): measure scale-up time |
| k6 runs on the same laptop as the shop | Run k6 from another machine                          |
| No automated feature tests             | Feature tests for the order flow                     |
