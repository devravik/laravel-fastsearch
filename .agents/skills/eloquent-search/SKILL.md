---
name: eloquent-search
description: Design, implement and review FastSearch query acceleration, Eloquent scopes, hybrid SQL execution, candidate selection, pagination, ranking, filters, tenant isolation, index synchronization and database search correctness.
---

# Eloquent Search Correctness

## Primary Invariant

The SQL database is authoritative. The search index is an acceleration structure, not an authorization system or independent record store.

## Search Semantics

Define the requested search semantics before implementation:

- Exact matching.
- Literal substring matching.
- Prefix matching.
- Token matching.
- Fuzzy matching.
- Relevance ranking.

Do not treat these strategies as interchangeable. Account for:

- SQL collation.
- Case sensitivity.
- Accent sensitivity.
- Unicode normalization.
- Nullable columns.
- Empty strings.
- SQL wildcard escaping.
- Numeric coercion.
- Field-specific normalization.

If native matching cannot safely preserve requested SQL semantics, use the documented SQL fallback.

## Candidate Selection

A candidate-based accelerator must not omit valid matches when exact search completeness is promised. Candidate false positives may be removed by SQL verification. Candidate false negatives cannot be repaired by simply verifying returned IDs.

Never silently truncate a candidate set. If candidate limits are exceeded, select a supported alternative strategy or fall back to SQL.

## Query Composition

Preserve:

- Existing scopes (global and local).
- Nested `where` groups.
- Boolean `AND` and `OR` conditions.
- Tenant predicates.
- Soft deletes.
- Relationship filters.
- Requested ordering.
- Column selection.
- Model hydration.

Do not append constraints in a way that changes the meaning of existing Boolean query groups. Do not assume every SQL `WHERE` clause can be pushed into the native search engine.

## Pagination

Apply all mandatory filters before final pagination. Do not:

1. Fetch the first 20 native results.
2. Apply SQL permission filters afterward.
3. Return the remaining records as a complete page.

For exact length-aware pagination, obtain an exact count after all applicable conditions. Use approximate counts only through an explicitly documented approximate-result interface.

## Ordering

Preserve explicit SQL ordering. Native relevance ordering must have its own documented contract and deterministic tie-breakers. Never silently replace user-provided ordering.

## Synchronization

Distinguish index freshness from SQL transaction consistency. Account for:

- Writes inside transactions.
- Rollbacks.
- Bulk operations without model events.
- Direct SQL changes.
- Duplicate notifications.
- Out-of-order updates.
- Deleted and recreated records.
- Rebuilds while writes are occurring.

A freshness threshold does not establish strong transactional consistency. Queries requiring strict current-data semantics must use a verified consistency mechanism or SQL fallback.

## Required Differential Tests

For equivalent supported semantics, compare accelerated results against authoritative SQL results. Test:

- Empty queries.
- Short substrings.
- Unicode and accents.
- Duplicate values.
- Multiple searchable columns.
- `OR` conditions.
- Nested filters.
- Soft deletes.
- Relationships.
- Multiple tenants.
- Pagination boundaries.
- Ordering ties.
- Stale indexes.
- Failed transactions.
- Native engine failures.

Validate both result IDs and result ordering where relevant. Correctness regressions block performance optimizations.
