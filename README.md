# OrderFlow

An order API that stays correct when many requests compete for the same stock,
built with Laravel on one MariaDB primary and two asynchronous read replicas.

It is a portfolio project about concurrency, transactions and replica lag, not
a shop. There are no payments, no UI and no external services. All data is
synthetic.

| | |
| --- | --- |
| PHP 8.5.14, Laravel 13.49.0 | nginx 1.30.9 |
| MariaDB 12.3.4 LTS: 1 primary, 2 replicas (GTID, row-based binlog) | PHPUnit 12.5, PHPStan level 8, Pint |

- [docs/DESIGN.md](docs/DESIGN.md): architecture, database diagram, decisions and acceptance criteria
- [docs/REVIEW.md](docs/REVIEW.md): review guide, problems found while building, known limitations
- [docs/receipts](docs/receipts): recorded results of the final test run

## Run it

You need Docker with Compose, plus `bash`, `openssl`, `git` and `patch`. Nothing
is installed on the host. Only the web port is published, on 127.0.0.1.

```bash
bin/setup                                       # random local credentials, never overwritten
bin/stack dev up -d --build --wait              # API on http://127.0.0.1:18480
bin/stack dev exec app php artisan db:seed      # demo products, prints two tokens
```

Useful while it runs:

```bash
bin/stack dev exec app php artisan orderflow:replication-status
bin/stack dev logs -f app        # one JSON line per query, with the server that answered it
bin/stack dev stop               # stops the containers and keeps the data
```

## API

Send `Authorization: Bearer <token>` with every request.

| Request | Result |
| --- | --- |
| `GET /api/products`, `GET /api/products/{id}` | Products with advisory stock |
| `POST /api/orders` | Creates an order and reserves stock. Needs an `Idempotency-Key` header |
| `GET /api/orders` | Your orders, newest first. `per_page` up to 100, `cursor` from `next_cursor` |
| `GET /api/orders/{id}` | One order |
| `POST /api/orders/{id}/cancel` | Cancels a pending order and restores its stock |
| `POST /api/orders/{id}/confirm` | Confirms a pending order. Staff only |

Create an order. The response is the canonical order:

```bash
curl -i -X POST http://127.0.0.1:18480/api/orders \
  -H "Authorization: Bearer $TOKEN" \
  -H "Idempotency-Key: demo-1" \
  -H "X-Trace-Id: demo-trace" \
  -H "Content-Type: application/json" \
  -d '{"items": [{"product_id": 1, "quantity": 2}]}'
```

```
HTTP/1.1 201 Created
Idempotency-Replayed: false
X-Db-Served-By: db-primary=8
X-Db-Transactions: 1
X-Trace-Id: demo-trace

{"data":{"id":"01MAYJ9DS3Y0W69PAD1EDCVKRE","status":"pending","total_cents":17800,
 "items":[{"product_id":1,"quantity":2,"unit_price_cents":8900}],
 "created_at":"2026-12-28T14:53:49Z","confirmed_at":null,"cancelled_at":null}}
```

Sending it again returns the same body with `Idempotency-Replayed: true` and
changes nothing. The same key with quantity 1 is refused:

```
HTTP/1.1 422 Unprocessable Content
{"error":{"code":"idempotency_key_reused","message":"This Idempotency-Key was already used with a different payload."}}
```

Order history comes from a replica and says so:

```
GET /api/orders?per_page=1
X-Db-Served-By: db-primary=1, db-replica-2=2

{"data":[{"id":"01MAYJ9DS3Y0W69PAD1EDCVKRE", ...}],
 "meta":{"consistency":"eventual","source":"replica","may_be_stale":true,"next_cursor":null}}
```

The `X-Db-*` headers are local diagnostics (`ORDERFLOW_DB_DIAGNOSTICS`). The
names come from each server's own `@@hostname`. The one primary query above is
the token lookup.

Numbers must be JSON integers. `"2"`, `2.0` and `true` are rejected, and only the
request body is read, never the query string.

### Errors

Errors look like `{"error": {"code": "...", "message": "...", "details": ...}}`.

