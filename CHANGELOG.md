# Changelog

## 1.0.1 (2026-12-16)

* Tests: declare what each test covers with PHPUnit's `#[CoversClass]` attribute instead of the `@covers` doc-comment
  tag, which PHPUnit 11 deprecates. The PHPUnit run on Moodle 5.2 and 5.3 no longer reports deprecations; Moodle 4.5
  (PHPUnit 9) is unchanged.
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
