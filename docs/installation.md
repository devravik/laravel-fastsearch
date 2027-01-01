# Installation

## Runtime Requirements

Prebuilt release binaries do **not** require Blood, Clang, or LLD.

- **PHP**: `8.2+` with `mbstring` and `stream_socket_client()` (`unix://` transport). `ext-sockets` is not required.
- **Laravel**: `11.x`, `12.x`, or `13.x`
- **Laravel Scout** *(optional, for Scout mode)*: `^10.0 || ^11.0`
- **Operating system**: Linux (`x86_64` or `aarch64`)
- **Database**: MySQL `8.0` or `8.4` LTS (SQLite & MariaDB also tested)
- **Optional**: `ext-posix` (for `fastsearch:stop`), `exec()` (for `fastsearch:start`), `ext-ffi` (for embedded FFI mode)

Verify PHP platform requirements at any time with:

```sh
composer check-platform-reqs
```

## Quick Install into Laravel

1. Require the package (and optionally `laravel/scout`):

```sh
composer require laravel/scout devravik/laravel-fastsearch
```

2. Run prerequisite checks (read-only) or full guided installation:

```sh
php artisan fastsearch:install --check
php artisan fastsearch:install
```

`fastsearch:install` detects your Linux architecture, resolves the package-compatible `fastsearchd` binary from the release manifest (`fastsearch-engine-manifest.json` / `SHA256SUMS.txt`), verifies its SHA-256 checksum and ELF64 architecture, prepares writable storage directories, publishes `config/fastsearch.php` (preserving existing configuration unless `--force` is passed), starts `fastsearchd`, and verifies the IPC protocol handshake.

Any failure preserves an existing working binary and exits with a non-zero status code.

### Offline / Air-Gapped Installation

```sh
php artisan fastsearch:install \
  --binary=/path/to/fastsearchd \
  --sha256=<64-char-hex-sha256> \
  --no-start
```

### Diagnostics

```sh
php artisan fastsearch:doctor
php artisan fastsearch:doctor --json
```

`fastsearch:doctor` exits with code `0` when all blocking checks pass and code `1` when any blocking check fails.

## Building `fastsearchd` from Source

Only required for contributors or custom builds (Blood `0.0.28`, Clang `16+`, `lld`):

```sh
cd engine
blood check
blood lint
blood test --engine native --all-reaching
blood build --release -o ../dist/fastsearchd
sha256sum ../dist/fastsearchd
```
