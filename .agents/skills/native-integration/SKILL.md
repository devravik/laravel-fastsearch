---
name: native-integration
description: Implement and review PHP-to-Blood native communication, Unix socket protocols, shared libraries, C ABI exports, PHP FFI, process management, platform compatibility, native packaging, binary installation and failure isolation.
---

# Native Integration Engineering

## Supported Architecture

Initial transport (Phase 1):

- Local Blood daemon (`fastsearchd`).
- Unix domain socket.
- Same application server.
- No public network listener.

Later transport (Phase 2):

- Native shared library (`libfastsearch.so` / `.dylib`).
- Stable C-compatible ABI.
- PHP FFI or PHP extension.

Do not introduce embedded mode before its reliability, compatibility, and resource-sharing behavior are tested.

## Documentation

Verify native interfaces against the pinned Blood release (`0.0.28`):

- https://github.com/anomalyco/blood
- `blood guide ffi` for the pinned compiler
- https://www.php.net/manual/en/book.ffi.php
- https://www.php.net/manual/en/ffi.configuration.php

Inspect generated C-compatible headers rather than manually guessing exported function signatures.

## Protocol Design

Define a versioned protocol (`docs/engine-protocol.md`) with:

- Explicit message framing.
- Maximum message size.
- Request identifiers.
- Operation identifiers.
- Status codes.
- Defined error responses.
- Engine version negotiation.
- Protocol version checks.
- Bounded payloads.

Handle partial socket reads and writes. Reject malformed, oversized, and unsupported messages. Do not serialize arbitrary PHP objects across the boundary.

## Native ABI Rules

When implementing embedded mode:

- Use explicit-width integer types.
- Specify buffer sizes.
- Define input and output ownership.
- Match allocation and deallocation responsibilities.
- Avoid compiler-dependent struct layout.
- Define initialization and shutdown behavior.
- Specify thread safety and reentrancy.
- Handle native failures consistently.
- Verify generated ABI headers.

Never retain PHP-owned memory beyond its valid lifetime. Never guess native structure alignment. Batch operations to avoid excessive cross-language calls.

## Installation

Detect:

- Operating system.
- CPU architecture.
- CPU instruction requirements.
- `libc` compatibility.
- Engine version.
- Protocol version.

Download only authenticated project release artifacts. Verify integrity (SHA-256) before execution. Do not require elevated privileges by default. Do not execute unverified installation scripts. Do not download binaries silently during ordinary application requests or Composer package discovery.

## Failure Isolation

Handle:

- Native engine unavailable.
- Connection refused.
- Connection timeout.
- Protocol mismatch.
- Interrupted responses.
- Invalid responses.
- Engine crash.
- Failed initialization.

Use SQL fallback where search semantics permit it. Never retry indefinitely. Do not allow the native engine to crash PHP-FPM in the default daemon deployment mode.

## Process Management

Support explicit start, stop, and health operations. Do not spawn a new native process for each search request. Use bounded connection and request timeouts. Protect socket and index paths through restrictive filesystem permissions.

## Required Tests

- Concurrent clients.
- Partial messages.
- Oversized inputs.
- Invalid protocol versions.
- Socket disconnects.
- Engine crashes.
- Stale socket files.
- Binary compatibility.
- Repeated initialization and shutdown.
- Memory ownership across the native boundary.
