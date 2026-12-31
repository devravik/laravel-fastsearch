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

*(High-water RSS during in-memory batch construction before daemon restart is `234–310 MiB` at 100k docs; steady-state cold serving RSS is `32.4–40.7 MiB`.)*

## Reproduce

```sh
cd engine && blood build -o /tmp/fastsearchd && cd ..
FASTSEARCH_BINARY=/tmp/fastsearchd BENCH_DOCS=100000 BENCH_ITERS=100 php benchmarks/scenarios/competitor_compare.php
```

Optional: set `FASTSEARCH_MYSQL_DATABASE`, `FASTSEARCH_MYSQL_HOST`, `FASTSEARCH_MYSQL_PORT`, `FASTSEARCH_MYSQL_USERNAME`, and `FASTSEARCH_MYSQL_PASSWORD` to include MySQL/MariaDB in the comparison.
