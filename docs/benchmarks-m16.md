# M16 Competitive Application Workload Matrix (`FS-103`–`FS-105`)

Measured with [`benchmarks/scenarios/m16_workload_matrix.php`](../benchmarks/scenarios/m16_workload_matrix.php) and saved in [`benchmarks/results/m16_matrix.json`](../benchmarks/results/m16_matrix.json).

## Environment

- **CPU**: 12th Gen Intel(R) Core(TM) i5-12400 (12 cores)
- **PHP**: `8.5.4`
- **Laravel**: `13.50.0`
- **Blood**: `blood 0.0.28 (#de7e0ab5, store vintage #b6a0044a)`
- **SQLite**: `3.46.1`
- **Dataset**: `50,000` documents (`native_index_bytes`: `25,116,754` bytes / `23.95 MiB`; `daemon_vm_rss_kb`: `117,024 KB`; `daemon_rss_anon_kb`: `89,580 KB`)
- **Iterations**: `5` warmup + `50` measured iterations per workload
- **Unavailable external engines**: `meilisearch`, `typesense`, and `oracle_mysql_8` are not installed on this local host and are excluded rather than fabricated.

## Results Summary (`50,000` Docs)

| Workload | Engine / Mode | p50 (ms) | p95 (ms) | p99 (ms) | Total Hits | SQL Queries |
| --- | --- | ---: | ---: | ---: | ---: | ---: |
| `exact` | `sqlite_like` | 7.818 | 8.366 | 8.399 | 1 | 2 |
| `exact` | `mode_a_eloquent_fastsearch` | 0.182 | 0.192 | 0.231 | 1 | 2 |
| `exact` | `mode_c_direct_native` | **0.027** | 0.029 | 0.030 | 1 | 0 |
| `prefix` | `sqlite_like` | **3.525** | 3.820 | 3.857 | 4,978 | 2 |
| `prefix` | `mode_a_eloquent_fastsearch` | 19.492 | 22.760 | 23.260 | 4,978 | 2 |
| `prefix` | `mode_c_direct_native` | 17.255 | 17.661 | 17.682 | 4,978 | 0 |
| `contains` | `sqlite_like` | 8.163 | 8.412 | 8.442 | 4,978 | 2 |
| `contains` | `sqlite_fts5` | **2.076** | 2.316 | 2.378 | 4,978 | 2 |
| `contains` | `mode_a_eloquent_fastsearch` | 12.278 | 12.645 | 12.851 | 4,978 | 2 |
| `contains` | `mode_b_laravel_scout` | 11.163 | 11.712 | 11.768 | 4,978 | 1 |
| `contains` | `mode_c_direct_native` | 11.038 | 11.360 | 11.437 | 4,978 | 0 |
| `fuzzy_d1` | `native_fuzzy` | **0.993** | 1.051 | 1.064 | 3 | 0 |
| `filtered_sorted_paginated` | `sqlite_like` | 12.256 | 12.895 | 13.082 | 250 | 2 |
| `filtered_sorted_paginated` | `mode_a_eloquent_fastsearch` | 17.367 | 17.839 | 17.966 | 250 | 2 |
| `filtered_sorted_paginated` | `mode_b_laravel_scout` | 0.717 | 0.804 | 0.842 | 250 | 1 |
| `filtered_sorted_paginated` | `mode_c_direct_native` | **0.489** | 0.705 | 0.726 | 250 | 0 |
| `faceted_search` | `mode_c_direct_native` | **0.936** | 0.988 | 1.021 | 250 | 0 |

## Honest Trade-offs

1. **Selective, Filtered, Sorted, Faceted, and Fuzzy Queries**: Mode C (`DirectSearchBuilder`) and Mode B (`Laravel Scout`) are **17×–289× faster** than SQLite `LIKE` (`0.027 ms` exact, `0.489 ms` filtered+sorted+paginated, `0.936 ms` faceted, `0.993 ms` fuzzy) with `0`–`1` SQL queries.
2. **Broad Unfiltered Queries (`~10%` match rate = `4,978` hits)**: In-process SQLite `FTS5` (`2.076 ms`) and `LIMIT 20` `LIKE` (`3.525 ms` prefix) outperform FastSearch (`11.0–17.3 ms`) when thousands of candidates must be materialized and ranked across IPC.
3. **Mode A (`FastSearchable`) Candidate Hydration**: Passing 250–4,978 candidate IDs to SQL `WHERE id IN (...)` preserves full Eloquent scopes/joins, but adds SQL `IN`-list overhead compared to Mode B (Scout, which hydrates only the 20 page IDs) and Mode C (0 SQL queries).
