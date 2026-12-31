# ADR-004: SQL Database as Authoritative Record Store

- **Status**: Accepted
- **Date**: 2026-12-31

## Context

Laravel applications rely on Eloquent global/local scopes, soft deletes, tenant isolation, relationship constraints, permissions, and exact pagination. Replicating all SQL semantics inside a native search index is error-prone and risks security or correctness regressions.

## Decision

The **SQL database remains the single authoritative source of records**. The native index is a derived, disposable, and rebuildable acceleration structure that returns candidate IDs (or bounded pre-filtered results) verified and hydrated by Eloquent/SQL.

## Consequences

- All mandatory SQL scopes, tenant filters, soft deletes, and authorization constraints are enforced before final pagination.
- Exact pagination counts come from SQL after applying all filters.
- Unsupported semantics or native engine unavailability fall back cleanly to SQL.
