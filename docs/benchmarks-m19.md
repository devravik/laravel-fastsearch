# M19 1,000,000-Record Competitor Benchmark (`FS-148`)

Measured with [`benchmarks/scenarios/m18_competitors_compare.php`](../benchmarks/scenarios/m18_competitors_compare.php) (`BENCH_DOCS=1000000`) against pinned Docker containers ([`benchmarks/docker/docker-compose.competitors.yml`](../benchmarks/docker/docker-compose.competitors.yml)) and saved in [`benchmarks/results/fs148_1m_competitors.json`](../benchmarks/results/fs148_1m_competitors.json).

## Environment (`1,000,000` Documents, `5` Warmup + `50` Measured Iterations)

- **MySQL**: `mysql:8.4.4` (`127.0.0.1:33084`, `338.7 MiB` container memory)
- **Meilisearch**: `getmeili/meilisearch:v1.12.8` (`127.0.0.1:7700`, `1.291 GiB` container memory)
- **Typesense**: `typesense/typesense:27.1` (`127.0.0.1:8108`, `576.1 MiB` container memory)
- **FastSearch**: Blood `0.0.28` (`fastsearchd` on `/tmp` `tmpfs`, `--memory-budget-mb 128`, `VmRSS: 1,705,760 KB`, `RssAnon: 1,150,128 KB` with full stored JSON + typed filter/sort columns)
- **PHP / Laravel**: `PHP 8.5.4` / `Laravel 13.50.0`

## Indexing Throughput (`1,000,000` Docs)

| Engine | Total Time (s) | Throughput (docs/sec) |
| --- | ---: | ---: |
| **FastSearch (`fastsearchd`)** | **68.71** | **14,553.1** |
| **Typesense `27.1`** | 90.55 | 11,043.1 |
| **MySQL `8.4.4`** | 346.29 | 2,887.8 |
| **Meilisearch `v1.12.8`** | 601.54 | 1,662.4 |

## Search Workload Matrix (`1,000,000` Docs)

| Workload | Engine / Mode | p50 (ms) | p95 (ms) | p99 (ms) | QPS | Hits Reported |
| --- | --- | ---: | ---: | ---: | ---: | ---: |
| `filtered_sorted_paginated` | Meilisearch `v1.12.8` | **0.876** | 2.040 | 2.353 | **901.5** | 1,000 (capped) |
| `filtered_sorted_paginated` | **FastSearch Mode B (Scout)** | **7.097** | 14.499 | 16.082 | **114.1** | **4,985** (exact) |
| `filtered_sorted_paginated` | **FastSearch Mode C (Direct)** | **9.562** | 15.183 | 15.505 | **101.4** | **4,985** (exact) |
| `filtered_sorted_paginated` | Typesense `27.1` | 31.341 | 33.512 | 33.746 | 32.3 | 4,985 |
| `filtered_sorted_paginated` | MySQL `8.4.4` `LIKE` | 1,687.056 | 2,748.888 | 2,908.194 | 0.5 | 4,985 |
| `filtered_sorted_paginated` | MySQL `8.4.4` `FULLTEXT` | 3,271.638 | 4,752.205 | 6,621.568 | 0.3 | 4,985 |
| `faceted_search` | Meilisearch `v1.12.8` | **1.184** | 1.346 | 1.381 | **830.4** | 1,000 (capped) |
| `faceted_search` | **FastSearch Mode C (Direct)** | **9.244** | 13.225 | 13.587 | **104.5** | **4,985** (exact) |
| `faceted_search` | Typesense `27.1` | 11.932 | 25.888 | 28.694 | 42.6 | 4,985 |
| `broad_contains` | Meilisearch `v1.12.8` | **0.852** | 0.969 | 0.976 | **1,153.9** | 1,000 (capped) |
| `broad_contains` | **FastSearch Mode C (Direct)** | **2.341** | 5.237 | 7.462 | **331.1** | **99,611** (exact) |
| `broad_contains` | Typesense `27.1` | 17.624 | 20.994 | 21.621 | 55.3 | 99,611 |
| `broad_contains` | MySQL `8.4.4` `FULLTEXT` | 121.349 | 124.096 | 125.121 | 8.2 | 99,611 |
| `fuzzy_typo` | Meilisearch `v1.12.8` | **0.461** | 0.870 | 1.028 | **1,873.2** | 7 |
| `fuzzy_typo` | Typesense `27.1` | 0.724 | 1.334 | 1.380 | 1,163.7 | 7 |
| `fuzzy_typo` | FastSearch Fuzzy | 22.161 | 22.759 | 23.005 | 45.2 | 7 |

## Honest Observations & Post-Optimization Fuzzy / 100K Results

1. **Indexing Leadership**: At 1M records, FastSearch (`14,553 docs/s`) indexed **8.75× faster than Meilisearch**, **1.32× faster than Typesense**, and **5.04× faster than MySQL `8.4.4`**.
2. **Exact Counts vs Bounded / Page-Only**: FastSearch returns exact hit counts (`4,985` and `99,611`) and outperforms Typesense by **3.3×–7.5×** and MySQL `8.4.4` by **51.8×–461×**. With configurable counting (`countExact()`, `countBounded(1000)`, `simplePaginate()`), callers can opt into bounded or page-only counting with explicit `totalIsExact()` / `countMode()` metadata.
3. **Fuzzy Search Optimization (461× Speedup at 1M)**: After adding pigeonhole trigram pruning and pre-UTF-8 length filtering to `MappedSegment.search_fuzzy` (`e67c37e`), `fuzzy_typo` (`'iphoen'`) at **1,000,000 documents** dropped from `22.161 ms` (`45.2 QPS`) to **`0.048 ms` p50 (`16,291.3 QPS`)** (`p95: 0.151 ms`, `p99: 0.202 ms`, `hits=7`).
4. **100K Verification Matrix** ([`benchmarks/results/m19_100k_competitors.json`](../benchmarks/results/m19_100k_competitors.json)): At 100K docs, FastSearch Mode C achieved **`0.033 ms` (`29,425.6 QPS`)** on `exact_match`, **`0.052 ms` (`19,140.8 QPS`)** on `fuzzy_typo`, **`0.225 ms` (`4,286.8 QPS`)** on `broad_contains` (exact `9,961` hits), and **`0.611 ms` (`1,447 QPS`)** on `filtered_sorted_paginated` (vs Meilisearch `0.443 ms`, Typesense `3.272 ms`, MySQL `8.4.4` `FULLTEXT` `44.116 ms`).
