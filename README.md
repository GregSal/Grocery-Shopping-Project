# Grocery Shopping App

A PHP + MariaDB web app for household grocery management:

1. **Menu planning** — a 4-week rotating meal calendar (breakfast / lunch /
   dinner / snacks, each can be turned off; individual meals can be skipped;
   dinners can supply later "leftover" lunches). Tick the week tabs to compare
   multiple weeks, with the current week selected by default. Weekdays share
   rows and each meal time groups the selected weeks together.
   On narrow screens, expand a day to compare and edit the selected weeks,
   grouped by meal time. Save selected weeks saves every day of the checked
   weeks, including collapsed ones; unchecked weeks are not changed.
   Type a meal name and choose a matching recipe or leftover from the list.
   Menu review can show any inclusive date range from today through the end
   of the current rotation's week 4; skips apply to those specific dates.
   The selected review range supplies the default dates for shopping-list
   suggestions during the current login session. Review dates apply when
   changed; save pending menu edits first. Shopping-list days also accepts
   manually entered whole numbers from 1 through 28.
2. **Shopping list builder** — the menu *suggests* groceries for a date range;
   you accept ("need it") or dismiss ("have it at home") each suggestion and
   add anything else manually. Menu ingredients and keep-in-stock staples
   appear together, grouped by category sort order and alphabetized within
   each category. The "Show" frame has "Show Need It" and "Show Have It"
   checked by default; uncheck either to hide those suggestions.
   "Show all items" overrides these choices and displays the full catalog,
   including inactive items and both needed and have-it selections.
   Needed, have-it, and unselected suggestions have distinct colors and labels;
   items not kept in stock also have an amber dashed border and label. The
   subtext lists the meals and/or "Keep In stock".
   On narrow screens, expand categories to review their suggestions; the Review
   List uses stacked rows rather than a wide table.
   Selecting "Need it" keeps a suggestion visible and marks it as needed.
   Entering details such as an amount, brand, or "cherry" also marks it
   needed when the field loses focus. After a suggestion is updated, the page
   returns to that suggestion, or the next one if it is no longer visible.
   The Review List shows the selected date range; changes to item details save
   when the field loses focus and return to the same list row. It also shows
   each catalog item's "Keeps for" value in days, when set.
   Menu ingredients are suggested only for meals from today onward that fall
   within the item's keeping time, measured from today. An empty value means
   no limit, and zero means the meal must be today. Stocked items, existing
   selections, and Show all remain visible regardless of this limit.
3. **Sorted shopping view** — the list ordered by your route through a chosen
   store (sections/aisles in walking order), phone-friendly with tap-to-check.
   Use an item's Location control to move it to another section.
   On narrow screens, quantities and location controls appear below item names.
4. **Items** — editing, saving, or cancelling returns to the item row while
   retaining the current category and search filters. If a saved item no longer
   matches the filters, the page returns to the former next item if still visible.
   Select column headings to sort; select one again to reverse it. Previously
   selected columns remain as secondary sorts, and filters retain the sort.
   Set "Keeps for" to a whole number of days, or leave it blank for no limit.
   Manage categories by dragging their handles into order, or focus a handle
   and use the up and down arrow keys. New categories are added at the end.
5. **Recipes** — type an existing ingredient's name to find it when adding
   ingredients. Deleting a recipe retains the current filters and returns to a
   neighboring recipe.
6. **Stores** — duplicate a store with a new name to copy its ordered route
   and item placements. The original and copy can then be edited independently.

Plain PHP (no framework, no Composer) + PDO/MariaDB + vanilla JS, so
deployment is a file upload and a database import.
On narrow screens, use the header's Menu button for navigation and logout.
Items, recipes, ingredient editing, stores, and lookup pages use stacked rows
on narrow screens; item, recipe, and store-placement sorting remains available.

## Accounts and databases

| Database | Purpose |
|---|---|
| `grocery_auth` | central `accounts` table and reserved database pool |
| `grocery_template` | reference data; the starting point for every new account |
| `grocery_acct_<name>` | one database per account, cloned from the template at signup |

Several people can share one login. Separate logins may also deliberately
share a household database; otherwise their data is independent.

### Account settings

Open the account name in the header (or the mobile Menu) to change the login
name or password and manage the household database. Enter the current account
password to open Account and again for each change. Leaving the Account page
locks it again. New account passwords on this page must be nonempty;
signup retains its eight-character minimum.

Enter database connection details to update them or connect to an existing
compatible household database. A completely blank database is initialized
from the template. The stored database password is never displayed; choose
whether to keep it or replace it, including with an empty password when needed.
Host, port and user may inherit configured defaults.

