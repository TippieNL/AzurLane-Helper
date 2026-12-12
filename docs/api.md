# REST API reference (Phase 1)

Base URL: wherever `backend/` is served, e.g. `http://127.0.0.1:8080/azurlane`.
All paths below are relative to it (`GET /api/ships` → `http://127.0.0.1:8080/azurlane/api/ships`).

If `mod_rewrite` is unavailable, every route also works as
`/index.php/api/ships` or `/index.php?route=/api/ships`.

## Conventions

### Authentication

Every endpoint except `GET /api/health` needs an API token:

```
Authorization: Bearer alc_<48 hex characters>
```

`X-API-Key: alc_…` is accepted as an alternative. Tokens have one scope;
scopes are hierarchical:

| Scope | Allows |
|---|---|
| `read` | All `GET` endpoints except `/api/system/*` |
| `write` | `read` + creating/updating/deleting ships, equipment, fleets, imports |
| `admin` | `write` + reference data sync, `/api/system/*` (diagnostics, tokens) |

Use a `read` token for anything that only needs to look at data (the Phase 4 MCP
server will get a read token). Only SHA-256 hashes of tokens are stored; the
plaintext is shown once when the token is created.

### Response envelope

Success:

```json
{ "success": true, "data": { … }, "meta": { … } }
```

`meta` is present on list endpoints:

```json
"meta": {
  "pagination": { "page": 1, "per_page": 50, "total": 4, "total_pages": 1 },
  "filters": { "faction": "HMS" },
  "sort": { "by": "level", "order": "desc" }
}
```

Error:

```json
{
  "success": false,
  "error": {
    "code": "validation_failed",
    "message": "The submitted data is invalid.",
    "details": { "fields": { "level": ["must be an integer between 1 and 125"] } },
    "request_id": "aca347e35cd38a54"
  }
}
```

Every response carries `X-Request-Id`; the same id appears in
`storage/logs/app-YYYY-MM-DD.log.php` (JSON lines after a one-line PHP guard
that keeps the file private; read it with `tail -n +2`).

### Error codes

| HTTP | code | Meaning |
|---|---|---|
| 400 | `invalid_json`, `empty_body` | Body is not valid JSON / missing |
| 401 | `unauthorized`, `invalid_token` | Missing, unknown, revoked or expired token |
| 403 | `insufficient_scope` | Token scope too low (`details.required_scope`) |
| 403 | `https_required` | `require_https` is on and the request was plain HTTP |
| 404 | `route_not_found`, `not_found` | Unknown route / record |
| 405 | `method_not_allowed` | `Allow` header lists valid methods |
| 409 | `conflict` | Duplicate name, quantity below equipped count, last admin token |
| 413 | `payload_too_large` | Body over `max_body_bytes` (imports: `max_import_bytes`) |
| 422 | `validation_failed` | Field errors in `details.fields` |
| 422 | `import_failed`, `invalid_import`, `unsupported_format`, `too_many_rows`, `empty_import` | Import problems |
| 429 | `rate_limited` | Per-IP limit hit; see `Retry-After` |
| 429 | `too_many_auth_failures` | Too many bad tokens from this IP |
| 500 | `internal_error`, `database_error`, `server_not_configured` | Server-side problem (details only in the log) |
| 503 | `database_unavailable`, `service_degraded` | Database down / not installed |

### Pagination, sorting, filtering

List endpoints accept `page` (default 1), `per_page` (default 50, max 200),
`sort` and `order` (`asc`/`desc`). Unknown sort columns or invalid filter
values return 422 instead of being ignored.

Multi-value filters take comma-separated values: `rarity=SR,UR`.
Boolean filters accept `1/0`, `true/false`, `yes/no`.

### Value normalisation

Common abbreviations are accepted on input and stored in canonical form:

| Field | Accepted examples → stored |
|---|---|
| rarity | `N`, `common` → `Normal`; `R`; `E`, `epic` → `Elite`; `SR`, `Super-Rare` → `Super Rare`; `UR`, `Ultra-Rare` → `Ultra Rare`; `PR` → `Priority`; `DR` → `Decisive` |
| faction | `USS` → Eagle Union, `HMS` → Royal Navy, `IJN` → Sakura Empire, `KMS` → Iron Blood, `ROC`/`PRAN` → Dragon Empery, `SN` → Northern Parliament, `FFNF` → Iris Libre, `MNF` → Vichya Dominion, `RN` → Sardegna Empire, `MOT` → Tempesta. Other values (collab factions) are kept as typed |
| ship_type | `DD`, `CL`, `CA`, `CB`, `BC`, `BB`, `BBV`, `CVL`, `CV`, `BM`, `AR`, `SS`, `SSV`, `AE`, `IX`/`IXs`/`IXm`/`IXv`, `DDG` → full names |
| equipment type | `cl main gun` → `CL Gun`, `aux` → `Auxiliary`, … (unknown types are accepted with category `other`) |
| formation | `double line`, `Double-Line` → `double_line` |

