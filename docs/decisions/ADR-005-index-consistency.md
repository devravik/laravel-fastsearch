# ADR-005: Explicit Eventual-Consistency Index Synchronization

- **Status**: Accepted
- **Date**: 2026-12-31

## Context

Eloquent model observers miss bulk SQL updates, direct DB writes, and rolled-back transactions, and asynchronous indexing introduces lag between SQL commits and index publication.

## Decision

Treat index synchronization as **explicitly eventual-consistent** unless a verified strong-consistency path is used. Combine model change tracking with a durable change log, idempotent batched application, freshness metadata, and SQL fallback when strict current-data semantics or stale thresholds apply.

## Consequences

- Never claim strong transactional consistency by default.
- Synchronization must handle transaction rollbacks, duplicate events, out-of-order updates, and online rebuilds safely.
