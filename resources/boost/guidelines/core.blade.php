# Laravel FastSearch

Laravel FastSearch accelerates selected Eloquent search operations using a native local search index. The SQL database remains the authoritative source.

## Usage

Use existing registered searchable models. Use the FastSearch APIs documented by the installed package version. Do not invent search methods or configuration options.

## Query Composition

Preserve model scopes, tenant restrictions, authorization, soft deletes, and existing Eloquent filters. Do not bypass the SQL database when retrieving authoritative model records.

## Index Management

Use documented FastSearch Artisan commands. Ensure indexes exist and synchronization is configured. Do not assume an index is strongly consistent with uncommitted or recent database changes.

## Performance

Do not use FastSearch for ordinary primary-key lookups or already efficient indexed SQL operations. Prefer FastSearch for expensive supported text-search workloads. Measure performance before claiming improvement.