Game limits enforced: level 1–125, limit break 0–3, stars 1–6, affinity 0–200,
equipment enhancement 0–13, equipment slots 1–6 (6 = augment).

---

## System

### `GET /api/health` (public)

```json
{
  "success": true,
  "data": {
    "status": "ok",
    "service": "Azur Lane Companion API",
    "version": "1.0.0",
    "time": "2026-12-11T19:41:28Z",
    "database": { "status": "ok", "latency_ms": 0, "schema_version": 1 },
    "storage": { "logs_writable": true }
  }
}
```

Returns **503** `service_degraded` with the same body under
`error.details` when the database is unreachable or not installed. Reveals no
configuration.

### `GET /api/system/info` (admin)

PHP version and extensions, database server version, missing tables, row
counts, active security settings (no secrets).

### `GET /api/system/tokens` (admin)

Lists tokens (id, name, scope, prefix, created/last used/expiry, revoked).
Never returns token values or hashes.

### `POST /api/system/tokens` (admin)

```json
{ "name": "claude-mcp", "scope": "read", "expires_at": "2027-12-31T00:00:00Z" }
```

`expires_at` is optional. Response **201**:

```json
{ "token": "alc_…", "record": { "id": 3, "name": "claude-mcp", "scope": "read", … },
  "warning": "Store this token now: it cannot be shown again." }
```

### `DELETE /api/system/tokens/{id}` (admin)

Revokes a token. Revoking the last active admin token returns **409**.

### `GET /api/sync/status` (read)

Record counts, last data change, last import, reference data version and last
sync, and the 10 most recent sync events (`import`, `export`,
`reference_ships`).

---

## Ships

