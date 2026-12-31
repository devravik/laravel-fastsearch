# FastSearch Architecture

> Status: Initial skeleton derived from `PROJECT_PLAN.md`. Update this document alongside actual implementation changes.

## Overview

Laravel FastSearch (`devravik/laravel-fastsearch`) is a local search acceleration package for Laravel Eloquent backed by a standalone native engine written in Blood.

- **Authoritative store**: The application's SQL database (primarily MySQL 8.x) remains the single source of truth for records, authorization, scopes, soft deletes, relationships, ordering, and exact pagination.
- **Derived index**: The Blood engine maintains disposable, rebuildable disk-backed index files organized into immutable segments.

## Component Boundaries

### Laravel Package (`src/`, namespace `DevRavik\FastSearch`)

- Model configuration (`FastSearchable` trait and model registry)
- Eloquent query integration (`fastSearch` scope, query planner, candidate resolver)
- SQL fallback when the native engine is unavailable or query semantics cannot be safely accelerated
- Authoritative model hydration and final SQL filtering/pagination
- Synchronization orchestration (initial indexing and incremental updates)
- Artisan commands and optional Laravel Scout adapter

### Native Blood Engine (`engine/`)

- Text normalization and tokenization
- Inverted index, trigram index, prefix index, and filter bitmaps
- Ranking and candidate selection
- Immutable segment storage, memory-mapped reads, atomic manifest publication, and compaction
- Local daemon transport (Phase 1: Unix domain socket) and optional C ABI shared library (Phase 2)

The native engine must have zero dependency on Laravel or PHP.

## Decision Records

Architectural decisions are recorded under [`docs/decisions/`](decisions/).
