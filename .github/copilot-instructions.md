# Grocery Shopping App

## Architecture

- This is a PHP 8.1+ and MariaDB application with server-rendered HTML and
  vanilla JavaScript/CSS. It has no framework or Composer dependencies.
- `public/index.php` is the front controller. Register routes in its page map;
  put page handlers in `src/pages/` and use the existing login requirement.
  Build links with `url()` so the configured base path works locally and on
  IONOS.
- Use `auth_db()` for shared account authentication and `account_db()` for
  household data. Each account owns a separate database cloned from
  `grocery_template`; do not mix household data across accounts.
- Account provisioning supports local database creation (`auto`) and
  pre-created hosted databases (`attach`). Preserve both modes.

## App conventions

- Follow the existing procedural PHP style, `declare(strict_types=1)`, and
  shared helpers in `src/helpers.php`, `src/db.php`, and `src/menu_lib.php`.
  Reuse `lookup_crud_page()` for matching simple lookup tables.
- Bind SQL values with PDO prepared statements or the `db_*` helpers; never
  interpolate user input into SQL identifiers. Escape rendered dynamic text
  and attributes with `e()`.
- Protect state-changing requests with `csrf_verify()` and include
  `csrf_field()` in forms. Follow the existing post/redirect/get and flash
  message pattern; preserve the JSON response used by shopping checkboxes.
- Preserve the four-week menu rotation, enabled meal times, date-specific
  skips, and leftover handling. Menu ingredients are suggestions: users
  explicitly accept or dismiss them before they become shopping-list lines.
- Preserve quantity/unit fields and the raw-text fallback for quantities that
  cannot be parsed. Shopping items are ordered by the chosen store's route.

## Data and development safety

- Keep `sql/template_schema.sql` loadable into an empty database. Schema
  changes also need a migration plan for existing account databases; changing
  the template alone does not update them. Preserve the separate auth schema.
- Never run `scripts/setup_dev.sh` without explicit approval: it drops and
  recreates the auth and template databases. `scripts/import_access.php`
  wipes and reloads template data; require approval before running it too.
- Do not commit or expose credentials, `config.local.php`, Access databases,
  extracted migration data, or development browser credentials. Do not add
  authentication bypasses for development.

## Validation

- For changed PHP files, run `/opt/lampp/bin/php -l <file>` when available.
  For JavaScript automation, use `node --check <file>`. Run relevant existing
  tests if present, and exercise affected flows through the local app when
  practical, including CSRF and account isolation for related changes.
- Local setup, VS Code tasks, and deployment details are in [README.md](../README.md)
  and [Grocery-Shopping.code-workspace](../Grocery-Shopping.code-workspace).
  The **Open app in browser** task uses a separate Chromium profile.
  **Open app in internal browser** uses the local extension in
  `scripts/vscode-dev-browser/`. Both sign in to the development account;
  do not print its stored password or enable credential-bearing debugger traces.
