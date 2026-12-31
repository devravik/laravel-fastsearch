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
