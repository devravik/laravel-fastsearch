# M18 Competitive Query Performance & Docker Competitor Matrix (`FS-134`–`FS-140`)

Measured with [`benchmarks/scenarios/m18_competitors_compare.php`](../benchmarks/scenarios/m18_competitors_compare.php) against pinned Docker containers ([`benchmarks/docker/docker-compose.competitors.yml`](../benchmarks/docker/docker-compose.competitors.yml)) and saved in [`benchmarks/results/m18_competitors.json`](../benchmarks/results/m18_competitors.json).

## Pinned Environment (`100,000` Documents, `5` Warmup + `50` Measured Iterations)

- **MySQL**: `mysql:8.4.4` (`127.0.0.1:33084`, InnoDB + `FULLTEXT(name, sku, description)`)
- **Meilisearch**: `getmeili/meilisearch:v1.12.8` (`127.0.0.1:7700`, `104.7 MiB` container memory)
- **Typesense**: `typesense/typesense:27.1` (`127.0.0.1:8108`, `232.9 MiB` container memory)
- **FastSearch**: Blood `0.0.28` (`fastsearchd` built with `--release --opt 3`, `--memory-budget-mb 128`, `VmRSS: 76,744 KB`, `RssAnon: 12,940 KB`)
- **PHP / Laravel**: `PHP 8.5.4` / `Laravel 13.50.0`

## Indexing Throughput (`100,000` Docs)

| Engine | Elapsed (ms) | Throughput (docs/sec) | Memory (`RssAnon` / Docker) |
| --- | ---: | ---: | ---: |
| **FastSearch (`fastsearchd`)** | **5,208.21** | **19,200.5** | **12.6 MiB (`RssAnon`) / 74.9 MiB (`VmRSS`)** |
| **Typesense `27.1`** | 5,297.48 | 18,876.9 | 232.9 MiB |
| **MySQL `8.4.4`** | 5,989.14 | 16,696.9 | 515.2 MiB |
| **Meilisearch `v1.12.8`** | 17,302.88 | 5,779.4 | 104.7 MiB |

## Search Workload Matrix (`100,000` Docs)

| Workload | Engine / Mode | p50 (ms) | p95 (ms) | p99 (ms) | QPS | Hits Returned |
| --- | --- | ---: | ---: | ---: | ---: | ---: |
| `exact_match` | **FastSearch Mode C (Direct)** | **0.036** | 0.049 | 0.073 | **25,440.7** | 1 |
| `exact_match` | Typesense `27.1` | 0.118 | 0.189 | 0.198 | 7,640.8 | 1 |
| `exact_match` | Meilisearch `v1.12.8` | 0.269 | 0.357 | 0.406 | 3,449.8 | 4 |
| `exact_match` | MySQL `8.4.4` `LIKE` | 85.221 | 88.102 | 89.979 | 11.7 | 1 |
| `fuzzy_typo` | **FastSearch Fuzzy** | **0.043** | 0.064 | 0.081 | **21,417.1** | 4 |
| `fuzzy_typo` | Meilisearch `v1.12.8` | 0.203 | 0.316 | 0.336 | 4,594.6 | 4 |
| `fuzzy_typo` | Typesense `27.1` | 0.203 | 0.367 | 6.841 | 1,950.5 | 4 |
| `broad_contains` | **FastSearch Mode C (Direct)** | **0.259** | 0.289 | 0.303 | **3,830.6** | **9,961** (exact) |
| `broad_contains` | FastSearch Mode C (Bounded 1K) | 0.273 | 0.359 | 0.387 | 3,529.1 | 1,000 |
| `broad_contains` | FastSearch Mode C (Page-only) | 0.276 | 0.430 | 0.432 | 3,383.2 | 9,961 |
| `broad_contains` | Meilisearch `v1.12.8` | 0.542 | 0.650 | 0.718 | 1,792.0 | 1,000 (capped) |
| `broad_contains` | Typesense `27.1` | 2.533 | 3.468 | 3.634 | 379.2 | 9,961 |
| `broad_contains` | MySQL `8.4.4` `FULLTEXT` | 12.446 | 12.999 | 13.263 | 80.1 | 9,961 |
| `faceted_search` | **FastSearch Mode C (Direct)** | **0.916** | 1.159 | 1.278 | **1,007.2** | 497 |
| `faceted_search` | Meilisearch `v1.12.8` | 1.431 | 1.655 | 1.711 | 685.3 | 497 |
| `faceted_search` | Typesense `27.1` | 5.906 | 11.233 | 21.025 | 150.2 | 497 |
| `filtered_sorted_paginated` | **Meilisearch `v1.12.8`** | **0.561** | 0.683 | 0.786 | **1,742.7** | 497 |
| `filtered_sorted_paginated` | FastSearch Mode C (Direct) | 0.630 | 0.817 | 0.861 | 1,475.6 | 497 |
| `filtered_sorted_paginated` | FastSearch Mode B (Scout + MySQL) | 1.144 | 1.567 | 1.786 | 834.8 | 497 |
| `filtered_sorted_paginated` | Typesense `27.1` | 8.747 | 26.265 | 36.022 | 86.8 | 497 |
| `filtered_sorted_paginated` | MySQL `8.4.4` `FULLTEXT` | 54.293 | 56.577 | 58.549 | 18.3 | 497 |
| `filtered_sorted_paginated` | MySQL `8.4.4` `LIKE` | 66.678 | 78.091 | 95.788 | 14.5 | 497 |

