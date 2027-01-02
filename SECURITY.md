# Security note

Site Manager gives an AI assistant real power over a Moodle site. This note explains what protects the site, what each
permission allows, and what the protections cannot promise.

## Reporting a vulnerability

Please open a private security advisory on GitHub (*Security › Report a vulnerability*) rather than a public issue.

## Layers, in the order a request meets them

1. **Emergency stop**: the file `sitemanager.stop` (Moodle folder or data folder) or the *Stop now* button. Checked first.
2. **Master switch** with a time limit; off after installation. A scheduled task also turns it off when the time runs
   out, so the switch does not stay on until the next request.
3. **HTTPS**: the site address must be `https://` and the request must arrive over HTTPS (or through Moodle's *SSL
   proxy*). Plain HTTP from 127.0.0.1 is accepted only when *Accept plain HTTP from this computer* is on (for tests).
4. **IP allowlist** of Site Manager, and the IP restriction of the token and of the service user, if set.
5. **Token**: a permanent token of the *Site Manager* external service, of a user who is an authorised user of the
   service, not suspended, deleted, unconfirmed or `nologin`. The token's expiry date is honoured.
6. **Capability** `local/sitemanager:use` in the system context (`403 api_not_allowed`).
7. **Roles**: every role has its own switch and is off until an administrator turns it on, for a time or until turned
   off. At least one of the user's roles must be on and have a permission that is on (`403 role_off` when the roles
   with permissions are all switched off, `403 role_not_allowed` when nothing was given or its time is over).
8. **Rate limit** per user.
9. **Permission** of the action: its position (Off, Read, Write, Modify), its time limit, the actions it is limited to
   (`403 action_not_allowed`) and the items it is limited to, checked again for every item the action touches (a
   course's category, a new category when moving, a role, a setting's page…). A permission limited to some actions
   counts, for every other tool, as no more than the highest of them.
10. **Parameters**: unknown parameters are refused; types and choices are checked.
11. **Protected list**: users, roles, settings, tables, plugins and file types that no permission reaches.
12. **Two-step confirmation** or approval.
13. The **log line** of a change, written before it starts (*Started, not finished*); then the **backup** of what the
    change touches, the change itself, masking of secrets in the answer, and the completed log line.

## Least privilege

* Leave the role *Site administrators* off, and turn on only the role the assistant uses, with a time limit.
* Tick only the actions the assistant needs, and give permissions you need for one job a time limit.
* A role that has Site Manager permissions cannot be given to an account through Site Manager: the assistant could
  otherwise hand out more than it has itself (other limits, other actions, no time limit).
* After 30 days the *Permissions* screen points out what was never used or only read; lower it.
* An approval the assistant has not used yet can be revoked on the *Approvals* screen.

## What each permission allows

| Permission | Worst case if misused |
|---|---|
| Site information, Health check | Reveals versions, PHP settings and the results of Moodle's checks. |
| Cache | Purging caches slows the site down for a while. |
| Reports | Reads Moodle's standard log: who did what, IP addresses. Personal data. |
| Course categories, Courses, Course content | Changes or deletes courses and their content in the categories it is limited to. Deletions need approval by default and cannot be undone. Activity and section texts are HTML, as a teacher could write. |
| Enrolments and groups | Enrols and unenrols users with roles that are not protected (student, teacher…). |
| Cohorts | Changes cohorts; members of cohorts synchronised to courses are enrolled there. |
| Files | Writes files in Moodle's file storage (never PHP, scripts, executables or SVG with scripts). |
| Scheduled tasks | Changes when tasks run; disabling a task can stop a site function. |
| Users | Creates, changes, suspends and deletes accounts that are not protected, including their passwords and e-mail addresses. |
| Role assignments | Gives and takes roles that are not protected, in the system, categories and courses. A role such as *Course creator* or *Teacher* in the system context reaches every course. |
| Site settings | Changes settings that are not protected, as the settings pages would. Many settings change how the whole site behaves. |
| Plugins | Disables plugins (a disabled activity type disappears from courses) and uninstalls add-ons with their data. |
| Maintenance mode | Takes the site offline for everyone but administrators. |
| Database | Reads and changes records of every table that is not protected. This bypasses Moodle's own rules: treat it as administrator access. Always needs approval. |
| Command-line scripts | Runs a fixed list of Moodle's maintenance scripts; `scheduled_task --execute` and `adhoc_task --execute` run any task now. Always needs approval. |

