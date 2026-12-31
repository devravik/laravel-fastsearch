# FastSearch Index Format

> Status: Initial skeleton derived from `PROJECT_PLAN.md`. Define exact binary layouts, endianness, alignment, and checksums before implementing serialization or readers.

## Storage Layout

Planned on-disk layout under `storage/fastsearch/`:

```text
indexes/<model_index>/
├── manifest.json
├── metadata.bin
└── segments/
    └── segment-00001/
        ├── terms.bin
        ├── postings.bin
        ├── trigrams.bin
        ├── documents.bin
        └── filters.bin
```

## Versioning & Invariants

- Every binary segment file must include an explicit magic header and format version.
- Published segments are immutable; updates write a new segment and atomically publish a new generation in `manifest.json`.
- Readers validate file lengths, offsets, magic bytes, format versions, and document counts with checked arithmetic before reading mapped memory or allocating buffers.
- Old generations are retained while active readers depend on them.
- Recovery must either restore the last valid generation or report the index as requiring a rebuild.

## Compatibility

Any breaking change to binary segment layouts or manifest schemas requires incrementing the format version and documenting migration/rebuild behavior in [`docs/compatibility.md`](compatibility.md).
