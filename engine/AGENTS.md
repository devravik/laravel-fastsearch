# FastSearch Native Engine Instructions

Inherit the root `AGENTS.md`. Load both `.agents/skills/blood/SKILL.md` and `.agents/skills/blood-engine/SKILL.md` before writing Blood code. For performance changes, also load `.agents/skills/performance-engineering/SKILL.md`.

## Scope

This directory implements the standalone native search engine in Blood. It must not depend on Laravel or PHP.

## Rules

- Use the pinned Blood toolchain (`0.0.28`; check `blood --version` or `~/.blood/bin/blood --version`).
- Verify language syntax and stdlib/package APIs through offline compiler introspection (`blood guide`, `blood map --sig`, `blood show --docs`, `blood pkg search`) and `.agents/skills/blood/SKILL.md`.
- Do not introduce unapproved native dependencies.
- Preserve documented index-format invariants in `docs/index-format.md`.
- Validate binary lengths, offsets, magic headers, format versions, and document counts before reading mapped data or allocating memory.
- Keep allocations bounded; use checked arithmetic for untrusted sizes.
- Maintain explicit resource ownership and avoid bypassing compiler ownership checks.
- Preserve concurrent reader safety.
- Do not silently weaken durability.

## Storage Guarantees

Never modify actively published immutable segments. Use explicit generation identifiers. Publish new generations only after required data and metadata have been prepared successfully. Retain old generations while readers depend on them. Recovery must either restore a valid generation or report an index as requiring rebuild.

## Validation

Run relevant native checks and tests using the pinned compiler:

- `blood test` during development
- `blood check` and `blood lint` before completion
- `blood build` when building binaries or shared libraries
- `blood bench` and `blood profile` when measuring engine performance

Run storage recovery and corruption tests whenever the persistence format changes. Changes to public protocol or index formats require versioning and compatibility documentation in `docs/engine-protocol.md`, `docs/index-format.md`, and `docs/compatibility.md`. No unverified Blood code may be marked complete.