## Key Engineering Takeaways (`beta.16`)

1. **Fastest in 5 of 6 workloads + Indexing + Private RAM at 100K**: FastSearch beats `meilisearch:v1.12.8` on indexing (**3.32×**), `exact_match` (**7.47×**), `fuzzy_typo` (**4.72×**), `broad_contains` (**2.09×**, exact `9,961` hits vs `1,000` capped), and `faceted_search` (**1.56×**), using **12.6 MiB `RssAnon`** (**8.3×** less private memory than Meilisearch's `104.7 MiB` container).
2. **Filtered + Sorted + Paginated**: At 100K, Meilisearch (`0.561 ms`) edges out FastSearch Mode C (`0.630 ms`, `p99: 0.861 ms`) by `0.069 ms`; FastSearch Mode B (Scout + MySQL hydration) runs at `1.144 ms`.
3. **Lock-free Concurrent Reads (`fs132_readers.json`)**: Across 1–8 concurrent readers on 100K docs, `p50` dropped from `0.105 ms` to **`0.047 ms`**, `p95` from `0.189 ms` to **`0.071 ms`**, and `p99` from `0.312 ms` to **`0.103 ms`** at **`30,043.4 QPS`** (`all_ok: true`).
4. **Honest Trade-offs**: At 1M docs, bounded dense `u64` filter bitsets (`4 MiB` cap/segment) cut `filtered_sorted_paginated` to **`2.956 ms`** (down from `9.562 ms` in `fs148`, vs Typesense `31.341 ms` and MySQL `1,687–3,272 ms`), `faceted_search` to **`2.666 ms`** (down from `9.244 ms` in `fs148`, vs Typesense `11.932 ms`), and `cat10_and_active` to **`0.427 ms`**. Meilisearch's pre-sorted roaring-bitmap layout remains faster at `1M` on `filtered_sorted_paginated` (`0.876 ms` capped `1,000` hits) and `faceted_search` (`1.184 ms` capped `1,000` hits), while FastSearch returns exact `4,985` hits, uses far less private RAM (`124.5 MiB` `RssAnon` with dense bitsets vs `1.291 GiB` Docker), and indexes significantly faster (`14,171 docs/s` in `m21_mixed_rw.json` vs `1,662 docs/s`).
