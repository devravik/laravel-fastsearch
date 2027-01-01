# FastSearch Index Format (v1)

> Status: Implemented specification (`FS-021`). All native segment writers, readers, and verification tools (`engine/`) must enforce these layouts and invariants.

## Storage Layout

On-disk layout under `storage/fastsearch/`:

```text
storage/fastsearch/
├── engine/
│   └── fastsearchd
├── sockets/
│   └── engine.sock
├── locks/
│   └── <index_name>.lock
├── logs/
│   └── engine.log
└── indexes/
    └── <index_name>/
        ├── manifest.json
        └── segments/
            ├── segment-00001/
            │   ├── documents.bin
            │   ├── terms.bin
            │   ├── postings.bin
            │   ├── trigrams.bin
            │   ├── tombstones.bin
            │   └── filters.bin
            └── segment-00002/
```

For compact single-buffer snapshots (used by in-memory VM verification and segment transfer), a self-contained segment bundle uses magic `FSS1` with the same header/CRC32C envelope.

## Binary File Envelope

Every binary segment file uses little-endian byte order:

| Offset | Size | Type | Description |
| --- | --- | --- | --- |
| `0` | `4` | `[u8; 4]` | Magic bytes (see table below) |
| `4` | `2` | `u16` LE | Format version (`1`) |
| `6` | `2` | `u16` LE | Flags (`0` reserved for v1) |
| `8` | `8` | `u64` LE | Entry / record count |
| `16` | `8` | `u64` LE | Payload byte length (excludes 24B header and 4B CRC32C trailer) |
| `24` | `N` | bytes | Payload |
| `24 + N` | `4` | `u32` LE | CRC32C checksum covering bytes `0..(24 + N)` |

### Magic Headers

| File | Magic | ASCII |
| --- | --- | --- |
| `documents.bin` | `0x46 0x53 0x44 0x31` | `FSD1` |
| `terms.bin` | `0x46 0x53 0x54 0x31` | `FST1` |
| `postings.bin` | `0x46 0x53 0x50 0x31` | `FSP1` |
| `trigrams.bin` | `0x46 0x53 0x47 0x31` | `FSG1` |
| `tombstones.bin` | `0x46 0x53 0x42 0x31` | `FSB1` |
| `filters.bin` | `0x46 0x53 0x46 0x31` | `FSF1` |
| Compact segment bundle | `0x46 0x53 0x53 0x31` | `FSS1` |

## Posting List Encoding

Posting lists contain strictly increasing internal document IDs (`u64`), encoded with delta + canonical unsigned base-128 varint:

1. `count`: unsigned varint (number of doc IDs in the list).
2. For `i = 0`: write `doc_id[0]`.
3. For `i > 0`: require `doc_id[i] > doc_id[i - 1]`; write `delta = doc_id[i] - doc_id[i - 1]`.

Decoders MUST reject:
- Truncated varints (EOF with continuation bit `0x80` set).
- Varints exceeding 10 bytes or overflowing `u64`.
- Non-canonical zero-padded continuation bytes (e.g. `0x80 0x00`).
- Zero deltas after the first entry (unsorted or duplicate document IDs).
- Counts exceeding bounded per-list limits or remaining byte capacity.

## Compact Segment Bundle (`FSS1`) Payload

1. `schema_field_count` (`u32` LE), followed by field names (`u16` LE len + UTF-8 bytes).
2. `doc_count` (`u32` LE), followed for each doc by:
   - `internal_id` (`u64` LE)
   - `external_id` (`u16` LE len + UTF-8 bytes)
   - `deleted` (`u8`, `0` or `1`)
   - `field_values_count` (`u16` LE), each `field_name_idx` (`u16` LE) + `value_len` (`u32` LE) + UTF-8 normalized bytes
3. `term_count` (`u32` LE), sorted lexicographically, each:
   - `term_len` (`u16` LE) + UTF-8 bytes
   - `postings_len` (`u32` LE) + delta-varint posting list bytes
4. `trigram_count` (`u32` LE), sorted lexicographically, each:
   - `trigram_len` (`u16` LE) + UTF-8 bytes
   - `postings_len` (`u32` LE) + delta-varint posting list bytes
5. `tombstone_count` (`u32` LE) + delta-varint list of deleted internal IDs (if `tombstone_count > 0`).

## `manifest.json` Schema (v1)

