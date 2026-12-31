# Release Gates

A milestone is complete only when its corresponding gate passes with recorded evidence.

| Gate | Milestone | Requirement | Status |
| --- | --- | --- | --- |
| `G00` | `M00` | Repository and toolchains ready (PHP & Blood compile/test cleanly with committed guidelines) | In Progress |
| `G01` | `M01` | Technical feasibility demonstrated (Blood ↔ PHP IPC, reference correctness, stable compilation, competitive benchmark) | Pending |
| `G02` | `M02` | Core search correctness verified (deterministic exact, prefix, and substring search matching reference tests) | Pending |
| `G03` | `M03` | Persistent storage and recovery verified (survives restart, incremental updates, interrupted-write recovery) | Pending |
| `G04` | `M04` | Native communication verified (same-machine Unix socket protocol with bounded resources and graceful fallback) | Pending |
| `G05` | `M05` | Functional Laravel alpha (`v0.1.0-alpha`: `Product::fastSearch(...)->where(...)->paginate(20)` on MySQL with fallback) | Pending |
| `G06` | `M06` | Supported synchronization paths verified (`v0.2.0-beta`: eventual consistency with retries and failures) | Pending |
| `G07` | `M07` | Advanced search correctness verified (`v0.3.0-beta`: native filters, ranking, typo tolerance, autocomplete, Scout) | Pending |
| `G08` | `M08` | Security and reliability requirements satisfied (fuzzing, crash recovery, tenant isolation, filesystem & diagnostics safety) | Pending |
| `G09` | `M09` | Published reproducible benchmarks (measured against baselines; embedded mode evaluated if beneficial) | Pending |
| `G10` | `M10` | Stable distribution and upgrade process (`v1.0.0`: cross-platform binaries, verified install, docs, CI matrix) | Pending |
