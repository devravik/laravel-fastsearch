# ADR-006: Native-First Search, First-Class Laravel Scout Driver, and Direct Index Search

- **Status**: Accepted
- **Date**: 2027-01-01
- **Amends**: [ADR-004: SQL Database as Authoritative Record Store](ADR-004-sql-authority.md)

## Context

Initially, FastSearch positioned Laravel Scout integration as a deferred optional adapter and treated SQL `LIKE` fallback as a default safety net. To support seamless migration from Meilisearch, Algolia, and Typesense—and to avoid unexpected expensive SQL wildcard queries on large tables—FastSearch needs:

1. **Native-first execution**: Blood handles all text-search operations by default, while SQL text fallback is opt-in.
2. **Three first-class usage modes**:
   - **Mode A — Eloquent Search** (`FastSearchable` trait): Blood performs text matching and eligible indexed filters; MySQL hydrates Eloquent models and enforces remaining SQL constraints/scopes.
   - **Mode B — Laravel Scout Search** (`SCOUT_DRIVER=fastsearch`): First-class `EngineManager` driver implementing Scout's engine contract for existing `Laravel\Scout\Searchable` models without requiring `FastSearchable`, while keeping `laravel/scout` an optional Composer dependency.
   - **Mode C — Direct Index Search** (`FastSearch::index(...)`): Full execution in Blood (search, filtering, ranking, sorting, pagination, stored documents) with no SQL query required.

## Decision

1. **Configurable SQL Search Policies**:
   - `native` (default: `FASTSEARCH_MODE=native`, `FASTSEARCH_SQL_FALLBACK=false`, `FASTSEARCH_VERIFY_SQL=false`): Native search only; Eloquent mode hydrates via SQL; no SQL `LIKE` text matching; returns a clear error if no valid native index is available.
   - `verified`: Native search with SQL verification of supported candidate matches (Eloquent mode only).
   - `fallback`: Native search with SQL text fallback only when native search is unavailable or unsupported and equivalent SQL semantics exist (Eloquent mode only; fuzzy search and relevance ranking do not silently degrade to `LIKE`).
2. **First-Class Scout Driver & Direct Search**:
   - Implement `DevRavik\FastSearch\Scout\*` (`FastSearchScoutEngine`, `ScoutQueryMapper`, `ScoutModelMapper`, `ScoutIndexSettings`), `DevRavik\FastSearch\Search\*` (`DirectSearchBuilder`, `SearchResult`, `SearchHit`), and `DevRavik\FastSearch\Facades\FastSearch`.
   - Verify Scout's engine contract against all supported Laravel/Scout versions rather than assuming a static abstract signature.
3. **Authorization & Correctness**:
   - Apply required tenant restrictions before native pagination.
   - Never expose unauthorized stored documents, result counts, or facets.
   - Preserve Eloquent global/local scopes during model hydration.
   - Use an explicitly versioned, backward-compatible index-format strategy (or documented reindexing) for stored fields and filter metadata.

## Consequences

- SQL remains authoritative for Eloquent record state, relationships, and unindexed SQL constraints, while Blood owns text search, indexed filtering, ranking, sorting, and direct document retrieval.
- `M15` is expanded to `P0` priority (`FS-054`–`FS-057`, `FS-060`, `FS-116`–`FS-125`).
