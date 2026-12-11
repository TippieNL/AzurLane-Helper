# Azur Lane Companion

A self-hosted companion for Azur Lane (EN): track your ships, equipment and
fleets on your own phone, and later let Claude read that data through a
read-only MCP server to give advice.

It never touches the game client or your account: no APK changes, no memory
reading, no account API (there is no official one). Data comes from manual
entry, file imports, and later from screenshots you capture yourself with
Android's normal screen-capture permission.

## Status

| Phase | Scope | Status |
|---|---|---|
| **1** | PHP/MySQL REST backend: schema, auth, ships, equipment, fleets, import/export, reference data, health | **Done, tested** |
| **2** | Android app (Kotlin, Jetpack Compose, Material 3, Android 10+): dashboard, ships, equipment, fleets, import, settings | **Done, tested** |
| 3 | OCR import (MediaProjection + ML Kit, confidence scores, manual correction) | Not started |
| 4 | Read-only MCP server for Claude over HTTPS | Not started |
| 5 | Analysis and recommendations | Not started |

## Repository layout

```
backend/                 PHP 8.0+ API (copy this folder to the web server)
├── index.php            front controller: every /api/* request
├── install.php          one-time installer (locked after first run)
├── .htaccess            Apache rewrite + access rules
├── config.example.php   configuration template → config/config.php
├── config/              config.php lives here (git-ignored)
├── core/                framework: App, Router, Request/Response, Database,
│                        Validator/Rule, Container, Pipeline, Logger, errors
├── middleware/          CORS, error boundary, HTTPS, rate limit, size limit, auth
├── controllers/         thin HTTP layer, one per resource
├── services/            business rules (ships, equipment, fleets, import,
│   └── Import/          export, reference sync, collection stats, tokens)
├── repositories/        all SQL (prepared statements only)
├── models/              row → API representation, game constants (GameData)
├── routes/api.php       route table with auth scopes
├── database/install.sql schema (idempotent)
└── storage/logs/        JSON-lines logs (not web-accessible)
android/                 Android app (Gradle project, see docs/android.md)
└── app/src/main/java/io/github/tippienl/alcompanion/
    ├── data/api/        REST client (OkHttp), DTOs mirroring the API JSON
    ├── data/settings/   DataStore settings, Keystore-encrypted token
    ├── data/cache/      last dashboard snapshot (offline view)
    └── ui/              Compose screens: dashboard, ships, equipment,
                         fleets, importer, settings, common components
deploy/                  verified nginx and lighttpd snippets
docs/                    API reference, install, import formats, remote access
tests/backend/           HTTP integration test suite + reference fixture
```

## Quick start

1. Copy `backend/` to your web root as `azurlane/`.
2. Create a MySQL database + user, copy `config.example.php` to
   `config/config.php` and fill in credentials and an `install_key`.
3. Open `/azurlane/install.php`, run it, save the admin token it shows once.
4. `curl http://127.0.0.1:8080/azurlane/api/health`

Full guide for the phone: [docs/installation-ksweb.md](docs/installation-ksweb.md).

Then install the app, create a `write` token for it and enter the URL and
token under Settings: [docs/android.md](docs/android.md).

## Documentation

- [docs/api.md](docs/api.md): every endpoint, fields, filters, errors, examples
- [docs/android.md](docs/android.md): app install, first start, screens,
  security, building a signed APK, tests, model consistency, troubleshooting
