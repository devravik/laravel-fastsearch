# Security Policy

## Reporting a Vulnerability

Do **not** open a public GitHub issue for security vulnerabilities. Please report security issues privately through GitHub Security Advisories on `devravik/laravel-fastsearch` with:

- Affected package/engine version (`composer.json`, `PROTOCOL_VERSION`, `SEGMENT_FORMAT_VERSION`).
- Minimal reproduction steps.
- Impact assessment (e.g., cross-tenant disclosure, SQL injection, memory corruption, daemon crash).

## Security Boundaries

See [`docs/security.md`](docs/security.md) for the full threat model and implemented controls:

- In Eloquent Mode A, SQL remains authoritative for all scopes, soft deletes, tenant predicates, and authorization (`ADR-004`). In Direct Index Search (Mode C), `forTenant()`, `authorizeIndex()`, and `require_tenant` enforce pre-pagination authorization filters before returning hits, counts, or facets (and reject unfiltered fuzzy queries when tenant/filter constraints are active).
- Only configured `searchable` columns are exported to `fastsearchd`.
- Local Unix domain sockets use mode `0600` and peer-UID verification (`std.os.unix_peer`).
- All frames, batches, segments, and manifests validate magic headers, format versions, bounds, path safety, and CRC32C checksums before trusting data.
- `fastsearch:install` requires a 64-character SHA-256 checksum (`hash_equals`) before installing any binary.
- Blood `0.0.28` `std.crypto`, `std.hash` BLAKE3, and crypto/TLS packages are unaudited and are **not** used in FastSearch.
