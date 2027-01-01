# Contribution Workflow

1. **Issue**: Open a Bug Report, Feature Request, or Performance Issue using `.github/ISSUE_TEMPLATE/`.
2. **Fork & Branch**: Fork `devravik/laravel-fastsearch` and branch from `main` (`feat/...`, `fix/...`, `perf/...`, `docs/...`, `test/...`, `refactor/...`).
3. **Implement & Test**: Write focused tests first, follow `AGENTS.md`, and verify locally (`pint`, `phpstan`, `phpunit`, `blood check/lint/test`).
4. **Pull Request**: Fill out `.github/PULL_REQUEST_TEMPLATE.md` completely, including benchmark evidence for performance changes.
5. **CI Gate**: All required jobs (`PHP/Laravel` matrix, `Blood Engine`, `MySQL 8.0` & `8.4` integration, and `CI Gate`) must pass.
6. **Review & Merge**: Maintainers review code against `AGENTS.md` and security/correctness boundaries, then squash-merge into `main`.
