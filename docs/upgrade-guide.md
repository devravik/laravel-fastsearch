# Upgrade Guide

## Versioning Contract

FastSearch uses explicit version numbers on three independent surfaces:

1. **Composer package** (`devravik/laravel-fastsearch`): follows SemVer.
2. **Engine wire protocol** (`docs/engine-protocol.md`): `PROTOCOL_VERSION = 1` (magic `FSCH`).
3. **Binary segment & manifest format** (`docs/index-format.md`): `SEGMENT_FORMAT_VERSION = 1` (`FSS1`) and `MANIFEST_FORMAT_VERSION = 1`.

## General Upgrade Procedure

1. Check [`CHANGELOG.md`](../CHANGELOG.md) and [`docs/compatibility.md`](compatibility.md) for protocol or format version changes.
2. Upgrade the PHP package and verify `fastsearchd` SHA-256 checksum via:
   ```sh
   php artisan fastsearch:install --binary=/path/to/fastsearchd --sha256=<64-char-hex-sha256>
   ```
3. Restart the daemon:
   ```sh
   php artisan fastsearch:stop
   php artisan fastsearch:start
   php artisan fastsearch:status
   ```
4. If the binary format version changed (or `fastsearch:verify` reports `CORRUPT_INDEX`), rebuild indexes from the authoritative SQL database:
   ```sh
   php artisan fastsearch:reindex 'App\Models\Product'
   ```
   While a rebuild runs or if `fastsearchd` reports a protocol version mismatch, Eloquent queries automatically fall back to equivalent SQL.

## Compatibility Policy

- Supported runtime: **PHP `8.2+`** and **Laravel `11.x`, `12.x`, `13.x`**.
- Laravel versions below `11.x` and PHP versions below `8.2` are out of scope.
- Laravel `11.x` and PHP `8.2` are legacy compatibility targets as of January 2027; prefer newer supported environments for production.
