# Android app (Phase 2)

Native Kotlin app (Jetpack Compose, Material 3) for Android 10 and newer. It
talks only to your own backend's REST API; it never touches the game.

## 1. Install

1. Copy `azurlane-companion-<version>.apk` to the phone and open it. Android asks
   you to allow installs from that app (Files, browser, …): allow it once.
2. Play Protect may warn about an unknown developer. That is expected for a
   self-built app that isn't on the Play Store. Choose *Install anyway*.

**Updates and signing.** Android only installs an update over an existing app
when both are signed with the same key. If a new APK is signed with a different
key, uninstall the old app first. That loses only the app's own settings
(backend URL, token, cached dashboard). Your collection lives in the backend
and is not affected.

## 2. First start

1. Create a **write** token for the app (the admin token from the installer
   should stay in your password manager):

   ```sh
   curl -H "Authorization: Bearer $ADMIN" -H "Content-Type: application/json" \
        -d '{"name":"android-app","scope":"write"}' \
        http://127.0.0.1:8080/azurlane/api/system/tokens
   ```

2. Open **Settings** and enter:
   - **Backend URL**: `http://127.0.0.1:<port>/azurlane` when KSWEB runs on
     the same phone, with the port KSWEB shows for your web server (e.g. 8000
     or 8080). Use the folder that contains the API, not `/api`.
   - **API token**: the `alc_…` token from step 1.
3. Tap **Save & test**. You should see *Backend online*, the database latency
   and *Token: accepted*.

| Token scope | What works |
|---|---|
| `read` | Everything is visible; saving, deleting and importing are refused |
| `write` | Everything except the two admin functions below (recommended) |
| `admin` | Also *Reference data → Update* and table sizes under *Database status* |

## 3. Screens

| Tab | What it does |
|---|---|
| **Dashboard** | Ships owned, equipment total, fleet count, collection completion % (overall and per faction), rarity breakdown, last sync times, backend/database status. The last result is cached on the phone, so the numbers stay visible when the backend is off. |
| **Ships** | Grid with portraits, search, sort (name, level, rarity, faction, hull, LB, affinity, recently updated), owned/not-owned filter, rarity and faction filters, endless scrolling. Detail: level, limit break, affinity, retrofit state, equipment loadout (tap a slot to equip, ✕ to unequip), fleets, base stats per level/retrofit, equipment efficiency, skills, limit-break bonuses, wiki link. **+** adds a ship with reference-catalogue autocomplete. |
| **Equipment** | Stacks with category chips, rarity filter, "has free copies" filter, sorting. Detail: quantity, equipped/free counts, which ships use it, editable enhancement, quantity, stats (`name: value` lines) and notes. |
| **Fleets** | Overview cards, detail per position (flagship marked), create/edit with type, purpose, formation and slot-by-slot ship assignment. Only owned ships whose hull fits the position are offered. |
| **Import** | Pick a JSON or CSV file → automatic **preview** (a dry run on the backend) showing new/updated/unchanged/skipped/error counts, every field change, row errors and warnings, plus a duplicate-file warning → **Import now**. *Replace* asks for confirmation. History of all imports below. |
| **Settings** | Backend URL and token, connection test, refresh-on-open toggle, clear cache, reference data update, JSON backup (saved through the system file picker), database status, version. |

All validation happens twice: in the app (instant feedback) and in the
backend (authoritative). Backend validation messages are shown per field.

## 4. Security

- **Token storage**: encrypted with AES-256-GCM under a key held in the Android
  Keystore. The key can't be exported, so a copy of the app's files doesn't
  reveal the token. The token field never shows the saved token again.
- **Cleartext HTTP is blocked** except to `127.0.0.1`, `localhost` and
  `10.0.2.2` (emulator host); see `res/xml/network_security_config.xml`.
  Traffic to the phone itself never leaves the device. Any other server must
  use HTTPS, so the token is never sent in clear text over Wi-Fi.
- **Only the INTERNET permission.** Files are opened and saved through
  Android's file picker (Storage Access Framework), so the app needs no
  storage permission.
- **No backup of app data** (`allowBackup=false`, data extraction excluded).

## 5. Build from source

Requirements: JDK 17 or newer, Android SDK with **platform 37.2**
(`platforms;android-37.2`) and build-tools 37. The Gradle wrapper downloads
Gradle 9.9.4 itself.

```sh
cd android
echo "sdk.dir=/path/to/Android/Sdk" > local.properties   # or set ANDROID_HOME
./gradlew assembleDebug            # app/build/outputs/apk/debug/app-debug.apk (unminified)
```

Signed, minified release build (≈4 MB instead of ≈40 MB). Create a keystore
once, **keep it and its password safe**: future updates must be signed with it.

```sh
keytool -genkeypair -keystore ~/alcompanion-release.jks -storetype PKCS12 \
        -alias alcompanion -keyalg RSA -keysize 4096 -validity 10000

ALC_KEYSTORE=~/alcompanion-release.jks ALC_KEYSTORE_PASSWORD='…' \
  ./gradlew assembleRelease        # app/build/outputs/apk/release/app-release.apk
```

Optional: `ALC_KEY_ALIAS` (default `alcompanion`) and `ALC_KEY_PASSWORD`
(default: the keystore password). Without `ALC_KEYSTORE` the release APK is
unsigned. Keystores are git-ignored.

