---
name: blood-engine
description: Implement, optimize, debug and review the Blood native FastSearch engine, including language syntax, ownership, effects, tokenization, inverted indexes, trigram indexes, binary storage, memory mapping, concurrency and compiler troubleshooting. Require pinned-version documentation and compiler validation.
---

# Blood Native Engine Engineering

## Mandatory Version Discovery

Before writing Blood code:

1. Determine the installed Blood compiler version (`blood --version`, or `~/.blood/bin/blood --version` if `~/.blood/bin` is not on `PATH`).
2. Read the toolchain pin in `engine/package.blood` or `workspace.blood` (currently pinned to `0.0.28`).
3. Read the pinned upstream Blood skill at `.agents/skills/blood/SKILL.md` and its `references/{language,errors,packages,traps}.md`.
4. Read relevant offline compiler guides.
5. Inspect nearby working code and tests.

Do not use development-branch APIs absent from the pinned compiler.

## Official References

- https://blood-lang.org
- https://github.com/anomalyco/blood
- https://github.com/anomalyco/blood/releases
- `.agents/skills/blood/SKILL.md` (pinned `0.0.28` snapshot bundled with the toolchain)

The `dev` branch is a discovery source, not automatic evidence that an API exists in the pinned toolchain. Resolve release-specific source and documentation.

## Compiler Discovery

Use supported compiler introspection before inventing APIs. Verified commands for `blood 0.0.28`:

```sh
blood --version
blood guide list
blood guide std
blood guide packages
blood guide ownership
blood guide ffi
blood guide effects
blood guide bytes
blood guide concurrency
blood guide testing
blood guide perf
blood guide traps
```

Discover available packages and stdlib signatures offline:

```sh
blood pkg search bitmap
blood pkg search trie
blood pkg search fuzzy
blood map --sig 'std.compress.*'
blood map --sig 'std.text.*'
blood show --docs <SYMBOL>
```

Inspect actual definitions through `blood show` and `blood map` rather than guessing signatures.

## Dependency Discovery

Before writing a reusable primitive:

1. Search existing FastSearch code (`blood map`).
2. Search the Blood standard library (`blood map --sig 'std.*<kw>*'`).
3. Search available Blood packages (`blood pkg search <kw>`).
4. Inspect candidate package APIs (`blood pkg add <name> --dry-run` / `blood show`).
5. Evaluate correctness, maturity, and licensing.
6. Benchmark when performance is relevant.

Do not reimplement compression, collection algorithms, bitmap primitives, parsing, or synchronization utilities without a documented reason. Do not add unnecessary dependencies. Note that in `0.0.28`, `std.crypto`, `std.hash` BLAKE3, and crypto/TLS packages are marked unaudited and not for production security use.

## Ownership and Allocation

Use verified Blood ownership conventions (`.agents/skills/blood/SKILL.md` and `blood guide ownership`). Prefer:

- Borrowed read-only access where appropriate (bare parameters borrow; `mut` is exclusive; `move` takes ownership).
- Explicit ownership transfer.
- Bounded allocation and reusable buffers (`.clear()`).
- Contiguous data for hot search paths (`Vec<T>`, `[T]`, `Bytes`).
- Sequential memory access.
- Minimal unnecessary copies (watch `view T` vs `.to_owned()` and `[T]` vs `.to_vec()`).

Do not introduce unsafe native operations merely to avoid ownership errors. Understand view lifetimes before storing borrowed data.

## Native Index Design

Maintain explicit invariants for:

- Sorted posting lists.
- Unique document identifiers.
- Valid segment offsets.
- Consistent index generations.
- Document deletion state.
- Field boundaries.
- Binary format compatibility (`docs/index-format.md`).

Validate lengths, offsets, magic bytes, format versions, and counts before allocating memory or reading mapped data. Use checked arithmetic for untrusted sizes.

## Concurrency

Start with a simple ownership model:

- One logical index writer.
- Multiple immutable snapshot readers.
- Atomic generation publication.
- Controlled compaction.
- Explicit resource ownership (`Shared<T>`, `Channel<T>`, `Mutex`, scoped tasks).

Add concurrency only where measurements justify it. Do not hold mutable references across incompatible concurrent operations.

## Effects and Failure Handling

Use Blood's verified effect (`needs { ... }`) and failure (`fails { ... }`) mechanisms. Allow filesystem (`std.sys.MemFs`), clock (`std.sys.Clock.{Test,Fixed}`), and other external services to be replaced in tests where practical.

Handle:

- Invalid queries.
- Missing index files.
- Corrupted manifests.
- Unsupported format versions.
- Resource exhaustion.
- Interrupted writes.
- Failed native operations.

Do not treat traps or crashes as ordinary recoverable business errors.

## Testing

After meaningful changes, run the pinned compiler commands:

```sh
blood test
blood check
blood lint
blood build
```

Run targeted tests during development and broader tests before completion. Add tests for ownership-sensitive operations, serialization, index boundaries, and corrupted input. Never submit uncompiled Blood code as verified code.

## Toolchain Upgrades

Treat compiler upgrades as separate engineering tasks:

1. Read release notes and `blood guide upgrading` (`blood rewrite --to VERSION`).
2. Identify syntax and API changes.
3. Run the complete native test suite.
4. Repeat benchmark baselines.
5. Verify release binary compatibility.

Do not automatically upgrade a working toolchain.
