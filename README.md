# Site Manager for Moodle (local_sitemanager)

Site Manager lets an AI assistant (Claude, or any MCP or REST client) manage a Moodle site through a secure
**REST API** and a remote **MCP server**. It is the Moodle counterpart of
[Site Manager for Joomla](https://github.com/aboarken/joomla-sitemanager).

**Full control is possible, but every permission is set per role.** For each role the site administrator sets each of
the 18 permissions to *Off*, *Read*, *Write* or *Modify*, can limit every permission to chosen items (categories,
cohorts, settings pages, tables, plugin types…), and chooses which changes wait for approval. The assistant gets its own
account, set up with one click, whose token opens Site Manager and nothing else. Risky permissions are off after
installation, and the whole API is off until the administrator turns on the master switch.

* [Screenshots](#screenshots)
* [Requirements](#requirements)
* [Install](#install)
* [Quick start](#quick-start)
* [Permissions per role](#permissions-per-role)
* [Safety](#safety)
* [Connecting an AI client](#connecting-an-ai-client)
* [REST API](#rest-api) and [MCP tools](#mcp-tools): full reference in [docs/REFERENCE.md](docs/REFERENCE.md)
* [Emergency stop](#emergency-stop)
* [Uninstall](#uninstall)
* [Development](#development)
* [Security note](SECURITY.md) · [Changelog](CHANGELOG.md) · [Licence](#licence) ·
  [Report a bug or ask a question](https://github.com/aboarken/moodle-sitemanager/issues)

## Screenshots

| Dashboard | Permissions per role |
|---|---|
| ![Dashboard: master switch, emergency stop, who has access, recent activity](docs/screenshots/dashboard.png) | ![Permissions: Off, Read, Write or Modify per role, limits and approval](docs/screenshots/permissions.png) |
| **Connect** | **Activity log** |
| ![Connect: one-click AI assistant account and client instructions](docs/screenshots/connect.png) | ![Activity log with Undo and CSV export](docs/screenshots/activity-log.png) |

## Requirements

* Moodle **4.5 (LTS)** up to the latest release, **5.3**: 4.5, 5.0, 5.1, 5.2 and 5.3
* PHP **8.1 to 8.6**. The plugin's own code runs on all of them; which one you can use is decided by your Moodle
  version:

  | Moodle | PHP that Moodle supports | Newer PHP, tested with the plugin |
  |---|---|---|
  | 4.5 | 8.1, 8.2, 8.3 | |
  | 5.0, 5.1 | 8.2, 8.3, 8.4 | |
  | 5.2, 5.3 | 8.3, 8.4 | 8.5: everything passes, no notices. 8.6: the plugin works and logs nothing, but Moodle's own code raises PHP 8.6 deprecations and, with developer debugging on, its pages stop on them |

  On PHP 8.6, wait for a Moodle release that supports it before you use it in production; Site Manager is ready for it.

* PostgreSQL, MySQL or MariaDB (any database Moodle supports): Site Manager only uses Moodle's database layer, with no
  database-specific SQL
* No other plugin, and no Composer or other tool to run after installing
* **HTTPS** for the API (Site Manager refuses plain HTTP requests)
* For the *Command-line scripts* permission only: *Path to PHP CLI* set in *Site administration › Server › System paths*

What was tested (the first three rows with version 1.3.0; the PHP 8.5 and 8.6 row with 1.1.1):

| | How it was tested |
|---|---|
| Moodle 4.5 (4.5.17+), PostgreSQL 16, PHP 8.3 | The 75 PHPUnit tests; the attack tests of the 1.2.0 audit; every tool through the MCP server and the REST API on a real site (a smoke test that creates, changes, undoes and deletes categories, courses, sections, activities, users, enrolments, groups, cohorts, role assignments, settings, plugin states, tasks, records and files); the admin screens and their forms; the default approval flow. |
| Moodle 5.0, PostgreSQL 16, PHP 8.3 | The same smoke test, and the admin screens with full developer debugging on. |
| Moodle 5.3 (5.3.2+, the new `public/` folder layout), PostgreSQL 17, PHP 8.3 | The same smoke test (including the command-line scripts), and the admin screens with full developer debugging on: no notices, no warnings, no deprecations. |
| Moodle 4.5 to 5.3 on PHP 8.1 to 8.4, PostgreSQL 17, MariaDB 11.4 and MySQL 8.4 | The GitHub workflow (`moodle-plugin-ci`): PHP lint, code checker, PHPDoc, validation, upgrade savepoints, PHPUnit, in 10 combinations that cover every Moodle version with its lowest and highest PHP and the three database families. |
| PHP 8.5 (8.5.13) and 8.6 (8.6.0), Moodle 5.3, PostgreSQL 17 | Every file compiled with all errors and deprecations reported: clean. The 42 PHPUnit tests: pass on both (on 8.6 the only deprecations reported are in Moodle's own files). Every tool through the MCP server and the REST API, the attack tests of the 1.1.0 audit and the admin screens, with full error reporting logged: no message from the plugin's files on either version. In the GitHub workflow: every file is compiled on PHP 8.1 to 8.6 and must be free of deprecations; Moodle 5.3 on PHP 8.5 runs the full checks. Moodle with PHP 8.6 is not in the workflow yet: the packages Moodle 5.3 locks do not install on PHP 8.6. |
| Code style | Moodle's code checker (`moodle-extra` standard): no errors, no warnings. |

Where Moodle changed an API between 4.5 and 5.3 (creating and updating users, moving and deleting activities), Site
Manager uses the newest API when it exists and the older one otherwise (`classes/local/compat.php`).

## Install

The easiest way: download `local_sitemanager-x.y.z.zip` from the
[Releases page](https://github.com/aboarken/moodle-sitemanager/releases) and upload it in *Site administration › Plugins ›
Install plugins*. Then visit *Site administration › Notifications* to finish the installation.

Or put the code in the folder `local/sitemanager` of your Moodle (`public/local/sitemanager` on Moodle 5.1 and later):

```bash
git clone https://github.com/aboarken/moodle-sitemanager.git local/sitemanager          # Moodle 4.5 and 5.0
git clone https://github.com/aboarken/moodle-sitemanager.git public/local/sitemanager   # Moodle 5.1 and later
```

and visit *Site administration › Notifications*.

It installs:

| Part | Purpose |
|---|---|
| `local/sitemanager/api.php` | The REST API |
| `local/sitemanager/mcp.php` | The MCP server (Streamable HTTP transport) |
| The external service *Site Manager* | Its tokens authenticate both. It holds no web service function, so its tokens cannot call Moodle's own web services. |
| The capability `local/sitemanager:use` | Given to no role by default |
| Admin pages in *Site administration › Plugins › Local plugins › Site Manager* | Dashboard, Permissions, Approvals, Activity log, Connect, Settings |
| A scheduled task | Turns the master switch off when its time runs out, records a stop file, removes old log lines and backups |

**Nothing is reachable yet**: the master switch is off.

## Quick start

1. **Set up the AI assistant's account**: *Site Manager › Connect*, type your password and click **Set up the AI
   assistant account**. It creates the role *AI Assistant* and the user `ai`, gives the role the capability to use Site
   Manager, makes `ai` an authorised user of the *Site Manager* service, and shows its token once.
2. **Choose what the AI may do**: *Site Manager › Permissions*, choose the role *AI Assistant* and set its permissions.
   Everything starts *Off*. Then **turn the role on** there, for a time or until you turn it off: a role gives nothing
   until you do.
3. **Turn on the master switch** on the Dashboard, with a time limit (1 hour, 4 hours, 1 day, 1 week or until you turn
   it off).
4. **Connect your AI client** with the address and the token from the *Connect* screen.
5. Ask the assistant to call `describe_site` first: it tells the AI which permissions it has and what it may touch.

## Permissions per role

The *Permissions* screen lists **every role**, and *Site administrators* (who may hold no role at all in Moodle). Choose
one, then set each permission to **Off / Read / Write / Modify**. Each permission shows its risk (Low, Medium, High,
Critical) and a short description. For each permission you also choose what it is *Limited to* and, from *Write* up,
which changes need *Approval*. *Check what a user can reach*, under the list, shows for any username what their roles
add up to and whether the account can connect.

### Least privilege

Five ways to give a role less, all on the *Permissions* screen:

* **A switch for each role, under the master switch.** Every role is **off until you turn it on**, for 1 hour, 4 hours,
  1 day, 1 week or until you turn it off; you can change the time limit while it is on. A role that is off gives its
  members nothing, whatever its permissions say, and the permissions are kept for the next time. Setting permissions
  does not turn a role on. So you can leave *Site administrators* off and turn on only the assistant's role. A user
  whose roles are all off is refused with `403 role_off`. (On the update to 1.3.0 the roles that had a permission stay
  on, once, so a connected assistant keeps working; on a new install nothing is on.)
* **Allowed actions.** A permission can be limited to the actions you tick, for example list and read courses but not
  create or update them. The list shows only what the chosen position allows, grouped: *Read* lists the read actions,
  *Write* adds the ones that change, *Modify* the ones that delete. An action that is not ticked is refused with
  `403 action_not_allowed` and is not offered to the assistant in the MCP tool list. A permission limited to some
  actions reaches no further than the highest of them: with only read actions ticked it counts as *Read* for every
  other tool and for Undo too.
* **A time limit for each permission.** A permission can turn itself off after 1 hour, 4 hours, 1 day or 1 week while
  the rest of the role stays on. It then shows as *Off* with the time it ended, and stays off when the page is saved
  for something else: turning it on again is a new decision (choose its time limit again, with your password where
  the permission needs one). `describe_site` tells the assistant when a permission ends (`on_until`).
* **Unused permissions are pointed out.** From the activity log, the screen marks a permission that was not used for
  30 days (*Turn it off*) or was only read (*Lower it to Read*), each with one click. It only ever lowers. Use is
  counted from the later of the time the permission was last widened and the time the role was turned on; a dry run
  counts as use; nothing is marked when the log is kept for less than 30 days.
* **A warning for the roles nearly everyone has** (*Authenticated user*, *Guest*, the front page and visitor roles)
  when one of them has a permission, and a stronger one when it is also on.

A High or Critical permission that is off starts at "only what I tick" with nothing ticked, so everything is never
given by accident.

| Position | What it allows |
|---|---|
| *Off* | Nothing: its tools are not listed and its endpoints answer `403 feature_off`. |
| *Read* | Listing and reading only. |
| *Write* | Read, plus **add and change**: create, edit, hide and show, enable and disable, enrol, assign, Undo. Nothing can be deleted. |
| *Modify* | Write, plus **delete**: every delete tool, unenrolling, unassigning, removing members, overwriting a file. |

* The roles that count are the user's roles **in the system context** (Site administration › Users › Permissions ›
  Assign system roles), the role every logged-in user has (*Authenticated user*), and *Site administrators* for an
  administrator. A user gets, for each permission, the **highest position of all these roles**. Give permissions to a
  dedicated role: the Dashboard warns when *Authenticated user* has any.
* A user also needs the capability **`local/sitemanager:use`** (`403 api_not_allowed`) and a token of the *Site Manager*
  service. The setup button gives both to the assistant's account.
* Moodle's own capabilities are not needed: a permission on *Write* or *Modify* covers the changes it allows while
  Site Manager handles the request. Nothing is stored in Moodle's permissions, so the assistant's role gives nothing on
  the site outside Site Manager.
* **Every permission can be limited** (*All* or *Chosen items only*), per role:

| # | Permission | Risk | Highest | Limited to | What the limit does |
|---|---|---|---|---|---|
| 1 | Site information | Low | Read | Sections (summary, PHP, database, plugins, storage, cron) | Only the chosen sections are returned |
| 2 | Health check | Low | Read | | (use *Allowed actions*) |
| 3 | Cache | Low | Write | Caches (all, theme, lang, js, templates, courses, MUC, filters) | Only the chosen caches are purged |
| 4 | Reports | Medium | Read | | Standard log, configuration changes, activity counts (use *Allowed actions*) |
| 5 | Course categories | Medium | Modify | Categories | Only the chosen categories and their subcategories; a new top-level category needs *All* |
| 6 | Courses | Medium | Modify | Categories | Only courses in the chosen categories (subcategories included); moving a course needs the new category too |
| 7 | Course content | Medium | Modify | Categories | Sections and activities of those courses |
| 8 | Enrolments and groups | Medium | Modify | Categories | Enrolments and groups of those courses |
| 9 | Cohorts | Medium | Modify | Cohorts | Only the chosen cohorts; a new cohort needs *All* |
| 10 | Files | Medium | Modify | Components (course, mod_resource, block_html…) | Only files of the chosen components |
| 11 | Scheduled tasks | Medium | Write | Tasks | Only the chosen tasks |
| 12 | Users | High | Modify | Authentication methods | Only accounts of the chosen methods |
| 13 | Role assignments | High | Modify | Roles | Only the chosen roles are given or taken |
| 14 | Site settings | High | Write | Settings pages | Only settings of the chosen pages of Site administration |
| 15 | Plugins | High | Modify | Plugin types | Only plugins of the chosen types |
| 16 | Maintenance mode | High | Write | | (use *Allowed actions*) |
| 17 | Database | **Critical** | Modify | Tables | Only the chosen tables (protected tables never) |
| 18 | Command-line scripts | **Critical** | Write | Scripts | Only the chosen scripts |

An item outside the list answers `403 outside_permission`; an item that is *Read* for every role of the user answers
`403 item_read_only` to a write, and *Write* only answers `403 item_no_delete` to a delete.

After installation only **site administrators** have permissions (*Site information* and *Health check* on *Read*),
and their role is off like every other: nothing is on until you turn it on.

**Your password is needed** (a site administrator's) for *Users*, *Role assignments*, *Site settings*, *Plugins*,
*Maintenance mode*, *Database* and *Command-line scripts*: to turn one on or raise it, to choose more items or tick more
actions, and to take away or lengthen its time limit. It is also needed to choose *No approval* for any permission.
Turning on a role that holds one of these permissions is for site administrators only, and sends an alert.

### Refusal codes

What the assistant (or your script) gets when a request is refused, before any action runs or by the permission:

| Code | Status | Meaning |
|---|---|---|
| `emergency_stop` | 403 | The emergency stop is in force. |
| `api_off` | 403 | The master switch is off, or its time ran out. |
| `https_required`, `ip_not_allowed` | 403 | Plain HTTP, or an address outside the allowlist. |
| `token_missing`, `token_invalid`, `token_expired` … | 401 | No valid token of the *Site Manager* service. |
| `api_not_allowed` | 403 | The account lacks the capability `local/sitemanager:use`. |
| `role_off` | 403 | The user's roles have permissions, but every one of those roles is switched off. |
| `role_not_allowed` | 403 | None of the user's roles has a permission that is on (none given, or their time is over). |
| `rate_limited` | 429 | Too many requests a minute. |
| `feature_off` | 403 | The permission is off for the user (or its time is over). |
| `feature_read_only` | 403 | The permission is on *Read*; the request changes something. |
| `feature_no_delete` | 403 | The permission is on *Write*; the request deletes. |
| `action_not_allowed` | 403 | The action is not among the permission's allowed actions. |
| `outside_permission`, `item_read_only`, `item_no_delete` | 403 | The item is outside what the permission is limited to. |
| `protected_user`, `protected_role`, `protected_setting`, `protected_table`, `protected_plugin` | 403 | Something no permission reaches. |
| `approval_required` / `confirmation_required` | 202 / 409 | The change waits for approval, or for its confirmation code. |
| `approval_pending`, `approval_rejected`, `approval_revoked` | 409 / 403 | The request still waits, was rejected, or its approval was taken back. |
| `confirm_invalid`, `confirm_expired`, `confirm_used`, `confirm_changed` | 403 / 409 | The code does not fit this request, is too old, was used, or the request would do something else by now. |
| `log_failed` | 500 | The activity log could not be written, so nothing was changed. |

**What no permission allows.** Whatever is turned on, the assistant cannot:

* log in to Moodle with the account the setup button makes (it uses the *Web services* authentication, which has no
  password login), or call Moodle's own web service functions with its token;
* change, suspend, delete or unenrol a site administrator, the guest, its own account, or an account with a protected
  role in any context (the system, a category or a course), or give any of them a role or put them in a cohort;
* give or take a **protected role**: the manager archetype, the *AI Assistant* role, and every role that allows a
  capability such as `moodle/site:config`, `moodle/role:manage`, `moodle/role:override`, `moodle/user:create`,
  `moodle/user:update`, `moodle/user:delete`, `moodle/user:loginas` or `local/sitemanager:use`; or change a role's
  definition; or name such a role anywhere a role is chosen (a default-role setting, the role of an enrolment method);
* read or change **protected settings**. Whole pages of Site administration are closed: site security, HTTP and HTTPS,
  sign-in and authentication, user policies (default roles), outgoing and incoming mail, the IP blocker, sessions, system
  paths, debugging, the proxy, policies and support contact, web services and the mobile app, notifications, enrolment
  from other systems (external database, LDAP, flat file, IMS, LTI, payments), the MathJax script address, profiling,
  cache stores and experimental settings. So are single settings elsewhere: the site administrators, additional HTML,
  every setting that points to a program, folder or file on the server, the settings of Site Manager itself, and any
  you add in the settings;
* enable, disable or uninstall sign-in methods, MFA factors, web service protocols, antivirus or log stores, Site
  Manager, or a plugin that is part of Moodle (uninstall only);
* reach **protected tables** with the Database permission: users, configuration, tokens, sessions, keys, roles and
  capabilities, contexts, the index of stored files, the web service function registry and the lists of modules and
  blocks (code Moodle loads by name), queues of serialized data, Moodle's own log, connections to other systems (OAuth 2,
  MFA, LTI, MNet, repositories, portfolios, SMS and AI providers, payments), tasks, Site Manager's own tables, and any you
  add; columns that hold passwords, secrets, tokens or keys are masked;
* store scripts in the HTML it writes: descriptions, summaries and activity texts are cleaned (scripts, event handlers
  and frames are taken out) unless you turn on *Allow unfiltered HTML* in the settings; links of URL activities must
  be `http` or `https`;
* write program files (PHP, scripts, executables, `.htaccess`) or SVG files with scripts through the Files permission;
  the Moodle code folder and the data folder are never reached directly;
* change its own permissions, the master switch, the approvals, the activity log or the backups.

## Safety

Always on, cannot be turned off (details in [SECURITY.md](SECURITY.md)):

* **Master switch**, off after installation, with a **time limit**; it turns itself off when the time runs out.
* **Emergency stop**: the big *Stop now* button, or a file named `sitemanager.stop` in the Moodle folder or the data
  folder.
* **Authentication**: a token of the *Site Manager* external service (restricted to authorised users), the capability
  `local/sitemanager:use`, permissions per role, HTTPS only, optional IP allowlist (and the token's own IP restriction
  and expiry date), rate limit (default 120 requests a minute per user).
* **HTTPS behind a proxy** (Cloudflare, a load balancer): turn on *SSL proxy* in *Site administration › Server › HTTP*,
  as Moodle itself needs.
* **Secrets stay on the site.** Passwords, keys and tokens are replaced before a response leaves, and every secret value
  the site holds (database password, salts, passwords and keys of settings) is taken out of every response wherever it
  appears. Password settings show only *(set)* or *(not set)*.
* **Super users only** in the admin: the changes that need the password, setting up the assistant's account, approving
  requests and Undo from the *Activity log*. The password check locks for 15 minutes after 5 wrong tries.
* **A change is in the log before it starts**, as *Started, not finished*, and its backups are tied to that line from
  the start; the line is completed when the change ends. A request that dies half way (time limit, memory) is not
  missing from the log. If the log cannot be written, nothing is changed.
* **Two-step confirmation** for risky changes: deleting a course, category, section, activity, user or cohort,
  disabling a plugin, turning maintenance mode on, uninstalling a plugin, everything the Database and Command-line
  scripts permissions change. By default an administrator approves each request in *Approvals*; in the settings you can
  choose a confirmation code that the assistant repeats instead. Per role and permission you can ask for approval of
  every change, or of none.
* **Automatic backups** before every change that can be undone, and **Undo** (`log_restore` tool, and the *Undo* button
  of the *Activity log*). Through the API a user undoes their own changes only.
* **Activity log** of every request, refused ones too; CSV export; not changeable through the API.
* **Dry run** on every write.
* **Alerts** to site administrators through Moodle's notifications (off by default).

### Two-step confirmation

| Choice (per role and permission) | What needs approval |
|---|---|
| **Risky changes only** (default) | Site Manager's built-in rules, for example deleting a course or a user |
| **Every change** | every change of that permission |
| **No approval** | nothing: changes go through straight away (choosing it needs your password) |

*Database* and *Command-line scripts* always need approval, and so does uninstalling a plugin. A user with several roles
gets the strictest choice of the roles that give the permission. Undoing a change follows the choice of the permission
it undoes. Reading never needs approval.

By default (*Approval in the Moodle administration*) the first request answers `202` with a code: an administrator
approves or rejects it in *Site Manager › Approvals*, and the code only works after approval. An approval the assistant
has not used yet can be **revoked** there: its code is then refused with `403 approval_revoked`, and the revoke is in the
log (a request that was already applied is undone in the *Activity log* instead). With *Confirmation code
(5 minutes)*, the first request answers `409` with the code, and the assistant repeats the request with it:

```bash
# 1. first request: nothing happens, you get a summary and a code
curl -X DELETE "$SM/courses/42" -H "Authorization: Bearer $TOKEN"
# → 409 {"ok":false,"confirmation_required":true,"confirm_code":"7F3A-19C2-B0D4","expires_at":"…","summary":"…"}

# 2. the same request with the code (usable once, bound to these exact parameters)
curl -X DELETE "$SM/courses/42?confirm=7F3A-19C2-B0D4" -H "Authorization: Bearer $TOKEN"
```

In MCP the tool result contains `confirmation_required` and `confirm_code`; the client shows the summary to the user and
calls the same tool again with `"confirm": "7F3A-19C2-B0D4"`.

### Dry run and Undo

```bash
curl -X PATCH "$SM/courses/42?dry_run=1" -H "Authorization: Bearer $TOKEN" \
     -H "Content-Type: application/json" -d '{"data":{"fullname":"New name"}}'
# → {"ok":true,"dry_run":true,"data":{"dry_run":true,"action":"update","before":{…},"after":{…}}}

# every change that was backed up returns its log_id; undo it with:
curl -X POST "$SM/log/42/restore" -H "Authorization: Bearer $TOKEN"
```

What is backed up and can be undone: changes of courses, categories, sections, activities, cohorts, users, enrolments,
group and cohort members, role assignments, settings, scheduled tasks, maintenance mode and database records; undoing
a creation deletes what was created. Deleting a course, category, section, activity, user, file or plugin cannot be
undone, and a plugin is enabled or disabled again with the opposite tool.

Undo is checked like a new change, at the time of the undo: it needs the permission of the change it undoes (also when
it undoes an earlier undo), it is refused for an account, role, setting or table that is protected now, it never puts a
password or sign-in method back, and it does not re-create something that was deleted in the meantime.

## Connecting an AI client

The *Connect* screen shows these instructions with your own addresses.

* MCP endpoint: `https://example.com/local/sitemanager/mcp.php` (Streamable HTTP transport)
* REST base address: `https://example.com/local/sitemanager/api.php/`, for example `…/api.php/courses/2`. If your web
  server does not pass the path after `api.php` to PHP, use `…/api.php?route=courses/2`.
* Header: `Authorization: Bearer YOUR_TOKEN` (or `X-SiteManager-Token: YOUR_TOKEN`)

### Claude Code

```bash
claude mcp add --transport http sitemanager https://example.com/local/sitemanager/mcp.php --header "Authorization: Bearer YOUR_TOKEN"
```

### ChatGPT desktop app and Codex

In `~/.codex/config.toml`:

```toml
[mcp_servers.sitemanager]
url = "https://example.com/local/sitemanager/mcp.php"
http_headers = { "Authorization" = "Bearer YOUR_TOKEN" }
```

### Gemini CLI

```bash
gemini mcp add --transport http --scope user --header "Authorization: Bearer YOUR_TOKEN" sitemanager https://example.com/local/sitemanager/mcp.php
```

### Claude desktop app and clients that only start local programs

```json
{
  "mcpServers": {
    "sitemanager": {
      "command": "npx",
      "args": ["-y", "mcp-remote", "https://example.com/local/sitemanager/mcp.php",
               "--header", "Authorization: Bearer ${SITEMANAGER_TOKEN}"],
      "env": { "SITEMANAGER_TOKEN": "YOUR_TOKEN" }
    }
  }
}
```

### Testing with the MCP Inspector

```bash
npx @modelcontextprotocol/inspector --cli https://example.com/local/sitemanager/mcp.php \
  --transport http --header "Authorization: Bearer YOUR_TOKEN" --method tools/list
```

### Give the AI assistant its own account

Use the setup button rather than a token of your own administrator account. It creates only what is missing:

1. the role **AI Assistant** (short name `sitemanagerai`), assignable in the system context only, with the capability
   `local/sitemanager:use` and nothing else;
2. the user **`ai`** with the *Web services* authentication (it cannot log in with a password), assigned that role in
   the system context;
3. `ai` as an authorised user of the *Site Manager* external service;
4. a new token of that service (an earlier token of `ai` stops working), shown once.

A role or user with those names that Site Manager did not create stops the setup before anything changes. Moodle ties a
token to one external service, so this token opens Site Manager only. You can also make tokens by hand in *Site
administration › Server › Web services › Manage tokens* (service *Site Manager*), with an IP restriction and an expiry
date if you want; the user must be an authorised user of the service and hold `local/sitemanager:use`.

## REST API

All endpoints live under `/local/sitemanager/api.php/`. Parameters go in the query string or as a JSON body; path
variables are part of the URL.

| Method | Path | Meaning |
|---|---|---|
| `GET` | `{things}` | list (filters, `limit`, `offset`) |
| `GET` | `{things}/{id}` | one item |
| `POST` | `{things}` | create (`{"data": {...}}`) |
| `PATCH` | `{things}/{id}` | update (`{"data": {only the fields to change}}`) |
| `DELETE` | `{things}/{id}` | delete |
| `POST` | `{things}/{id}/{action}` | special actions (enable, run, restore…) |

Answers are JSON: `{"ok": true, "action": "…", "data": …, "log_id": 12}`. Errors use the right HTTP code (400, 401, 403,
404, 405, 409, 413, 415, 422, 429, 500) and `{"ok": false, "error": {"status", "code", "message"}}`.

```bash
TOKEN=your-token
SM=https://example.com/local/sitemanager/api.php

curl "$SM/site" -H "Authorization: Bearer $TOKEN"                               # describe_site
curl "$SM/siteinfo?section=summary" -H "Authorization: Bearer $TOKEN"           # versions and counts
curl "$SM/courses?search=biology" -H "Authorization: Bearer $TOKEN"             # courses
curl -X POST "$SM/courses/7/enrolments" -H "Authorization: Bearer $TOKEN" \
     -H "Content-Type: application/json" -d '{"userid": 25, "role": "student"}' # enrol
curl -X PUT "$SM/config/core/forcetimezone" -H "Authorization: Bearer $TOKEN" \
     -H "Content-Type: application/json" -d '{"value": "Europe/Oslo"}'          # a setting
curl "$SM/log?limit=10" -H "Authorization: Bearer $TOKEN"                       # your activity log
```

**Every endpoint, with its parameters and an example, is listed in [docs/REFERENCE.md](docs/REFERENCE.md).**

## MCP tools

There is one MCP tool per REST endpoint, with the same name and parameters: 87 tools, for example `courses_list`,
`courses_update`, `content_activity_create`, `enrolments_enrol`, `users_create`, `config_set`, `plugins_disable`,
`db_select`, `cli_run`. Tools carry `readOnlyHint` and `destructiveHint` annotations. The tool list always matches the
user's permissions: a tool is listed only when the permission's position allows it. `describe_site` returns the
permissions, what they are limited to, which changes need approval and the list of tools.

```json
{"jsonrpc":"2.0","id":1,"method":"tools/call","params":{"name":"courses_get","arguments":{"id":7}}}
```

## Emergency stop

Two ways to switch everything off immediately:

* the red **Stop now** button on the Site Manager dashboard;
* a file named **`sitemanager.stop`** in the Moodle folder (next to `config.php`; on Moodle 5.1 and later also accepted
  in the `public` folder) or in the data folder (`$CFG->dataroot`).

The file works even when you cannot log in: create it with an FTP/SFTP program or your hosting's file manager. From the
next request on, every API and MCP call answers `403 emergency_stop` (and the site administrators get a notification if
alerts are on). To turn Site Manager on again, delete the file and turn the master switch on again on the dashboard (a
stop is never lifted automatically). The API cannot create or delete this file.

## Uninstall

*Site administration › Plugins › Plugins overview*, find **Site Manager** and click *Uninstall*. Moodle removes its
tables, settings, the external service and its tokens. The role *AI Assistant* and the user `ai` stay: delete them by
hand if you no longer need them.

## Development

```
version.php, settings.php                          plugin definition and admin settings
api.php, mcp.php                                   the two endpoints (token authentication, no session cookie)
index.php, permissions.php, approvals.php,         admin screens
  logs.php, connect.php
classes/local/
  gateway.php                                      every check runs here (REST and MCP)
  features.php                                     the permission definitions (risk, positions, limits)
  permissions.php                                  permissions per role and their limits
  catalog.php, action.php                          the actions: one REST endpoint = one MCP tool
  actions/*_actions.php                            one provider per permission
  protected_list.php, secret_mask.php              what is never reached, and the masking of secrets
  backups.php, confirmations.php, activity_log.php Undo, two-step confirmation, log
  mcp/server.php                                   JSON-RPC 2.0 / Streamable HTTP
  token_auth.php, endpoint.php                     authentication and HTTP handling
classes/privacy/provider.php                       Privacy API
db/                                                tables, capabilities, service, cache, task, messages
tests/                                             PHPUnit
cli/reference.php                                  regenerates docs/REFERENCE.md
```

Run the tests in a Moodle development site (with `local/sitemanager` installed):

```bash
php admin/tool/phpunit/cli/init.php
vendor/bin/phpunit --testsuite local_sitemanager_testsuite
php local/sitemanager/cli/reference.php > local/sitemanager/docs/REFERENCE.md
```

The GitHub workflow runs [moodle-plugin-ci](https://moodlehq.github.io/moodle-plugin-ci/) (PHP lint, code checker,
PHPDoc, validation, upgrade savepoints, Mustache, Grunt, PHPUnit) on every supported Moodle version (4.5 to 5.3) with PHP 8.1
to 8.5 and PostgreSQL, MariaDB and MySQL. A second job compiles every file on PHP 8.1 to 8.6 and fails on any error,
warning or deprecation.

**Releasing:** set the new `$plugin->version` and `$plugin->release` in `version.php`, add a `CHANGELOG.md` section
`## x.y.z (date)` (and an upgrade step in `db/upgrade.php` if the database changes), and merge it into `main`. The
*Release* workflow then builds `local_sitemanager-x.y.z.zip` (the folder inside is `sitemanager`) with its SHA-256
checksum, creates the tag `vx.y.z` and publishes the GitHub release with the changelog section as notes. A version that
already has a release is left alone; the workflow can also be started by hand (*Actions › Release › Run workflow*).

To add an action, add it to the provider of its permission (`classes/local/actions/*_actions.php`). It becomes a REST
route and an MCP tool automatically, and goes through the gateway like every other action.

## Licence

GNU General Public License version 3 or later; see [LICENSE](LICENSE). Site Manager does not phone home, does not track,
and contains no encoded code.
