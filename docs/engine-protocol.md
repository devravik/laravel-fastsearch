# FastSearch Engine Protocol

> Status: Initial skeleton derived from `PROJECT_PLAN.md`. Specify exact wire framing, opcodes, status codes, and C ABI signatures before implementing IPC or FFI.

## Transport Modes

1. **Phase 1 - Local Daemon (Unix Domain Socket)**:
   - PHP-FPM workers communicate with a local `fastsearchd` process over a local Unix domain socket (no public network listener).
   - Process isolation prevents native engine faults from crashing PHP-FPM workers.
2. **Phase 2 - Embedded Shared Library (Optional)**:
   - `libfastsearch.so` / `.dylib` exposing a stable C ABI inspected via generated headers (`blood guide ffi`).

## Protocol Requirements

- Explicit length-prefixed framing with a strict maximum message size.
- Protocol version negotiation and engine version reporting.
- Request IDs, operation IDs, status codes, and structured error payloads.
- Bounded payloads and bounded connection/request timeouts.
- Safe handling of partial socket reads/writes, malformed inputs, and disconnects.
- Graceful SQL fallback in PHP when the engine is unavailable or mismatched.
