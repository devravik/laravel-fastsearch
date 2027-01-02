# Security Model

## Database & Tenant Isolation

- In Eloquent Mode A, SQL enforces all global/local scopes, soft deletes, tenant predicates, authorization, ordering, and exact pagination counts (`ADR-004`).
- In Direct Index Search (Mode C), `DirectSearchBuilder` enforces `forTenant()`, `authorizeIndex()`, and `FASTSEARCH_DIRECT_REQUIRE_TENANT=true` **before** native pagination and facet aggregation, and rejects `fuzzy` mode whenever tenant or `where` constraints are present.
- `DocumentMapper` and `ScoutModelMapper` export only configured attributes; sensitive non-searchable columns are never indexed, and native schema validation rejects queries targeting unconfigured `searchable`, `filterable`, or `sortable` fields.
- Calling `fastSearch()` with unconfigured columns throws `FastSearchException`.
- `SearchBuilder` validates column identifiers against `/^[a-zA-Z0-9_]+(?:\.[a-zA-Z0-9_]+)?$/`, wraps them via the SQL grammar, binds search terms with `?`, and escapes `!`, `%`, `_` using portable `ESCAPE '!'`.

## Native Daemon & IPC Hardening

- Unix domain socket only (`0600`), published atomically without a permissive `umask` window via `std.os.unix_listen_with_mode`.
- Peer UID checked against `geteuid()` via `std.os.unix_peer` on every accepted connection.
- `std.os.send_all` (`MSG_NOSIGNAL`) prevents mid-response client disconnects from killing `fastsearchd` with `SIGPIPE`.
- Per-request socket closing prevents idle PHP workers from starving queued peers.
- Strict bounds enforced before allocation: `MAX_FRAME_BYTES=16 MiB`, `MAX_QUERY_BYTES=1024`, `MAX_BATCH_DOCS=5000`, `MAX_BATCH_DELETE_IDS=10000`, `MAX_FIELDS_PER_DOC=64`, `MAX_FIELD_VALUE_BYTES=65536`, `MAX_CANDIDATE_LIMIT=50000`.
- Protocol errors and logs never echo raw user queries or indexed contents.

## Storage & Installation Integrity

- `FSS1` segments carry a 24-byte header and trailing CRC32C checksum verified before reading payload data.
- `manifest.json` rejects unsupported versions, invalid index names, and path-traversal segment filenames (`../`, `/`, `\`).
- `BinaryVerifier` and `fastsearch:install` require a 64-character SHA-256 hex digest (`hash_equals`) before installing any local binary atomically with mode `0755`.
