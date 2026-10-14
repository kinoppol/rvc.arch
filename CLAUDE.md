# CLAUDE.md

This file provides guidance to Claude Code (claude.ai/code) when working with code in this repository.

## What this repo is

A **Thai-language Research Repository web app** (ระบบคลังงานวิจัย) for วิทยาลัยอาชีวศึกษาร้อยเอ็ด (Roi Et Vocational College), built from a Claude Design prototype. Stack: **vanilla PHP 8.2 + MariaDB 10.4 (PDO), zero Composer dependencies**, served under XAMPP at `http://localhost/rvc.arch/`. All UI text is Thai; years use the Buddhist calendar (2568 = 2025).

The original design prototype is preserved in [project/](project/) (`Research Repository.dc.html` + generated `support.js` runtime) — it is the visual source of truth. The live app recreates it; it does **not** reuse the prototype's `<x-dc>`/React runtime.

## Commands

- **Install / reset database (destructive):** [install.php](install.php) is a **form-based web installer** — open `/rvc.arch/install.php` in a browser to enter DB connection, admin account, app name, and a "seed sample data" toggle; it tests the connection, creates the DB, runs `sql/schema.sql` (drops & recreates tables), **writes `config/config.php` from the entered values**, creates the admin, optionally seeds 4 categories + 4 sample users + 12 research, writes `storage/uploads/sample.pdf`, and drops a `config/installed.lock` marker. CLI fallback `php install.php` uses the existing `config/config.php` (does not overwrite it) and seeds the demo with admin `somchai@rvc.ac.th` / `admin1234`. `run_install()` is the shared core used by both paths; delete/restrict `install.php` after a real deploy.
- **Lint PHP:** `"/c/xampp2/php/php" -l <file>` (CLI binary is `C:\xampp2\php\php.exe`).
- **Sync users from RVC-ONE:** `php sync_users.php` (incremental), `--full` (refetch everyone), `--type=staff|student|all`. CLI only; cron'd every 30 min by the deploy workflow. Admins also have "ซิงค์ตอนนี้" on `/admin/users`.
- **Run:** Apache + MySQL must be running in XAMPP. MySQL start (if not using the control panel): `C:\xampp2\mysql_start.bat`. App is then at `http://localhost/rvc.arch/`.
- **Local run without Apache:** `php -S 127.0.0.1:8123 <router>` where the router serves real static files and otherwise `require`s `index.php` (base-path detection resolves to `/` automatically). There is no test suite.
- **Admin login (seeded):** `somchai@rvc.ac.th` / `admin1234`.

## Architecture

Front-controller MVC-ish, no framework. Request flow: `.htaccess` rewrites everything except real files to **[index.php](index.php)**, which owns the **route table** (`[method, pattern, [Controller, action], access?]`; `{id}` captures a numeric segment) and dispatches. `access` is `'admin'` (calls `Auth::requireAdmin()`), `'login'` (any signed-in user, `Auth::requireLogin()`), or absent (public).

- **[app/App.php](app/App.php)** — config loader, base-path/URL detection (`App::url()`, `App::basePath()` — critical because the app lives in the `/rvc.arch` subdirectory, so never hardcode absolute paths), view rendering (`App::render()` wraps a view in `views/layout.php`; `App::partial()` renders to string), and the domain constants `CAT_COLORS`, `CHAPTER_NAMES`, `DEPTS`, `STATUSES`, `AUTHOR_ROLES`.
- **[app/Database.php](app/Database.php)** — shared PDO (DSN `charset=utf8mb4`, exceptions on, real prepares). `serverPdo()` connects without a DB for the installer.
- **[app/Repository.php](app/Repository.php)** — **all** SQL lives here. `decorate()` attaches the view fields the design needs (category name/colour, status badge colours, lead-author initial, short abstract) so public and admin screens stay consistent. `save()` writes a research record + its authors/keywords/chapter rows in one transaction.
- **[app/Auth.php](app/Auth.php)** — session auth against `users.password_hash` (`password_hash`/`password_verify`), regenerates id on login/logout. **Roles:** `isAdmin()` (role `ผู้ดูแลระบบ`), `requireAdmin()` (members get bounced to `/my`), `homeUrl()` (admins → `/admin`, members → `/my`; used for post-login redirect). Login also gates on account `status` (`pending`/`approved`/`suspended`).
- **[app/ResearchFormTrait.php](app/ResearchFormTrait.php)** — `buildResearchData()` + `storeUploads()` shared by `AdminController` and `MemberController` so both submit paths stay identical; the caller passes which statuses are allowed.
- **[app/helpers.php](app/helpers.php)** — globals used everywhere in views: `h()` (escape — every dynamic value in a view must go through it), `url()`, `asset()`, CSRF (`csrf_field()`/`verify_csrf()` — every POST controller calls `verify_csrf()` first), flash messages, and design helpers (`name_initial()`, `category_color()`, `status_meta()`, `role_meta()`).
- **Controllers** ([app/controllers/](app/controllers/)) — `PublicController` (home/search/detail/download), `AuthController` (login/logout + public self-registration), `AdminController` (`/admin/*`, admin only: dashboard/manage/submit/categories/users), `MemberController` (`/my/*`, teachers & students: submit + manage **their own** research only, cannot self-publish — statuses limited to `แบบร่าง`/`รอตรวจสอบ`), `AccountController` (shared `/account` change-password for any signed-in user), `SsoController` (RVC-ONE SSO: `GET /sso/login` → IdP, `POST /callback` verifies the token server-side). They read `$_GET`/`$_POST`, call the Repository, and either `App::render(...)` or `redirect()`.
- **Views** ([views/](views/)) — plain PHP templates. `layout.php` picks a chrome by `$section`: public (`partials/public_header` + `public_footer`), admin (`partials/admin_shell` = sidebar + top bar), member (`partials/member_shell` = top-bar nav), or `bare` (login/register). `views/submit.php` and `views/account.php` are shared between the admin and member areas (submit is area-aware via `$area`/`$statuses`). Inline styles are ported verbatim from the prototype for pixel fidelity; the design **tokens** (`--bg`, `--primary`, `--c1..--c5`, light/dark) live once in [assets/app.css](assets/app.css) on `.app-root[data-theme]`.