A ship record is one ship design in your collection (one row per ship; the
game's duplicate copies are not tracked).

### Fields

| Field | Type | Notes |
|---|---|---|
| `id` | int | Read-only |
| `game_id` | int \| null | Reference ship id (Lycoris/AzurAPI id). Filled automatically when the name matches exactly one reference ship |
| `name` | string ≤100 | Unique (case-insensitive) |
| `rarity`, `faction`, `ship_type` | string | Required unless the ship is identified in the reference data, which then fills them |
| `level` | 1–125 | default 1 |
| `experience` | int ≥0 | default 0 |
| `stars` | 1–6 | default: reference value, else 1 |
| `limit_break` | 0–3 | default 0 |
| `retrofitted` | bool | Refused if the reference data says the ship has no retrofit |
| `retrofit_available` | bool \| null | Read-only, from reference data |
| `affinity` | 0–200 | > 100 implies `oathed` |
| `oathed` | bool | Requires affinity ≥ 100 |
| `owned` | bool | default true. Cannot be set to false while the ship is in a fleet or has equipment |
| `notes` | string ≤500 \| null | |
| `source` | `manual` \| `import` \| `ocr` | |
| `ocr_confidence` | 0–1 \| null | Reserved for Phase 3 OCR |
| `thumbnail_url` | string \| null | Read-only, from reference data |
| `equipment` | list | Detail view and write: see loadouts |
| `fleets` | list | Detail view only |
| `reference` | object \| null | Detail view only: names, class, stats, slots, skills, limit breaks, fleet tech, construction, obtain sources |

### `GET /api/ships` (read)

Filters: `search` (name contains), `faction`, `rarity`, `ship_type`
(comma-separated, abbreviations allowed), `owned`, `retrofitted`, `oathed`,
`identified` (has `game_id`), `game_id`, `min_level`, `max_level`,
`limit_break`, `updated_since` (ISO-8601).
Sort: `name` (default), `level`, `rarity`, `faction`, `ship_type`, `affinity`,
`limit_break`, `stars`, `created_at`, `updated_at`, `id`.

```
GET /api/ships?faction=HMS&rarity=SR,UR&min_level=100&sort=level&order=desc
```

### `GET /api/ships/{id}` (read)

```json
{
  "success": true,
  "data": {
    "id": 160, "game_id": 20212, "name": "Belfast",
    "rarity": "Super Rare", "faction": "Royal Navy", "ship_type": "Light Cruiser",
    "level": 125, "experience": 0, "stars": 6, "limit_break": 3,
    "retrofitted": true, "retrofit_available": true,
    "affinity": 100, "oathed": false, "owned": true,
    "notes": "Maid captain", "source": "manual", "ocr_confidence": null,
    "thumbnail_url": "https://raw.githubusercontent.com/iujab/azurlane-images/main/thumbnails/20212.png",
    "created_at": "2026-12-11T19:40:08Z", "updated_at": "2026-12-11T19:40:08Z",
    "equipment": [
      { "slot": 1, "equipment_id": 51, "game_id": null, "name": "Twin 152mm (Mk XXIII)",
        "category": "weapon", "type": "CL Gun", "rarity": "Elite", "enhancement_level": 10 }
    ],
    "fleets": [ { "fleet_id": 31, "name": "Main Fleet", "position": "vanguard", "slot": 1 } ],
    "reference": {
      "game_id": 20212, "name": "Belfast",
      "names": { "en": "Belfast", "jp": "ベルファスト", "cn": "贝尔法斯特", "code": "HMS Belfast" },
      "rarity": "Super Rare", "stars": 6, "class": "Edinburgh Class",
      "ship_type": "Light Cruiser", "retrofit_ship_type": "Light Cruiser",
      "faction": "Royal Navy", "has_retrofit": true,
      "wiki_url": "https://azurlane.koumakan.jp/wiki/Belfast",
      "stats": { … }, "slots": [ … ], "skills": [ … ], "limit_breaks": [ … ],
      "fleet_tech": { … }, "construction": { … }, "obtained_from": { … },
      "data_version": "2026-12-06T19:36:07.248Z", "synced_at": "2026-12-11T19:29:56Z"
    }
  }
}
```

### `POST /api/ships` (write) → 201

Minimal (identified from reference data; canonical spelling is stored):

```json
{ "name": "belfast", "level": 120, "limit_break": 3, "affinity": 100 }
```

Ambiguous names (e.g. two different "Enterprise") return 422 listing the
candidates; add `faction`, `ship_type` or `game_id`:

```json
{ "name": "Enterprise", "faction": "USS" }
```

Custom ship not in the reference data:

```json
{ "name": "My Ship", "rarity": "R", "faction": "kms", "ship_type": "dd" }
```

Optional `equipment` sets the loadout in the same transaction.

### `PUT` / `PATCH /api/ships/{id}` (write)

Both are **partial** updates: omitted fields keep their value.

```json
{ "level": 125, "retrofitted": true }
```

#### Loadouts

`equipment` replaces the ship's whole loadout; `[]` unequips everything:

```json
{ "equipment": [ { "slot": 1, "equipment_id": 51 }, { "slot": 5, "equipment_id": 49 } ] }
```

Rules: slots 1–6, each slot once, the equipment must exist, and a stack can't
be used more times (across all ships) than its `quantity`. Only owned ships can
hold equipment.

### `DELETE /api/ships/{id}` (write)

```json
{ "success": true, "data": { "id": 166, "name": "Javelin", "deleted": true } }
```

Removes the ship from fleets and frees its equipment.

---

## Equipment

One record per **stack**: same item at the same enhancement level, with a
`quantity`. `Twin 152mm +10` and `Twin 152mm +0` are separate stacks.

| Field | Type | Notes |
|---|---|---|
| `id` | int | Read-only |
| `game_id` | int \| null | Free-form id (no equipment reference data exists yet) |
| `name` | string ≤120 | Unique together with `enhancement_level` |
| `type` | string ≤40 | Required. Alias `equipment_type` accepted on input |
| `category` | `weapon` \| `aircraft` \| `auxiliary` \| `augment` \| `other` | Read-only, derived from `type` |
| `rarity` | Normal … Ultra Rare | Required |
| `enhancement_level` | 0–13 | default 0 |
| `quantity` | 0–100000 | default 1; can't drop below `equipped_count` (409) |
| `equipped_count`, `available_quantity` | int | Read-only |
| `stats` | object \| null | Free-form key → number/string, max 50 keys |
| `notes`, `source`, `ocr_confidence` | | As for ships |
| `equipped_on` | list | Detail view only |

### `GET /api/equipment` (read)

Filters: `search`, `category`, `type`, `rarity`, `min_enhancement`,
`max_enhancement`, `equipped`, `available`, `game_id`, `updated_since`.
Sort: `name`, `type`, `category`, `rarity`, `enhancement_level`, `quantity`,
`created_at`, `updated_at`, `id`.

### `GET /api/equipment/{id}` (read)

Includes `equipped_on: [{ ship_id, ship_name, ship_type, slot }]`.

### `POST /api/equipment` (write) → 201

```json
{ "name": "Twin 152mm (Mk XXIII)", "type": "CL Gun", "rarity": "Elite",
  "enhancement_level": 10, "quantity": 2, "stats": { "firepower": 25 } }
```

### `PUT` / `PATCH /api/equipment/{id}` (write)

Partial update.

### `DELETE /api/equipment/{id}` (write)

Also unequips it; the response lists `unequipped_from` ships.

---

## Fleets

| Field | Type | Notes |
|---|---|---|
| `name` | string ≤60 | Unique |
| `fleet_type` | `surface` (default) \| `submarine` | |
| `purpose` | `general` (default), `campaign`, `event`, `exercise`, `operation_siren`, `commission`, `other` | |
| `formation` | `line_ahead` (surface default), `double_line`, `diamond` | Must be null for submarine fleets |
| `notes` | string ≤500 \| null | |
| `ships` | list of `{ship_id, position, slot?}` | Replaces the whole composition |

Composition rules:

- Surface fleets: up to 3 `main` + 3 `vanguard`; submarine fleets: up to 3 `submarine`.
- Position must fit the hull: DD/CL/CA/CB → vanguard; BC/BB/BBV/CVL/CV/BM/AR → main;
  SS/SSV → submarine. Munition ships, sailing frigates and DDG are not restricted.
- Only owned ships; a ship appears once per fleet (it may be in several fleets).
- `slot` 1–3 is optional; omitted slots are numbered in order. Main slot 1 is the flagship.

### `GET /api/fleets` (read)

Filters: `search`, `fleet_type`, `purpose`. Sort: `name`, `fleet_type`,
`created_at`, `updated_at`, `id`.

### `GET /api/fleets/{id}` (read)

```json
{
  "id": 31, "name": "Main Fleet", "fleet_type": "surface", "purpose": "campaign",
  "formation": "double_line", "notes": null, "ship_count": 4,
  "ships": [
    { "position": "main", "slot": 1, "flagship": true,
      "ship": { "id": 163, "game_id": 20403, "name": "Hood", "ship_type": "Battlecruiser",
                "rarity": "Super Rare", "faction": "Royal Navy", "level": 120,
                "limit_break": 0, "retrofitted": false, "thumbnail_url": "…" } }
  ]
}
```

### `POST /api/fleets` (write) → 201

```json
{
  "name": "Main Fleet", "purpose": "campaign", "formation": "double line",
  "ships": [
    { "ship_id": 162, "position": "main", "slot": 1 },
    { "ship_id": 163, "position": "main" },
    { "ship_id": 160, "position": "vanguard" }
  ]
}
```

### `PUT` / `PATCH /api/fleets/{id}`, `DELETE /api/fleets/{id}` (write)

Changing `fleet_type` re-validates the existing ships.

---

## Collection

### `GET /api/collection/stats[?history_days=30]` (read)

- `ships`: `tracked`, `owned`, `not_owned`, `level_120_plus`, `max_level`
  (level 125), `max_limit_break`, `retrofitted`, `oathed`, `unidentified`
  (owned ships without `game_id`), `average_level`, `by_rarity`, `by_faction`, `by_type`
- `collection`: `reference_ships`, `owned_reference_ships`, `missing_ships`,
  `completion_percent`, `by_faction`
- `equipment`: `stacks`, `total` (sum of quantities), `equipped`, `by_category`, `by_rarity`
- `fleets`: `count`
- `history`: daily snapshots, only with `history_days` (1–366)

A snapshot for today is stored on each call.

Note: the reference catalogue contains every ship known to the dataset,
including some not (yet) released on the EN server, so 100 % may not be
reachable.

### `GET /api/collection/missing` (read)

Reference ships you don't own. Same filters as `/api/reference/ships`.

---

## Reference data (Lycoris-AzurAPI)

Stored separately in `ref_ships` and never mixed with your collection.

### `GET /api/reference/ships` (read)

Filters: `search` (EN/JP/CN names and code), `faction`, `rarity`,
`ship_type`, `has_retrofit`, `missing` (not in your collection).
Sort: `name`, `game_id`, `rarity`, `faction`, `ship_type`.

### `GET /api/reference/ships/{game_id}` (read)

Full entry including stats, skills, slots, limit breaks.

### `GET /api/reference/enums` (read)

Allowed values for clients (the Android app builds its pickers from this):
`ship_rarities`, `equipment_rarities`, `ship_types`, `known_factions`,
`equipment_types`, `equipment_categories`, `fleet_types`, `fleet_purposes`,
`formations`, `fleet_positions`, `position_capacity`, `fleet_type_positions`,
`limits`, `reference_factions`, `reference_ship_types`.

### `POST /api/reference/sync` (admin)

- No body: downloads `ships.json` from `reference.ships_url`. Skipped
  (`status: up_to_date`) when `version.json` matches the stored version, unless `force=1`.
- With a body (raw JSON or multipart `file`): imports the uploaded file.
  Optional `version=<label>`.
- `prune=1`: delete reference ships that are not in the document (your ships
  keep their `game_id`, they only lose the reference join).

Unchanged rows are skipped by content hash. After a sync, unlinked personal
ships whose name matches exactly one reference ship get their `game_id`.

```json
{ "status": "synced", "data_version": "2026-12-06T19:36:07.248Z", "ships_in_source": 900,
  "created": 889, "updated": 0, "unchanged": 11, "removed": 0, "invalid": 0,
  "personal_ships_linked": 0, "total_reference_ships": 900, "duration_ms": 137 }
```

---

## Import

See [import-formats.md](import-formats.md) for file formats and column names.

Options (query string, both endpoints):

| Option | Values | Default |
|---|---|---|
| `dry_run` | `1` = preview: runs the real import, then rolls back | `0` |
| `mode` | `merge` \| `replace` (deletes all ships, equipment, fleets first) | `merge` |
| `confirm` | must be `replace` for a non-dry-run replace | |
| `on_duplicate` | `update` \| `skip` | `update` |
| `strict` | `1` = any invalid row aborts everything (422 `import_failed`) | `0` |
| `include_unowned` | create rows marked not owned | `1` for this app's backup format, `0` otherwise |
| `type` | CSV only: `ships` \| `equipment` | `ships` |
| `filename` | label stored in the history | upload name |

An import runs in a single transaction. A preview reports exactly what a real
import would do because it executes the same code.

### `POST /api/import/json` (write)

Body: raw JSON (`Content-Type: application/json`), or multipart with field `file`.

### `POST /api/import/csv` (write)

Body: raw CSV, or multipart `file`.

### Response

```json
{
  "dry_run": false, "format": "csv", "entity_type": "ships", "mode": "merge",
  "on_duplicate": "update", "strict": false, "include_unowned": false,
  "filename": "AL_fleet_tech.csv", "checksum": "…", "previously_imported": null,
  "deleted": null, "import_id": 12, "status": "completed",
  "totals": { "rows": 4, "created": 1, "updated": 1, "unchanged": 2, "skipped": 0, "errors": 0 },
  "summary": {
    "ships": { "total": 4, "created": 1, "updated": 1, "unchanged": 2, "skipped": 0, "errors": 0 },
    "loadouts": { "applied": 0, "failed": 0 }
  },
  "rows": [
    { "entity": "ships", "row": 3, "name": "Ayanami", "action": "update",
      "changes": { "owned": { "from": true, "to": false } } }
  ],
  "rows_truncated": false,
  "errors": [],
  "warnings": [ "Ignored columns: retroHull, techBonus, techStat, …" ]
}
```

`status`: `completed`, `partial` (some rows failed) or `failed`. Row numbers
refer to the file (CSV: header = row 1). `previously_imported` warns when the
same file (by SHA-256) was imported before.

### `GET /api/import/history` (read)

Paginated list of past imports with their summaries.

---

## Export

### `GET /api/export/json` (read)

The full collection in the portable backup format (`format:
"azurlane-companion"`, `version: 1`). Ships reference equipment and fleets
reference ships by name/game_id, never by local ids, so a backup can be
imported into a fresh installation:

```
POST /api/import/json?mode=replace&confirm=replace   (body = the export document)
```

`?download=1` returns the bare document as a file attachment
(`azurlane-companion-YYYYMMDD-HHMMSS.json`).

### `GET /api/export/csv?type=ships|equipment` (read)

UTF-8 CSV with BOM (opens correctly in Excel). Cells starting with `=`, `+`,
`-`, `@` are prefixed with `'` to prevent formula injection.

---

## Limits and security

| Setting (`config.php`) | Default |
|---|---|
| `security.max_body_bytes` | 1 MiB (normal requests) |
| `security.max_import_bytes` | 10 MiB (imports, reference upload) |
| `security.rate_limit.requests_per_minute` | 240 per IP |
| `security.rate_limit.auth_failures_per_window` | 20 bad tokens per IP per 15 min |
| import rows | 5000 per file |

Responses include `X-Content-Type-Options: nosniff`, `X-Frame-Options: DENY`,
`Referrer-Policy: no-referrer`, `Content-Security-Policy: default-src 'none'`
and `Cache-Control: no-store`. CORS is off unless origins are configured.
