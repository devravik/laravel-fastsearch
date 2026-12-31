# ADR-001: Native Engine Language (Blood)

- **Status**: Accepted (subject to Gate `G01` validation)
- **Date**: 2026-12-31

## Context

Laravel FastSearch requires a low-memory, fast native search engine that runs on the same machine as the Laravel application without external services or JVM/runtime bloat.

## Decision

Implement the standalone native search engine (`engine/`) in **Blood**, pinned to toolchain `0.0.28`.

## Consequences

- Agents and developers must strictly follow `.agents/skills/blood/SKILL.md`, `.agents/skills/blood-engine/SKILL.md`, and compiler introspection (`blood guide`, `blood map --sig`, `blood show --docs`) rather than assuming Rust/Go/C++ syntax.
- Blood is pre-alpha; Gate `G01` (`M01`) explicitly validates native capabilities, compilation stability, and comparative performance before building the full persistent engine.
- Compiler upgrades are isolated engineering tasks and must not happen automatically.
