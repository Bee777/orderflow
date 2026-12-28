# Review guide

The code, tests and documentation in this repository were written by an AI
assistant, Claude Code, on 28 December 2026, from a written specification. They
have not been reviewed by a person yet. This file says where to look, what went
wrong while building, and what is still weak.

## Where to look first

| Question | File |
| --- | --- |
| Is an order atomic and created once per key? | [PlaceOrder.php](../app/Orders/PlaceOrder.php) |
| Can stock go wrong? | [StockLedger.php](../app/Orders/StockLedger.php) |
| Can two status changes both win? | [ChangeOrderStatus.php](../app/Orders/ChangeOrderStatus.php) |
| Are retries bounded and safe? | [PrimaryTransaction.php](../app/Support/PrimaryTransaction.php) |
| Can a stale read pass as current? | [ReadRouter.php](../app/Reads/ReadRouter.php) |
| What does the database itself refuse? | [the migration](../database/migrations/2026_12_28_000000_create_orderflow_tables.php) |
| Can the tests hit a wrong database? | [DisposableDatabaseGuard.php](../tests/Support/DisposableDatabaseGuard.php) |
| Do the races really overlap? | [HttpClient.php](../tests/Support/HttpClient.php), `parallelBehind` |

## Changes, in order

Read each one with `git show <commit>`.

| Commit | What it does |
| --- | --- |
| `97fa493` | Design and acceptance criteria, before any code |
| `cabdabb` | Compose stack, replication, database accounts |
| `ca7f120` | Schema, order logic, API |
| `c4d4f88` | Guard and test suites |
| `6332e20` | **Fix:** frozen replicas |
| `4d0672f` | Full test runner and receipts |
| `70d9cfc` | **Fix:** lock order when creating orders |
| `0100c52` | Negative controls |

## Problems found while building

### In the application

1. **Frozen replicas caused `504`s** (`6332e20`). The connect timeout does not
   help when a server accepts the connection and never answers. With both
   replicas paused, every eventual read failed after 40 s, although the design
   promised a fallback to the primary. Found by pausing the containers by hand.
   It is now a test.
2. **Needless `503`s for duplicate requests** (`70d9cfc`). Claiming the key
   before locking products was correct, but caused 51 to 64 deadlocks when 20
   identical requests failed together. 3 to 6 clients got `503` instead of
   `409`. Evidence: [before-lock-order-fix.json](receipts/before-lock-order-fix.json).
3. **Missing tokens returned `500`.** Laravel tried to redirect to a login page
   that does not exist. Found on the first request and fixed before `ca7f120`.

### In the tests and scripts

4. **The race gate never opened.** InnoDB refreshes `INNODB_TRX` only after
   100 ms without a read. Polling every 10 ms showed zero waiting transactions
   forever. Fixed before `c4d4f88`.
5. **The first negative control proved nothing.** Removing only the stock lock
   did not oversell, because foreign-key locks and the affected-row check still
   caught it. The control now uses the usual "read, check, save" code, which
   does oversell.
6. **`bin/test` could hide a guard failure**, because `set -e` ignores failures
   inside `a && b`. It also exited 1 after success, because of its own cleanup.
   Both fixed before `4d0672f`.
7. **`bin/setup` failed on a fresh clone**, because git does not keep the empty
   `docker/env` directory. Found by testing a clone.

## Questions worth asking in review

- Is `409` right for repeating a cancel, or should it return `200`?
- Is falling back to the primary right when all replicas are down? It keeps
  reads working but moves their load to the primary.
- A replay returns the original response, even if the order was cancelled
  since. Is that what clients expect?
- Five attempts without a pause between them: enough for the expected load?

Known limitations are listed in the [README](../README.md#limitations).

## Receipts

- [Final run](receipts/run-20261228T145429Z-ee7d07) on commit `0100c52`. Later
  commits change only `bin/setup` and documentation.
- [Negative controls](receipts/negative-20261228T145505Z-d4dfa8) on the same
  commit. The failing output in there is intended.
