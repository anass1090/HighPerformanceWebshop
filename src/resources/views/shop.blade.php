<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Shop</title>
    <script src="https://cdn.tailwindcss.com"></script>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&display=swap" rel="stylesheet">
    <script>
        tailwind.config = {
            theme: {
                extend: {
                    fontFamily: {
                        sans: ['Inter', 'ui-sans-serif', 'system-ui', 'sans-serif'],
                    },
                    colors: {
                        border: 'hsl(240 5.9% 90%)',
                        input: 'hsl(240 5.9% 90%)',
                        ring: 'hsl(240 5.9% 10%)',
                        background: 'hsl(0 0% 100%)',
                        foreground: 'hsl(240 10% 3.9%)',
                        primary: {
                            DEFAULT: 'hsl(240 5.9% 10%)',
                            foreground: 'hsl(0 0% 98%)',
                        },
                        secondary: {
                            DEFAULT: 'hsl(240 4.8% 95.9%)',
                            foreground: 'hsl(240 5.9% 10%)',
                        },
                        muted: {
                            DEFAULT: 'hsl(240 4.8% 95.9%)',
                            foreground: 'hsl(240 3.8% 46.1%)',
                        },
                        destructive: {
                            DEFAULT: 'hsl(0 84.2% 60.2%)',
                            foreground: 'hsl(0 0% 98%)',
                        },
                    },
                    borderRadius: {
                        lg: '0.5rem',
                        md: 'calc(0.5rem - 2px)',
                        sm: 'calc(0.5rem - 4px)',
                    },
                },
            },
        };
    </script>
</head>
<body class="bg-background text-foreground font-sans antialiased min-h-screen flex items-center justify-center p-6">
    <!-- shadcn/ui Card -->
    <div class="w-full max-w-sm rounded-xl border border-border bg-background text-foreground shadow-sm">
        <!-- Product placeholder -->
        <div class="p-6 pb-0">
            <div class="aspect-[4/3] w-full rounded-lg bg-secondary border border-border flex items-center justify-center text-muted-foreground text-sm font-medium">
                Product Image
            </div>
        </div>

        <!-- CardHeader -->
        <div class="flex flex-col space-y-1.5 p-6 pb-4">
            <div class="flex items-start justify-between gap-4">
                <div>
                    <h1 id="productName" class="text-lg font-semibold leading-none tracking-tight">Sneaker</h1>
                    <p class="text-sm text-muted-foreground mt-1.5">Limited release</p>
                </div>
                <span id="productPrice" class="text-lg font-semibold tabular-nums">$180.00</span>
            </div>
        </div>

        <!-- CardContent -->
        <div class="p-6 pt-0 space-y-4">
            <div class="flex items-center justify-between rounded-md border border-border px-3.5 py-2.5 text-sm">
                <span class="text-muted-foreground">Remaining stock</span>
                <span id="stockDisplay" class="font-medium tabular-nums">—</span>
            </div>

            <!-- shadcn/ui Primary Button -->
            <button
                id="buyBtn"
                type="button"
                onclick="placeOrder()"
                class="inline-flex h-10 w-full items-center justify-center rounded-md bg-primary px-4 py-2 text-sm font-medium text-primary-foreground shadow transition-colors hover:bg-primary/90 focus-visible:outline-none focus-visible:ring-1 focus-visible:ring-ring disabled:pointer-events-none disabled:opacity-50"
            >
                Order
            </button>

            <p id="statusMsg" class="hidden text-center text-xs text-muted-foreground"></p>
        </div>

        <!-- CardFooter -->
        <div class="flex items-center justify-between border-t border-border px-6 py-3 text-xs text-muted-foreground">
            <span>Orders: <strong id="paidCount" class="font-medium text-foreground tabular-nums">0</strong></span>
            <button
                type="button"
                onclick="resetStock()"
                class="underline-offset-4 hover:underline hover:text-foreground transition-colors"
            >
                Reset stock
            </button>
        </div>
    </div>

    <script>
        async function fetchProduct() {
            try {
                const res = await fetch('/api/product');
                if (!res.ok) return;
                const d = await res.json();

                document.getElementById('productName').textContent = d.name;
                document.getElementById('productPrice').textContent = '$' + (d.price_cents / 100).toFixed(2);
                document.getElementById('paidCount').textContent = d.orders;

                const stockEl = document.getElementById('stockDisplay');
                stockEl.textContent = d.stock;
                stockEl.className = 'font-medium tabular-nums ' + (d.stock <= 0 ? 'text-destructive' : 'text-foreground');

                const btn = document.getElementById('buyBtn');
                if (!btn.dataset.loading) {
                    btn.disabled = d.stock <= 0;
                    btn.textContent = d.stock <= 0 ? 'Sold out' : 'Order';
                }
            } catch (_) {}
        }

        async function placeOrder() {
            const btn = document.getElementById('buyBtn');
            const status = document.getElementById('statusMsg');

            btn.dataset.loading = '1';
            btn.disabled = true;
            btn.textContent = 'Ordering...';
            status.classList.add('hidden');

            try {
                const res = await fetch('/api/order', {
                    method: 'POST',
                    headers: { 'Accept': 'application/json' },
                });
                const data = await res.json();

                if (res.status === 202) {
                    // The pair is reserved; the payment happens in the queue. Ask until it's done.
                    btn.textContent = 'Processing...';
                    const final = await waitForOrder(data.order_id);
                    const paid = final === 'paid';
                    status.textContent = paid ? 'Order confirmed.' : final === 'failed'
                        ? 'Payment failed, your pair was released.'
                        : 'Still processing, check back later.';
                    status.className = 'text-center text-xs ' + (paid ? 'text-muted-foreground' : 'text-destructive');
                } else {
                    status.textContent = data.message || 'Order failed.';
                    status.className = 'text-center text-xs text-destructive';
                }
            } catch (_) {
                status.textContent = 'Something went wrong.';
                status.className = 'text-center text-xs text-destructive';
            } finally {
                delete btn.dataset.loading;
                await fetchProduct();
            }
        }

        // Asks for the order's status every half second, for at most 30 seconds.
        async function waitForOrder(id) {
            for (let i = 0; i < 60; i++) {
                await new Promise((r) => setTimeout(r, 500));
                const res = await fetch('/api/orders/' + id);
                if (!res.ok) continue;
                const { status } = await res.json();
                if (status !== 'pending') return status;
            }
            return 'pending';
        }

        async function resetStock() {
            await fetch('/api/reset', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ stock: 100 }),
            });
            const status = document.getElementById('statusMsg');
            status.classList.add('hidden');
            await fetchProduct();
        }

        fetchProduct();
    </script>
</body>
</html>