| Status | Code | Meaning |
| --- | --- | --- |
| 400 | `idempotency_key_required` | Header missing or malformed |
| 401 | `unauthenticated` | No valid token |
| 403 | `forbidden` | Staff only |
| 404 | `order_not_found`, `product_not_found`, `not_found` | Missing, not yours, or no such URL |
| 409 | `insufficient_stock` | Nothing was reserved. `details` lists every shortage |
| 409 | `invalid_transition` | The order is already confirmed or cancelled |
| 413 | `content_too_large` | Body over 64 KiB |
| 422 | `idempotency_key_reused` | Same key, different payload |
| 422 | `validation_failed`, `unknown_product` | Invalid request |
| 500 | `internal_error` | Unexpected failure. The cause is only in the log |
| 503 | `busy` | Retries used up, nothing written. Safe to retry with the same key |

Repeating a cancel returns `409`, not `200`, because the order is no longer
pending. The `409` does not say whose request restored the stock. If the
response to a cancel is lost and the retry gets a `409`, the first attempt may
have succeeded, or another request may have changed the order. The client should
then fetch the order with `GET /api/orders/{id}` to see its current status.

## How concurrent requests stay correct

**One transaction per write.** The idempotency record, order, items, stock
change and stock movement commit together or not at all.

**Lock, then check.** Product rows are locked with `SELECT ... FOR UPDATE`
before their stock is read, so each request sees the result of the one before
it. Cancel and confirm lock the order row the same way.

**One lock order.** Products are always locked by ascending id, whatever order
the client lists them in. Two orders for the same products queue up instead of
deadlocking.

**Bounded retries.** Deadlocks can still happen. The whole transaction then
runs again, five attempts in total, and after that the client gets a `503`.
This is safe because the transaction changes nothing but the database. Local
diagnostics do log queries as they run, so each line carries its attempt number.

**Idempotency by unique index.** The key is claimed by inserting it, not by
checking first. Concurrent duplicates wait for the owner to commit, then return
its stored response byte for byte. Keys belong to one user. A failed request
does not use up its key.

**The database has the last word.** `CHECK (stock >= 0)` and a unique index on
stock movements reject negative stock and a second release even if the code is
wrong. The API's database account cannot delete rows or change the schema.

The transaction isolation level is `READ COMMITTED`. The reason, including a
MariaDB default that surprises applications upgrading from 11.4, is in
[DESIGN.md](docs/DESIGN.md) (D3).

## How stale reads are handled

Replication is asynchronous, so a replica can always be behind.

| Read | Default | Why |
| --- | --- | --- |
| `GET /orders/{id}` | strong: primary | Clients read an order right after creating it |
| `GET /orders`, `GET /products` | eventual: replica | Slightly old data is acceptable |

Add `?consistency=strong` or `?consistency=eventual` to any read to choose.
Every response says what it got:

```json
"meta": { "consistency": "eventual", "source": "replica", "may_be_stale": true }
```

A `404` from a replica carries the same label, because the order may simply not
have arrived yet. Anything checked before a write is read from the primary,
under a lock.

**One read, one server.** An order and its items are two queries. Each eventual
read runs in one transaction on one replica. If that replica is lost halfway,
the whole read starts again on the next server, so an order can never appear
without its items.

**Why not Laravel's `sticky` option?** It sends reads to the primary only after
a write *in the same request*. The next request starts fresh and can reach a
lagging replica, which is exactly the "create, then view" case.
`ReplicaLagTest` demonstrates this with replication paused. OrderFlow makes the
primary the default connection and uses replicas only where the code asks for
them.

**When replicas fail**

| Situation | Eventual reads | Writes and strong reads |
| --- | --- | --- |
| One replica stopped | The other replica answers | Unaffected |
| Both stopped | Primary, with `"source": "primary"` | Unaffected |
| Frozen: accepts connections, never answers | The next server, after a delay: about 2 s with one frozen, 4 s with both | Unaffected |

A replica is never promoted or written to.

## Tests

```bash
bin/test                  # everything, about 45 seconds
bin/negative-controls     # proves the tests can fail, about 25 seconds
```

