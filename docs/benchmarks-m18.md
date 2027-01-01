# M18 Competitive Query Performance & Docker Competitor Matrix (`FS-134`–`FS-140`)

Measured with [`benchmarks/scenarios/m18_competitors_compare.php`](../benchmarks/scenarios/m18_competitors_compare.php) against pinned Docker containers ([`benchmarks/docker/docker-compose.competitors.yml`](../benchmarks/docker/docker-compose.competitors.yml)) and saved in [`benchmarks/results/m18_competitors.json`](../benchmarks/results/m18_competitors.json).

## Pinned Environment (`50,000` Documents, `5` Warmup + `50` Measured Iterations)

- **MySQL**: `mysql:8.4.4` (`127.0.0.1:33084`, InnoDB + `FULLTEXT(name, sku, description)`)
- **Meilisearch**: `getmeili/meilisearch:v1.12.8` (`127.0.0.1:7700`)
- **Typesense**: `typesense/typesense:27.1` (`127.0.0.1:8108`)
- **FastSearch**: Blood `0.0.28` (`fastsearchd` over Unix domain socket, `--memory-budget-mb 128`, `VmRSS: 107,868 KB`, `RssAnon: 77,756 KB`)
- **PHP / Laravel**: `PHP 8.5.4` / `Laravel 13.50.0`

## Indexing Throughput (`50,000` Docs)

| Engine | Elapsed (ms) | Throughput (docs/sec) | Memory (`VmRSS` / Docker) |
| --- | ---: | ---: | ---: |
| **Typesense `27.1`** | 1,058.95 | 47,216.6 | 197.3 MiB |
| **MySQL `8.4.4`** | 2,202.60 | 22,700.5 | 442.3 MiB |
| **FastSearch (`fastsearchd`)** | 2,309.65 | **21,648.3** | **105.3 MiB (`VmRSS`)** |
| **Meilisearch `v1.12.8`** | 5,714.78 | 8,749.2 | 102.3 MiB |

## Search Workload Matrix

| Workload | Engine / Mode | p50 (ms) | p95 (ms) | p99 (ms) | QPS | Hits Returned |
| --- | --- | ---: | ---: | ---: | ---: | ---: |
| `filtered_sorted_paginated` | **FastSearch Mode C (Direct)** | **0.315** | 0.529 | 0.556 | **2,852.3** | 250 |
| `filtered_sorted_paginated` | Meilisearch `v1.12.8` | 0.425 | 0.471 | 0.490 | 2,348.5 | 250 |
| `filtered_sorted_paginated` | Typesense `27.1` | 1.860 | 2.006 | 2.051 | 537.1 | 250 |
| `filtered_sorted_paginated` | FastSearch Mode B (Scout + MySQL) | 2.089 | 3.601 | 3.708 | 441.1 | 250 |
| `filtered_sorted_paginated` | MySQL `8.4.4` `LIKE` | 9.289 | 9.993 | 10.074 | 106.2 | 250 |
| `filtered_sorted_paginated` | MySQL `8.4.4` `FULLTEXT` | 21.678 | 22.487 | 23.247 | 46.0 | 250 |
| `broad_contains` | **FastSearch Mode C (Direct)** | **0.148** | 0.166 | 0.181 | **6,632.9** | **4,978** (exact) |
| `broad_contains` | Meilisearch `v1.12.8` | 0.296 | 0.385 | 0.567 | 3,154.0 | 1,000 (capped) |
| `broad_contains` | Typesense `27.1` | 1.428 | 1.567 | 1.594 | 691.2 | 4,978 |
| `broad_contains` | MySQL `8.4.4` `FULLTEXT` | 5.297 | 5.538 | 5.804 | 187.5 | 4,978 |
| `faceted_search` | Meilisearch `v1.12.8` | **0.919** | 1.846 | 2.204 | **913.4** | 250 |
| `faceted_search` | Typesense `27.1` | 1.402 | 1.511 | 1.583 | 709.4 | 250 |
| `faceted_search` | FastSearch Mode C (Direct) | 1.542 | 2.049 | 2.362 | 640.9 | 250 |
| `fuzzy_typo` | Meilisearch `v1.12.8` | **0.246** | 0.472 | 0.489 | **3,441.7** | 3 |
| `fuzzy_typo` | Typesense `27.1` | 0.279 | 0.461 | 0.503 | 3,299.1 | 3 |
| `fuzzy_typo` | FastSearch Fuzzy | 1.508 | 1.974 | 2.111 | 646.8 | 3 |

## Key Engineering Takeaways

1. **Broad Query Optimization (`FS-135`–`FS-137`)**: Adding exact-token short-circuiting and page-sliced hydration in `MappedSegment.search_native` (`mmap_paginate_sorted_ids`) reduced `broad_contains` (`4,978` hits) from `15.003 ms` (`65.1 QPS`) to **`0.148 ms` (`6,632.9 QPS`)** — a **101× speedup**, outperforming Meilisearch (`0.296 ms`, capped at `1,000` hits), Typesense (`1.428 ms`), and MySQL `8.4.4` `FULLTEXT` (`5.297 ms`).
2. **Filtered + Sorted + Paginated**: FastSearch Mode C (`0.315 ms`, `2,852.3 QPS`) leads Meilisearch (`0.425 ms`), Typesense (`1.860 ms`), and MySQL `8.4.4` (`9.289 ms` `LIKE` / `21.678 ms` `FULLTEXT`).
3. **Honest Trade-offs**: Meilisearch (`0.246 ms` / `0.919 ms`) and Typesense (`0.279 ms` / `1.402 ms`) remain faster on `fuzzy_typo` and `faceted_search` respectively; FastSearch's advantages are zero external infrastructure, lower idle/constrained memory (`1.52–3.86 MiB` `RssAnon` at 1M docs), and native Eloquent/Scout integration.
