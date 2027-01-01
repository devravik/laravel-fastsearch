# Development Roadmap

> Source of truth for milestones: Development Execution Plan (`M00`–`M10`).

## Milestones & Weights

| ID | Milestone | Weight | Gate | Release Target |
| --- | --- | --- | --- | --- |
| `M00` | Project foundation | 5% | `G00` | - |
| `M01` | Blood feasibility proof | 5% | `G01` | - |
| `M02` | Core search algorithms | 15% | `G02` | - |
| `M03` | Persistent index storage | 15% | `G03` | - |
| `M04` | Native service and protocol | 10% | `G04` | - |
| `M05` | Laravel and Eloquent integration | 15% | `G05` | `v0.1.0-alpha` |
| `M06` | Automatic synchronization | 10% | `G06` | `v0.2.0-beta` |
| `M07` | Advanced search capabilities | 8% | `G07` | `v0.3.0-beta` |
| `M08` | Reliability and security | 7% | `G08` | - |
| `M09` | Performance optimization | 5% | `G09` | - |
| `M10` | Distribution and release | 5% | `G10` | `v1.0.0` |

### Production Readiness & Scalability Backlog (`M11`–`M17`)

| ID | Milestone | Priority | Gate | Focus |
| --- | --- | --- | --- | --- |
| `M11` | Close alpha release blockers | `P0` | `G11` | License decision, remote CI matrix + Oracle MySQL `8.0`/`8.4`, docs audit |
| `M12` | Memory-bounded indexing | `P0` | `G12` | Streaming runs (`FSR1`), external k-way merge, `128 MiB` configurable budget |
| `M13` | Million-record scalability | `P0` | `G13` | 100K/1M/5M/10M datasets and constrained VPS validation |
| `M13.1` | Large index residency optimization | `P0` | `G13.1` | Profile `RssAnon`/`RssFile`/`PSS`, lazy segment init, cgroups, 10M scale, `FS-126`–`FS-132` |
| `M14` | Non-blocking search and indexing | `P0` | `G14` | Separated read/write paths, concurrent readers, online maintenance tail latency |
| `M15` | First-class Scout, Direct Search & native filters | `P0` | `G15` | Complete `M07` (`FS-054`–`FS-058`, `FS-060`) + Direct Search, stored docs, native sorting/pagination, SQL policies, Scout migration (`FS-116`–`FS-125`) |
| `M16` | Competitive application benchmarks | `P1` | `G16` | End-to-end Eloquent vs FULLTEXT/Scout/FTS5/Meilisearch/Typesense |
| `M17` | Production deployment and beta | `P1` | `G17` | Remote verified installer, ARM64, L11–13 fresh installs, sync stress, beta |

## Dependency Flow

1. `M00` (Foundation) → `M01` (Feasibility Gate `G01`).
2. `M02` (Core Search), `M03` (Persistent Storage), `M04` (Daemon & Protocol), `M05` (Laravel Integration).
3. `M06`–`M10` initial implementation complete at functional alpha level.
4. Production path: `M11` (Alpha Blockers) → `M12` (Memory-Bounded Indexing) → `M13` (Scalability) → `M13.1` (Large Index Residency Optimization) & `M14` (Non-Blocking Concurrency) → `M15` (Stages A–G: Native-first policies, extensible storage, persistent filters, stored docs, Direct Search, Scout driver, facets) → `M16` (End-to-End Competitive Benchmarks) → `M17` (Production Beta).
