# OrderFlow design

Written before the implementation. The README describes the result; this file
records the decisions and the bar the code has to meet.

## Scope

A REST API that reserves stock and records orders correctly under concurrent
requests, on one MariaDB primary with two asynchronous replicas. No payments,
shipping, carts, UI, queues or external services.

## Architecture

```mermaid
flowchart LR
    C[HTTP client] --> N[nginx]
    N --> P["PHP-FPM, 32 workers<br/>Laravel 13"]
    P -- "all writes, locks, auth,<br/>strong reads" --> DB1[(db-primary)]
    P -- "eventual reads only" --> R1[(db-replica-1)]
    P -- "eventual reads only" --> R2[(db-replica-2)]
    DB1 -. "async GTID replication" .-> R1
    DB1 -. "async GTID replication" .-> R2
```

| Component | Pinned version |
| --- | --- |
| PHP | 8.5.14 (FPM) |
| Laravel | 13.49.0 |
| MariaDB | 12.3.4 (LTS), InnoDB, row-based binlog, GTID |
| nginx | 1.30.9 |

Images are pinned by digest; PHP packages by `composer.lock`.

The same Compose file runs as two separate projects, `orderflow-dev` and
`orderflow-test`. Each has its own network, volumes, database name and
generated credentials, so a test cannot reach the dev database.

## Decisions

**D1. The primary is the default connection; replicas are opt-in.** Laravel's
built-in read/write split sends plain `SELECT`s to a replica, except inside a
transaction, for locking reads, and after a write with `sticky`. A check made
outside those cases can be stale if someone forgets an override. Here,
forgetting something costs a little primary load instead of correctness. The
replica connections are used for reads in exactly one class.

**D2. Every write is one transaction on the primary**, containing the
idempotency record, order, items, stock change and stock movement. The closure
changes nothing but the database, so retrying it is safe. Local diagnostics log
queries as they run, rolled-back attempts included, and number each attempt.

**D3. `READ COMMITTED` with explicit row locks.** Correctness comes from
`SELECT ... FOR UPDATE`, conditional updates and constraints, not from a
snapshot. Under MariaDB's default `REPEATABLE READ`, a lock taken after an
older snapshot fails with error 1020 (`innodb_snapshot_isolation`, on by
default since 11.6.2). `READ COMMITTED` avoids that and most gap locks.

**D4. One global lock order.** Create: products by ascending id, then the
idempotency key. Cancel: order, then products by ascending id. Create never
waits on an existing order row, so the two cannot form a cycle.

*Changed during implementation.* The key was first claimed before the products.
That was correct but noisy: when 20 identical requests could not be fulfilled,
the first one's rollback made the other 19 deadlock on the freed index entry,
and 3 to 6 of them ran out of retries and got `503` instead of `409`. With
products locked first, duplicates queue on the product row.

**D5. Retries are bounded.** Deadlocks and lock-wait timeouts retry the whole
transaction, five attempts in total, then return `503` with `Retry-After`.

**D6. The idempotency key is claimed by an insert.** `UNIQUE (user_id, key)`
decides the winner. A concurrent duplicate waits until the winner commits, then
replays its stored response. A failed attempt rolls its
claim back too, so a key is only consumed by a successful order.

**D7. Constraints back up the code.** `CHECK (stock >= 0)` and
`UNIQUE (order_id, product_id, type)` on stock movements mean that even a code
bug cannot commit negative stock or a second release.

**D8. Staleness is labelled, never hidden.** Every read response says which
consistency it used, whether a replica or the primary answered, and whether it
may be stale. That includes a `404` from an eventual read.

**D9. One eventual read uses one replica.** *Added after review.* Outside a
transaction, Laravel replaces a lost connection and repeats only the last query,
possibly on another replica. Each read therefore runs in one transaction on one
named replica, or moves to the next server as a whole.

## Consistency rules