The tests use a separate Compose project, `orderflow-test`, with its own
images, network, volumes, database name and credentials. A guard checks the
settings and a random marker inside each database server, first before the
migrations run, then again on every connection the tests open. Only the outage
tests may run with replicas missing. Tests never delete, truncate or drop
anything: each one creates a few rows and checks those. The exceptions are the
deadlock counter and the replica checksums, which cover the whole test server.

In the race tests, the test process first locks the contended row. It sends all
20 requests, waits until MariaDB itself reports 20 blocked transactions, then
releases the lock. Only requests waiting behind that lock count, and a race that
never waited is an error. That makes the overlap a fact, not a matter of luck.

### Results

Final run `run-20261228T154702Z-265a34` on commit `f198db2`: 124 tests passed,
as did Pint, PHPStan and the four guard checks. Each scenario's JSON receipt in
[docs/receipts](docs/receipts) holds its own trace ID, which is also stored on
the orders and stock movements it created.

| Scenario | HTTP responses | Database afterwards | Trace ID ends in |
| --- | --- | --- | --- |
| 20 requests for 5 units, all blocked first | 5 x `201`, 15 x `409` | stock 0, 5 orders | `4cdf7648` |
| The same, free running | 5 x `201`, 15 x `409` | stock 0, 5 orders | `9a1afdb9` |
| 20 identical requests, one key | 20 x `201`, one body | 1 order, 1 deduction | `2ad034f4` |
| Two payloads racing for one key | 10 x `201`, 10 x `422` | 1 order, for the payload that got `201` | `bc2c5d5d` |
| 20 different products, one key | 1 x `201`, 19 x `422` | 1 order | `ec0242bb` |
| 20 identical requests that cannot be fulfilled | 20 x `409` | nothing written, 0 deadlocks | `8bcde477` |
| 20 cancels of one order | 1 x `200`, 19 x `409` | stock restored once | `87309ad3` |
| 10 confirms against 10 cancels, 10 rounds | 1 x `200`, 19 x `409` per round | 4 confirmed, 6 cancelled, always as the `200` said | `b97be2e7` |
| 10 creates against 10 cancels, same products | 10 x `201`, 10 x `200` | 0 deadlocks, stock adds up | `37867f8d` |
| Products listed in opposite order | 20 x `201` | 0 deadlocks | `158f1916` |
| Forced deadlock | `201` on the second attempt | 1 order | `d9209b4f` |
| Lock never released | `503` after 5 attempts | nothing written | `b445ea0e` |
| Replication paused | strong read finds the order, replica reads do not | replicas identical after resuming | `5a2bab2e` |
| Both replicas frozen | writes in 10 ms, reads from the primary in 4 s | | `845a4850` |

**Negative controls.** A race test is only worth something if it can fail. Each
control removes one safeguard and reruns the matching test, which must then fail
with exactly this result:

| Safeguard removed | What happened |
| --- | --- |
| Stock lock and conditional update | 20 orders sold from 5 units, stock left at 4 |
| Claiming the key by insert | 20 orders for one key |
| Order row lock on cancel | 19 cancels got a `500`: the unique index refused every second release, so stock stayed correct |
| Primary as default for `GET /orders/{id}` | A new order returned `404` while replicas lagged |

## Limitations

- **Staleness is labelled, not bounded.** A replica whose replication stopped
  hours ago keeps serving old data, marked `may_be_stale`.
- **Frozen replicas are slow.** There is no circuit breaker, so every eventual
  read that picks a frozen replica pays the delay again.
- **The primary is a single point of failure**, by design. Even eventual reads
  need it for the token lookup.
- **One popular product is a queue.** Its orders run one at a time. These tests
  check correctness with 20 parallel requests. They are not a load test.
- **A connection lost during commit** leaves the client unsure. Repeating the
  request with the same key gives the right answer, but no test covers this.
- **Idempotency keys never expire**, and there is no clean-up job.
- **Not included:** issuing tokens, rate limiting, TLS, product management, a
  dashboard. Run it locally only.
- Tested on one machine: Apple silicon with Docker Desktop.

