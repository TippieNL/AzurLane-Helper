# Import formats

There is **no official Azur Lane account API**. Nothing in this project reads
game servers or your account. Imports come from files you export yourself
(from this app or a community tool), and later from on-screen OCR (Phase 3).

## 1. Native backup format (recommended)

Produced by `GET /api/export/json`. Lossless: ships, equipment stacks,
loadouts and fleets.

```json
{
  "format": "azurlane-companion",
  "version": 1,
  "exported_at": "2026-12-11T19:41:28Z",
  "generator": "Azur Lane Companion API 1.0.0",
  "reference_data_version": "2026-12-06T19:36:07.248Z",
  "counts": { "ships": 1, "equipment": 1, "fleets": 1 },
  "equipment": [
    { "game_id": null, "name": "Twin 152mm (Mk XXIII)", "type": "CL Gun", "category": "weapon",
      "rarity": "Elite", "enhancement_level": 10, "quantity": 2, "stats": { "firepower": 25 },
      "notes": null, "source": "manual", "ocr_confidence": null, "updated_at": "…" }
  ],
  "ships": [
    { "game_id": 20212, "name": "Belfast", "rarity": "Super Rare", "faction": "Royal Navy",
      "ship_type": "Light Cruiser", "level": 125, "experience": 0, "stars": 6, "limit_break": 3,
      "retrofitted": true, "affinity": 100, "oathed": false, "owned": true, "notes": null,
      "source": "manual", "ocr_confidence": null,
      "equipment": [ { "slot": 1, "name": "Twin 152mm (Mk XXIII)", "game_id": null, "enhancement_level": 10 } ],
      "updated_at": "…" }
  ],
  "fleets": [
    { "name": "Main Fleet", "fleet_type": "surface", "purpose": "campaign", "formation": "double_line",
      "notes": null,
      "ships": [ { "name": "Belfast", "game_id": 20212, "position": "vanguard", "slot": 1 } ],
      "updated_at": "…" }
  ]
}
```

- Records are matched by `game_id` or name, never by local database id.
- Order of processing: equipment → ships → loadouts → fleets.
- A loadout entry is `{slot, name, enhancement_level}` (or `game_id` +
  `enhancement_level`, or a local `equipment_id`).
- A fleet entry refers to a ship by `game_id` or `name`; ships missing from
  the collection are left out with a message.
- `format`/`version` are optional but, when present, must be
  `azurlane-companion` / ≤ 1. `version` 2+ is refused instead of half-imported.
- Not-owned ships in a backup are restored (`include_unowned` defaults to on
  for this format).

Hand-written JSON is fine too: any subset of `equipment`, `ships`, `fleets`,
or a bare list (treated as ships):

```json
[ { "name": "Belfast", "level": 120, "limit_break": "MLB" }, { "name": "Laffey", "level": 125 } ]
```

The API response envelope (`{"success": true, "data": {…}}`) is unwrapped
automatically.

## 2. CSV

`POST /api/import/csv?type=ships` or `?type=equipment`.

Parser behaviour:

- Delimiter auto-detected: `,` `;` or tab (Excel in Dutch/German locales writes `;`).
- UTF-8 with or without BOM; Windows-1252 (old Excel "CSV") is converted to UTF-8.
- Header row required; column names are matched case-, space- and
  punctuation-insensitively (`Ship Name` = `ship_name` = `shipname`).
- Unknown columns are reported as a warning, never silently used.
- Empty cells mean "not provided" (the current value is kept on update).
- Max 5000 rows; max size `security.max_import_bytes`.

### Ship columns

| Field | Accepted column names |
|---|---|
| name | `name`, `ship name`, `ship` |
| game_id | `game_id`, `ship_id`, `ref_id`, `reference_id` |
| rarity | `rarity` |
| faction | `faction`, `nation`, `nationality` |
| ship_type | `ship_type`, `type`, `hull`, `hull_type` |
| level | `level`, `lv`, `lvl` |
| experience | `experience`, `exp`, `xp` |
| stars | `stars`, `star` |
| limit_break | `limit_break`, `limit_breaks`, `lb` (values `0`–`3`, `LB2`, `MLB`) |
| retrofitted | `retrofitted`, `retrofit`, `is_retrofitted`, `retro` |
| affinity | `affinity`, `aff` |
| oathed | `oathed`, `oath`, `is_oathed`, `married` |
| owned | `owned`, `is_owned`, `obtained`, `is_obtained` |
| notes | `notes`, `note`, `comment`, `comments` |

