# Deployment Topology (`v0.3.0-rc.1`)

`devravik/laravel-fastsearch` is designed as a **single-host native search accelerator** for Laravel applications.

## Supported Topology (`v0.3.0-rc.1`)

- **Single application + daemon host**: `fastsearchd` runs on the same host as the PHP-FPM / Octane / queue workers, communicating over a local Unix domain socket (`0600` permissions, peer-UID verified).
- **Local SSD / ext4 index storage**: Segment files (`FSS1` v2) and `manifest.json` live on local filesystem storage (`storage/app/fastsearch`), not on shared network filesystems (NFS/SMB/EFS), because `mmap_ro` and atomic `rename()` semantics require local POSIX filesystem guarantees.
- **Process supervision**: Run `fastsearchd` under `systemd`, Supervisor, or a container entrypoint alongside your Laravel queue/sync workers (see [installation.md](installation.md)).
- **Authoritative database**: MySQL 8.0 / 8.4 (or SQLite for development/testing) remains the single source of truth; the native index is derived, disposable, and rebuildable.

## Multi-Server & Horizontal Scaling Limitations

Multi-server deployments (multiple web/app nodes behind a load balancer) are **not supported as a shared-index topology** in `v0.3.0-rc.1`:

1. **No distributed index replication**: `fastsearchd` does not ship segment replication or consensus across nodes.
2. **Do not share `storage/app/fastsearch` over NFS/EFS**: Concurrent `mmap_ro` readers and atomic manifest swaps across hosts over network filesystems can cause stale page reads or `SIGBUS` on truncation/unlink.
3. **Per-node local daemon (advanced / experimental only)**: If you run multiple app servers, each server must maintain its own local `fastsearchd` instance and local index directory, and consume synchronization events independently (or route search/indexing to a single designated node). Automated multi-node fan-out is out of scope for `v0.3.0-rc.1`.

## Synchronization & Drift Recovery

- **Recommended production defaults**: Set `FASTSEARCH_SYNC_DRIVER=outbox` and `FASTSEARCH_SCOUT_DURABLE_SYNC=true` (with `php artisan migrate` and `php artisan fastsearch:sync` supervised alongside your queue workers) so rolled-back transactions never leave phantom index changes and post-commit daemon outages recover automatically.
- **Bulk / direct SQL writes**: On MySQL 8.0 / 8.4, install optional database triggers via `php artisan fastsearch:watch <Model>` (and remove with `fastsearch:unwatch <Model>`) so `UPDATE`/`DELETE` queries bypassing Eloquent still enqueue into `fastsearch_changes`.
- **Periodic reconciliation**: Run `php artisan fastsearch:reconcile --all --repair` on a schedule (or `--dry-run` in monitoring) to detect and repair any missed or obsolete documents.
- **Health checks**: Use `php artisan fastsearch:status` and `php artisan fastsearch:doctor --json` to monitor daemon availability, pending/failed outbox counts, and indexing lag.
