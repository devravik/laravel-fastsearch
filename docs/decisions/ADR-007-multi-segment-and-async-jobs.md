# ADR-007: Searchable Multi-Segment Publication & Asynchronous Lifecycle Jobs

- **Status**: Proposed (`M19`)
- **Date**: 2027-01-01
- **Relates to**: [ADR-003](ADR-003-index-storage-format.md), `FS-143`–`FS-147`

## Context

In the `FS-130` 10,000,000-record benchmark (`benchmarks/results/fs130_10m.json`), `indexBatch` ingestion completed in **179.4 seconds** (`55,737 docs/s`), while `commit()` took **557.0 seconds** (`75.6%` of total runtime). Two structural issues arise at scale:

1. **Synchronous full-corpus merge on every commit**: `StreamingBuilder.finalize()` merges every `.fsr` run into a single monolithic `FSS1` segment before `commit()` returns, causing write amplification on incremental updates and forcing multi-minute `commit()` / `compact()` calls.
2. **Socket timeout ambiguity**: When a long-running `commit`, `rebuild`, or `compact` exceeds the PHP `SocketConnection` read timeout, the caller receives an `EngineUnavailableException` and cannot determine whether the background operation succeeded, failed, or is still running.

## Decision

1. **Asynchronous Lifecycle Job Protocol (`FS-146`, `FS-147`)**:
   - Long-running maintenance operations (`compact`, and optional async `commit`) return a structured `job_id` immediately when `async: true` is requested, and execute on the daemon's writer worker.
   - A `job_status` opcode (`{"op": "job_status", "index": "...", "job_id": "..."}`) reports deterministic state (`queued`, `running`, `succeeded`, `failed`, plus `error_code`, `error_message`, `elapsed_ms`, and `generation`).
   - Bounded in-memory job history (`MAX_TRACKED_JOBS = 128`, FIFO eviction of completed jobs) prevents unbounded memory growth.
   - PHP `SocketEngine::compactAsync()` / `jobStatus()` / `waitForJob()` allows callers to survive transient socket timeouts without losing visibility into operation outcomes.

2. **Multi-Segment Publication & Tiered Compaction (`FS-144`, `FS-145`)**:
   - Before replacing the single-segment merge strategy, profile the `557.0 s` 10M commit breakdown (run flush vs k-way merge vs CRC32C readback vs `fsync`).
   - Incremental writes publish bounded L0 segments referenced by an atomic `manifest.json` segment list (with tombstone bitsets), while tiered background compaction merges small segments asynchronously without blocking readers or forcing full-corpus rewrites on every commit.

## Consequences

- Callers never mistake a PHP read timeout for a failed compaction or rebuild.
- `JobRegistry` is bounded in-memory (`MAX_TRACKED_JOBS = 128`); after a daemon restart, `job_status` returns `JOB_NOT_FOUND` for pre-restart `job_id`s, while committed generations remain durably persisted in `manifest.json` (`FS-146`/`FS-147`).
- Existing synchronous `commit` and `compact` contracts remain backward-compatible (`async` is opt-in or surfaced via dedicated helpers).
- Multi-segment search must preserve exact global `total_candidates`, deduplicated `external_id`s (newest generation wins), and tenant/filter semantics.
