# RGSX Sources Manager

[Version française](./README.md)

Quick downloads:
- Windows (portable): https://github.com/RetroGameSets/rgsx-sources-manager/releases/latest/download/RGSX_Sources_Manager_Windows.zip
- PHP (hosted, minimal): https://github.com/RetroGameSets/rgsx-sources-manager/releases/latest/download/RGSX_Sources_Manager_PHP.zip

RGSX Sources Manager is an all‑in‑one tool to:
- Scrape game lists from pages/URLs (archive.org, 1fichier, myrient, edgeemu.net…)
- Edit `systems_list.json` and manage your platforms
- Edit per‑platform game lists (`games/*.json`)
- Build a ready‑to‑use ZIP package (systems_list.json, images/, games/)

This repository contains a working version that can be used:
- Locally on Windows (with bundled portable PHP)
- On a web server with PHP

---

## 1) Local usage on Windows (recommended)

Requirements: Windows 10/11. No PHP installation needed (included in `data/php_local_server`).
The PC must be able to reach MariaDB; remote access must be restricted by the host to the Manager/server IPs.

Steps:
1. Download and extract the project archive into a folder (avoid spaces if possible).
2. Open the folder and run `RGSX_Manager.bat`.
3. The script starts a small built‑in PHP server on `127.0.0.1:8088` and opens your browser at:
  - `http://127.0.0.1:8088/data/rgsx_database_manager.php`
4. Enter the MariaDB host, port, database, user, and password, then use Platforms, Games, and Scrape. Select the remember option to save the connection in an encrypted cookie in this browser.

Notes:
- If your firewall prompts for PHP access, allow local access.
- The built‑in server stops when you close the window that opened ("PHP Server").
- In the **Games** tab, sizes are displayed using the normalized units **B**, **KB**, **MB**, or **GB**.
- In **Platforms** and **Games**, click a column heading to sort the results; click it again to reverse the order. Scraper result previews can also be sorted.
- In **Platforms**, use **Proposer des correspondances** to compare platform names with ScreenScraper's official system list. Unique matches are preselected; review suggestions before selecting and saving them. Existing IDs are never overwritten. This feature requires the ScreenScraper proxy to be deployed over HTTPS.
- The Manager has no built-in database host, name, or user. `RGSX_MYSQL_HOST`, `RGSX_MYSQL_PORT`, `RGSX_MYSQL_DATABASE`, and `RGSX_MYSQL_USER` may optionally prefill the login form. The password is prefilled only when the remember option is selected.
- Remembered connection cookies are encrypted. Set `RGSX_MANAGER_REMEMBER_KEY` to keep a stable encryption key on hosted servers whose temporary directory is cleared; PHP must have `pdo_mysql` and `openssl` enabled.

---

## 2) Usage on a hosted server with PHP (accessible from any PC or mobile)

Requirements: Web Server (Apache/Nginx) + PHP 8.1 or newer.

Minimal deployment:
1. Copy `data/rgsx_database_manager.php`, `data/rgsx_catalog_db.php`, `data/rgsx_sources_manager.php`, `data/rgsx_catalog_api.php`, and `data/assets` to the server.
2. Configure your DocumentRoot (or place the files under a publicly accessible path).
3. Deploy the files together under `/rgsx/`, then open:
  - `https://your-domain.tld/rgsx/rgsx_database_manager.php`

Remarks:
- The exact path depends on your virtual host structure. The file must be reachable via HTTPS.
- For server‑side deployments, use a standard PHP/Apache setup rather than portable PHP.

### RGSX catalog API

RGSX clients must not receive MySQL credentials or connect to MariaDB directly. Deploy `rgsx_catalog_api.php` at `https://your-domain.tld/rgsx/rgsx_catalog_api.php`. The API only accepts `GET` requests for the allowlisted `manifest`, `snapshot`, and `changes` actions; it uses prepared SQL, paginates snapshots/deltas, returns no write operation, and applies a per-IP rate limit. Catalog data is intentionally public and read-only, so no hard-coded client token is treated as a secret.

In the Manager's **Platforms** tab, visibility controls temporarily hide an entire source or an individual platform from the catalog distributed to RGSX. MariaDB data is retained; on the next synchronization, clients remove only the hidden platforms and their data. When a platform is re-enabled, they download data only for those platforms.

Configure a separate, server-only database user with `SELECT` privileges only on `platforms`, `games`, `platform_assets`, `catalog_changes`, `catalog_visibility`, and `schema_meta`:

```sh
export RGSX_CATALOG_API_ENV_FILE=/srv/rgsx/secrets/catalog-api.env
```

