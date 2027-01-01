# Changelog

## 1.3.0 (2027-01-01)

Least privilege, taken from Site Manager for Joomla 1.8.0 to 2.0.0: five ways to give a role less. The upgrade adds
two columns and one small table; nothing to do by hand.

Added:

* **A switch for each role**, under the master switch. Every role is off until an administrator turns it on, for 1
  hour, 4 hours, 1 day, 1 week or until turned off, and its time limit can be changed while it is on. A role that is
  off gives nothing, whatever its permissions say; a user whose roles are all off is refused with `403 role_off`.
  On this update the roles that have a permission stay on, once, so a connected assistant keeps working; on a new
  install nothing is on. Turning on a role that holds a permission only a site administrator may give is for site
  administrators, and sends an alert.
* **Allowed actions.** Every permission can be limited to the actions that are ticked. An action that is not ticked is
  refused with `403 action_not_allowed` and is not offered in the MCP tool list. The list shows only what the chosen
  position allows, grouped by Read, Write and Modify, and a saved list never keeps an action its position refuses. A
  permission limited to some actions reaches no further than the highest of them, for every other tool and for Undo.
  Health check, Reports and Maintenance mode, which were limited to their tools with *Limited to*, use this list now
  (the upgrade moves what was chosen).
* **A time limit for each permission.** A permission can turn itself off after a time while the rest of the role stays
  on; it stays off when the page is saved for something else, and `describe_site` shows when it ends (`on_until`).
* **Unused permissions are pointed out** on the Permissions screen from the activity log: not used for 30 days (turn
  it off) or only read (lower it to Read), each with one click.
* **Revoke an approval** the assistant has not used yet (Approvals screen): its code is refused with
  `403 approval_revoked`, and the revoke is in the log.
* **A change is in the log before it starts**, as *Started, not finished*, with its backups tied to it; the line is
  completed when the change ends. If the log cannot be written, nothing is changed (`500 log_failed`).
* A table of refusal codes in the README, and *How permissions work* on the Permissions screen.

Security:

* A role that has Site Manager permissions is a protected role: the assistant cannot give it to an account, so it
  cannot hand out more than it has itself.
* Site settings: whether a key or password setting changed is no longer told (`secrets_not_listed`); "unchanged"
  confirmed a guess of the stored value.
* Your password is also needed to tick more actions or to take away or lengthen a time limit of a permission that needs
  the password, and now for *Maintenance mode* too.
* Privacy: a removal request keeps the activity log and the record of what was approved, rejected or revoked, without
  the user, the user name and the IP address; requests that were never decided and the backups are deleted.
* The IP allowlist recognises an IPv4 address that arrives in its IPv6 spelling (`::ffff:203.0.113.5`).

Fixed:

* **1.2.0 refused every request that named a text format** (`summaryformat`, `contentformat`, `introformat`…), also
  the values it documents: the check compared Moodle's format constants, which are text, with a number.

Changed:

* The copyright holder in the file headers is Abo Arken (it read "Site Manager contributors"). The licence is
  unchanged: GNU GPL version 3 or later.
* A user whose only permissions have ended is refused with `403 role_not_allowed`; `403 role_off` is for a role that is
  switched off.

## 1.2.0 (2026-12-26)

Security release after a second audit, of 1.1.1 (four independent code reviews and attack tests on a live Moodle 4.5
site). Upgrade if the assistant has any permission that writes. See SECURITY.md. The upgrade adds one small table (the
rate limit counters) and widens one column; nothing to do by hand.

Security:

* Database: tables whose columns Moodle uses as the name of a file to load are protected (`tag_area`, `tag_coll`,
  `portfolio_tempdata`, `portfolio_log`, `user_info_field`, `user_info_category`), and so are the notification tables.
  Enrolment methods, enrolments, cohort members and group members are read but no longer written by this tool (the
  Enrolments and Cohorts tools write them, with their checks). Integer columns take whole numbers only. A record that
  names a protected role cannot be changed or deleted. Enrolment keys are masked.
* Command-line scripts: the options `showsql` and `showdebugging` are gone (they returned every query with its values);
  running a scheduled task with `--execute` needs the *Scheduled tasks* permission for that task.
* Undo: an undo that deletes what was created (a course, category, user, activity, section, cohort, group) is confirmed
  like a delete, whatever the approval choice; a category that holds courses by now is not deleted by an undo; the
  limits of the permission are checked again for everything the undo touches; only the columns the change touched go
  back, so what others changed since stays; a moved course or category goes back the way Moodle moves it; an undo
  runs once.
* Confirmation: a code is void when the request would do something else than the summary that was confirmed showed;
  two requests that arrive together cannot both use one code; parameters that cannot be written down exactly (text
  that is not UTF-8, numbers that are not finite, nesting deeper than 20) are refused, because every such set looked
  the same to the confirmation; the same request repeated while it waits for approval is one line and one alert.
* Files: HTML, XHTML, XML and JavaScript files are refused (a browser runs them from the site's address); SVG files
  are checked more strictly; course backups and the code H5P runs are never reached; when *Courses* or *Course content*
  is limited to categories, the files of courses elsewhere are out of reach too.
* Course content: columns of activities that hold scripts, styles, keys or launch parameters are never written (the
  JavaScript and CSS templates of the Database activity, External tool addresses and parameters); every address column
  must be http or https; Markdown is no longer accepted as the format of a text (it becomes HTML after the cleaning),
  and a cleaned text is stored as HTML.
* Site settings and plugins: `custommenuitems`, `enableportfolios`, `cron_enabled` and the TeX filter's settings are
  protected; the TeX filter and the e-mail and web message outputs (they carry Site Manager's alerts) cannot be turned
  on or off.
* Permissions screen: the labels of the "Limited to" lists are escaped (a cohort's ID number could carry a script into
  the administrator's browser), and cohort ID numbers written through the API hold no markup. The password is asked
  for "No approval" also when it was chosen while the permission was still Off or Read.
* Rate limit: counted in a table instead of a cache, which the caller could purge; requests that arrive together are
  all counted. REST requests refused before any action ran (the API off, a stop, the rate limit) are logged at most 20
  times a minute per user, as MCP requests already were.
* Reports: the values of protected settings are masked in the configuration changes and in "setting changed" log
  entries.
* The front page: role assignments on it are refused (the check compared a number with text and never matched).
* A batch of MCP calls ends when the master switch is turned off or the stop is used while it runs.

Fixes:

* Undo of maintenance mode failed through the API.
* Undoing a change of an activity's name or text did not show until the course cache was rebuilt.
* Users: one account per e-mail address unless the site allows more, as Moodle's own forms; values that are not text
  answer 400 instead of 500; a changed password ends the account's sessions.
* Site settings: text sent for a setting stays as written ("007" was stored as "7", "no" as "0").
* A section number far beyond the last section is refused when adding an activity.
* The name of a backed-up setting can be as long as Moodle allows (255 characters).

Not changed, by design (see SECURITY.md): the *Database* permission still writes the records of tables that are not
protected, which bypasses Moodle's own rules; choosing *Confirmation code* in the settings lets the assistant confirm
its own requests, for *Database* and *Command-line scripts* too.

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
