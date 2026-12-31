# ADR-002: Local Daemon First (Unix Domain Socket)

- **Status**: Accepted
- **Date**: 2026-12-31

## Context

PHP-FPM spawns multiple short-lived worker processes. Sharing memory-mapped index structures and avoiding per-request engine startup requires either an in-process shared library via PHP FFI or a local daemon process.

## Decision

Start with a **local daemon (`fastsearchd`) over a local Unix domain socket** (Phase 1), with no public network listener. Defer embedded shared-library mode (`libfastsearch.so` via PHP FFI) to Phase 2 (`M09`) after daemon reliability and protocol stability are proven.

## Consequences

- Native engine crashes or traps are isolated from PHP-FPM workers and trigger clean SQL fallback.
- Multiple PHP workers share a single engine process and OS page cache without requiring `ffi.enable` configuration.
- Requires explicit daemon lifecycle commands (`start`, `stop`, `health`), socket permissions, and bounded framing/timeouts.
