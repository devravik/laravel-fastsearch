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

## Dependency Flow

1. `M00` (Foundation) → `M01` (Feasibility Gate `G01`). Do not begin production index architecture before `G01` passes.
2. After `G01`, `M02` (Core Search Engine), `M03` (Persistent Storage), `M04` (Native Service & Protocol), and `M05` (Laravel Integration) proceed along parallelizable streams toward `v0.1.0-alpha` (`G05`).
3. `M06` (Synchronization), `M07` (Advanced Search), `M08` (Hardening), `M09` (Optimization & Embedded Mode), and `M10` (Distribution & Stable Release `v1.0.0`).
