# Maintainer Guide

## Repository Governance

- **`main` branch**: Protected via GitHub Ruleset (`Protect Main`) — requires PRs, up-to-date branches, conversation resolution, linear history, and passing `CI Gate` check; blocks force pushes and branch deletion.
- **`v*` tags**: Protected via GitHub Tag Ruleset (`Protect Release Tags`) — restricts creation, update, and deletion to repository admins/maintainers.
- **CI/CD Security**:
  - Default `GITHUB_TOKEN` permissions are `read`.
  - Third-party actions in `.github/workflows/` are pinned to full commit SHAs.
  - Dependabot monitors `composer` and `github-actions` weekly.
  - Secret scanning, push protection, and private vulnerability reporting are enabled.

## Reviewing External Pull Requests

1. Verify the PR does not touch `.github/workflows/` to exfiltrate secrets or weaken checks.
2. Confirm `CI Gate` passed without skipped required jobs.
3. Check SQL authority (`ADR-004`), tenant isolation, transaction safety, and Blood bounds/checksums.
4. Squash-merge into `main` once all review threads are resolved.
