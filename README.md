# Apple ID Store — Backend Assignment

Safe checkout under concurrency, idempotent order creation, an HMAC-verified
payment webhook, async account delivery with retry/backoff, policy-based
authorization, plus the optional rate limiting and Redis caching features.

## Setup

This code was written outside a sandbox with internet access to Packagist,
so dependencies are **not** vendored in this submission. To run it:

```bash
composer create-project laravel/laravel apple-id-store
# then copy app/, database/, routes/, config/services.php, tests/,
# phpunit.xml, .env.example, composer.json from this submission into the
# fresh project, overwriting the generated defaults.

cd apple-id-store
composer require laravel/sanctum
composer install

cp .env.example .env
php artisan key:generate

# Register the policy provider. Laravel 11+ no longer auto-generates
# AuthServiceProvider, so add it to bootstrap/providers.php manually:
#
#   return [
#       App\Providers\AppServiceProvider::class,
#       App\Providers\AuthServiceProvider::class,
#   ];

# Use MySQL or Postgres, not SQLite — see "Why locking needs a real DB" below.
php artisan migrate

php artisan test
```

To run the queue worker for real (instead of `QUEUE_CONNECTION=sync`):

```bash
php artisan queue:work
```

To verify oversell prevention with genuinely concurrent HTTP requests
(not just sequential calls in a PHPUnit test):

```bash
php artisan serve &
php artisan app:verify-concurrent-checkout --requests=20 --stock=1
```

## Assumptions

- One product per order (no multi-line-item carts) — kept the domain
  model small since the assignment is about checkout mechanics, not
  cart design.
- Auth uses Laravel Sanctum personal access tokens (`Authorization:
  Bearer <token>`) rather than a full session/registration flow, since
  building a login system wasn't the point of the exercise.
- The "payment gateway" is a black box we only ever hear from via its
  webhook — there's no outbound "create payment intent" call, we just
  create the order in `pending_payment` and wait for the gateway to
  tell us it succeeded.
- Webhook events are `payment.succeeded` only; other event types are
  acknowledged with 200 and ignored, matching how most gateways expect
  you to behave (ack everything you don't handle, or they'll retry
  forever).
- `is_admin` is a simple boolean on `users` rather than a full role
  system — sufficient for the two roles the assignment describes.
- Browsing the product catalog (`GET /api/products*`) is public/unauthenticated,
  since customers should be able to see what's for sale before logging in.

## Incomplete / not implemented

- Structured logging and OpenAPI docs (both listed as optional) were
  skipped in favor of spending the time budget on the six core
  requirements, plus rate limiting and Redis caching, and their tests.
- No real payment gateway integration — the webhook is fully
  functional, but there's nothing generating outbound requests to a
  gateway, only handling inbound ones.

## Optional feature: Rate limiting

Two named limiters, defined in `AppServiceProvider::boot()` via
`RateLimiter::for(...)` and applied with the `throttle:<name>` middleware
in `routes/api.php`:

- **`checkout`** — 10 requests/minute, keyed by authenticated user ID.
  Generous enough for normal retry behavior, tight enough to blunt a
  script trying to rapid-fire snipe the last unit of a scarce SKU.
- **`webhook`** — 60 requests/minute, keyed by IP (there's no
  authenticated user on this route). A secondary defense layer on top
  of the HMAC signature check — real gateways rarely exceed a handful
  of calls/minute per merchant, so this is generous for legitimate
  traffic while capping abuse or a misbehaving retry loop.

Throttled requests get Laravel's default `429 Too Many Requests`
response with `Retry-After`/`X-RateLimit-*` headers. See
`tests/Feature/RateLimitingTest.php`.

## Optional feature: Redis caching

`GET /api/products` and `GET /api/products/{id}` (public catalog
browsing, `app/Http/Controllers/ProductController.php`) are cached for
60 seconds via Laravel's `Cache` facade.

**This cache is display-only, on purpose.** The authoritative "is there
stock left" check always happens inside `CheckoutService`'s locked
database transaction, never against this cache — using cached stock to
decide whether a sale is allowed would silently reintroduce the exact
oversell race condition the pessimistic locking exists to prevent (two
requests reading the same cached "stock: 1" would both believe they're
allowed to buy).

Cache invalidation is explicit at every write path that changes stock:
`CheckoutService::checkout()` forgets the product's cache entry (and the
list) immediately after decrementing, and `OrderController::cancel()`
does the same after restocking. See
`tests/Feature/ProductCatalogCachingTest.php`, which proves both that
stale reads are served within the TTL and that they're invalidated on
write.

The code itself is store-agnostic (plain `Cache::remember()`/`forget()`
calls) — it works unchanged with `CACHE_STORE=file` or `database` for
local development. Redis is recommended for production specifically
because it's in-memory (fast) and shared across multiple app server
instances (a file/database cache is local to one server, so under a
load-balanced setup each server would see different stale windows).
`.env.example` sets `REDIS_CLIENT=predis` and `composer.json` includes
`predis/predis`, so Redis works without needing the `phpredis` PHP
extension compiled — simpler to set up on Windows.

