# Performance & Benchmarks

All figures below are **measured outputs** on the local Linux x86-64 development host (`PHP 8.5.4`, `blood 0.0.28`, NDK 29 `clang 20.0.0` / `lld 20.0.0`, identical deterministic dataset, `parity_ok: true`).

## 4-Way 100,000-Document Competitor Comparison

Source: [`benchmarks/results/competitor_100k.json`](../benchmarks/results/competitor_100k.json) (`100,000` docs, query `'iphone'`, `100` iterations, `50` iterations for MariaDB):

| Engine | Version | Indexing | p50 Latency | p95 Latency | Speedup of `fastsearchd` IPC (p50) |
| --- | --- | --- | --- | --- | --- |
| `11.8.6-MariaDB` InnoDB `LIKE` | `11.8.6-MariaDB` | `2,163.05 ms` | `75.534 ms` | `76.869 ms` | **`4,443×`** |
| SQLite `:memory:` `LIKE` | `3.46.1` | `84.30 ms` | `13.775 ms` | `14.042 ms` | **`810×`** |
| SQLite `:memory:` FTS5 (`trigram`) | `3.46.1` | `840.24 ms` | `0.035 ms` | `0.038 ms` | **`2.06×`** |
| **Blood `fastsearchd` (`MappedSegment` cold `mmap_ro` + IPC)** | `0.1.0` | `1,391.47 ms` (`71,866.4 docs/sec`) | **`0.017 ms`** (native: `0.001 ms`) | **`0.021 ms`** (native: `0.001 ms`) | Baseline (`1×`) |

`fastsearchd` resource metrics (100k docs, cold restart):
- On-disk `FSS1` segment: `25,367,458` bytes (`24.19 MiB`)
- Fresh idle daemon `VmRSS`: **`2,220 kB` (`2.17 MiB`)**
- Cold `MappedSegment` serving `VmRSS`: **`41,680 kB` (`40.7 MiB`)** (varies `32.4–40.7 MiB` depending on page-cache residency)

## Scaling History (`m01_compare.php`)

Source: [`benchmarks/results/m01_latest.json`](../benchmarks/results/m01_latest.json):

| Dataset | Build | Indexing | SQLite `LIKE` p50 | `fastsearchd` IPC p50 | Speedup |
| --- | --- | --- | --- | --- | --- |
| `10,000` docs | Pre-`M09` fix | `6,982.8 docs/sec` | `1.363 ms` | `0.011 ms` | `123.91×` |
| `25,000` docs | Pre-`M09` fix | `2,959.3 docs/sec` | `3.430 ms` | `0.011 ms` | `311.82×` |
| `25,000` docs | Zero-copy `M09` | **`72,710.5 docs/sec`** | `3.405 ms` | `0.011 ms` | `309.55×` |
| `100,000` docs | Zero-copy + `MappedSegment` | **`71,655.1 docs/sec`** | `13.765 ms` | `0.016 ms` | `860.31×` |

*(Cold `MappedSegment` RSS was measured after restarting `fastsearchd` and executing a search against the committed 100k-doc `FSS1` segment; post-index high-water RSS during in-memory batch construction was `234–317 MiB`.)*

## `M12` Memory Baseline (`FS-094.1`, `100,000` Docs)

Measured identically across `dev` and `release` Blood builds (`segment_bytes: 24,945,037`, confirming memory is dominated by data-structure layout rather than optimization level):

| Build | Throughput | Idle `VmRSS` | After 100k Batch `VmRSS` | After `commit` `VmRSS` / `VmHWM` | Cold Serving `VmRSS` |
| --- | --- | --- | --- | --- | --- |
| `dev` | `74,344.7 docs/sec` | `2,224 kB` | `251,100 kB` (`245.2 MiB`) | `306,072` / **`324,576 kB`** (`317.0 MiB`) | `41,268 kB` (`40.3 MiB`) |
| `release` | `74,005.3 docs/sec` | `2,224 kB` | `251,100 kB` (`245.2 MiB`) | `306,072` / **`324,576 kB`** (`317.0 MiB`) | `41,260 kB` (`40.3 MiB`) |

## `M12` Streaming External-Merge Results (`FS-094`–`FS-096`, `100,000` Docs)

Measured on the same Linux x86-64 host with calibrated `RunBuffer`, `FSR1` temporary disk runs, bounded k-way merge (`engine/streaming.blood`), `parity_ok: true`, `segment_bytes: 26,374,697` (`25.15 MiB`), and `tmp_leftover: []`:

| Budget | Fan-in | Runs | Merge Passes | Est. Heap Peak | After Batch `VmRSS` | Peak `VmHWM` | Cold Serving `VmRSS` | Peak Temp Disk | Throughput |
| --- | --- | --- | --- | --- | --- | --- | --- | --- | --- |
| `128 MiB` | `16` | `3` | `1` | `64.0 MiB` | `83.9 MiB` | **`109.0 MiB`** (`-65.6%`) | `41.9 MiB` | `26.6 MiB` | `35,147.4 docs/sec` |
| `32 MiB` | `16` | `11` | `1` | `16.0 MiB` | `27.1 MiB` | **`52.8 MiB`** (`-83.3%`) | `41.9 MiB` | `26.6 MiB` | `36,286.1 docs/sec` |
| `16 MiB` | `16` | `21` | `2` | `8.0 MiB` | `16.1 MiB` | **`48.0 MiB`** (`-84.9%`) | `41.9 MiB` | `48.0 MiB` | `24,861.4 docs/sec` |
| `8 MiB` | `4` | `41` | `3` | `4.0 MiB` | `9.4 MiB` | **`45.6 MiB`** (`-85.6%`) | `41.9 MiB` | `37.2 MiB` | `19,218.4 docs/sec` |

Apples-to-apples `m01_compare.php` (`100,000` docs, query `'iphone'`, `128 MiB` budget):
- `daemon_rss_kb`: **`109,952 kB` (`107.4 MiB`)**
- `fastsearch_ipc_p50_ms`: **`0.017 ms`** (p95 **`0.018 ms`**, native **`0.001 ms`**)
- `speedup_ipc_vs_sqlite_p50`: **`815.76×`**, `parity_ok: true`
- `docs_per_sec`: `39,008.7 docs/sec` (below the `50K/sec` target due to full CRC32C readback + section scan per run; optimizing redundant passes is tracked for `M13`).

## Benchmark Limitations

- The 4-way 100k comparison above measures **search engine / IPC latency**, NOT full Laravel Eloquent request latency (which also includes SQL verification, filters, authorization scopes, pagination counts, and model hydration). End-to-end Eloquent benchmarks against MySQL `FULLTEXT`, Laravel Scout, Meilisearch, and Typesense are tracked in `M16` (`FS-103`–`FS-105`).
- Database comparisons used local `11.8.6-MariaDB` and SQLite `3.46.1` `:memory:` rather than Oracle MySQL `8.0`/`8.4` on disk.
- Do **not** cite `4,443×` as an end-to-end application speedup without equivalent full-request measurements.

## Reproduce

```sh
cd engine && blood build -o /tmp/fastsearchd && cd ..
FASTSEARCH_BINARY=/tmp/fastsearchd BENCH_DOCS=100000 BENCH_ITERS=100 php benchmarks/scenarios/competitor_compare.php
```

Optional: set `FASTSEARCH_MYSQL_DATABASE`, `FASTSEARCH_MYSQL_HOST`, `FASTSEARCH_MYSQL_PORT`, `FASTSEARCH_MYSQL_USERNAME`, and `FASTSEARCH_MYSQL_PASSWORD` to include MySQL/MariaDB in the comparison.
