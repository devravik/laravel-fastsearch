# Performance & Benchmarks

All figures below are **measured outputs** from [`benchmarks/scenarios/m01_compare.php`](../benchmarks/scenarios/m01_compare.php) on the local Linux x86-64 development host (`PHP 8.5.4`, `blood 0.0.28`, NDK 29 `clang 20.0.0` / `lld 20.0.0`, identical deterministic dataset, `100` iterations, `parity_ok: true` across `'iphone'`, `'titanium'`, `'apl-ip16-4242'`, `'meridian'`).

## Measured Results

| Dataset | Mode / Build | Indexing | `FSS1` Disk | Daemon `VmRSS` | SQLite `LIKE` p50 | `fastsearchd` IPC p50 | Speedup |
| --- | --- | --- | --- | --- | --- | --- | --- |
| `10,000` docs | Pre-`M09` fix | `6,982.8 docs/sec` | `2.38 MiB` | `32.6 MiB` (post-index) | `1.363 ms` | `0.011 ms` | `123.91×` |
| `25,000` docs | Pre-`M09` fix | `2,959.3 docs/sec` | — | `83.3 MiB` (post-index) | `3.430 ms` | `0.011 ms` | `311.82×` |
| `25,000` docs | Zero-copy `M09` | **`72,710.5 docs/sec`** | `6.00 MiB` | `80.3 MiB` (post-index) | `3.405 ms` | `0.011 ms` | `309.55×` |
| `100,000` docs | Zero-copy + `MappedSegment` | **`71,655.1 docs/sec`** (`1.40 s`) | `24.19 MiB` | **`2.17 MiB` idle** / **`32.4 MiB` cold serving** | `13.765 ms` | **`0.016 ms`** (connect+search+close) | **`860.31×`** |

*(Cold `MappedSegment` RSS was measured after restarting `fastsearchd` and executing a search against the committed 100k-doc `FSS1` segment; post-index high-water RSS during in-memory batch construction was `234–310 MiB`.)*

## Reproduce

```sh
cd engine && blood build -o /tmp/fastsearchd && cd ..
FASTSEARCH_BINARY=/tmp/fastsearchd BENCH_DOCS=100000 BENCH_ITERS=100 php benchmarks/scenarios/m01_compare.php
```
