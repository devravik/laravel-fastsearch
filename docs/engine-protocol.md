# FastSearch Engine Protocol (v1)

> Status: Implemented specification (`FS-030`). All PHP clients (`src/Connections/`) and the native Blood daemon (`engine/`) must conform to this wire contract.

## Transport Modes

1. **Phase 1 — Local Daemon (Unix Domain Socket)**:
   - Default socket path: `storage/fastsearch/sockets/engine.sock`.
   - Family/type: `AF_UNIX`, `SOCK_STREAM`, owner-only filesystem permissions (`0600`).
   - No public TCP listener is bound.
   - Process isolation prevents native engine faults from crashing PHP-FPM workers.
2. **Phase 2 — Embedded Shared Library (Deferred to `M09`)**:
   - `libfastsearch.so` / `.dylib` exposing a C ABI generated/verified via `blood guide ffi`.

## Frame Format

Every request and response uses a fixed **16-byte little-endian header** followed by a UTF-8 JSON object payload:

| Offset | Size | Type | Description |
| --- | --- | --- | --- |
| `0` | `4` | `[u8; 4]` | Magic bytes: `FSCH` (`0x46 0x53 0x43 0x48`) |
| `4` | `2` | `u16` LE | Protocol version (`1`) |
| `6` | `2` | `u16` LE | Frame flags (`0` reserved for v1) |
| `8` | `4` | `u32` LE | Payload byte length (`1..=MAX_FRAME_BYTES`) |
| `12` | `4` | `u32` LE | Request ID (server echoes verbatim in response) |
| `16` | `N` | UTF-8 JSON | JSON object payload |

### Limits

- `HEADER_BYTES = 16`
- `MAX_FRAME_BYTES = 16_777_216` (16 MiB hard ceiling; servers and clients MUST reject larger frames before allocating).
- `DEFAULT_MAX_QUERY_LENGTH = 256` characters (configurable).
- `DEFAULT_MAX_CANDIDATE_IDS = 5_000` (configurable).
- Index names MUST match `^[a-z0-9][a-z0-9_-]{0,63}$`.
- Both sides MUST loop on partial reads and writes until exact byte counts transfer or timeout/EOF occurs.

## Request Envelope

```json
{
  "op": "search",
  "index": "products",
  "payload": {
    "query": "iphone",
    "mode": "contains",
    "fields": ["name", "description"],
    "limit": 5000
  }
}
```

### Supported Opcodes (`op`)

| Opcode | `index` Required | Payload Fields | Description |
| --- | --- | --- | --- |
| `ping` | No | `{}` | Liveness and version negotiation check |
| `stats` | Optional | `{}` | Engine-wide or per-index health/statistics |
| `search` | Yes | `query`, `mode` (`exact` \| `prefix` \| `contains` \| `tokens`), `fields` (optional array), `limit`, `filters` (optional) | Return matching external primary keys |
| `index_batch` | Yes | `documents`: `[{"id": "123", "fields": {"name": "..."}}]` | Upsert a bounded batch of documents |
| `delete_batch` | Yes | `ids`: `["123", ...]` | Tombstone a bounded batch of external primary keys |
| `commit` | Yes | `{}` | Flush pending segment writes and atomically publish a new generation |
| `drop_index` | Yes | `{}` | Delete an index and its segments |
| `compact` | Yes | `{}` | Merge smaller segments and drop superseded tombstones |
| `verify` | Yes | `{}` | Verify segment headers, lengths, and CRC32C checksums |
| `suggest` | Yes | `prefix`, `limit` (`1..=100`) | Return prefix autocomplete terms ordered by active document count then term |
| `fuzzy` | Yes | `query`, `fields` (optional array), `max_distance` (`0..=2`), `limit` | Damerau-Levenshtein typo-tolerant search returning `ids`, `scores`, `total_candidates`, `truncated` |
| `shutdown` | No | `{}` | Request graceful daemon shutdown |

## Response Envelope

```json
{
  "status": "ok",
  "code": "OK",
  "protocol_version": 1,
  "engine_version": "0.1.0",
  "data": {
    "ids": ["101", "205"],
    "total_candidates": 2,
    "truncated": false,
    "generation": 4,
    "latency_us": 420
  }
}
```

Error response:

```json
{
  "status": "error",
  "code": "CANDIDATE_LIMIT_EXCEEDED",
  "protocol_version": 1,
  "engine_version": "0.1.0",
  "message": "Candidate set exceeded configured limit."
}
```

### Status Codes (`code`)

| Code | Meaning | PHP Action |
| --- | --- | --- |
| `OK` | Request succeeded | Use `data` |
| `BAD_REQUEST` | Invalid JSON, missing fields, invalid index name | Throw or fallback per op |
| `UNSUPPORTED_VERSION` | Protocol version mismatch | Disable acceleration / SQL fallback |
| `UNKNOWN_OP` | Unrecognized opcode | Throw protocol exception / fallback |
| `INDEX_NOT_FOUND` | Requested index has not been built | SQL fallback for search |
| `PAYLOAD_TOO_LARGE` | Payload exceeded `MAX_FRAME_BYTES` or configured limit | Reject / SQL fallback |
| `CANDIDATE_LIMIT_EXCEEDED` | Matches exceeded `limit`; result NOT silently truncated | SQL fallback (do NOT paginate partial set) |
| `TIMEOUT` | Request exceeded engine timeout | SQL fallback |
| `CORRUPT_INDEX` | Header/length/checksum validation failed | Mark index for rebuild / SQL fallback |
| `INTERNAL_ERROR` | Unexpected native error | Log non-sensitive summary / SQL fallback |

## Security & Privacy Rules

- Never log raw user search queries or indexed document contents in protocol error messages or default logs.
- Never serialize PHP objects across the boundary (strict UTF-8 JSON scalars/arrays/maps only).
- Validate magic bytes, protocol version, payload length, and matching request ID on every response.
- Verify `truncated === false` before treating candidate IDs as complete for SQL pagination (`ADR-004`).
