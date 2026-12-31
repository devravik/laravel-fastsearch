# Task Index

> Authoritative individual task state should live in GitHub Issues (`.github/ISSUE_TEMPLATE/development-task.md`). This file provides the master task breakdown (`FS-001`–`FS-090`).

## M00 - Project Foundation (`P0`)

- `FS-001` - Initialize repository structure (`None`)
- `FS-002` - Configure Composer package (`FS-001`)
- `FS-003` - Configure Blood workspace (`FS-001`)
- `FS-004` - Establish agent instructions (`FS-001`)
- `FS-005` - Configure testing and quality tools (`FS-002`, `FS-003`)

## M01 - Blood Feasibility Proof (`P0`)

- `FS-006` - Validate native functionality (`M00`)
- `FS-007` - Basic search proof (`FS-006`)
- `FS-008` - PHP communication proof (`FS-007`)
- `FS-009` - Initial comparative benchmark (`FS-008`)

## M02 - Core Search Engine

- `FS-010` - Document identifiers
- `FS-011` - Document schema
- `FS-012` - Normalization
- `FS-013` - Tokenization
- `FS-014` - Term dictionary
- `FS-015` - Posting lists
- `FS-016` - Trigram index
- `FS-017` - Prefix search
- `FS-018` - Search request representation
- `FS-019` - Native query executor
- `FS-020` - Core correctness suite

## M03 - Persistent Storage Engine

- `FS-021` - Storage specification
- `FS-022` - Posting-list compression
- `FS-023` - Index reader and writer
- `FS-024` - Memory-mapped index access
- `FS-025` - Memory budgeting
- `FS-026` - Immutable segments
- `FS-027` - Updates and deletion
- `FS-028` - Compaction
- `FS-029` - Recovery and integrity

## M04 - Native Service and Communication

- `FS-030` - Protocol specification
- `FS-031` - Unix socket server
- `FS-032` - Engine operations
- `FS-033` - Concurrency
- `FS-034` - Resource protection
- `FS-035` - PHP transport layer
- `FS-036` - Engine lifecycle

## M05 - Laravel and Eloquent Integration

- `FS-037` - Service provider
- `FS-038` - Model registration
- `FS-039` - Laravel index builder
- `FS-040` - Implement `fastSearch()`
- `FS-041` - SQL fallback
- `FS-042` - Query compatibility
- `FS-043` - Pagination
- `FS-044` - Authorization and tenant isolation
- `FS-045` - Index administration commands
- `FS-046` - Laravel integration tests

## M06 - Automatic Synchronization

- `FS-047` - Model observers
- `FS-048` - Durable change log
- `FS-049` - Change processor
- `FS-050` - Direct SQL change support
- `FS-051` - Freshness tracking
- `FS-052` - Rebuild workflow
- `FS-053` - Synchronization reliability tests

## M07 - Advanced Search Capabilities

- `FS-054` - Bitmap indexes
- `FS-055` - Numeric filters
- `FS-056` - Hybrid query planner
- `FS-057` - Relevance ranking
- `FS-058` - Typo tolerance
- `FS-059` - Autocomplete
- `FS-060` - Laravel Scout adapter

## M08 - Reliability and Security Hardening

- `FS-061` - Binary parser hardening
- `FS-062` - Protocol fuzzing
- `FS-063` - Crash recovery
- `FS-064` - Resource exhaustion
- `FS-065` - Tenant isolation
- `FS-066` - Database safety
- `FS-067` - Filesystem security
- `FS-068` - Installation security
- `FS-069` - Diagnostics safety
- `FS-070` - Stability testing

## M09 - Performance Optimization

- `FS-071` - Synthetic datasets
- `FS-072` - Competitor benchmarks
- `FS-073` - Load testing
- `FS-074` - Profile query execution
- `FS-075` - Reduce unnecessary allocations
- `FS-076` - Optimize posting-list intersections
- `FS-077` - Improve index compression
- `FS-078` - Optimize mapped-file access
- `FS-079` - Reduce PHP serialization overhead
- `FS-080` - Improve synchronization throughput
- `FS-081` - Optimize query planning
- `FS-082` - Native shared library
- `FS-083` - PHP embedded transport

## M10 - Distribution and Stable Release

- `FS-084` - Native binary packaging
- `FS-085` - Laravel installation command
- `FS-086` - Upgrade compatibility
- `FS-087` - User documentation
- `FS-088` - Technical documentation
- `FS-089` - Beta testing
- `FS-090` - Stable release