Starting a new household uses an available reserved blank database or creates
one in `auto` mode. Alternatively, supply a pre-created blank database.
Hosted `attach` mode cannot create provider databases. Switching or
disconnecting does not copy or delete the previous data; an unlinked database
remains registered for administration. Other accounts sharing it are unaffected.
A disconnected login can access only Account and logout until it reconnects.
Existing databases must have a compatible household schema; apply any required
household migrations before connecting.

### Encrypted connection files

Account can export its current connection; the administrator's Databases page
can also export a registered, reachable, non-protected connection. Choose a
nonempty file password and enter it again to download a `.gdb` file. To use it,
select the file and enter its password during signup or on Account, then submit.
This shares a connection, not a copy of the household data. A blank database
is initialized from the template.

The file contains the effective database name, host, port, user and password,
encrypted using AES-256-GCM and PBKDF2-HMAC-SHA-256 (600,000 iterations).
PHP's OpenSSL extension is required. The app cannot recover a lost file
password. Use HTTPS and send the file password separately over a secure channel.
Use a strong file password; someone with a copied file can try password guesses
without using the app.
Anyone with the file and its password can extract and use the database
credentials. Inherited credentials may grant access to authentication,
template, or other databases; share files only with trusted recipients.
Hosts such as `localhost` or `127.0.0.1` refer to the importing server and may
not identify the original server from another installation.

## Independent administration

Open `<base_url>/admin.php` directly (locally,
`http://localhost/grocery/admin.php`). There is no admin link in household
navigation. The console has one separately configured username/password and
a separate session; household accounts cannot access it.

Before deploying to an existing installation, apply
`sql/migrations/009_admin_console.sql` to **only the auth database**, after
migration 008. Fresh installations use the updated auth schema. No template
or household schema migration is required for administration.
For encrypted connection files and per-database ports, back up the auth
database and apply `sql/migrations/010_account_database_port.sql` after 009
to **only the auth database** before deploying this version. Existing rows
inherit the configured port. No household or template migration is needed.
Before reverting to older code, back up and review connections using nondefault
ports: older code ignores the per-database port.

In private `config.local.php`, set `admin_username` and
`admin_password_hash`. Administration is disabled until both are configured.
Generate a hash locally without putting the password in shell history or
process arguments, for example:

```bash
read -r -s -p 'New admin password: ' ADMIN_PASSWORD; printf '\n'
printf '%s' "$ADMIN_PASSWORD" | /opt/lampp/bin/php -r \
  'echo password_hash(stream_get_contents(STDIN), PASSWORD_DEFAULT), PHP_EOL;'
unset ADMIN_PASSWORD
```

On IONOS, the unversioned `php` command may not be the PHP CLI and can reject
`-r`. Use a PHP 8.1+ CLI executable instead. For example, on contracts purchased
before July 21, 2026:

```bash
/usr/bin/php8.4-cli -v
read -r -s -p 'New admin password: ' ADMIN_PASSWORD; printf '\n'
printf '%s' "$ADMIN_PASSWORD" | /usr/bin/php8.4-cli -r \
  'echo password_hash(stream_get_contents(STDIN), PASSWORD_DEFAULT), PHP_EOL;'
unset ADMIN_PASSWORD
```