Booleans accept `1/0`, `true/false`, `yes/no`, `y/n`, `x`, `✓`, `owned`,
`obtained`, `not owned`, `-`.

Columns from this app's own CSV export that are informational (`id`,
`category`, `equipped_count`, `available_quantity`, `created_at`,
`updated_at`, `retrofit_available`, `thumbnail_url`) are ignored without a
warning.

Example (Excel, Dutch locale):

```csv
Ship Name;Rarity;Nation;Type;Lv;LB;Affinity;Oath
Belfast;SR;HMS;CL;120;MLB;100;yes
```

### Equipment columns

| Field | Accepted column names |
|---|---|
| name | `name`, `equipment_name`, `equipment`, `gear`, `item` |
| game_id | `game_id`, `equipment_id`, `ref_id` |
| type | `type`, `equipment_type`, `kind` |
| rarity | `rarity` |
| enhancement_level | `enhancement_level`, `enhancement`, `enhance`, `plus`, `level`, `lv` (`+10` accepted) |
| quantity | `quantity`, `qty`, `count`, `amount` |
| stats | `stats` (a JSON object in the cell) |
| notes | `notes`, `note` |

```csv
name,type,rarity,enhancement,qty,stats
Quadruple 356mm Main Gun Mount,BB Gun,Elite,+10,3,"{""firepower"": 45}"
```

## 3. Third-party tools (investigated)

I checked the community tools that could hold an existing Azur Lane collection.
None of them reads the game account; they are all manual trackers.

### Azur Lane Fleet Tech Tracker (Retropaint) — **supported**

Source: <https://github.com/Retropaint/azur-lane-fleet-tech-tracker>
(`src/app/services/csv.service.ts`).

Its CSV export (`AL_fleet_tech.csv`) has one row per ship:

```
name,id,level,isObtained,faction,rarity,hull,retroHull,techBonus,techStat,appliedHulls,obtainStat,obtainBonus,obtainAppliedHulls,techPoints,obtainTechPoints,mlbTechPoints
Javelin (Retrofit),3045,110,true,HMS,Super-Rare,DD,DD,1,TRP,DD,HP,2,DD,9,3,5
```

How it is interpreted:

- Ships are matched by name (the tracker's `id` is a wiki id, not the game id,
  and is ignored).
- `Name (Retrofit)` only means the ship **has** a retrofit and the tracker's
  "retrofit forms" setting was on. The tracker does not record whether you
  actually retrofitted the ship, so `retrofitted` is **not** set from it, and
  the raised retrofit rarity it writes is ignored in favour of the reference data.
- `isObtained=false`: new ships are skipped (the export lists every ship in
  the game); existing ships are set to not owned. The placeholder level of
  unobtained ships is ignored.
- `MISC` faction (collabs) is treated as unknown; the reference data fills it in.
- Tech columns are ignored (warning). What you gain: ownership and levels.

Use `dry_run=1` first: it shows exactly which ships would be created or changed.

### Azur Lane Fleet Tool / "AzurLaneFleet" (x94fujo6rpg) — **not supported**

Source: <https://github.com/x94fujo6rpg/AzurLaneFleet>.
Exports a `.alft` file (`JSON!md5`) describing fleet layouts. Owned ships and
equipment are stored as LZString-compressed sets of the tool's internal ids,
with **no level, limit break or affinity**. Importing it would mean
reverse-mapping internal skin ids for ownership flags only; not worth the
fragility. Recreate fleets via the API instead.

### avalon-azurlane — not supported

Source: <https://github.com/Avalon1230/avalon-azurlane>. Has a JSON export
of its own data model; no stable, documented format to target.

## 4. Reference data (not a collection import)

`POST /api/reference/sync` accepts a Lycoris-AzurAPI / AzurAPI `ships.json`
(object keyed by id or list). This fills the separate reference catalogue,
never your collection. See [api.md](api.md#reference-data-lycoris-azurapi).