| Operation | Served by | Reason |
| --- | --- | --- |
| Token lookup | primary | Revocation must apply at once |
| Create, cancel, confirm | primary, locked | Changes stock or state |
| `GET /orders/{id}` | primary | Must be visible right after `POST` |
| `GET /orders` | replica | History; labelled as possibly stale |
| `GET /products`, `GET /products/{id}` | replica | Stock is advisory; create re-checks it under a lock |

All four reads accept `?consistency=strong` or `?consistency=eventual`.

Replica failure: the other replica answers. If neither can be reached, eventual
reads fall back to the primary and say so. Writes never depend on a replica,
and no replica is ever promoted.

*Added during implementation.* A frozen server accepts connections but never
answers, so a connect timeout does not catch it. At first, two frozen replicas
turned every eventual read into a `504` after 40 seconds. Replica connections
now have a one-second read timeout.

## Schema

```mermaid
erDiagram
    users ||--o{ orders : places
    users ||--o{ idempotency_keys : owns
    orders ||--|{ order_items : contains
    products ||--o{ order_items : "sold as"
    orders ||--|{ stock_movements : causes
    products ||--o{ stock_movements : "changes stock of"
    orders ||--o| idempotency_keys : "created under"

    users {
        bigint id PK
        varchar name
        varchar role "customer | staff"
        char api_token_hash UK "SHA-256"
    }
    products {
        bigint id PK
        varchar sku UK
        varchar name
        int price_cents "CHECK >= 0"
        int stock "CHECK >= 0"
    }
    orders {
        bigint id PK
        char public_id UK "ULID"
        bigint user_id FK
        varchar status "pending | confirmed | cancelled"
        bigint total_cents
        varchar trace_id
        datetime confirmed_at "set only when confirmed"
        datetime cancelled_at "set only when cancelled"
    }
    order_items {
        bigint id PK
        bigint order_id FK "UNIQUE with product_id"
        bigint product_id FK
        int quantity "CHECK > 0"
        int unit_price_cents
    }
    stock_movements {
        bigint id PK
        bigint order_id FK "UNIQUE with product_id, type"
        bigint product_id FK
        varchar type "reserve | release"
        int quantity "negative for reserve"
        varchar trace_id
    }
    idempotency_keys {
        bigint id PK
        bigint user_id FK "UNIQUE with key"
        varchar key "case-sensitive"
        char request_hash
        bigint order_id FK
        json response_body
    }
```

Status transitions: `pending -> confirmed` (staff) and `pending -> cancelled`
(owner or staff). Both targets are final.

## Acceptance criteria

All run over real HTTP against real MariaDB. Tests that inject a failure, or need
a zero lock timeout, run inside the test process against the same database.

| # | Criterion |
| --- | --- |
| A1 | 20 simultaneous orders for a product with 5 units: 5 x `201`, 15 x `409`, stock 0 |
| A2 | 20 simultaneous identical requests with one key: one order, one deduction, 20 identical bodies |
| A3 | Same key, different payload: rejected, nothing written. Same key, other caller: independent |
| A4 | One unavailable item, or an exception injected mid-transaction: no row and no stock change |
| A5 | 20 simultaneous cancels: one `200`, 19 x `409`, stock restored once |
| A6 | Simultaneous confirm and cancel: one winner, and stock matches the final status |
| A7 | A forced deadlock is retried and succeeds; permanent contention ends in `503` with nothing written |
| A8 | Replication paused: strong read sees the new order, eventual reads miss it and say so; after resuming, both replicas hold identical data |
| A9 | One replica stopped: the other serves. Both stopped or frozen: labelled primary fallback. Writes work throughout |
| A10 | Create, list, show, cancel, validation and authorization behave as documented |
| A11 | The suite, and its migrations, refuse to run against anything but the approved disposable database |

Concurrency tests must prove the requests overlapped: the test holds the
contended row lock until the server reports every request waiting on a lock,
then releases it.

## Plan

1. Compose stack: primary, two replicas, least-privilege users, health checks.
2. Schema, order logic, API.
3. Safety guard, then the test suites in the order of the criteria above.
4. Negative controls: remove a safeguard and confirm the matching test fails.
5. README, API examples and recorded results.