The version output should identify `(cli)`. For newer contracts, the equivalent
path is `/usr/bin/php8.4`; select another installed PHP 8.1+ CLI version if
necessary. See [IONOS PHP CLI paths](https://www.ionos.com/help/hosting/using-php-for-web-projects/executing-php-files-via-the-command-line-php-cli/)
for the paths for your contract.

Copy the generated hash, not the plaintext password, into the configuration.
Use HTTPS in production and keep configuration outside the document root.
Changing the admin username or hash invalidates existing admin sessions.
Five failed attempts from one client address block login for the remainder of
a 15-minute window; attempts are persisted in the auth database.

The **household administration** tabs provide:

- **Databases**: inspect registered connections (including existing account
  records), identify unlinked databases, and count distinct, reachable,
  verified blank databases ready for signup. Unknown server/hosting databases
  are not discovered. Register new, already-created blank databases using their
  credentials; host/user/port can inherit defaults, but the password must be entered
  explicitly, even when empty. Stored passwords are never displayed.
- **Reset**: type the database name to permanently remove its contents while
  leaving the database itself intact. Linked databases, auth, template and
  system databases are protected. Maintenance/error databases are excluded
  from signup and the blank count; use **Erase / retry reset** to recover.
  Database DDL cannot be rolled back. A failed clear can leave a partially empty
  database, and a failed final-account deletion can remove the login before
  clearing finishes. Inspect both tabs before retrying.
- **Accounts**: reset a forgotten household password by confirming the account
  name and entering a nonempty new password twice. Existing signed-in sessions
  remain active. Or type the account name to delete that login. Other logins
  sharing its database retain their data; deleting the last login clears the
  database and reserves it for reuse. Deleted account IDs are not recycled, so
  old sessions cannot become a newly provisioned household.
- **Shopping lists**: select a registered household database, then select
  individual completed (`done`) lists. Review their names, creation dates and
  statuses, and type the database name to confirm deletion. Their lines are
  deleted too. Active/unselected lists, other households and the template are
  untouched. Completion dates and date-based bulk cleanup are not provided.

The separate **Template database** tabs edit starter items, recipes/ingredients,
stores/routes, categories, meal tags, people, seasons, complexity, meal times,
and four-week menu/settings. They clearly identify the template. Changes affect
future provisioning only, not existing household databases. Shopping lists and
date-specific skips are not template-editing features.

Back up household/template data before destructive operations. The console
does not create IONOS databases or manage provider accounts. Its database users
need the appropriate schema/data permissions (including dropping existing
objects for reset). Inventory is a point-in-time observation; readiness and
links are checked again under the shared signup/administration lock.
Both provisioning modes can reuse ready reservations; `auto` still creates
a new database when the pool is exhausted.

Administration integration tests use uniquely named disposable local databases:

```bash
GROCERY_TEST_ALLOW_WRITES=1 /opt/lampp/bin/php tests/account-provisioning.test.php
GROCERY_TEST_ALLOW_WRITES=1 /opt/lampp/bin/php tests/account-management.test.php
GROCERY_TEST_ALLOW_WRITES=1 /opt/lampp/bin/php tests/admin-console.test.php
GROCERY_TEST_ALLOW_WRITES=1 /opt/lampp/bin/php tests/admin-http.test.php
/opt/lampp/bin/php tests/admin-reset-failure.test.php
/opt/lampp/bin/php tests/connection-file.test.php
```

## Local development (LAMPP)

Requirements: [XAMPP/LAMPP for Linux](https://www.apachefriends.org/) at
`/opt/lampp`, and `mdbtools` for the Access migration
(`sudo apt install mdbtools`).

```bash
# 1. Create grocery_auth + grocery_template and load schemas/seed
scripts/setup_dev.sh            # add the MySQL root password as $1 if set

# 2. Serve the app at http://localhost/grocery/
sudo cp apache/grocery.conf /opt/lampp/etc/extra/grocery.conf
echo 'Include etc/extra/grocery.conf' | sudo tee -a /opt/lampp/etc/httpd.conf
sudo /opt/lampp/lampp reloadapache
# Apache's daemon user must be able to traverse into the project:
setfacl -m u:daemon:x /home/<you>

# 3. (Optional) import the old Access database into the template
/opt/lampp/bin/php scripts/import_access.php /path/to/GroceryList.accdb

# 4. Open http://localhost/grocery/ and create an account
```

`scripts/setup_dev.sh` is safe to re-run: it rebuilds the auth + template
databases but never touches `grocery_acct_*` account databases.

Local overrides (credentials, paths) go into `config.local.php` in the project
root — copy `config.local.php.example`. The file is gitignored.

The VS Code **Open app in browser** task signs into the local `dev` account
using Chromium and a separate development profile. It requires Node.js and
Chromium on `PATH`. The generated credentials and browser profile are stored
outside the repository in `~/.config/grocery-shopping-dev/`, accessible only
to your OS user. Close the development browser before running the task again.
The task runs until that browser closes. Rebuilding the auth database removes
the account login even though its account database and credentials remain.

### Internal VS Code browser

The local extension in `scripts/vscode-dev-browser/` adds the command
**Grocery: Open App in Internal Browser** and powers the workspace task
**Open app in internal browser**. It requires VS Code 1.149 or later.
It reads the same owner-only credentials file, launches the integrated
browser, and submits the regular login form with its CSRF token. No app
authentication bypass or credentials in URLs are used. The existing Chromium
task remains available.

The **Restore local VS Code extension** task checks the extension in the
**PHP** profile whenever this trusted workspace opens. It installs the version
in `scripts/vscode-dev-browser/package.json` when missing or different. Allow
automatic tasks when VS Code prompts, or use **Tasks: Manage Automatic Tasks in
Folder** to allow them. The check requires `bash`, Node.js, npm, and the `code`
CLI on `PATH`; npm may download `@vscode/vsce` when packaging is necessary.
Create and use the PHP profile for this workspace; the check cannot list a
profile that does not exist. The task does not enable a disabled extension.
It uses `~/.vscode/extensions` by default; if VS Code uses a different
extensions directory, set `GROCERY_VSCODE_EXTENSIONS_DIR` in VS Code's
environment to that directory. To see errors, open the task terminal.

To repair the installation manually or reinstall after changing extension code
without changing its version, run:

```bash
bash scripts/ensure_vscode_extension.sh --force
```

Increment the extension manifest version when changing its code so the
automatic check can detect the update. Reload VS Code if the command is not
yet available after installation, and enable the extension in the PHP profile
if it is disabled. Open this project's trusted workspace, then run the
internal-browser task or command. Closing the browser
before sign-in finishes cancels the flow with an error; run it again to retry.
Launch errors and progress appear in the **Grocery Development Browser** output
channel, without credentials.
Do not enable JavaScript debugger tracing while automatically signing in,
since debug protocol traces can include form values.

The extension's `test.js` integration test exercises both the command and
workspace task against the running local app. Use a separate VS Code test
profile so it does not disturb the current editor:

```bash
code --user-data-dir=/tmp/grocery-vscode-test --disable-extensions \
  --extensionDevelopmentPath="$PWD/scripts/vscode-dev-browser" \
  --extensionTestsPath="$PWD/scripts/vscode-dev-browser/test.js" \
  "$PWD/Grocery-Shopping.code-workspace" --wait
```

## Access migration

`scripts/import_access.php` extracts the legacy Access database with mdbtools
and maps it into the new schema (categories, items, per-store aisles →
normalized stores/sections/placements, meals → recipes with seasons, cooks,
meal times and meal complexity, leftover flags, the 4-week menu rotation, and
leftover-lunch slots). Recipes retain their meal time where the old meal
description provides one; otherwise they use Supper. Complexity is imported as
the standard lookup, but is left unassigned for review. It wipes and reloads
`grocery_template` on each run, so iterate until
the result looks right, then create a fresh account to review it in the app.
Existing account databases are never modified.

## Project layout

```
public/            Apache docroot (index.php front controller + assets)
src/               config, db, auth, provisioning, menu logic, page modules
sql/               auth schema, template schema, minimal seed
scripts/           setup_dev.sh, import_access.php
apache/            local Apache alias snippet
```

## Deploying to IONOS

1. **Databases** — in the IONOS control panel create (at least) two MariaDB
   databases: one for `auth`, one for `template`. Note each database's name,
   host, user and password.
2. **Load schemas** — import via phpMyAdmin (or mysql CLI if available):
   - auth DB ← `sql/auth_schema.sql`
   - template DB ← `sql/template_schema.sql` + `sql/template_seed.sql`
   - Loading the template seed replaces all existing data in its template tables.
   - To ship your migrated data, export the local `grocery_template` with
     mysqldump and import that instead of schema+seed.
3. **Upload files** — upload the project (everything except `config.local.php`,
   Access files and `migration_data/`) via SFTP. Point the domain/subdomain's
   docroot at the `public/` folder (IONOS lets you choose the target
   directory for a domain).
4. **Configure** — create `config.local.php` in the project root on the server:

   ```php
   <?php
   return [
       'db_host'        => 'AUTH_DATABASE_HOST',
       'db_user'        => 'AUTH_DATABASE_USER',
       'db_pass'        => 'AUTH_DATABASE_PASSWORD',
       'auth_db'        => 'dbs1234567',   // the auth database's name
       'template_db'    => 'dbs1234568',   // the template database's name
       'template_db_host' => 'TEMPLATE_DATABASE_HOST',
       'template_db_user' => 'TEMPLATE_DATABASE_USER',
       'template_db_pass' => 'TEMPLATE_DATABASE_PASSWORD',
       'provision_mode' => 'attach',
       'base_url'       => '',             // '' when public/ is the docroot
       'admin_username' => 'YOUR_ADMIN_USERNAME',
       'admin_password_hash' => 'GENERATED_ADMIN_PASSWORD_HASH',
   ];
   ```

   The `db_*` settings connect to the auth database and are also the default
   for account databases. The `template_db_*` settings connect to the
   template database; omit any of them to use the corresponding `db_*`
   value. The configured `db_port` (3306 by default) applies to auth, template
   and household connections unless a household specifies its own port.
   Keep this file private and outside the public document root.

   **Set up the independent admin login:**

   - Choose an admin username and a strong, unique password, separate from
     household logins and IONOS/database credentials. Do not use the weak local
     development credentials in production.
   - Generate the password hash on a trusted machine using the PHP
     `password_hash()` command in [Independent administration](#independent-administration).
     Replace `YOUR_ADMIN_USERNAME` with your chosen username and
     `GENERATED_ADMIN_PASSWORD_HASH` with the complete generated hash, keeping
     the hash in single quotes. Never put the plaintext password in configuration
     or commit the server's `config.local.php`.
   - For an existing auth database, apply
     `sql/migrations/009_admin_console.sql` after migration 008, followed by
     `sql/migrations/010_account_database_port.sql`, against **only the auth
     database**, using phpMyAdmin or the mysql CLI. Newly created auth
     databases loaded from the current `sql/auth_schema.sql` already include
     these changes; do not apply those migrations again.
   - Enable HTTPS for the domain and open
     `https://YOUR_DOMAIN/admin.php` when `public/` is the document root.
     If using a nonempty `base_url`, include that path before `/admin.php`.
     Sign in with the chosen admin username and original password, not its
     hash. No household login is required.

   Administration remains disabled until a username and valid password hash
   are configured. The default admin session name is separate from the main
   app's session; keep them different if overriding session settings.

5. **Prepare databases for signup** (`provision_mode = 'attach'`): create
   empty databases in the IONOS control panel. For each database to offer
   automatically, insert a row into the auth database's `accounts` table:

   ```sql
   INSERT INTO accounts (name, password_hash, db_name, db_host, db_user, db_pass, created_at)
   VALUES (NULL, NULL, 'DATABASE_NAME', NULL, NULL, NULL, NOW());
   ```

   Replace `DATABASE_NAME` with the created database name. NULL connection
   fields use the configured `db_host`, `db_port`, `db_user`, and `db_pass`; set them
   explicitly when the database has different connection details. Keep these
   records and credentials private.    A row is available only if both `name`
   and `password_hash` are NULL, `database_state` is `ready`, and no other
   account uses the same resolved database endpoint.
   Signup claims one such row and copies the template to its empty database.
   Add more rows as needed; signup reports when none are available.

   Alternatively, select **Enter database connection details** at signup.
   An empty database is initialized from the template; a nonempty database is
   attached as-is and must already contain a compatible grocery schema.
   The host and user can use the configured defaults, but the password must
   be entered explicitly (leave it blank only if the database password is
   actually empty); signup does not supply the configured password.
   Entering the same database and valid credentials for another login shares
   all its household data. Anyone with those database credentials can use
   them to create such a login, so share them only with trusted users.

   If provisioning fails after tables have been copied, the auth row remains
   unassigned but the database may be partially populated. An administrator
   must inspect and empty that database before retrying; the app will not
   overwrite existing tables in a reserved database.

   For an existing auth database, run
   `sql/migrations/008_auth_database_pool.sql` against **only the auth
   database** before deploying these changes. It permits NULL login fields
   and replaces the unique database-name constraint to allow shared databases.

### Notes

- PHP: written for PHP 8.1+ (IONOS offers current 8.x versions).
- The number of accounts is limited by how many MariaDB databases the IONOS
  plan includes.
- **Schema changes** must be applied to the template **and** every account
  database. Keep ALTER statements in numbered files (e.g.
  `sql/migrations/001_add_brands.sql`) and run them against each database.
  For item details, run `sql/migrations/002_add_shopping_list_item_details.sql`
  on existing databases before deploying the updated app. For the recipe meal
  time and complexity changes, run
  `sql/migrations/003_convert_meal_descriptions_to_meal_complexity.sql` against
  the template and every account database before deploying. For the meal tag
  descriptions and standard rows, run
  `sql/migrations/004_replace_meal_tags.sql` against the template and every
  account database before deploying. For recipe ingredient descriptions, run
  `sql/migrations/005_recipe_item_descriptions.sql` against the template and
  every account database before deploying. For the separate item and recipe
  details fields and shopping-list quantity consolidation, run
  `sql/migrations/006_item_details_and_shopping_quantities.sql` against the
  template and every account database after migration 005 and before deploying.
  For item keeping times, run `sql/migrations/007_add_items_keeps_for.sql`
  against the template and every account database after migration 006 and
  before deploying. Existing items default to no limit.
  A freshly loaded template schema already includes the updated structure.
  (Planned future extensions — brands with required/preferred/cheapest
  levels, price tracking per item/store, unit conversions, richer route
  planning — attach to the existing keys; see the schema comments.)
