# Installation

## Requirements

- **PHP**: `8.2+` (with `sockets`, `mbstring`, `json`, `hash`)
- **Laravel**: `11.x`, `12.x`, or `13.x`
- **Database**: MySQL `8.0` / `8.4` LTS (integration suite also verified against `11.8.6-MariaDB`)
- **Native Engine**: Compiled `fastsearchd` binary (Blood `0.0.28` + Clang 16+ / `lld` when building from source)

## Build `fastsearchd` from Source

```sh
cd engine
blood check
blood lint
blood test --engine native --all-reaching
blood build -o fastsearchd
sha256sum fastsearchd
```

## Install into Laravel

1. Require the package via Composer (once published) or path repository:

```sh
composer require devravik/laravel-fastsearch
```

2. Prepare `0700` storage directories, verify & install the native binary by SHA-256, and publish `config/fastsearch.php`:

```sh
php artisan fastsearch:install \
  --binary=/path/to/fastsearchd \
  --sha256=<64-char-hex-sha256>
```

`fastsearch:install` refuses to install a local binary without a matching `--sha256` checksum.

3. Run migrations (required when using the `outbox` sync driver):

```sh
php artisan migrate
```

4. Register searchable models in `config/fastsearch.php` (`models`), start the daemon, and build initial indexes:

```sh
php artisan fastsearch:start
php artisan fastsearch:index --all
php artisan fastsearch:status
php artisan fastsearch:doctor
```
