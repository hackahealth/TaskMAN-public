# Updates: server and mobile app

## How an installed server updates (2.3+)
- Every 12 hours (cron) the server reads the releases of the public repository (default `hackahealth/TaskMAN-public`).
- **Automatic installation (2.4, on by default):** a newer stable release is installed by the cron and the owner and admins
  of the workspace that installed the server are told (Bale / Telegram / e-mail). Switch: **Settings → Server update →
  Install new versions automatically**. When it is off, or the host cannot do it, they get one notice per version instead.
- **By hand:** Settings → Server update → Update.
- **Through a connector (2.4):** tell a connected AI «TaskMAN را به‌روز کن». Tools: `check_server_update`,
  `apply_server_update {version}`, `rollback_server_update`. Only connections of that workspace's owner or admins with write
  access and no project limit; an admin can turn it off in the same page. The two switches themselves are for people only.
- Every installation: downloads `TaskMAN-server.zip`, checks it against the release's `SHA256SUMS.txt`, backs up the current
  code to `storage/updates/backups/` (the last 3 are kept), extracts the package and calls `/api/ping`. If writing fails or
  the new version does not run, the previous code is put back and that version is not installed by itself again. The same
  goes for a version an admin rolled back or answered with «later». `config.php` and `storage/` are never written.
- Database changes run on the next request. The backup holds code, not the database: a rollback does not undo them.
- Hosts without PHP `zip`/`curl` or with read-only code folders are told so; install `TaskMAN-server.zip` by hand.

REST (admins): `GET /api/server/update`, `POST /api/server/update/check`, `POST /api/server/update/apply {"version"}`,
`POST /api/server/update/dismiss {"version"}`, `POST /api/server/update/settings {"auto", "connector"}`, `POST /api/server/update/rollback`.

Optional `config.php` keys:
```php
'update_repo'  => 'hackahealth/TaskMAN-public', // owner/name of the repository whose releases are read
'update_api'   => 'https://api.github.com',     // a GitHub-API-compatible mirror if GitHub is blocked
'update_token' => '',                           // GitHub token, only for rate limits / private repositories
'update_auto'  => false,                        // never install by itself, whatever the switch says
'update_check' => false,                        // turn the automatic check (and GitHub APK lookups) off
```

## How the Android app updates
`GET /api/app/version` answers the APK of the server's own version: from the server (`public/downloads/TaskMAN.apk`)
when it has a current one, otherwise from the GitHub release of the same version (`source: github`). When both exist
the GitHub copy is `fallback_url`, used if the download from the server fails. The app checks on start and resume.

## How the connectors and extensions update (2.4)
| Part | How |
|---|---|
| Web connectors (claude.ai, ChatGPT, Gemini) | The tools live on the server: nothing to install |
| Claude Desktop extension (from 1.3.0) | Fetches its own new code from the server; used from the next start of Claude Desktop |
| Local runner | Replaces its files from the server twice a day (`config.json` stays); `"auto_update": false` turns it off |
| TaskMAN-Storage (Windows, from 1.1.0) | Replaces itself when the server carries another build (sha256 checked), and restarts |
| Cloudflare relay | Connected to the public repository once, Cloudflare redeploys it (docs/RELAY.md) |
| Claude skill, Gem and Gemini CLI texts | Their rules come live from `get_agent_guide`; the text itself is re-installed by hand when `_warning` says so |

The first three programs only update over https, from the server they are configured for. Copies installed before 2.4 have no
updater: install them once more from `/api/integrations`.

## Publishing a release (maintainer)
1. Set the same version in `app/pubspec.yaml` and `server/src/Guide.php` (`SERVER_VERSION`), e.g. `3.0.0+19`.
2. Write `docs/releases/<version>.md` (features and fixes; admins read it before updating).
3. Run `tools/publish.sh`. It copies the committed source to the public repository without the signing key and pushes the tag
   `v<version>` there; GitHub Actions of the public repository (free for public repositories) tests, builds and publishes
   `TaskMAN-server.zip`, `TaskMAN.apk` and `SHA256SUMS.txt`. The public repository needs the secrets
   `ANDROID_KEYSTORE_BASE64` (`base64 -w0 app/android/app/taskman-release.jks`) and `ANDROID_KEYSTORE_PASSWORD`.
   Or push the tag in the private repository: its `public-release` job does the same (Actions minutes and the secret
   `PUBLIC_REPO_TOKEN` needed).
