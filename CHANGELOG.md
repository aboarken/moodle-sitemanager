# Changelog

## 1.1.1 (2026-12-23)

* PHP 8.5 and 8.6: tested and declared compatible. The plugin's code needed no change: every file compiles on PHP 8.1
  to 8.6 without a deprecation, and the tests, every tool and the admin screens run on Moodle 5.3 with PHP 8.5 and 8.6
  without a message from the plugin's files. Moodle 5.3 itself is not ready for PHP 8.6 (its own code raises
  deprecations there).
* The GitHub workflow now compiles every file on PHP 8.1 to 8.6 and fails on any deprecation, and runs the full checks
  on Moodle 5.3 with PHP 8.5. Moodle with PHP 8.6 is not in the workflow yet: the packages Moodle 5.3 locks do not
  install on PHP 8.6.
* No change to the plugin's behaviour, database or settings.

## 1.1.0 (2026-12-23)

Security release after an audit of 1.0.1 (code review and attack tests on a live Moodle 5.3 site). Upgrade if any of
*Database*, *Site settings*, *Users* or a content permission is on for the assistant. See SECURITY.md.

Security:

* Database: many more protected tables, among them the web service function registry, the lists of modules and
  blocks, contexts, the index of stored files, queues of serialized data, Moodle's log and the tables of connections
  to other systems; a record can no longer name a protected role (for example an enrolment method with the manager
  role); more columns are masked.
* Site settings: whole pages are now protected (site security, sign-in, mail, sessions, IP blocker, web services,
  enrolment from other systems, the MathJax script address and others), and a setting that holds roles can no longer
  be given a protected role.
* Undo is checked at the time of the undo: refused for what is protected now, never puts a password or sign-in method
  back, does not re-create what was deleted in the meantime, and undoing an undo needs the permission of the original
  change.
* HTML the assistant writes (descriptions, summaries, activity texts) is cleaned unless *Allow unfiltered HTML* is
  turned on (new setting, off by default); links of URL activities must be http or https.
* An account with a protected role in any context (not only site-wide) is protected; protected accounts can no longer
  be put in cohorts or have their enrolments changed.
* Deleting or moving a category that holds courses needs the *Courses* permission too.
* Requests refused before any action ran (no token, wrong token) are logged at most 20 times a minute per address,
  then answered 429 without a log line.
* The CSV export of the activity log prefixes cells that start like a formula.

Fixes:

* Creating a page or URL activity failed with developer debugging on (missing form defaults).
* After uninstalling and installing the plugin again, the setup button refused its own leftover role and user.
* Database tool: table names are normalised before use; `like` on a number column and a text compared with a number
  column answer 400 instead of a database error.
* Enrolling with a role that cannot be assigned in a course is refused.
* Enabling or disabling a plugin is no longer reported as undoable (it was not for modules, blocks and filters): use
  the opposite tool.

## 1.0.1 (2026-12-16)

* Tests: declare what each test covers with PHPUnit's `#[CoversClass]` attribute, which PHPUnit 11 (Moodle 5.2 and 5.3)
  reads instead of the deprecated `@covers` doc-comment tag, so the PHPUnit run no longer reports deprecations. The
  `@covers` tag stays for PHPUnit 9 (Moodle 4.5) and Moodle's code checker on 4.5; PHPUnit 11 ignores it when the
  attribute is present.
* No change to the plugin's behaviour, database or settings.

## 1.0.0 (2026-12-16)

First release of Site Manager for Moodle, modelled on Site Manager for Joomla.

* REST API (`api.php`) and remote MCP server (`mcp.php`, Streamable HTTP, protocol versions 2024-11-05 to 2025-11-25)
  with 87 actions in 18 permissions: site information, health check, cache, reports, course categories, courses, course
  content, enrolments and groups, cohorts, files, scheduled tasks, users, role assignments, site settings, plugins,
  maintenance mode, database and command-line scripts.
* Permissions per role (and for site administrators): Off, Read, Write or Modify, limited to chosen items, with the
  approval choice per permission.
* Authentication with tokens of the *Site Manager* external service; one-click setup of the AI assistant's account.
* Master switch with time limit, emergency stop (button and stop file), HTTPS only, IP allowlist, rate limit.
* Two-step confirmation: approval in the Moodle administration or a confirmation code.
* Backups before every change and Undo; dry run on every write; activity log with CSV export.
* Protected users, roles, settings, tables, plugins and file types; masking of secrets in every response.
* Notifications to site administrators; Privacy API provider; PHPUnit tests.
* Runs on Moodle 4.5 (LTS) to 5.3 (including the `public/` folder layout of 5.1 and later) with PHP 8.1 to 8.4, on
  PostgreSQL, MySQL and MariaDB; uses the newest Moodle APIs where they exist, without deprecation notices.
