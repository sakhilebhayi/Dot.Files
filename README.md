<div align="center">

<img src="public/img/logo.png" alt="Dot.Files" width="200" />

<h1>Dot.Files</h1>

<p>Secure, team-based digital file storage and sharing — organise, collaborate, and access your documents anywhere.</p>

[![PHP](https://img.shields.io/badge/PHP-8.4-777BB4?style=flat-square&logo=php&logoColor=white)](https://php.net)
[![Laravel](https://img.shields.io/badge/Laravel-12.x-FF2D20?style=flat-square&logo=laravel&logoColor=white)](https://laravel.com)
[![Livewire](https://img.shields.io/badge/Livewire-3.x-4E56A6?style=flat-square)](https://livewire.laravel.com)
[![PostgreSQL](https://img.shields.io/badge/PostgreSQL-16-4169E1?style=flat-square&logo=postgresql&logoColor=white)](https://postgresql.org)
[![License](https://img.shields.io/badge/license-MIT-green?style=flat-square)](LICENSE)

</div>

---

## Overview

Dot.Files is the team file storage and management platform in the Dot ecosystem. Each team gets a recursive folder tree (`objects` table, adjacency-list model) that files and folders both hang off of; teams upload, organise, search, rename, and delete files and folders, and download individual files — with single sign-on from InfoDot.

**Status:** this is a working application — real models, migrations, a Livewire file browser, and the ecosystem SSO handoff all exist and are wired together — but the domain is intentionally small. There is no S3 integration, no file previews, no version history, no sharing/collaboration layer, and no real-time notifications yet, despite earlier drafts of this README describing them. See "Features" below for what's actually implemented versus not.

---

## Features

**Implemented:**
- Recursive folder hierarchy per team, backed by a self-referential `objects` table (`staudenmeir/laravel-adjacency-list`)
- Drag-and-drop file upload (FilePond) with progress, size-limited to 100MB and restricted to an explicit set of document/image/archive/media MIME types
- Create folder, rename file/folder, delete file/folder (all scoped to the current team via `Obj::forCurrentTeam()`)
- File download, gated by `FilePolicy::download` (team-membership check)
- Full-text search across files and folders via Laravel Scout (TNTSearch driver by default)
- Ecosystem SSO — authenticate from InfoDot via `/auth/ecosystem` with a single-use Sanctum token

**Not implemented (despite being modeled or referenced elsewhere):**
- File storage is local disk (`Storage::disk('local')`) everywhere in the codebase — the `.env.example` AWS keys are present but no S3/Flysystem-S3 code exists in `app/`
- No file previews (images, PDFs, or otherwise) — the file browser only renders a download link
- No version history or restore
- No granular per-file permissions (view/edit/share) — the only authorization check is team-membership on download
- No real-time collaboration or notifications — Reverb env vars are present in `.env.example` but nothing in `app/` broadcasts or listens on them

---

## Tech Stack

| Layer | Technology |
|---|---|
| Framework | Laravel 12 + PHP 8.4 |
| Frontend | Livewire 3 + Vite 6 + Tailwind CSS 3.4 (plus legacy Bootstrap/now-ui-kit assets still loaded on some pages) |
| Auth | Jetstream 5 + Sanctum (ecosystem SSO) |
| Database | PostgreSQL 16 (shared `infodot` instance — see `DB_DATABASE` in `.env.example`) |
| Storage | Local disk (`storage/app`) via Laravel's `local` filesystem disk — no S3 integration exists in this repo |
| Search | Laravel Scout (`SCOUT_DRIVER=tntsearch` by default) |
| WebSockets | Laravel Reverb — configured via env vars only, not wired to any broadcast event |

---

## Quick Start

\`\`\`bash
git clone https://github.com/sakhileb/Dot.Files.git && cd Dot.Files
composer install && npm install
cp .env.example .env && php artisan key:generate
php artisan migrate && npm run dev & php artisan serve
\`\`\`

\`\`\`bash
bash bin/test.sh   # Run tests
\`\`\`

---

## Deploying

Production is `https://files.infodot.co.za`, one Laravel checkout on the shared Dot cPanel host, deployed only by the GitHub Actions workflows in `.github/workflows/` (the same pattern as Dot.Dopemine and Dot.Memory). Nothing is ever uploaded by hand: a cache compiled on another machine is exactly what broke `/up` before this pipeline existed.

| Workflow | When | What it does |
|---|---|---|
| `adopt.yml` (`confirm=adopt`, optional `migrate=migrate`) | once | Tars the live tree as a rollback copy, turns it into a checkout of `main` without deleting anything untracked (`.env`, `storage/`, `database/`, the Scout index), rebuilds dependencies and caches on the host, lists pending migrations (runs them only with `migrate=migrate`), checks `/up`. |
| `deploy.yml` (`confirm=deploy`) | every release | Refuses unless CI passed for the exact commit (waits for a fresh merge's run). Then maintenance mode, a SQLite snapshot in `storage/backups/pre-deploy-*.sqlite` (newest 5, mode 600; no snapshot, no deploy), `git reset --hard <that commit>`, the release history in `storage/app/deploy-history.log`, `composer install`, migrate, rebuild caches, `/up` health gate. Prints the exact rollback command. Reports the mailer and sender in force. Never touches the shared crontab: under the owner's cron order (`config/dot_cron.php`, `php artisan dot:cron-status`) only email work may run from cron, and Dot.Files needs none; the 30-day trash purge runs from the app's own traffic, at most hourly (`App\Services\TrashPurge`). |
| `rollback.yml` (`sha=…`, `confirm=rollback`) | when a release misbehaves | Returns the code to an earlier commit of `main` (the deploy log names it), with the same guards and cache rebuild as a deploy, then checks `/up`. The database is not touched; the pre-deploy snapshot is there for a deliberate manual restore. |
| `mail-config.yml` (`mode=status\|copy\|test`) | mail settings | Shows which `MAIL_*` names are set; copies InfoDot's mail settings on the host; sends one test to the `MAIL_TEST_TO` secret. Never prints a value. |
| `server-logs.yml` | when diagnosing | Read-only tail of the newest Laravel log (daily files, kept 30 days), plus the pre-deploy snapshots and release history. Fixed commands; never a remote shell. |

Before a deploy, back the database up from the InfoDot repository: `gh workflow run backups.yml -f mode=run -f keys=files`, then `-f mode=verify`.

CI (`ci.yml`) gates every pull request: the suite on PHP 8.4 and 8.5, Pint across the tree, PHPStan level 5 against `phpstan-baseline.neon`, every migration on a SQLite file, `composer audit` and `npm audit`, the committed `public/build` matching a fresh build, and an axe accessibility scan of the signed-in pages in light and dark. Response times are measured on purpose with `tests/Performance` (see `docs/programme/EA_ENTERPRISE_AUDIT.md`). Vulnerability reports: see `SECURITY.md`.

Repository secrets (set once by the owner): `DEPLOY_HOST`, `DEPLOY_USER`, `DEPLOY_SSH_KEY`, `DEPLOY_KNOWN_HOSTS`, `DEPLOY_PATH` (the checkout directory under the docroot, e.g. `~/files.infodot.co.za/dotfiles`).

Rollback: run `rollback.yml` with the commit the deploy log printed. A red deploy leaves the site in maintenance mode on purpose: inspect with `server-logs.yml`, then re-run or roll back.

Search reads each company's own records from `objects.search_text` (EA-2); the old shared TNTSearch index (`storage/objects.index`) is no longer read or written and can be deleted on the host.

## Part of the Dot Ecosystem

Dot.Files connects to [InfoDot](https://github.com/sakhileb/InfoDot) — the central hub. Log in to InfoDot once and navigate here without re-authenticating via \`/auth/ecosystem\`.

---

MIT — © SK Digital / BluPin Incorporated