```json
{
  "format_version": 1,
  "index_name": "products",
  "generation": 12,
  "primary_key_type": "u64",
  "searchable_fields": ["name", "description", "sku"],
  "filterable_fields": ["category_id", "status"],
  "sortable_fields": ["price", "created_at"],
  "document_count": 100000,
  "active_document_count": 99850,
  "tombstone_count": 150,
  "created_at": "2026-12-31T18:00:00Z",
  "last_synced_at": "2026-12-31T18:05:00Z",
  "segments": [
    {
      "id": "segment-00001",
      "doc_count": 100000,
      "tombstone_count": 150,
      "byte_size": 4194304
    }
  ]
}
```

## Atomicity & Recovery Invariants

- Published segments are immutable (`ADR-003`). Updates write a new segment directory or bundle before updating the manifest.
- Manifest publication writes to `manifest.json.tmp.<generation>`, flushes/fsyncs, and atomically renames over `manifest.json`.
- Readers validate `file_len == 24 + payload_len + 4`, magic bytes, `format_version == 1`, checked arithmetic on counts/lengths, and trailing CRC32C **before** trusting payload data or allocating large buffers.
- Corrupt or truncated segments fail explicitly with `CORRUPT_INDEX`; recovery restores the last valid generation or flags the index for rebuild.

## Compatibility

Any breaking change to binary header layout, varint encoding, or `manifest.json` schema requires incrementing `format_version` and documenting rebuild instructions in [`compatibility.md`](compatibility.md).

---

## Extensible Index Storage Strategy (v2 / `M15` Target)

To support `M13.1` (`FS-127`/`FS-128` lazy residency) and `M15` features (persistent filters, stored documents, sortable columns, ranking statistics, facets, and optional field compression) without introducing a new incompatible file format per feature:

1. **Format Versioning & Coexistence**:
   - Readers preserve `FSS1` (`format_version = 1`) readability for existing text-only indexes.
   - New capabilities use `format_version = 2` (`FSS2` / section-directory layout) with explicit `manifest.json` `format_version = 2`.
   - Requesting v2-only features (e.g., persisted native filters or stored documents) against a v1 segment returns an explicit `REINDEX_REQUIRED` error with instructions to run `php artisan fastsearch:index` (or `scout:import`).

2. **Section Directory Table**:
   - Following the 24-byte envelope header, `v2` writes a fixed-size-entry **Section Directory** (`section_count: u32`, followed by 32-byte entries):
     - `section_id` (`u16` LE)
     - `flags` (`u16` LE — e.g., compression codec: `0` = none, `1` = zstd/lz4)
     - `reserved` (`u32` LE = `0`)
     - `offset` (`u64` LE — absolute byte offset in file)
     - `length` (`u64` LE — byte length of section payload)
     - `crc32c` (`u32` LE — section-level CRC32C checksum)
     - `entry_count` (`u32` LE or `u64` LE via extended header)
   - Unknown optional `section_id`s are safely skipped by older v2 readers if `flags` marks them optional.

3. **Standard Section IDs**:
   - `0x0001` `SCHEMA`: field names, roles (`searchable`, `filterable`, `sortable`, `stored`), and types (`string`, `integer`, `float`, `boolean`, `datetime`, `nullable`).
   - `0x0002` `DOCUMENTS`: `internal_id`, `external_id`, `deleted` flag, and optional stored document fields.
   - `0x0003` `TERMS`: sorted term dictionary + delta-varint posting lists.
   - `0x0004` `TRIGRAMS`: sorted trigram dictionary + delta-varint posting lists.
   - `0x0005` `TOMBSTONES`: deleted `internal_id` delta-varint list.
   - `0x0006` `TERM_SPARSE_INDEX`: fixed-stride sparse block offsets (`(term_prefix, offset)`) for O(log N) disk-backed binary search without hydrating all terms into heap `Map`s (`FS-128`).
   - `0x0007` `FILTER_BITMAPS`: typed equality, boolean, and null bitmaps per `filterable` field (`FS-054`).
   - `0x0008` `NUMERIC_INDEX`: sorted `(value, internal_id)` / block-min-max range index for `integer`, `float`, and `datetime` filters (`FS-055`).
   - `0x0009` `SORT_COLUMNS`: dense columnar arrays for `sortable` fields (`FS-118`).
   - `0x000A` `RANKING_STATS`: per-doc/field lengths and BM25/relevance metadata (`FS-057`).
   - `0x000B` `FACET_METADATA`: value dictionaries and pre-aggregated facet structures (`FS-122`).

4. **Lazy & Block-Level Verification (`FS-127`)**:
   - Header + Section Directory carry a dedicated CRC32C so `open_path()` validates structural integrity in microseconds without faulting in the entire segment file.
   - Individual sections validate their `crc32c` on demand (or via background/explicit `verify`).
