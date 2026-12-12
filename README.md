# Hirale Async Index

Asynchronous core index event and full reindex orchestration for OpenMage and
Maho.

The module keeps `index_event` and `index_process_event` as the durable source
of truth, then dispatches a message to wake a background worker. Handlers are
at least once, so the DB-backed pending event state is always used to decide
what work remains.

## Queue backend

There is no shared queue package any more. The module picks a backend at
runtime, in this order:

| Platform | Backend | Package to install |
| --- | --- | --- |
| Maho with the core `Maho_Queue` module | `\Maho\Queue\QueueManager` | none — it ships with the platform |
| OpenMage | `\Hirale\Queue\Bus` | [`hirale/queue`](https://github.com/hirale/queue) `^3.0` |
| Neither | — | async indexing stays off, core indexing is untouched |

`Maho_Queue` wins whenever it is present and enabled, even on a store that also
has `hirale/queue` installed.

> **2.0.0 is a breaking change.**
>
> - `hirale/queue` moved from `require` to `suggest`. OpenMage installs that
>   upgrade from 1.x must require it explicitly, or async indexing silently
>   turns itself off.
> - Four settings were removed because nothing read them: *Full Reindex Max
>   Runtime Seconds*, *Max Attempts*, *Retry Delay Seconds* and *Coalesce TTL
>   Seconds*. Retry behaviour has always come from the queue backend
>   (`system/queue/*` on Maho, the Hirale Queue section on OpenMage). Values
>   already saved under those paths are ignored; nothing needs to be migrated.

> **2.3.0** runs on Maho core that has native return types on
> `Mage_Index_Model_Indexer::indexEvents()` and
> `Mage_Index_Model_Process::reindexEverything()`, and that creates the
> `Varien_*` class aliases only when `MAHO_ENABLE_VARIEN_ALIASES=1` (Maho
> `main` since core commit `b09932b6b`). On that core, 2.2.0 and earlier fail:
> the index rewrites do not load, and a fresh install stops in the setup
> script. 2.3.0 also stops the parallel lanes of `index:reindex:all` from
> deadlocking (MySQL error 1213) when they schedule full reindex runs.

## Install

**Maho** (with core `Maho_Queue`):

```bash
composer require hirale/openmage-async-index
composer dump-autoload
```

`composer dump-autoload` is required: it compiles the
`#[\Maho\Config\MessageHandler]` attributes into
`vendor/composer/maho_attributes.php`. Without it the messages have no
registered handler, and the queue refuses to decode them.

**OpenMage** (20.17+, PHP 8.3+) — one-time tweaks first; details in the
[hirale/queue README](https://github.com/hirale/queue#openmage-one-time-composer-adjustments):

```bash
composer config platform.php 8.3
composer config allow-plugins.hirale/magento-module-installer true
composer require hirale/magento-module-installer hirale/queue hirale/openmage-async-index
```

For local development, add a path repository next to the application:

```json
{
    "repositories": [
        {
            "name": "openmage-async-index",
            "type": "path",
            "url": "../openmage-async-index",
            "options": {
                "symlink": true
            }
        }
    ]
}
```

## Queues and worker pools

On Maho, drain messages ride an `index_drain` queue and full reindex batches an
`indexer`-style `full_reindex` queue. Neither uses core's shared `default`
queue: no module may reroute that one, so a host could never move drain onto a
pool of its own. `config.xml` leaves `index_drain` unrouted, which means the
catch-all (`slow`) pool consumes it — the same place it went before.

The catch-all pool is on-demand: it exits after 60 seconds idle and the
watchdog cron restarts it once a minute, so a drain can wait up to about a
minute on a quiet store. It is also where `full_reindex` batches run, one at a
time, and a single global batch can take many minutes; a drain queued behind
one waits for it to finish. If either matters, route the queue from your own
`config.xml` or `app/etc/local.xml`:

```xml
<global>
    <queue>
        <routing>
            <index_drain>fast</index_drain>
        </routing>
    </queue>
</global>
```

`fast` is resident, but it is core's tier for work a human is waiting on, and a
drain can run for up to `max_runtime_seconds`. Declaring a resident pool of your
own and routing `index_drain` to it keeps checkout mail out of the way:

```xml
<pools>
    <index><sort_order>15</sort_order></index>
</pools>
```

A custom name in `Hirale > Async Index > Full reindex queue` is used verbatim on
both platforms. On OpenMage it maps onto a `hirale/queue` transport, which has
to exist in that module's own configuration; leaving it empty uses the routing
in `hirale/queue`'s `config.xml`.

### Deduplication (Maho only)

`hirale/queue` v3 has no dispatch-time dedup, so on OpenMage every dispatch
inserts a job.

- Drain messages carry a shared key, so a drain that is already pending or
  processing suppresses further ones.
- Full reindex batches carry a key per run, so the once-a-minute reconciler and
  the batch chain cannot pile up dozens of messages for the same run — while
  runs still never suppress each other.
- A message a handler dispatches to continue its own chain keeps the key but
  skips the check, otherwise its own in-flight row would swallow the rest.
- The reconciler's drain carries **no** key at all. It is the recovery path for
  a worker killed mid-drain, whose row stays `processing` for the five minutes
  the queue takes to call the claim abandoned; an enforced key would suppress
  the very dispatch meant to get indexing moving again. Its schedule is the
  rate limit. This makes the reconciler cron the only crash-recovery mechanism
  there is — disabling it disables recovery.

## Cache invalidation

Core purges a saved record's cache tags **before** the index is rebuilt: both
happen in `afterCommitCallback()`, and `cleanModelCache()` plus
`catalog_product_save_commit_after` run first, with `processEntityAction()`
after them. Synchronously that is harmless — the index is rebuilt in the same
request. Asynchronously it is not: a page rendered between the purge and the
drain caches the *stale* index, and nothing purges it again. Neither
`Mage_Index` nor the catalog indexers invalidate anything of their own.

So the module announces what it touched, once per drain and once per
full-reindex batch:

```php
#[\Maho\Config\Observer('hirale_asyncindex_reindex_after')]   // Maho
public function purgeReindexed(\Maho\Event\Observer $observer): void
{
    $event = $observer->getEvent();
    if ($event->getFull()) {
        $this->purgeEverything();
        return;
    }

    foreach ($event->getEntities() as $entity => $ids) {
        // An empty list means every record of that entity.
        $ids === [] ? $this->purgeEntity($entity) : $this->purgeIds($entity, $ids);
    }
}
```

On OpenMage the parameter type is `Varien_Event_Observer`, and you bind it in
`config.xml` under
`<global><events><hirale_asyncindex_reindex_after>` instead. The payload is the
same on both:

| Key | Meaning |
| --- | --- |
| `source` | `drain` or `full_reindex` |
| `full` | everything was rebuilt; `entities` says nothing about scope |
| `entities` | entity name (`catalog_product`, …) to touched ids; an **empty list means every record of that entity** |
| `indexer_code` | the indexer for a full-reindex batch, `null` for a drain |

Ids are deliberately generous. Core swallows an indexer's exception and marks
the event failed rather than reporting it, so an id means "this record was
handed to its indexer", not "this record is certainly fresh". Invalidating one
record too many is cheap; missing one is the bug this exists to fix.

An id list longer than *Invalidation Entity Limit* (500) is reported as the
entity types wholesale instead — past that point, carrying and acting on the
list costs more than invalidating the type.

**Never save a model from this observer.** The event is dispatched after the
index lock is released and outside the drain context, so a save would not
deadlock — it would queue another drain, which announces again, which saves
again. Invalidate, log, enqueue your own work; do not write.

An observer that throws is caught and logged. Letting it escape would fail the
message, and the whole batch would be reindexed on the retry.

If you have no cache of your own, turn on *Clean Cache After Reindex*. It
invalidates `catalog_product` / `catalog_category` tags through
`Mage::app()->cleanCache()`, which also fires core's `application_clean_cache`.
It is off by default because the event is the better extension point.

Those two are the only tags the fallback knows, because they are the only ones
core models carry. Other entities — `cataloginventory_stock_item`,
`catalog_product_attribute`, `core_store` — still appear in the event payload
in full; invalidating whatever you derive from them is the host's job.

## Operations

```bash
./maho hirale:asyncindex:runs                 # active full-reindex runs
./maho hirale:asyncindex:cancel <run_id>      # cooperative cancel, after the current batch
./maho hirale:asyncindex:events               # index events an indexer failed on
./maho hirale:asyncindex:events --prune-done  # also drop leftover completed rows
```

**These three commands are Maho only.** They are registered through
`lib/MahoCLI/Commands/`, which OpenMage has no equivalent of. On OpenMage, read
the same state from the database — failed events are
`index_process_event.status = 'error'` joined to `index_process` for the indexer
code, and full-reindex runs live in `hirale_asyncindex_full_run` — or from the
admin, where the index grid shows which indexers need attention.

### Long full-reindex batches

A full reindex of a product-backed indexer is split into batches of *Full
Reindex Batch Size*. The rest — `catalog_url`, `catalog_category_flat`,
`catalog_category_product` — rebuild in one piece: core exposes no checkpoint
inside `reindexAll()`, so one batch is one message, however long it takes.

A product-backed indexer is only split when its resource model can reindex by id
(`reindexProductIds()`, `reindexEntities()` or `reindexProducts()`). Without one,
core's `reindexEntity()` processes a mass-action event it never registered, the
indexer finds nothing on it, and the batch silently does nothing. On Maho that
is `catalogsearch_fulltext` and `catalog_product_attribute`, so those two rebuild
in one piece as well. A run an earlier version queued as product batches is
rebuilt in one piece when it executes.

Each backend eventually decides a worker has died holding that message:

| Backend | After | What happens |
| --- | --- | --- |
| Maho `Maho_Queue` | 300s (`DbTransport::ABANDONED_AFTER_SECONDS`) | Reported abandoned in the admin. Nothing redelivers it; an operator may re-queue it by hand. |
| OpenMage `hirale/queue` | 3600s (the Symfony Redis transport's `redeliver_timeout`) | Another consumer claims and redelivers it, so the batch can start a second time. |

**Re-running is harmless.** A batch whose run already finished is skipped, and
while one is still going the index lock makes a second wait rather than run
alongside it. The cost is wasted work, not a corrupted index. (On several
servers, set `<global><lock><backend>db</backend></lock></global>` — the default
file lock is machine-local and cannot serialise across hosts.)

Every batch logs its duration to `var/log/asyncindex.log`, and one that runs
past *claim timeout minus 60 seconds* logs a forced warning naming the indexer,
the elapsed time and the catalog size. For reference, `catalog_url` took **75s**
over 3,220 products and 61,893 rewrites on one store, so a catalog several times
that size will cross Maho's 300s.

On Maho the fix is `ext-pcntl`: `Maho_Queue`'s worker refreshes its claim every
few seconds through a `pcntl_alarm`, and without the extension it cannot — the
usual php-fpm images do not ship it, and `queue:work` says so at startup. With
it, a long batch stops being reported at all. Note that the refresh is skipped
while a handler holds a transaction, so it shortens the exposure rather than
removing it.

### Failed events are not retried

Core catches an indexer's exception, marks the event failed and returns
normally — it never reports the failure to its caller. The drain then only ever
selects events marked *new*, so a failed one is never looked at again: not
retried, not counted as pending, and invisible in the admin. The index silently
drifts.

`hirale:asyncindex:events` is that missing view, and a drain that leaves
failures behind writes a warning to `var/log/asyncindex.log` — forced, so it
appears even on a store with `dev/log/active` off, since there is no other
channel for it. To clear them, reindex the affected indexer.

There is deliberately no automatic retry. An event fails because its indexer
threw, and the input that made it throw is stored in the event row — retrying on
a schedule re-runs the same failure forever, burning a worker each time. A retry
worth having needs an attempt counter and a give-up state on a table this module
does not own. Until then, failing loudly beats failing in a loop.

`--prune-done` exists for one migration: full reindex runs before 2.0.0 marked
their event rows done instead of deleting them, and nothing ever removed a done
row. New runs delete as they go, and this clears what the old ones left. It
deletes in batches of `--prune-batch` (5000), each its own transaction, so a
store carrying a large backlog is not cleared under one long-held lock.

## Runtime

Enable `Hirale > Async Index` only after the queue backend is configured and
working. When async index is disabled, core indexing behaves as it did before.

When enabled, the module switches manual index processes to `real_time` so the
platform records index events. The mode each process had at the moment it was
taken over is stored, and handed back when async index is disabled.

An indexer you switch back to manual while async index is running is taken over
again on the next reconciler tick — `real_time` is what makes events land in the
first place. The takeover is logged to `var/log/asyncindex.log`, so a change
that does not stick is distinguishable from a bug. Turn async index off first if
you want an indexer to stay manual.

Turning *Restore Modes on Disable* off leaves the indexers on `real_time` and
keeps the stored modes, so a later re-enable still knows what to hand back.

The queue job only wakes the runner. The runner scans pending index events and
`require_reindex` processes from the database, processes them in batches, and
publishes continuation jobs while work remains.

Full reindex runs are also queued. Product-backed indexers are split into
product ID batches. Indexers that cannot be safely split by product still run
through the same async full reindex coordinator as a global batch unit, so admin
and CLI calls do not perform the heavy full reindex inside the request process
while async index is enabled.

### Drains during a full reindex

A drain leaves alone only what an active run (queued or running) is
rebuilding: the run's own indexer and the dependencies core's
`reindexEverything()` rebuilds ahead of it, since `reindexAll()` throws on a
process someone else has locked. Every other indexer keeps draining, and so do
indexers that depend on the one being rebuilt. Drains and full batches take
separate locks; a batch that finds one of its processes locked by a drain
retries 15 seconds later instead of failing the run.

The events held back are picked up when the run ends — succeeded, canceled or
failed — by a drain the run queues itself. That drain carries no dedupe key: one
already in flight may have decided to skip the process before the run ended. The
reconciler also keeps dispatching drains while a run is active.

Before 2.2.0, any active run made every drain step aside until the reconciler's
next tick after the run, so a rebuild of `catalog_category_product` held back
stock, price and catalog updates for its whole length.
