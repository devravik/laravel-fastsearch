# Streaming Index Builder & External Merge Architecture (`M12`)

> Status: Architecture & format specification (`FS-094.2`, `FS-094.3`, `FS-095`, `FS-096`). Baseline memory profile recorded in [`docs/performance.md`](performance.md).

## Problem Statement (`FS-094.1` Baseline)

Measured on the local Linux x86-64 host (`100,000` documents, identical `dev` and `release` builds):

| Stage | `VmRSS` | `VmHWM` | `VmSize` |
| --- | --- | --- | --- |
| Fresh idle daemon | `2.17 MiB` (`2,224 kB`) | `2.17 MiB` | `4.78 MiB` |
| After 100k `index_batch` calls | `245.2 MiB` (`251,100 kB`) | `245.2 MiB` | `277.0 MiB` |
| After `commit` (`FSS1` serialize + `MappedSegment` open) | `298.9 MiB` (`306,072 kB`) | **`317.0 MiB` (`324,576 kB`)** | `356.6 MiB` |
| Cold `MappedSegment` serving 100k docs | **`40.3 MiB` (`41,260 kB`)** | **`40.3 MiB`** | — |

The two root causes of high peak build memory are:
1. All documents, normalized field strings, term postings, and trigram postings remain uncompressed in heap across the entire batch run (`~2.5 kB/doc`).
2. `commit` allocates the full serialized `FSS1` buffer (`~24 MiB`) and opens `MappedSegment` while the uncompressed `SearchIndex` is still live (`+73 MiB` `VmHWM` spike).

## Design Goals & Budgets (`FS-094.2`)

- Configurable **internal indexing memory budget**: default `128 MiB` (distinct from total process RSS, which includes allocator overhead and OS page cache; both MUST be measured separately).
- Track temporary disk usage explicitly; fail cleanly with a structured error (`INSUFFICIENT_DISK` / `INTERNAL_ERROR`) without corrupting the active published generation.
- Preserve existing published generation searches until atomic `manifest.json` publication completes (`ADR-003`).
- Maintain exact parity with in-memory `SearchIndex` semantics, including duplicate/updated document superseding and deletions.

## Temporary Disk Run Format (`FSR1`, `FS-094.3`)

Each flushed in-memory batch produces an immutable temporary run file under `<index_path>/.tmp/<index>.build-<build_id>/run-<seq>.fsr`:

| Offset | Size | Type | Description |
| --- | --- | --- | --- |
| `0` | `4` | `[u8; 4]` | Magic: `FSR1` (`0x46 0x53 0x52 0x31`) |
| `4` | `2` | `u16` LE | Format version (`1`) |
| `6` | `2` | `u16` LE | Flags (`0`) |
| `8` | `8` | `u64` LE | Run sequence number (monotonic; higher wins on duplicate `external_id`) |
| `16` | `8` | `u64` LE | Document record count |
| `24` | `8` | `u64` LE | Term entry count |
| `32` | `8` | `u64` LE | Trigram entry count |
| `40` | `8` | `u64` LE | Payload byte length |
| `48` | `N` | bytes | Sorted sections: (1) schema fields, (2) docs sorted by `external_id` (`internal_id`, `seq`, `deleted`, fields), (3) sorted terms + delta-varint postings, (4) sorted trigrams + delta-varint postings |
| `48 + N` | `4` | `u32` LE | CRC32C checksum covering bytes `0..(48 + N)` |

### Duplicate & Update Semantics (`FS-094.7`)

- Each document carries `(external_id, run_seq, op)` where `op` is `upsert` or `delete`.
- During merge, when multiple runs contain the same `external_id`, **only the entry with the highest `(run_seq, local_order)` survives**; earlier versions are dropped (if latest is `delete`, it is omitted or recorded as a tombstone if merging incrementally against an existing segment).
- Surviving documents receive fresh monotonic `internal_id` values (`1..=active_count`) during the final merge pass, avoiding sparse ID ranges.

## Bounded k-Way External Merge (`FS-095`)

1. **Flush phase**: Accumulate incoming documents in a bounded buffer (`SearchIndex` / `RunBuffer`). When estimated buffer bytes >= `memory_budget_bytes`, sort keys, write `run-<seq>.fsr` using `std.sys.Fs`, verify CRC32C/write status, **drop the buffer immediately** before accepting the next batch.
2. **Multi-pass k-way merge**:
   - Bound simultaneous open runs to `MERGE_FAN_IN = 16` so file descriptors and read buffers stay strictly bounded.
   - If `run_count > MERGE_FAN_IN`, merge groups of `MERGE_FAN_IN` into intermediate runs (deleting consumed input runs immediately after intermediate run closes).
   - Stream terms and trigrams lexicographically using a small cursor/min-heap over the `k` active readers:
     - When multiple readers share the same term/trigram key, merge their sorted posting lists, remap `old_doc_id → final_doc_id`, drop superseded doc IDs, delta-varint encode straight to the output stream, and emit immediately.
3. **Atomic final publication**:
   - Write final immutable `FSS1` segment `<index>.gen-<gen>.fss` (computing CRC32C incrementally via `std.hash.crc32c_from` without holding the entire file in RAM).
   - Fs/atomically publish `<index>.manifest.json`.
   - Delete temporary `.tmp/<index>.build-<build_id>/` directory.
   - Swap live reader to `MappedSegment` (`mmap_ro`) and retire obsolete segment once no reader holds it.

## Crash Recovery & Failure Cleanup (`FS-096`)

- On any write failure, CRC error, or disk-full error:
  - Leave the previously published `<index>.manifest.json` and active `.fss` segment **untouched**.
  - Best-effort delete `<index_path>/.tmp/<index>.build-<build_id>/`.
- On daemon startup:
  - Scan `<index_path>/.tmp/` and remove stale build directories whose build is no longer active.

## Available Blood `0.0.28` Primitives (Verified)

- `std.hash.crc32c_from(crc: u32, d: [u8]) -> u32` (streaming incremental CRC32C)
- `std.sys.Fs.write_atomic`, `std.sys.Fs.make_dir_all`, `std.sys.Fs.remove`
- `std.os.mmap_ro` (`ReadMap`) for streaming/bounded run reads without heap loading
- `bind.read_uleb128`, `bind.varint_len` (already used in `engine/postings.blood`)

## Acceptance Criteria

- Configurable memory budget (default `128 MiB`) enforced by run flushing.
- Complete search parity against the in-memory reference index, including duplicates, updates, and deletes.
- Verified at `100K`, then `1M`, then `10M` records with separately reported internal budget and total process `VmRSS` / `VmHWM`.
- Verified cleanup and intact previous generation after simulated mid-build failure.