Note: this is a separate concern from the "move stock counts into
Redis" idea discussed in the scaling answer below — that would use
Redis as a fast atomic counter in the checkout hot path itself, whereas
this caching feature only ever caches data for *display*, never for the
oversell-prevention decision.

## Key design decisions

**Concurrency: pessimistic locking (`lockForUpdate`), not optimistic.**
Under a flash-sale-style spike on one popular SKU, contention on that
single product row is high. Optimistic locking (version column + retry
on conflict) means most of the competing transactions fail their
compare-and-swap and have to retry from scratch — multiplying DB round
trips exactly when the DB is busiest. Pessimistic locking just
serializes access to that one row: everyone else queues briefly at the
DB level, and the lock is scoped to a single product row, so checkouts
for other products aren't affected. See `app/Services/CheckoutService.php`
for the full reasoning inline.

**Why locking needs a real DB.** SQLite has no row-level locking — a
write lock escalates to the whole database file. `tests/Feature/CheckoutTest.php`
runs fine against SQLite because it proves the *logic* is correct
(exactly one success out of N contenders for one unit of stock), but it
cannot prove *row-level* concurrency, since SQLite serializes
everything anyway. `app/Console/Commands/VerifyConcurrentCheckout.php`
fires real simultaneous HTTP requests via Guzzle's async pool against a
running server and is meant to be run against MySQL/Postgres for a true
end-to-end proof.

**Idempotency is scoped per (user, route, key)**, not global, so two
different users — or two different endpoints — can reuse the same key
string without colliding. Reusing a key with a *different* request body
is treated as a client bug and rejected with 422 rather than silently
replaying a mismatched cached response.

**Webhook signature is verified against the raw request body**
(`$request->getContent()`), not re-serialized JSON — gateways sign the
exact bytes they sent, and re-encoding can change whitespace/key order
and break the signature.

**The delivery job is state-driven, not queue-driven, for the "already
delivered" case**: it checks the order's current status before doing
anything, so a stale/duplicate job execution is a no-op instead of
double-delivering.

## Written Questions

### 1. Scaling to 100,000 orders/day — first bottleneck?

100k orders/day is ~1.16 orders/sec on average, which is trivial for a
single well-indexed Laravel app — the real question is peak load, since
flash-sale-style traffic on a fixed number of SKUs is bursty, not flat.

The first bottleneck would be **database write contention on hot
product rows** during a spike: every checkout attempt for the same
popular SKU serializes on that row's lock, so throughput per SKU is
capped by how fast MySQL can process lock-acquire → decrement →
release cycles, not by application server capacity (which scales
horizontally trivially — just add more PHP-FPM workers behind a load
balancer).

Mitigations, roughly in the order I'd reach for them:
- Move stock counts into Redis (`DECR` is atomic and far faster than a
  row lock + transaction) and reconcile to MySQL asynchronously, or use
  MySQL directly but keep the locked transaction as short as humanly
  possible (nothing but the lock/decrement/insert inside it — no HTTP
  calls, no heavy validation).
- Read replicas for anything that doesn't need the lock (order lookups,
  admin dashboards), keeping the primary free for writes.
- Queue-based leveling for delivery and any non-critical-path work
  (already the design here) so the request/response cycle for checkout
  stays fast and doesn't hold connections open.
- If a single SKU regularly needs more throughput than one row lock can
  give, pre-partition its stock into N "shards" (N rows each holding
  stock/N units) and route each checkout to a random shard — trades a
  small amount of allocation unfairness for much higher parallelism.

The database, specifically hot-row lock contention, is the bottleneck
that appears first and earliest, well before app servers, network, or
queue throughput become relevant at this order volume.

### 2. Biggest security risk, and mitigation?

The biggest risk is **webhook forgery / replay** — the payment webhook
is the one endpoint that, if compromised, directly triggers "goods
shipped" (a valuable digital account) without an actual payment having
occurred. An attacker who can call that endpoint, or replay a
previously-valid legitimate request, gets free inventory.

Mitigations implemented here:
- HMAC-SHA256 signature verification against the raw body, using
  `hash_equals()` for constant-time comparison so the check itself
  can't be timing-attacked.
- Signature check happens before any business logic runs, so an invalid
  request never touches the order/product tables.
- Processing is idempotent per order (`pending_payment → paid` is a
  one-way transition guarded by a status check), so a legitimately
  signed webhook that the gateway retries doesn't double-dispatch
  delivery.
- Rate limiting on the webhook endpoint (60 req/min per IP — see the
  Rate limiting section above) to blunt brute-force signature-guessing
  attempts and misbehaving retry loops, on top of the HMAC check.

What I'd add for production hardening beyond this assignment's scope:
- A timestamp in the payload, checked against a small tolerance window
  (e.g. 5 minutes) and rejected if stale, to close the replay window
  even for a captured *valid* signed request.
- IP allowlisting for the gateway's known webhook source ranges, as a
  second layer (defense in depth — the HMAC check is the real control,
  IP allowlisting just narrows the attack surface further).