## Audit of version 1.1.1

Version 1.2.0 is the result of a second audit (four independent code reviews and attack tests against a live Moodle 4.5
site). With the named permission turned on, an assistant could do more than intended in 1.1.1; each item below is
fixed in 1.2.0 and has a test (`tests/audit_120_test.php`).

| Permission | What was possible before 1.2.0 |
|---|---|
| Database | Write a record that makes Moodle load a file of the caller's choice (`tag_area`, `portfolio_tempdata`), or break every page (`user_info_field`); put any account into a cohort, group or enrolment; on MySQL and MariaDB possibly name the manager role as `0.5`. |
| Command-line scripts | Read every query a task runs, with its values (`--showsql`); run any scheduled task whatever the *Scheduled tasks* permission said. |
| Files | Upload an HTML or JavaScript file that a browser runs from the site's address; read course backups; reach the files of courses outside the categories other permissions were limited to. |
| Course content | Store a script in the JavaScript template of a Database activity; store a `javascript:` link by choosing Markdown as the text format. |
| Cohorts | Run a script in the administrator's browser on the Permissions screen, through a cohort's ID number. |
| Site settings | Put a `javascript:` link into the main menu of every page (`custommenuitems`). |
| Cache | Reset its own rate limit by purging all caches. |
| Any with Undo | Delete a course, user or category it had created earlier, with everything added since, without the confirmation a delete needs; with *Course categories* only, delete courses by moving them into a category it created and undoing the creation; put a stale record back over what others changed since; undo outside the limits of its permission. |
| Any with approval | Use an approved code for a different change when the parameters could not be written as JSON; use one code twice with two requests at once; get a harmless request approved and make it harmful before using the code. |
| Role assignments | Give a role on the front page. |
| Any (a valid token) | Fill the activity log through the REST API while the API was off. |

What this audit did not change is listed at the end of the 1.2.0 section of CHANGELOG.md.

## Audit of version 1.1.0

Version 1.1.0 is the result of a security audit of 1.0.1 (a code review and attack tests against a live Moodle 5.3 site).
With the named permission turned on, an assistant could do more than intended; all of it is fixed in 1.1.0, each with a
test. If you run 1.0.0 or 1.0.1 with any of these permissions on, upgrade.

| Permission | What was possible before 1.1.0 |
|---|---|
| Database | Change Moodle's web service function registry (which decides what code a function loads), the index of stored files, contexts and other tables that grant power or hold keys; give an enrolment method the manager role. |
| Site settings | Change settings that were not on the protected list but are as sensitive: divert all site e-mail (password reset links), the login and forgotten-password addresses, incoming mail and external enrolment connections, the MathJax script address, default roles. |
| Any with Undo | Undo an old change to an account that had become an administrator since, putting its old record (and password) back; re-create a deleted course as a bare record; undo an undo without the permission. |
| Course content, Courses, Categories, Cohorts, Groups | Store scripts in descriptions and activity texts, which Moodle shows uncleaned. |
| Users | Change accounts that hold a powerful role in a category or course only (not site-wide). |
| Course categories | Delete or move the courses of a category without the Courses permission. |
| None (no token) | Fill the activity log with refused requests. |

## What masking cannot promise

* A secret that is not stored under a name that says so (for example a key someone pasted into a course summary) is
  only masked if the same value is also stored in a password or key setting.
* Values shorter than 8 characters are masked by their name only, not wherever they appear.
* Binary files are sent as they are.
* What the assistant reads is sent to the AI provider behind the client you connect.

## What the protected lists cannot promise

The protected settings, tables and roles are lists of what is known to be dangerous. Moodle has thousands of settings
and hundreds of tables, and add-ons bring their own: a list cannot know them all. Treat *Site settings*, *Plugins*,
*Database* and *Command-line scripts* as administrator-level access even with the lists in place: limit them to the
pages and tables the assistant needs, keep approval on, and add what your add-ons need to *More protected settings* and
*More protected tables*.

## The assistant's account

The setup button creates a user with the *Web services* authentication method: it has no password login. Its role
holds only `local/sitemanager:use`. Its token belongs to the *Site Manager* external service, which holds no web service
function, so the token cannot be used with Moodle's own web services (REST, SOAP, the mobile app).

Do not give `local/sitemanager:use` to a role that real people have, and do not give Site Manager permissions to
*Authenticated user*: every account with the capability and a token could then connect.
