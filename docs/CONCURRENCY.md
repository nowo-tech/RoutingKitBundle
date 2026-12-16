# Concurrency (REQ-RUNTIME-003)

How RoutingKit stays correct when two operators, two workers or a request and a Messenger consumer write the same
data at the same time.

## Table of contents

- [Storage model](#storage-model)
- [Write paths](#write-paths)
- [Conflict codes](#conflict-codes)
- [Host options](#host-options)
- [Host storages](#host-storages)
- [Multi-server deployments](#multi-server-deployments)
- [Worker mode](#worker-mode)
- [Residual risks](#residual-risks)
- [Tests](#tests)

## Storage model

The default stores are JSON files, not a database. They are `FilesystemRoutePathStorage` (`storage.paths_file`) and
`FilesystemUrlRedirectStorage` (`url_redirects.file`). Both work the same way:

- **Every write** takes an exclusive `flock()` on `{file}.lock`. It reads the file, re-checks the uniqueness rule and
  writes a temporary file, then renames it over the store. The rename is atomic, so a reader never sees a torn file.
- **Reads** take a shared lock. Readers do not block each other.
- **Uniqueness** is checked under the exclusive lock, never only before it:
  - one path per route + locale;
  - one redirect per source path.

  A losing writer gets a `RuntimeException` ("already exists"). The panel shows it as a form error.
- **Lock waits are bounded** (since this release). The lock is tried without blocking, again and again with a short
  growing pause (1 ms up to 50 ms), until `storage.lock_timeout` runs out (default 5 s). Then the store throws
  `StorageLockTimeoutException`. Nothing was read or written by that call. Before, the wait had no limit, so a stuck
  holder could hang every worker.
- **Corrupt JSON fails closed.** The next save does not wipe the file.

There is no database transaction and no Doctrine EntityManager. Rules 1–3 of REQ-RUNTIME-003 (transaction runner,
host EntityManager, nested transactions) do not apply to the default stores.

## Write paths

| Path | Atomic unit | Control (rule 4) | Conflict answer (rule 6) |
|---|---|---|---|
| Panel: create / edit a path (`RoutePathManager::save`) | One `save()` under the exclusive lock | Route + locale re-checked under the lock | 409 `CONFLICT_001` |
| Panel: delete a path (`RoutePathManager::delete`) | One `delete()` | Delete by id; deleting a missing id is a no-op | 409 `CONFLICT_001` |
| Panel: import, replace all (`RoutePathManager::import(..., true)`) | One `replaceAll()` | Duplicates in the payload refused under the lock | 409 `CONFLICT_001` |
| Panel: import, merge (`RoutePathManager::import(..., false)`) | One `save()` per row: **not atomic as a whole** | Each row re-checked under the lock | 409 `CONFLICT_002` once a row was saved, else `CONFLICT_001` |
| Panel: create / edit a redirect (`UrlRedirectManager::save`) | One `save()` | Source path re-checked under the lock; a losing writer gets a field error | 409 `CONFLICT_001` |
| Panel: delete a redirect (`UrlRedirectManager::delete`) | One `delete()` | Delete by id | 409 `CONFLICT_001` |
| Panel: list, form and preview pages (reads) | Shared lock | None needed | 409 `CONFLICT_001` |
| Redirect hit, synchronous (`UrlRedirectMatcher::flushHits`, at `kernel.terminate`) | One `recordHit()` | `hits + 1` under the exclusive lock: no lost increment | None: the response is already sent; a failed hit is logged and dropped |
| Redirect hit, Messenger (`RecordRedirectHitHandler`) | One `recordHit()` | As above | The failure propagates, so Messenger retries the message. Not idempotent (statistics only) |
| Host routes: redirect matching, canonical redirects, route loading (reads) | Shared lock | None needed | Never answered by the bundle (see below) |

Events (`RoutePathDefinitionChangedEvent`, `UrlRedirectChangedEvent` and the deprecated `RoutePathsChangedEvent`) are
dispatched after the store write has returned. The cache is invalidated after the write too.

## Conflict codes

A `StorageLockTimeoutException` (or any `Nowo\TransactionContract\TransientStorageFailure`, see
[Host storages](#host-storages)) reaching the kernel on one of the **bundle's own admin routes** is answered by
`ConcurrencyConflictSubscriber`:

| Situation | Status | `X-Conflict-Code` | `Retry-After` |
|---|---|---|---|
| Nothing was written in this request | 409 (or `conflict_response.status`) | `CONFLICT_001` | `conflict_response.retry_after` (default 1), or the failure's larger hint |
| The request already wrote something | 409 (or `conflict_response.status`) | `CONFLICT_002` | none: reload, do not repeat |

- **What "already wrote" means.**
  - A filesystem store wrote since the main request started. `StorageWriteLedger` is a monotonic counter; a mark is
    taken at the main `kernel.request` and read back from the main request (also when a bundle controller runs in a
    sub-request) at `kernel.exception`. Redirect hit counts are statistics and are not
    counted, so a leftover hit flushed at the start of a request never turns its conflict into `CONFLICT_002`.
  - Or, when the host runs nowo-tech/transaction-doctrine ≥ 1.6 with `commit_detection`, its request `CommitMark` saw
    a database commit. This covers the host's own writes earlier in the request.
- **How the answer is rendered.** It is an `HttpException`, so the host's error page renders it, in HTML or JSON. The
  headers come along: `X-Conflict-Code`, `Retry-After` for 001, and `Cache-Control: no-store`.
  - The message is generic. The lock path stays in the exception's `lockPath` property, for the logs only.
  - The header only ever carries `CONFLICT_001` or `CONFLICT_002`.
- **Only the bundle's routes are answered.** The subscriber checks that `_controller` belongs to
  `Nowo\RoutingKitBundle\Controller\`. On host routes the exception is left alone. The bundle's own host-route readers
  already fail open:
  - the redirect matcher logs and serves no redirect;
  - the canonical redirect subscriber logs and skips.
- **What is not a conflict.**
  - A duplicate route + locale or source path. It stays a form error (domain refusal).
  - I/O failures: unwritable directory, corrupt JSON, a lock that fails for another reason than "would block".
  - These are never mapped to `CONFLICT_*`.

## Host options

```yaml
nowo_routing_kit:
    storage:
        lock_timeout: 5.0        # seconds a read or write waits for {file}.lock; 0 = try once (max 60)
    conflict_response:
        status: 409              # or 503
        retry_after: 1           # seconds, sent with CONFLICT_001 only
```

`storage.lock_timeout` applies to both JSON stores (paths and `url_redirects`).

## Host storages

`storage.path_storage` and `url_redirects.storage` replace the JSON files, for example with a Doctrine repository.
Such a store owns its own concurrency. To get the same answers:

- Throw `Nowo\TransactionContract\TransientStorageFailure` (nowo-tech/transaction-contract) for a deadlock, a lock-wait
  timeout or a serialization failure. Never throw it for a unique violation or a lost connection. The admin routes then
  answer 409 + `X-Conflict-Code`, with the `Retry-After` hint you pass.
- Call `StorageWriteLedger::record()` after each commit, or run transaction-doctrine's commit detection. A later
  conflict in the same request then answers `CONFLICT_002`.
- Keep "one row per route + locale" and "one redirect per source" with a unique key. Turn the violation into the
  `RuntimeException` the interfaces document.

## Multi-server deployments

`flock()` is advisory and local to one kernel:

- **Several hosts** (several app servers, or containers on different nodes) that share the JSON files do **not**
  exclude each other. Two of them can read the same file and both rename their copy, and one update is lost.
- **Network filesystems.** Most of them either ignore `flock()` or emulate it unreliably: NFS (depending on version and
  mount options), SMB/CIFS, many FUSE mounts, and object-storage mounts. `rename()` may also not be atomic there.
- **Several workers or containers on one host,** sharing a local volume, are safe.

On more than one server, use the Doctrine backend (`storage.backend: doctrine`, since 1.21.0) or a host storage
backed by your database (`storage.path_storage`, `url_redirects.storage`), and a shared version marker
(`storage.version_marker.adapter: doctrine` or `cache`). The default marker is a file in `kernel.cache_dir`, which only
reaches the workers of one host.

The Doctrine backend never touches the host's entity manager: plain DBAL statements, every write in one transaction of
transaction-doctrine's runner (`DoctrineTransactionRunner::forConnection()`). Per write:

| Write | Control | Conflict answer |
| --- | --- | --- |
| Path / redirect save with a version | conditional `UPDATE … WHERE id = ? AND version = ?` | stale: `StaleVersionException`, 409 `CONFLICT_001` |
| Path / redirect save without a version | unique (route_name, locale) / unique source_path, checked then caught | duplicate: form error, never a conflict |
| Path import (replace all) | one transaction: delete + inserts | lock conflict: 409 `CONFLICT_001` |
| Redirect hit | atomic `hits = hits + 1` (the version does not move) | logged, never a 500 |
| Path / redirect delete | `DELETE … WHERE id = ?`, **not version-checked**: a delete removes the row whatever its version (an edit saved meanwhile is deleted too) | none |
| Version marker publish | one upsert statement (`ON CONFLICT DO UPDATE` / `ON DUPLICATE KEY UPDATE`; elsewhere UPDATE then INSERT in a savepoint) | lock conflict: TransientStorageFailure |
| Copy to the database | one transaction for every row; markers published after the commit | lock conflict: the command fails, nothing copied |
| `--create-tables` | `CREATE TABLE` per missing table; "already exists" from a concurrent run counts as present | none |

Keys (route names, locales, source paths) use a binary collation on MySQL / MariaDB and are re-checked in PHP.

## Worker mode

FrankenPHP worker mode with kernel reset off is covered:

- `StorageWriteLedger` only grows, and is only read by difference against a mark kept on the request. It needs no
  reset.
- `ConcurrencyConflictSubscriber` and `FileLock` hold no state.
- The lock handle is released in a `finally`, also when the callback throws, so a failed request never leaves the lock
  held for the next request of the worker.

## Residual risks

- **Merge import is not atomic.** A merge import (`replace_all` off) saves row by row. If the lock times out half way,
  the rows already saved stay saved, and the route cache is still invalidated so they go live. The answer is
  `CONFLICT_002`: reload the list before importing again. Use
  "replace all" for an all-or-nothing import.
- **Synchronous hits may be dropped.** A synchronous redirect hit that meets a held lock after the response is logged
  (`Redirect hit not recorded`) and dropped. Hit counts are statistics. Use `url_redirects.hits.message_bus` to get
  retries, or turn hits off on very hot legacy URLs.
- **Messenger may count a hit twice.** A redelivered hit message counts again (no idempotency key; statistics only).
- **Read timeouts on host routes.** On host routes, a read that times out raises `StorageLockTimeoutException`
  wherever the caller does not catch it, for example `PublicPathResolver` from Twig. The host's error handling decides
  the answer. Before this release such a read waited without limit.
- **Busy sites without a cache pool.** Lock waits poll: on a busy site with `url_redirects.cache_pool` or
  `redirects.canonical_cache_pool` set to `null`, every request reads the store under a shared lock. A save, or a
  synchronous hit, may then not find a free moment before `storage.lock_timeout` and time out. Keep a cache pool
  configured on busy sites (the default is `cache.app`).
- **No cross-host locking.** See [Multi-server deployments](#multi-server-deployments).

## Tests

- `tests/Unit/Storage/FileLockTest.php`:
  - a held lock times out after the deadline, and not before;
  - a zero timeout tries once;
  - shared locks do not exclude each other but do exclude writers;
  - a lock held by **another process** is taken as soon as it is released.
- `tests/Unit/Storage/Filesystem*StorageTest.php`: every read and write meets a held lock with a timeout, leaves the
  file byte-identical, and counts only real writes in the ledger.
- `tests/Integration/Concurrency/FilesystemStoreRaceTest.php`: four separate PHP processes race on one store.
  - 100 concurrent hit increments are all kept.
  - 40 concurrent inserts are all kept.
  - Exactly one writer wins the same source path, and the same route + locale.
- `tests/Integration/Concurrency/StorageLockConflictKernelTest.php`, through a real kernel:
  - a held lock answers 409 + `CONFLICT_001` + `Retry-After` on the panel form and the list, and writes nothing;
  - a host route is still served;
  - a write followed by a conflict in the same request answers `CONFLICT_002` without `Retry-After`;
  - `conflict_response.status: 503` is honoured.
- `tests/Unit/EventSubscriber/ConcurrencyConflictSubscriberTest.php`: the mapping rules, including host routes, domain
  refusals and I/O errors left alone, transaction-doctrine's mark, and a cyclic exception chain.
- `tests/Integration/Redirect/UrlRedirectPanelRaceKernelTest.php`: two operators race for the same source path, and the
  loser gets a field error, not a 500.
- `tests/Integration/SharedStorage/RoutePathsSharedStorageTest.php` (since 1.21.0): two kernels with their own cache
  directories share the Doctrine backend, each kept alive without the services resetter:
  - `testEditIsVisibleToAnotherKernel`: a panel edit on one kernel is served by the other on its next request;
  - `testRedirectIsVisibleToAnotherKernel`: a redirect created on one kernel is applied by the other;
  - `testStaleEditAnswersConflict`: two editors of the same path (and redirect) on two kernels; the second save
    answers 409 `CONFLICT_001` + `Retry-After` and the first edit stands.
- `tests/Integration/Doctrine/*`: the Doctrine storages, version marker and copy command
  (`CopyStorageToDatabaseCommandTest::testCopyIsIdempotent`); the "Databases" CI job runs them on MySQL 8.4 (DBAL 3
  and 4), MariaDB 11.4 and PostgreSQL 16.
