# Review guide

The code, tests and documentation in this repository were written by an AI
assistant, Claude Code, on 28 December 2026, from a written specification.
OpenAI Codex then reviewed them, and Claude Code fixed the findings. The owner
reviewed the key files on 29 December 2026 and accepted them. This file says
where to look, what went wrong while building, what the reviews found and
decided, and what is still weak.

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
| `5c3b7fb` | **Review fix:** strict JSON input |
| `b7ca395` | **Review fix:** one eventual read, one replica |
| `51e8bbe` | **Review fix:** guard, overlap gate and stronger race assertions |
| `b0d7fe7` | **Review fix:** test runners |
| `49b7e23` | **Follow-up fix:** problems found in the fixes above |
| `1d98800` | Test for the log fix |
| `f198db2` | **Third-round fix:** test scripts |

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

## What the Codex review found

Codex reviewed commit `d7d35a6` read-only, in two parts. It found no way to
oversell a valid order. Every finding below was reproduced or confirmed in the
code before it was fixed. The application fixes started with a failing test.

### Application

| Severity | Finding | Now |
| --- | --- | --- |
| High | `1.9999999999999998` and `true` passed as integers and were cut to 1. A fractional product id could overwrite another line of the order | Only JSON integers are accepted |
| Medium | A malformed body still created an order if the URL contained valid items | Only the body is read |
| Medium | Losing a replica mid-read could return an order without its items | One read, one replica |
| Medium | A bad cursor gave a `500`, or silently restarted at page one | `422` |
| Medium | A failed diagnostics query could break a read that had succeeded | Diagnostics never fail a request |
| Low | A misconfigured replica was reported or hidden depending on random order | Always reported |
| Low | Huge product ids gave a `500` | `404` |
| Low | Some errors, including nginx's own, were not in the documented format | All JSON |
| Low | Query logs did not say which transaction attempt they came from | Attempts are numbered. Logging is still immediate, which is deliberate |
| Low | `replication-status` could say "caught up" just after the primary moved on | The primary is read last |

### Tests and scripts

| Severity | Finding | Now |
| --- | --- | --- |
| High | Another PHPUnit configuration could skip the safety guard | Checked on every connection and request |
| High | `bin/test` ran migrations before approval, and exported variables could override its settings | Approval first, clean environment |
| High | The guard could check a different port or configuration than Laravel used | Fixed port, cached configuration refused |
| High | An unreachable replica was accepted in every suite | Only in the outage tests |
| High | A negative control accepted any failure, even a misspelled test name | One named test with one expected symptom, after a passing baseline |
| Medium | The overlap gate counted unrelated transactions, and a race could finish without waiting at all | Only waiters behind the lock count, and none is an error |
| Medium | Cleanup could leave replication stopped or patched code running | Verified, and reported as a failure |
| Medium | Dev and test shared image names | One name per project |
| Medium | Race tests checked totals, not whether the right request won | Every response is tied to its request |
| Medium | A rollback check could miss a movement stored under another trace ID | Counted by order |
| Medium | The lag receipt could name the wrong replica | Recorded per response |
| Low | The pagination test passed without pagination, some documentation overstated the evidence, and `bin/setup` could write empty secrets | Fixed |

Codex also listed behaviour without a test. New tests cover a replay after the
last unit is sold, `503` for cancel and confirm, a retry after partial work,
token revocation during lag, creates racing cancels, and read-only replicas
after a restart.

### Follow-up

Codex then reviewed the fixes themselves and reported nine more points, some of
them caused by the fixes. All were accepted:

- `?cursor[]=x` crashed the new cursor check. It is now a `422`.
- The warning about an unreachable replica could contain query values. It now
  holds only the connection name and the error code.
- An exported `suites` variable could silently skip the outage tests, and two
  runs could take the same lock.
- `bin/negative-controls` still migrated before approval, and exported test
  credentials could reach a new dev database.
- Laravel's own connection was not approved in tests that boot Laravel.
- `bin/setup` was unsafe when run twice at once, and one lag assertion could
  still name the wrong replica.

The first test for the log problem passed on the old code too, so it proved
nothing. It was replaced by one that fails there (`1d98800`).

### Third round

Codex reviewed those two commits as well. It found no further defects in the
application and three small ones in the scripts, fixed in `f198db2`:

- The run lock covered one checkout, but every checkout uses the same
  `orderflow-test` project. The lock is now shared by the whole machine.
- `bin/setup` reported success on a disk without hard links, although it had
  created nothing.
- `bin/negative-controls` left a temporary folder behind when approval failed.

Each was shown to fail before the fix and pass after it. `f198db2` itself changes
only three scripts and was not part of that round.

### Final review

An independent review of `8ebbec6` left two findings, both fixed:

- The README said a `409` for a repeated cancel tells a client whether its own
  request restored the stock. It does not, if the first response was lost. The
  README now says so and tells the client to fetch the order.
- `bin/setup` left a partial credential file behind when `openssl` or a write
  failed. It now removes the file on every exit. `tests/setup-check.sh` fails on
  the old script and is part of `bin/test`.

## What the owner decided

These questions were open until the owner's review. None of the answers needed a
code change.

| Question | Decision |
| --- | --- |
| Should repeating a cancel return `409` or `200`? | Keep `409`. The request cannot be processed, and this is a business rule. It does not say which request restored the stock, so a client that lost a response should fetch the order |
| Should reads fall back to the primary when all replicas are down? | Yes. It keeps reads working, at the cost of more load on the primary |
| Should a replay return the original response, even if the order was cancelled since? | Yes. `Idempotency-Replayed: true` tells the client that the request is a duplicate. It can then read the order to see its current status before going on |
| Are five attempts without a pause enough? | Yes, for this project. Limits for a larger system belong in the API gateway and the application together |

Ideas for a much larger system, not built here: limit how many reads may fall
back to the primary, and put a queue in front of order creation, so that the
customer is told the order is waiting to be processed.

Known limitations are listed in the [README](../README.md#limitations).

## Receipts

- [Final run](receipts/run-20261228T154702Z-265a34) on commit `f198db2`. Later commits change
  documentation, `bin/setup` and its check, but not the application or its
  PHPUnit tests.
- [Negative controls](receipts/negative-20261228T154752Z-f47749) on the same commit. The failing output in
  there is intended.
- Receipts of the version Codex first reviewed are in the Git history, under
  commit `d7d35a6`.