### Key behaviours to preserve

- **Publish gating:** only `status = 'เผยแพร่'` research appears on the public site (home/search/detail); an admin or the record's owner (`created_by`) can view an unpublished record's detail, and locked chapter files download only for admin-or-owner. Enforced in `Repository::search()`/`latestPublished()` and `PublicController::detail()`/`download()`.
- **Only admins publish:** members submit as `แบบร่าง`/`รอตรวจสอบ`; the server coerces any other status they POST. Admins move records to `เผยแพร่`/`ไม่เผยแพร่`.
- **Per-chapter files:** every research has 9 `research_files` rows (one per `CHAPTER_NAMES` slot), each `is_public` or locked. Downloads go **only** through `/download/{id}` (`PublicController::download`), which enforces public-vs-locked access — uploads are never served directly (denied via `storage/uploads/.htaccess` and the root `.htaccess`).
- **Client JS is enhancement only** ([assets/theme.js](assets/theme.js) theme cycle system→light→dark; [assets/admin.js](assets/admin.js) sidebar collapse, repeatable authors, keyword chips, upload preview). All server actions work without JS via POST forms.
- **Category accent colour** is positional (`CAT_COLORS[index % 5]`), matching the prototype — computed at read time, not stored.

### RVC-ONE integration (SSO + user sync)

- Settings come only from `App::oa()`: committed defaults in [config/oa.php](config/oa.php) (endpoints, `client_id=arc`, `redirect_uri=https://arch.rvc.ac.th/web/callback`), overridden by `config.php['oa']`; `client_secret` from env `OA_CLIENT_SECRET` or `config.php` — never commit it.
- [app/OaClient.php](app/OaClient.php) is the only HTTP caller (curl, stream fallback; timeouts). [app/UserSync.php](app/UserSync.php) pages through the users API and stores the API's `server_time` in `settings.oa_sync_since` **only after every page succeeds**; last run summary in `settings.oa_sync_last`.
- Users are matched by `users.oa_user_id` (= RVC-ONE `user.id` from both verify_token and the sync API) via `Repository::upsertOaUser()`; an unlinked local account with the same email is linked. Role is set only on creation. RVC-ONE-only accounts have `password_hash = ''` (password login impossible) and may have `email = NULL`.
- `/callback` is a cross-site POST with no CSRF token — the session cookie (Lax) is usually not sent, so the state is also kept in an `oa_state` cookie (SameSite=None; Secure on HTTPS). Empty state with nothing stored = IdP-initiated login (allowed). Never log `token_id`/`token_key`.

## Gotchas

- **UTF-8 everywhere.** DB is `utf8mb4`; PDO DSN sets the charset. When verifying Thai data from the Windows shell, note that **Git Bash mangles UTF-8 in command-line arguments** — `mysql -e "... 'ไทย' ..."` and `curl -F field=ไทย` corrupt the bytes. Verify by piping a UTF-8 `.sql` file (`mysql db < file.sql`) or via a PHP/HTTP client with literal strings, not argv. The app itself handles browser UTF-8 form posts correctly.
- **Credentials:** [config/config.php](config/config.php) is gitignored (defaults to XAMPP root/no-password). [config/config.sample.php](config/config.sample.php) is the template.
- `install.php` is destructive and unauthenticated — intended for local setup; remove or protect it in any real deployment.