- [docs/import-formats.md](docs/import-formats.md): backup JSON, CSV columns,
  which third-party trackers can be imported (and why others can't)
- [docs/installation-ksweb.md](docs/installation-ksweb.md): KSWEB setup,
  security notes, running the tests
- [docs/remote-access.md](docs/remote-access.md): HTTPS tunnel, what Claude's
  connectors require (Phase 4 preparation)

## Endpoints at a glance

| Method | Path | Scope |
|---|---|---|
| GET | `/api/health` | public |
| GET / POST | `/api/ships` | read / write |
| GET / PUT / PATCH / DELETE | `/api/ships/{id}` | read / write |
| GET / POST | `/api/equipment` | read / write |
| GET / PUT / PATCH / DELETE | `/api/equipment/{id}` | read / write |
| GET / POST | `/api/fleets` | read / write |
| GET / PUT / PATCH / DELETE | `/api/fleets/{id}` | read / write |
| GET | `/api/collection/stats`, `/api/collection/missing` | read |
| POST | `/api/import/json`, `/api/import/csv` | write |
| GET | `/api/import/history` | read |
| GET | `/api/export/json`, `/api/export/csv` | read |
| GET | `/api/sync/status` | read |
| GET | `/api/reference/ships`, `/api/reference/ships/{game_id}`, `/api/reference/enums` | read |
| POST | `/api/reference/sync` | admin |
| GET | `/api/system/info`, `/api/system/tokens` | admin |
| POST / DELETE | `/api/system/tokens`, `/api/system/tokens/{id}` | admin |

## Design decisions

- **No physical `/api/ships/` etc. folders.** API paths are routes handled by
  `index.php`. Real directories with those names would make Apache serve or
  list them instead of rewriting, so they are deliberately absent.
- **No `/mcp` folder yet.** The MCP server is Phase 4; it will be a separate,
  read-only entry point that uses the same services.
- **Reference data is separate.** Ship stats, skills and names come from the
  community dataset [Lycoris-AzurAPI](https://github.com/iujab/Lycoris-AzurAPI)
  (unofficial, GPL-3.0) into `ref_ships`. Your collection only stores what you
  own and links to it by `game_id`. Nothing is invented when the dataset lacks it.
- **Extra tables** beyond the original list: `ref_ships` (reference
  catalogue), `rate_limits`, `app_meta` (schema/reference versions).
- **One record per ship design.** Duplicate copies of the same ship aren't
  tracked (rarely relevant for planning; can be added if needed).
- **Equipment is tracked as stacks** (same item + enhancement level, with a
  quantity), and loadouts can't use more copies than you own.
- **Imports are transactional**; a preview (`dry_run=1`) runs the real import
  and rolls it back, so the preview is exactly what will happen.
- **Tokens:** random 192-bit, only SHA-256 hashes stored, scopes
  `read < write < admin`. Claude will only ever get a `read` token.
- No external PHP dependencies (no Composer); runs on stock KSWEB PHP.

## Data model notes for API clients

The Android app mirrors the API's JSON, not the database:

- Enumerations come from `GET /api/reference/enums`; don't hard-code them.
- `id` is the local database id; `game_id` is the reference id and may be null.
- Booleans are JSON booleans; timestamps are UTC ISO-8601 (`…Z`).
- `ocr_confidence` (0–1) and `source` (`manual`/`import`/`ocr`) exist on ships
  and equipment for Phase 3.
- PUT/PATCH are partial updates: omitted fields keep their value.

## Tests

**Backend:** `tests/backend/ApiIntegrationTest.php`: 62 end-to-end checks over HTTP
(auth and scopes, validation, game rules, loadouts, fleets, imports including a
real Fleet Tech Tracker CSV, backup round trip, CSV export, limits, routing
fallbacks, file protection). Verified on Apache + mod_php, nginx + PHP-FPM and
lighttpd + php-cgi with PHP 8.3 and MariaDB 10.11. **Destructive: run it
against a test installation only.** See
[docs/installation-ksweb.md](docs/installation-ksweb.md#10-running-the-automated-tests).

**Android:** `cd android && ./gradlew testDebugUnitTest`: API client and form
logic unit tests, plus a contract test (every endpoint decoded with the app's
models) and a Robolectric UI walk-through of all screens, both against a real
backend when `ALC_TEST_URL`/`ALC_TEST_TOKEN` are set. See
[docs/android.md](docs/android.md#6-tests).

## Licence notes

`tests/backend/fixtures/reference-ships.json` is an excerpt of
Lycoris-AzurAPI data (GPL-3.0). The application downloads the full dataset at
runtime rather than bundling it. Azur Lane is a trademark of its respective
owners; this is an unofficial fan project.
