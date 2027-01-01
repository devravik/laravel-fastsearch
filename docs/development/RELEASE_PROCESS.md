# Release Process

1. **Pre-Release Checklist**:
   - Confirm `main` is clean and all `CI` checks (`PHP/Laravel` 10-combo matrix, `Blood Engine 0.0.28`, `MySQL 8.0` & `8.4`) are green.
   - Update `CHANGELOG.md` / release notes and `docs/compatibility.md` if needed.
   - Verify `composer validate --strict`.
2. **Tagging**:
   - Only authorized maintainers may create `v*` tags (enforced by GitHub tag ruleset).
   - Never re-tag an already-published version (Packagist blocks re-tagged commits for supply-chain security); increment the pre-release or patch version instead.
3. **Automated Artifact Build (`.github/workflows/release.yml`)**:
   - Builds Linux `x86_64` and `aarch64` binaries (`fastsearchd`, `libfastsearch.so`, `fastsearch.h`), tarballs, `SHA256SUMS.txt`, and `fastsearch-engine-manifest.json`.
   - Marks versions containing `-` (e.g. `v0.3.0-beta.8`) as GitHub pre-releases automatically.
4. **Post-Release Verification**:
   - Download all release assets and verify `sha256sum -c SHA256SUMS.txt`.
   - Confirm Packagist synced the new tag and commit hash.
   - Test `composer require` + `php artisan fastsearch:install` + `php artisan fastsearch:doctor` in a clean Laravel application.
