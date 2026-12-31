# ADR-003: Immutable Segment Index Storage Format

- **Status**: Accepted
- **Date**: 2026-12-31

## Context

Rebuilding an entire index on every write is untenable for large tables, while mutating live files risks corruption and breaks concurrent PHP reader snapshots.

## Decision

Store indexes as **immutable incremental segments** with atomic generation publication (`manifest.json`), tombstone/deletion tracking, background compaction, and read-only memory-mapped file access.

## Consequences

- Active readers hold consistent index snapshots while new generations are prepared and published.
- Interrupted writes leave the previously published manifest generation intact.
- Readers must validate magic headers, format versions, offsets, and lengths before accessing mapped memory.
