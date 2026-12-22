<div align="center">

# TaskMAN

**A self-hosted, project-centric hub where people and AI models share the same tasks, documents and memory.**

[![License: MIT](https://img.shields.io/badge/License-MIT-green.svg)](LICENSE)
[![Version](https://img.shields.io/badge/version-2.4.0-blue)](https://github.com/hackahealth/TaskMAN-public/releases/latest)
![PHP](https://img.shields.io/badge/PHP-%E2%89%A5%208.1-777BB4?logo=php&logoColor=white)
![MySQL](https://img.shields.io/badge/MySQL%20%2F%20MariaDB-supported-4479A1?logo=mysql&logoColor=white)
![Flutter](https://img.shields.io/badge/Flutter-Web%20%7C%20Android-02569B?logo=flutter&logoColor=white)
![MCP](https://img.shields.io/badge/MCP-230%2B%20tools-8A2BE2)
![Languages](https://img.shields.io/badge/UI-%D9%81%D8%A7%D8%B1%D8%B3%DB%8C%20%7C%20English-orange)

**English** · [فارسی](README.fa.md)

</div>

---

TaskMAN brings projects, cascading tasks, engineering documents, team memory and communications into one place on **your own server**. It is built for a team of humans working side by side with several AI models (Claude, ChatGPT, Gemini, local models) that all read and write the same data through MCP, REST or a local runner, with permissions, audit trail and human approval where it matters.

It runs on ordinary shared hosting (PHP + MySQL, no Composer, no Docker) and ships with a Flutter app for the web and Android.

## Contents

- [Why TaskMAN](#why-taskman)
- [Features](#features)
- [Architecture](#architecture)
- [Quick start](#quick-start)
- [Updating](#updating)
- [Connecting AI models](#connecting-ai-models)
- [Endpoints](#endpoints)
- [Repository layout](#repository-layout)
- [Development and tests](#development-and-tests)
- [Release history](#release-history)
- [Documentation](#documentation)
- [Contributing](#contributing)
- [License](#license)

## Why TaskMAN

- **One source of truth for people and AIs.** Every model works on the same projects, tasks, files and memory instead of separate chat histories.
- **Memory that behaves like memory.** Ranked recall, deduplication, superseding of outdated facts, and evidence on every entry. Task tools hand the relevant memories to the model automatically.
- **Built for engineering documents.** Document codes, revisions, MDL/MDR, transmittals, issue workflows, QA gates and generated DOCX/PDF that follow each project's standards.
- **Your server, your data.** Self-hosted, with storage on the server, your laptop, FTP/SFTP, WebDAV, S3, Google Drive or Dropbox.
- **Human in control.** AI results start as proposals; confirmations, issuing and destructive actions stay with people.
- **Keeps itself up to date.** The server installs new GitHub releases with a backup and automatic return to the old code; the Android app and desktop extensions follow it.
- **Persian-first, bilingual.** Full Persian and English UI, Jalali and Gregorian calendars, Persian/Latin digits.

## Features

| Area | What you get |
|---|---|
| **Projects and tasks** | Independent projects, cascading subtasks, inbox, private/team general tasks, owner and reviewer, checklists, tags, start/due/estimate, priority and stars, dependencies with cycle prevention, blocked reasons and chained-delay warnings |
| **Daily planning** | Today, overdue, this week and review dashboards; list, Kanban, Eisenhower matrix and Jalali calendar; saved views, quick add, timers and time logs, recurrence, reminders and task templates |
| **Engineering documents** | Versioned files, MDL/MDR, planned rows separate from real files, code/revision/status, virtual folders, comments and replies, dependencies, transmittals, issue stages and "valid for use" revision; the document code is the identity, so a new revision becomes a new version and DXF/DWG sheets become parts of the same document |
| **Document sync (2.2)** | Every coding, revision, status, issue, transmittal or portal publish updates MDL, MDR, project status and memory together; `check_document_sync` finds and repairs drift |
| **Reading files** | Built-in preview of PDF/Word/Excel, version history, full-text search, OCR and optional semantic retrieval with references to the source version; `get_file_content` returns text, PDF pages, images or checksummed base64 chunks directly in MCP |
| **Document generation** | DOCX/PDF from project standards, Persian/English signer names, templates and logos; a versioned project design paradigm and a six-check QA certificate bound to the exact file hash |
| **Smart memory (2.2)** | Facts, decisions, preferences and notes with versions and evidence; indexed recall with ranking by relevance, confidence, recency and kind; deduplication and topic replacement; `related_memories` on task tools; compact project context |
| **Knowledge graph** | Evidence-backed relations between files, tasks, memories, comments, commitments and transmittals; AI-proposed relations with human approval; change-impact analysis |
| **AI collaboration** | Per-connection and per-project permissions, task claiming, versioned task contracts, work runs with checkpoints and handoff, cross-model review, real or estimated token usage and model recommendations |
| **Internal AI engine** | OpenAI-compatible APIs plus native Claude/Gemini; encrypted keys, budgets, leased job queue with idempotency and retry; automatic briefs, revision summaries, embeddings and speech-to-text |
| **Scheduler roles** | Eight roles: triage, revisions, commitments, briefs, memory audit, review, overdue and execution, each driven by versioned prompts and usable from a local runner |
| **Communications** | Bale and Telegram bots (including Persian voice messages), inbound email, reply drafts, commitment extraction, daily digest and a client/consultant portal with per-project access and review codes |
| **Companies and parties (2.2)** | Company bank with official, English and short names plus logos; project parties (client, consultant, contractor, supervisor) feed headers of generated documents |
| **Proposals** | Proposal and pro-forma hub with unique Jalali numbering, status workflow, history and conversion of won proposals into projects |
| **Mobile** | Offline-first change queue with conflict handling, resumable chunked uploads, voice notes and photos, Android widgets and local notifications |
| **Storage** | Server, FTP/SFTP, WebDAV, S3, Google Drive, Dropbox and a Windows storage agent for a laptop; server-side transfer and cache, versioning, project backup and restore |
| **Enforced AI write-back (2.3)** | AIs check documents out before editing; the server refuses damaged or outdated text, keeps it in quarantine, and lists missed write-backs; brief and description history with rollback |
| **Automatic updates (2.4)** | New GitHub releases are installed by the server after a SHA-256 check and a code backup; can also be started from the settings page or through a connected AI |
| **Administration** | Users and roles, module/project/connection permissions, health page, optional Google Calendar, Persian/English UI with independent calendar and digit settings |

A detailed status of every planned feature lives in [docs/FEATURES.md](docs/FEATURES.md).

## Architecture

```mermaid
flowchart LR
    subgraph Clients
        A[Flutter web app]
        B[Android app]
        P[Client portal]
    end
    subgraph AI[AI models]
        C[Claude / ChatGPT / Gemini]
        L[Local runner + LM Studio]
    end
    subgraph Server[TaskMAN server · PHP + MySQL]
        R[REST API]
        M[MCP endpoint]
        T[(Tool registry · 230+ tools)]
        E[AI engine + job queue]
        S[Storage adapters]
    end
    BOT[Bale / Telegram / Email]
    ST[(Server · FTP · WebDAV · S3 · Drive · Dropbox · Windows agent)]

    A & B & P --> R
    C --> M
    L --> R
    R & M --> T
    T --> E
    T --> S --> ST
    BOT <--> R
```

A single tool registry backs every interface: the same operation is exposed as an MCP tool, a REST call, an OpenAPI operation for GPT Actions and Gemini function calling, and a batch entry for models without tool support.

| Component | Stack |
|---|---|
| Server | PHP 8.1+, MySQL/MariaDB, no external PHP dependencies, automatic schema migrations |
| App | Flutter (web and Android), SQLite offline store |
| Storage agent | Go 1.22, Windows tray app with autostart |
| Local runner | PowerShell + Windows Task Scheduler, LM Studio or any OpenAI-compatible endpoint |
| Relay | Cloudflare Worker for hosts that block AI providers |

## Quick start

**Requirements:** PHP 8.1+ with `pdo_mysql` and `mbstring` (plus `zip`, `curl`, `ftp` for full features), MySQL or MariaDB, HTTPS and a writable private folder.

1. **Database.** Create a database and a user with all privileges in your hosting panel.
2. **Upload.** Download `TaskMAN-server.zip` from the [latest release](https://github.com/hackahealth/TaskMAN-public/releases/latest) and extract it into your site folder.
3. **Install.** Open `https://your-domain/install.php`, enter your server address and database details, and press Install.
4. **Sign in.** Save the generated admin credentials and open `https://your-domain/app/`.

The installer creates the tables, places file storage outside the web root, writes `config.php`, creates the admin account and then locks and removes itself. Nothing in TaskMAN is tied to a fixed domain; the server address is asked at install time and every connector is generated for it.

Optional extras: LibreOffice and the project fonts for paged Office-to-PDF conversion, Poppler and Tesseract for OCR, an embedding endpoint for semantic search, and a cron job every 5 minutes for automatic updates, reminders, transfers and scheduled work.

Full guide (Persian): [docs/INSTALL.md](docs/INSTALL.md).

## Updating

**From 2.3 or older: once by hand.** Versions before 2.3 have no updater, and 2.3 does not install by itself. Back up the database, `config.php` and private storage, extract `TaskMAN-server.zip` from the [latest release](https://github.com/hackahealth/TaskMAN-public/releases/latest) over the old installation without touching `config.php` and `storage/`, and the migrations run on the first request. On 2.3 you can press **Settings → Server update → Update** instead.

**From 2.4 on**, with the cron job set up:

| Part | How it updates |
|---|---|
| Server | Reads the releases of this repository every 12 hours and installs a newer one by itself. The switch is in **Settings → Server update**, which also has the manual update and rollback |
| Through a connected AI | Ask it to update TaskMAN (`check_server_update`, `apply_server_update`, `rollback_server_update`); only for connections of the server's owner and admins |
| Android app | Offers the APK that matches the server's version |
| Claude Desktop extension, local runner, TaskMAN-Storage | Fetch their new version from your server. Copies installed before 2.4 must be reinstalled once |
| Relay | Redeployed by Cloudflare once it is connected to this repository |

Every installation is checked against `SHA256SUMS.txt`, backs up the current code first and puts it back if the new version does not run. The backup covers code, not the database. Details: [docs/UPDATES.md](docs/UPDATES.md).

## Connecting AI models

| Model | How it connects |
|---|---|
| Claude (Desktop, Code, claude.ai) | MCP connector or the bundled desktop extension and skill |
| ChatGPT | MCP connector or GPT Actions through `/api/openapi.json?profile=gpt` |
| Gemini | Gemini CLI extension, Gem instructions or function calling via OpenAPI |
| Local models | `integrations/local-runner` with LM Studio and the scheduler roles |
| Models without tools | `/api/context.md` for context and `/api/batch` to apply their JSON output |

Ready-to-install packages, generated for your own server address, are served at `/api/integrations` and inside the app under **AI → Extensions and skills**. Each connection gets its own key, project scope, capabilities and cost cap. See [docs/AI-CONNECT.md](docs/AI-CONNECT.md).

## Endpoints

Assuming an installation at `https://task.example.com`:

| Path | Purpose |
|---|---|
| `/app/` | Web app |
| `/mcp` | MCP server (Streamable HTTP) |
| `/api/tools` · `/api/tools/{name}` | Live tool list and schemas · run a tool |
| `/api/openapi.json` | OpenAPI 3.1 contract |
| `/api/batch` | Run a list of operations |
| `/api/guide.md` | The agent guide every model follows |
| `/api/integrations` | Extensions, skills, runner and connection commands |
| `/portal/` | Client and consultant portal (a separate subdomain is supported) |

## Repository layout

```
server/          PHP server: API, MCP, tools, migrations, installer, tests
app/             Flutter app for web and Android
integrations/    Claude extension and skills, Gemini CLI/Gem, local runner,
                 storage agent (Go), relay worker, file audit tool
docs/            Install, AI connection, features, upgrade guides, roadmap
legacy/          Earlier AI workspace kept for reference
```

## Development and tests

Run the server locally:

```bash
cd server
cp config.example.php config.php        # set your local database details
mysql -u <user> -p <db> < sql/schema.sql
PHP_CLI_SERVER_WORKERS=6 php -S 127.0.0.1:8080 -t public public/index.php
```

Run the tests against it:

```bash
B=http://127.0.0.1:8080 bash tests/smoke.sh
B=http://127.0.0.1:8080 python3 tests/features_test.py
```

The suite covers REST, MCP, OAuth, uploads, documents, memory, the AI engine, collaboration and a browser test. The tests write data, so use a fresh database for each full run.

Run the app:

```bash
cd app
flutter pub get
flutter run -d chrome          # or an Android device
```

The CI workflow in [.github/workflows/build.yml](.github/workflows/build.yml) lints and tests the server against MariaDB, analyzes and tests the Flutter app, and builds the server package, web app and APK. A `v*` tag publishes them as a release. Release signing uses repository secrets; no signing key is stored in this repository.

## Release history

| Version | Highlights |
|---|---|
| 1.0 | Core projects, tasks and AI connections |
| 1.1 – 1.4 | File transfer, EDMS with MDL/MDR, users and permissions, bots and email, client portal, signers, multi-destination storage |
| 1.5 | Document browser and preview, evidence-backed versioned memory, handoff, sync and backup |
| 1.6 | Issue stages, document generation, comment replies, model routing, task contracts, bilingual UI |
| 1.7 | Task manager, dashboards, recurrence and reminders, widgets, sync and system health |
| 2.0 | Internal AI engine, scheduler roles, memory graph, output quality gates, proposal workflow |
| 2.1 | Document identity with server-chosen paths, single-language MDL, project reorganization, shared AI memory |
| 2.2 | Smart memory redesign, direct file reading in MCP, ChatGPT attachment import, document sync, design paradigm, company bank and project parties, voice commands |
| 2.3 | Server update from GitHub releases, enforced AI write-back with quarantine and rollback |
| **2.4** | Automatic installation, updates through AI connectors, self-updating extensions, runner and storage app |

Release notes are in [docs/releases](docs/releases) and on the [releases page](https://github.com/hackahealth/TaskMAN-public/releases); upgrade notes are in [docs/upgrades](docs/upgrades).

## Documentation

| Guide | Topic |
|---|---|
| [INSTALL](docs/INSTALL.md) | Installation, portal, storage locations, security |
| [UPDATES](docs/UPDATES.md) | Updating the server, app and extensions; publishing a release |
| [AI-CONNECT](docs/AI-CONNECT.md) | Connecting Claude, ChatGPT, Gemini and local models |
| [FEATURES](docs/FEATURES.md) | Feature-by-feature status |
| [TEAM-MEMORY](docs/TEAM-MEMORY.md) | How shared memory, evidence and conflicts work |
| [ANDROID](docs/ANDROID.md) | Building and installing the Android app |
| [RELAY](docs/RELAY.md) | Relay for hosts that cannot reach AI providers |
| [server/README](server/README.md) | Server routes and local testing |
| [Local runner](integrations/local-runner/README.md) | Scheduler roles with LM Studio and Task Scheduler |

Most documentation is written in Persian.

## Contributing

Issues and pull requests are welcome. Please keep changes focused, add or update tests for server behavior, and never commit secrets, API keys or signing keys. Configuration belongs in `config.php` (ignored by git) and secrets in your hosting environment or CI secrets.

## License

Released under the [MIT License](LICENSE). Copyright (c) 2026 Yaghoob Tayyebi.
