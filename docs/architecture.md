# FastSearch Architecture

> Status: Initial skeleton derived from `PROJECT_PLAN.md`. Update this document alongside actual implementation changes.

## Overview

Laravel FastSearch (`devravik/laravel-fastsearch`) is a native search engine and Laravel integration powered by a standalone engine written in Blood. Blood handles all text-search operations by default, while SQL fallback is an explicit opt-in policy (`native` default, `verified`, `fallback`).

FastSearch supports three usage modes:

- **Mode A — Eloquent Search (`FastSearchable`)**: Blood performs text matching and eligible indexed filters; SQL hydrates Eloquent models and enforces remaining SQL scopes, soft deletes, relationships, and authorization.
- **Mode B — Laravel Scout Search (`SCOUT_DRIVER=fastsearch`)**: First-class Scout engine driver for existing `Laravel\Scout\Searchable` models (with `laravel/scout` remaining an optional Composer dependency).
- **Mode C — Direct Index Search (`FastSearch::index(...)`)**: Executes search, filtering, ranking, sorting, and pagination directly in Blood using stored documents—requiring no SQL query.

- **Authoritative store (Eloquent / Scout hydration)**: The application's SQL database (primarily MySQL 8.x) remains the single source of truth for Eloquent model hydration, relationships, unindexed SQL filters, and exact SQL-scoped pagination.
- **Derived index**: The Blood engine maintains disposable, rebuildable disk-backed index files organized into immutable segments (with explicit index-format versioning for stored fields and filter metadata).

## Component Boundaries

### Laravel Package (`src/`, namespace `DevRavik\FastSearch`)

- Model configuration (`FastSearchable` trait and model registry)
- Eloquent query integration (`fastSearch` scope, hybrid query planner, candidate resolver)
- First-class Laravel Scout driver (`src/Scout/`: `FastSearchScoutEngine`, `ScoutQueryMapper`, `ScoutModelMapper`, `ScoutIndexSettings`)
- Direct native search builder & facade (`src/Search/`: `DirectSearchBuilder`, `SearchResult`, `SearchHit`; `src/Facades/FastSearch.php`)
- Configurable SQL policies (`native`, `verified`, `fallback`) and opt-in SQL fallback
- Authoritative model hydration, tenant isolation, and final SQL filtering/pagination
- Synchronization orchestration (initial indexing and incremental updates)
- Artisan commands

### Native Blood Engine (`engine/`)

- Text normalization and tokenization
- Inverted index, trigram index, prefix index, and typo-tolerant (fuzzy) search
- Persistent bitmap and numeric range filter indexes
- Stored document fields, relevance ranking, native sorting, native pagination, and facets
- Immutable segment storage, memory-mapped reads, atomic manifest publication, and compaction
- Local daemon transport (Phase 1: Unix domain socket) and optional C ABI shared library (Phase 2)

The native engine must have zero dependency on Laravel or PHP.

## Decision Records

Architectural decisions are recorded under [`docs/decisions/`](decisions/) (including [ADR-006](decisions/ADR-006-native-first-search-and-scout.md)).
