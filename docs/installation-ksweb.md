# Installing the backend on Android with KSWEB

Target: KSWEB on your phone (web server + PHP + MySQL/MariaDB), backend in a
sub-folder, e.g. `http://127.0.0.1:8080/azurlane/`.

## 0. Check your assumptions first

| Check | Why |
|---|---|
| **Which port does KSWEB really use?** | Unrooted Android apps can't bind ports below 1024, so "port 80" normally only works on a rooted phone. KSWEB's default is 8080. Use whatever URL actually opens your KSWEB start page. |
| **Which web server is active?** (KSWEB → Server: Apache, lighttpd or nginx) | `.htaccess` (URL rewriting **and** the protection of `config.php`, SQL and logs) only works on Apache. On lighttpd/nginx you must add the snippet from `deploy/` (step 3). |
| **PHP version** (KSWEB → PHP) | PHP 8.0+ with `pdo_mysql`. `mbstring`, `curl`, `openssl` recommended. |
| **MySQL/MariaDB running** | MariaDB 10.2.7+ or MySQL 5.7.8+ (JSON columns). |

## 1. Copy the files

Copy the **contents** of `backend/` to the document root, into a folder named
`azurlane`. KSWEB's default document root is `htdocs` on internal storage:

```
/storage/emulated/0/htdocs/azurlane/
├── index.php
├── install.php
├── .htaccess
├── config.example.php
├── config/  controllers/  core/  database/  middleware/
├── models/  repositories/  routes/  services/  storage/
```

The folder name is free: the base path is detected automatically
(`/azurlane`, `/al`, or the document root itself all work).

Hidden files: make sure `.htaccess` (and the `.htaccess` files inside the
sub-folders) were copied — some Android file managers skip dot-files.

## 2. Create the database and a dedicated user

KSWEB's MySQL `root` account often has **no password**. Set one, and don't
let the app use root. In phpMyAdmin/Adminer (installable from KSWEB) or the
MySQL console:

```sql
CREATE DATABASE azurlane_companion CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE USER 'alc_user'@'localhost' IDENTIFIED BY 'a-long-random-password';
CREATE USER 'alc_user'@'127.0.0.1' IDENTIFIED BY 'a-long-random-password';
GRANT SELECT, INSERT, UPDATE, DELETE, CREATE, ALTER, INDEX, DROP, REFERENCES
  ON azurlane_companion.* TO 'alc_user'@'localhost', 'alc_user'@'127.0.0.1';
FLUSH PRIVILEGES;
```

(`DROP` is only needed if you later drop tables yourself; the installer uses
`CREATE TABLE IF NOT EXISTS`.)

In KSWEB's MySQL settings (`my.ini`), make sure the server listens on
localhost only:

```ini
bind-address = 127.0.0.1
```

Otherwise anyone on the same Wi-Fi can try to log in to MySQL.

## 3. Web server configuration

**Apache:** the backend's `.htaccess` files do two jobs: they route
`/api/...` to `index.php`, and they block web access to the internal folders
(`config/`, `database/`, `storage/`, …). Apache only reads them when
`mod_rewrite` is loaded and `AllowOverride` allows it for `htdocs`. Not every
KSWEB install has that, so check it in step 6. If it is off:

1. In KSWEB → Apache, open the configuration (`httpd.conf`) in the editor.
2. Make sure this line exists and is not commented out (no `#` in front):
   ```apache
   LoadModule rewrite_module modules/mod_rewrite.so
   ```
   (Keep the module path that the other `LoadModule` lines in the file use.)
3. In the `<Directory>` block for the htdocs folder (the folder named by
   `DocumentRoot`), set:
   ```apache
   AllowOverride All
   ```
   (`AllowOverride FileInfo` is the minimum the backend's `.htaccess` files
   need.)
4. Save and restart Apache from KSWEB.

If afterwards **every** URL under `/azurlane` gives Apache's "Internal Server
Error" page, even a plain text file such as `/azurlane/config/README.txt`,
Apache refuses a line in one of the `.htaccess` files: `AllowOverride` is
narrower than the files need (older backend versions needed exactly `All`).
Apache writes the reason to its own error log, not to PHP's log. The
`ErrorLog` line in `httpd.conf` names that file; look for
`.htaccess: … not allowed here` or `Invalid command`.

**Can't find `httpd.conf` or the log?** KSWEB keeps Apache's configuration in
its private app folder, which file managers can't open, but PHP runs as the
KSWEB app and can read it. Copy `tools/ksweb-diag.php` from this repository to
the htdocs root (next to the backend folder, not into it) and open
`http://127.0.0.1:8000/ksweb-diag.php` on the phone. It shows the
`AllowOverride`, `LoadModule` and `ErrorLog` lines with their file names and
line numbers, which `.htaccess` version is installed, and the end of Apache's
error log. It is read-only, only answers requests from the phone itself, and
never reads `config/config.php`. Delete it afterwards.

Until this works, use `…/azurlane/index.php` as the backend URL (the app
offers this itself when it detects the problem). The API works the same way.
Log files stay private either way: they are `.php` files that send nothing
when requested. But `install.sql`, `config.example.php` and the source files
can be downloaded by anyone who can reach the server, so don't expose it beyond
the phone until the checks in step 6 pass.

**nginx:** add `deploy/nginx-azurlane.conf` inside the `server { }` block,
adjusting `fastcgi_pass` to the value KSWEB already uses for PHP.

**lighttpd:** append `deploy/lighttpd-azurlane.conf` to `lighttpd.conf`.

Restart the server from KSWEB afterwards.

## 4. PHP settings

In KSWEB → PHP → `php.ini`:

```ini
post_max_size = 12M
upload_max_filesize = 12M
memory_limit = 256M        ; the reference sync raises this to 512M itself when allowed
max_execution_time = 120
```

`post_max_size`/`upload_max_filesize` must be ≥ `security.max_import_bytes`
(10 MiB by default), or large imports fail with HTTP 413.

## 5. Configure and run the installer

```
cd /storage/emulated/0/htdocs/azurlane
cp config.example.php config/config.php
```

Edit `config/config.php`:

- `database.user` / `database.password` from step 2.
- `security.install_key`: 16+ random characters (password manager). Only used once.
- Leave `app.debug` = `false`.

Open `http://127.0.0.1:8080/azurlane/install.php`, enter the install key,
tick "create database" if you skipped `CREATE DATABASE`, and run it.

The installer:

1. checks PHP and extensions,
2. creates the tables (`database/install.sql`, idempotent),
3. creates the first **admin** token and shows it **once**,
4. writes `storage/install.lock`; `install.php` then returns 403 forever.

Copy the admin token into your password manager. Afterwards you can clear
`install_key` in `config.php`.

Command-line alternative (Termux, with PHP installed there):

```
php install.php --key=YOUR_INSTALL_KEY --create-database --token-name=admin
```

## 6. Verify

Replace `$T` with your token and the base URL with yours.

```bash
B=http://127.0.0.1:8080/azurlane

curl $B/api/health                                   # 200, "status": "ok"
curl -H "Authorization: Bearer $T" $B/api/sync/status # 200

# These must NOT return 200 (expect 403 or 404):
curl -o /dev/null -w '%{http_code}\n' $B/database/install.sql
curl -o /dev/null -w '%{http_code}\n' $B/storage/install.lock
curl -o /dev/null -w '%{http_code}\n' $B/config.example.php
```

(You can also open these URLs in the phone's browser.)

If `install.sql` or `install.lock` come back with 200, **stop**: the web server
is not applying the protection rules (step 3). Don't expose the server until it
does. Don't test with the `storage/logs/` folder URL: it gives 403 whenever
directory listing is off, even if the files inside are readable.

If `/api/health` gives Apache's "404 Not Found" page but
`$B/index.php/api/health` returns JSON, the web server is ignoring `.htaccess`
(step 3). Every route also works as `$B/index.php/api/...` or
`$B/index.php?route=/api/...` in the meantime.

## 7. Load the reference data (optional, recommended)

Downloads the Lycoris-AzurAPI ship catalogue (~5 MB, 900 ships) used to
identify ships, fill rarity/faction/type and compute collection completion:

```bash
curl -X POST -d '' -H "Authorization: Bearer $T" $B/api/reference/sync
```

(`-d ''` sends `Content-Length: 0`; lighttpd rejects a POST without it.)

If this fails with a cURL certificate error (error 60/77), PHP on the phone
has no CA bundle. Either download `cacert.pem` from
<https://curl.se/docs/caextract.html> to the phone and set
`reference.ca_bundle` to its path, or download `ships.json` yourself and
upload it:

```bash
curl -X POST -H "Authorization: Bearer $T" -H "Content-Type: application/json" \
     --data-binary @ships.json "$B/api/reference/sync?version=manual-2026-12"
```

TLS verification is never switched off.

## 8. Create tokens for daily use

Don't use the admin token in apps. Create one token per client, with the
lowest scope it needs:

```bash
curl -X POST -H "Authorization: Bearer $T" -H "Content-Type: application/json" \
     -d '{"name":"android-app","scope":"write"}' $B/api/system/tokens
curl -X POST -H "Authorization: Bearer $T" -H "Content-Type: application/json" \
     -d '{"name":"claude-mcp","scope":"read"}' $B/api/system/tokens
```

Revoke with `DELETE /api/system/tokens/{id}`.

## 9. Security notes specific to a phone

- **Shared storage is readable by other apps.** `htdocs` lives on
  `/storage/emulated/0`, which any app with "All files access" can read,
  including `config/config.php` (database password). Mitigations: a
  dedicated DB user limited to this database, MySQL bound to `127.0.0.1`
  (so the password is useless off the phone), and only stored token
  *hashes* in the database. Don't reuse that password anywhere.
- **The web server listens on your Wi-Fi.** KSWEB normally binds to all
  interfaces, so devices on the same network can reach the API over plain
  HTTP. Tokens are still required, but they travel unencrypted on the LAN.
  If only the phone itself (and later the tunnel) needs access, bind the
  server to `127.0.0.1` in its configuration (Apache: `Listen 127.0.0.1:8080`).
- **Change KSWEB's own web interface password** (default `admin`/`admin`).
- **Battery optimisation kills background servers.** Exclude KSWEB (and a
  tunnel app later) from battery optimisation, otherwise the API disappears
  when the phone sleeps.
- `app.debug` must stay `false` on anything reachable from outside.

Internet exposure (needed for Claude in Phase 4) is covered in
[remote-access.md](remote-access.md).

## 10. Running the automated tests

The suite in `tests/backend/ApiIntegrationTest.php` talks to a running
installation over HTTP. **It deletes all ships, equipment and fleets** and
replaces the reference catalogue with an 11-ship fixture, so point it at a
separate test installation (second folder + second database), never at your
real data:

```bash
php tests/backend/ApiIntegrationTest.php \
    --base-url=http://127.0.0.1:8080/azurlane-test \
    --token=ADMIN_TOKEN_OF_THE_TEST_INSTALL \
    --allow-destructive
```

Optional `--test-rate-limit` (blocks your IP for up to a minute) and
`--verbose`. It needs PHP CLI with the curl extension (Termux:
`pkg install php`), or run it from a PC on the same network.