Toolchain: AGP 9.5 (built-in Kotlin support), Kotlin 2.5, Compose BOM
2026.12, OkHttp 5, kotlinx.serialization, DataStore, Coil 3. No DI framework
and no Retrofit: `AppContainer` wires everything by hand.

## 6. Tests

```sh
./gradlew testDebugUnitTest
```

| Suite | What it checks | Needs |
|---|---|---|
| `ApiClientTest` | Envelope decoding, auth headers, query building, error mapping (validation details, 401, non-API 404, non-JSON 200, unreachable server), empty-body POST, the `…/index.php` probe | nothing (local mock server) |
| `LogicTest` | URL normalisation, form validation and payloads, stats parsing, CSV/JSON detection, fleet payload rules | nothing |
| `BackendContractTest` | Every endpoint the app uses, decoded with the app's models against a **real** backend; create → equip → fleet → delete round trip; import previews | backend + token |
| `AppSmokeTest` | Robolectric: renders the real app against a real backend and walks through every tab, ship/equipment/fleet details and edit forms | backend + token |
| `IndexPhpFallbackTest` | Robolectric: a mock Apache that ignores `.htaccess` (web server 404 for `/api/…`, no `Authorization` header reaching PHP); Settings must offer `…/index.php`, save it and authenticate | nothing (local mock server) |

The last two are skipped unless you point them at a backend. They create only
uniquely named records and delete them again; imports are dry runs.

```sh
ALC_TEST_URL=http://localhost/azurlane ALC_TEST_TOKEN=alc_… \
  ./gradlew testDebugUnitTest --rerun
```

(`--rerun`: Gradle doesn't treat environment variables as task inputs, so
without it a previous skipped run may be reported as up to date.)

## 7. Model consistency (database → API → app)

The app mirrors the **API JSON**, never the database. Every class in
`data/api/Models.kt` maps one API object with `@SerialName` for each field.
Unknown fields are ignored, so a newer backend doesn't break an older app.

| Table | API object | Kotlin |
|---|---|---|
| `ships` (+ `ref_ships` join) | ship, `reference` in detail | `Ship`, `ReferenceShip` |
| `ship_equipment` | `ship.equipment[]` | `LoadoutSlot` |
| `equipment` | equipment, `equipped_on[]` | `Equipment`, `EquippedOn` |
| `fleets`, `fleet_ships` | fleet, `ships[]` | `Fleet`, `FleetAssignment`, `FleetShip` |
| `import_history` | import result / history | `ImportResult`, `ImportHistoryEntry` |
| `collection_stats` | `history[]` in stats | `Snapshot` |
| (computed) | collection stats, sync status, enums | `CollectionStats`, `SyncStatus`, `Enums` |

`BackendContractTest` is the check that this table stays true. Allowed values
(rarities, hull types, factions, limits such as max level 125) are loaded from
`GET /api/reference/enums` at runtime, not hard-coded.

## 8. Troubleshooting

| Message | Cause / fix |
|---|---|
| *Can't connect to 127.0.0.1:8080. Is the web server (KSWEB) running?* | Start KSWEB's web server and MySQL. Android may stop KSWEB in the background: exclude it from battery optimisation. |
| *Plain HTTP is only allowed to 127.0.0.1 / localhost* | You entered `http://` with a LAN or public address. Use HTTPS (see [remote-access.md](remote-access.md)). |
| *config/config.php has a PHP syntax error on line N* | Fix that line in `config/config.php` (often a missing comma, a missing `;` or curly "smart" quotes from the phone keyboard). Compare with `config.example.php`. |
| *The backend needs PHP 8.0 or newer* | Switch KSWEB to a PHP 8.x version (or update KSWEB). |
| *HTTP 500 with an empty response* | PHP crashed before the API could answer (older backend version without the two checks above, or a server problem). The web server's PHP error log in KSWEB names the file and line. Also open `<URL>/api/health` in the phone's browser. |
| *HTTP 500 from the web server, not from the API* | The quoted text comes from the web server itself. *"Internal Server Error … misconfiguration"* from Apache for every URL under `/azurlane` (open `<URL>/config/README.txt` in the browser: 500 there too) means Apache refuses a line in the backend's `.htaccess`: set `AllowOverride All` ([installation-ksweb.md](installation-ksweb.md), step 3). Otherwise PHP/FastCGI may not be running. |
| *HTTP 404: the API was not found at this URL* | The URL must point at the folder that contains `index.php` (e.g. `/azurlane`), without `/api`. If the quoted text is Apache's *"The requested URL was not found on this server"* while `<URL>/install.php` does open, the web server ignores the backend's `.htaccess`. **Test connection** then offers `…/azurlane/index.php`, which works without it. Fix the web server as well ([installation-ksweb.md](installation-ksweb.md), step 3): without `.htaccess` the folder protection is off. |
| *The backend rejected the API token* | Token mistyped, revoked or expired. Create a new one (section 2). |
| *This token is not allowed to do that* | `read` token used for an edit, or a `write` token for an admin function. |
| *HTTP …, but the response is not API JSON* | The URL points at a web page, not the API (often KSWEB's start page). |
| Dashboard shows *Showing saved data from …* | The backend was unreachable; the numbers are from the last successful load. |

## 9. Not in this phase

- Screenshot/OCR import is Phase 3. The `source` and `ocr_confidence` fields
  are already shown when present.
- No offline editing: changes go straight to the backend. Only the dashboard
  is cached.