The environment file must be outside the web root and readable only by PHP-FPM. It contains `RGSX_CATALOG_DB_HOST`, `RGSX_CATALOG_DB_PORT`, `RGSX_CATALOG_DB_NAME`, `RGSX_CATALOG_DB_USER`, `RGSX_CATALOG_DB_PASSWORD`, and optionally `RGSX_CATALOG_DB_SSL_CA`. Grant that dedicated database account `SELECT` only on the catalog tables and restrict its host to localhost when possible. Remove all RGSX client IPs from cPanel Remote MySQL. If the Windows Manager connects directly to MariaDB, allow only that trusted machine's fixed IP; if the Manager runs on the database host, use localhost and disable remote access. RGSX clients keep a local SQLite catalog cache and user state; synchronization changes catalog tables only, preserving history, downloaded games, and torrent-manifest cache.

---

## UI tour and typical workflow

The application has 4 tabs.

### 1) Scrape
- Import a data ZIP (file or URL):
  - "Load" uploads a ZIP that contains `systems_list.json`, `games/*.json`, `images/*`.
  - "Use official RGSX base" fills the URL with the official RGSX source to get a complete base you can edit.
- "URLs or HTML" area:
  - Paste one or more URLs to scrape (archive.org, 1fichier, myrient, any HTML page).
  - Paste a direct `.torrent` file URL: its content is parsed immediately and games are listed with ready-to-use download links.
  - If the URL returns a **JSON feed** (array of `[[name, url, size], …]`), entries are imported directly without an HTML parser (e.g. `rgsx_feed.php` deployed on a server).
  - `.torrent` links found while scraping an HTML page are also expanded automatically on the fly.
  - Provide a password if a 1fichier folder is protected.
  - Click "Scrape".
- Torrent file (direct upload):
  - Import a local `.torrent` file via the dedicated field; its content is parsed and games listed as a torrent source.
- Results:
  - Each detected source shows its file count and total size.
  - **Extension filter**: detected extensions (e.g. `wsquashfs`, `zip`) appear as checkboxes. Uncheck any extensions you want to exclude before attaching.
  - To attach the result to a platform: choose a platform (list) and click "Attach to platform".
  - You can also "Add all" (all results) to a chosen platform.

### 2) Platforms (systems_list.json)
- Add a platform:
  - Pick a name from the list, fill in `platform_name` and `folder`.
  - In the MariaDB Manager, the Batocera catalog can prefill the name and folder; choosing a missing Batocera system as a scrape target creates it in the catalog when merging.
  - Optional: image (`platform_image_file`). If none, the tool suggests `<platform_name>.png` by default.
- Paginated list:
  - "Per page" selector: 10 / 20 / 25 / 50 / 100 (20 by default).
  - "Prev/Next" navigation.
- Edit/Delete:
  - "Edit" opens an inline edit row to change name/folder and image.
  - "View" shows a preview if the image is available in `images/`.

### 3) Games (games/*.json)
- Import platform files:
  - Upload one or more `games/Platform.json` files (or a ZIP, recommended for >20).
- Add a row (manually):
  - Choose the platform file, then fill Name, URL, Size.
- Per‑platform display (accordion):
  - Shows the number of rows and the games table.
  - Each row has Edit/Delete. Long names and URLs are truncated (ellipsis, URL middle truncation) for readability.
- Systems pagination (tab 2) is independent from the games content.

### 4) ZIP Package
- Actions:
  - "Create ZIP": generates `games.zip` containing `systems_list.json` (root), `images/`, and `games/`.
  - "Download systems_list.json": to fetch only this file.

---

## Updating the Batocera list

From the repository root, run `php scripts/sync_batocera_systems.php` to generate `assets/batocera_systems.json` from the [Batocera systems page](https://wiki.batocera.org/systems)'s raw export. On Windows, use the bundled PHP executable: `php_local_server\php.exe scripts\sync_batocera_systems.php`. Add `--dry-run` to either command to check the download and parsing without changing the file.

Folder names that differ from the wiki short name are maintained in `assets/batocera_system_overrides.json`, keyed by Batocera short name. After syncing, deploy the generated JSON with the Sources Manager.

---

## Troubleshooting

- Built‑in server doesn’t start:
  - Ensure `data/php_local_server/php.exe` exists.
  - Run `RGSX_Manager.bat` from a folder with sufficient permissions.
- Batocera lists don’t populate:
  - Check `data/assets/batocera_systems.json` and your browser’s network console.
- Generated ZIP is empty or incomplete:
  - Make sure you added systems and games in the session before clicking "Create ZIP".

---

## License

This project bundles third‑party components (portable PHP) under their respective licenses.
