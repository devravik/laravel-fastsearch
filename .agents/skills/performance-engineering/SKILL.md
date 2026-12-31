---
name: performance-engineering
description: Profile, benchmark, optimize and review Laravel FastSearch and its Blood engine. Use for latency, throughput, memory, allocation, CPU usage, indexing speed, SQL performance, regression investigation and comparison with MySQL, SQLite, Meilisearch or other engines.
---

# Performance Engineering

## Core Policy

Measure before optimizing. Never invent benchmark results or claim improvement based solely on algorithmic assumptions. Correctness is a mandatory prerequisite.

## Required Workflow

1. Identify the workload.
2. Define equivalent search semantics.
3. Establish a reproducible baseline.
4. Profile the implementation (`blood profile`, `blood bench`, PHP profiling).
5. Locate the dominant bottleneck.
6. Propose a focused optimization.
7. Verify correctness.
8. Repeat the same benchmark.
9. Report measured differences.
10. Document regressions and trade-offs.

## Benchmark Dimensions

Measure:

- p50 latency.
- p95 latency.
- p99 latency.
- Throughput.
- CPU utilization.
- Process RSS.
- Peak memory.
- Whole-system memory impact.
- Index size.
- Initial indexing time.
- Incremental indexing time.
- Native-call overhead.
- Full Laravel request latency.
- Database load.
- Synchronization lag.

For mapped indexes, distinguish process allocations, resident pages, and operating-system page cache.

## Reproducibility

Record:

- CPU and architecture.
- CPU instruction features.
- RAM.
- Operating system.
- Blood compiler version.
- PHP and Laravel versions.
- Database versions.
- Competitor versions.
- Compiler optimization settings (`--dev` vs `--release` / `--opt` / `--lto` / `--pgo`).
- Dataset generation seed.
- Dataset size and field sizes.
- Query distribution.
- Concurrency.
- Cache state.
- Warm-up procedure.
- Sample counts.

Store raw measurements and benchmark scripts under `benchmarks/`. Do not report only the fastest observed result.

## Fair Comparison

Compare equivalent workloads. Do not compare:

- Exact matching against fuzzy search.
- Warm caches against cold caches without disclosure.
- Different datasets.
- Different result completeness.
- Different filter requirements.
- Native-only latency against full HTTP latency.
- Different durability guarantees without disclosure.
- Limited result counts against complete-result queries.

## Baselines

Choose appropriate baselines from:

- MySQL `LIKE`.
- MySQL `FULLTEXT`.
- PostgreSQL `pg_trgm`.
- SQLite `FTS5`.
- Laravel Scout database engine.
- Meilisearch.
- Typesense.
- Tantivy.

A baseline is useful only when its workload and semantics are sufficiently comparable.

## Optimization Priorities

Investigate in this order:

1. Unnecessary database work.
2. Algorithmic complexity.
3. Excessive candidate sets.
4. Unnecessary copying.
5. Excessive allocations.
6. Serialization overhead.
7. Disk access patterns.
8. Lock contention.
9. Cache locality.
10. SIMD and parallel execution.

Do not add threads, caches, or unsafe code before identifying a measured bottleneck.

## Regression Gates

Every important optimization requires:

- Equivalent correctness tests.
- Before-and-after measurements.
- Recorded benchmark environment.
- Explanation of memory and CPU trade-offs.
- Repeatable results.

Reject improvements that silently weaken correctness, authorization, durability, or result completeness.

## Reporting

Report:

- Baseline.
- Modified implementation.
- Measured improvement.
- Test workload.
- Remaining bottlenecks.
- Known regressions.
- Whether acceptance criteria were satisfied.

Distinguish measured results from engineering targets.
