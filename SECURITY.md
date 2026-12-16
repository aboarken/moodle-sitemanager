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
7. **Roles**: at least one of the user's roles must have a permission on (`403 role_not_allowed`).
8. **Rate limit** per user.
9. **Permission** of the action: its position (Off, Read, Write, Modify) and the items it is limited to, checked again
   for every item the action touches (a course's category, a new category when moving, a role, a setting's page…).
10. **Parameters**: unknown parameters are refused; types and choices are checked.
11. **Protected list**: users, roles, settings, tables, plugins and file types that no permission reaches.
12. **Two-step confirmation** or approval.
13. **Backup** of what the change touches, the change itself, masking of secrets in the answer, and the **log line**.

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

## What masking cannot promise

* A secret that is not stored under a name that says so (for example a key someone pasted into a course summary) is
  only masked if the same value is also stored in a password or key setting.
* Values shorter than 8 characters are masked by their name only, not wherever they appear.
* Binary files are sent as they are.
* What the assistant reads is sent to the AI provider behind the client you connect.

## The assistant's account

The setup button creates a user with the *Web services* authentication method: it has no password login. Its role
holds only `local/sitemanager:use`. Its token belongs to the *Site Manager* external service, which holds no web service
function, so the token cannot be used with Moodle's own web services (REST, SOAP, the mobile app).

Do not give `local/sitemanager:use` to a role that real people have, and do not give Site Manager permissions to
*Authenticated user*: every account with the capability and a token could then connect.
