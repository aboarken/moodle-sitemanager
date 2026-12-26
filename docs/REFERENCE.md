# Site Manager for Moodle: REST API and MCP tools

Generated from the code by `cli/reference.php`. Every REST endpoint is also an MCP tool with the same name and parameters.

* REST base address: `https://example.com/local/sitemanager/api.php/` (or `api.php?route=…` where the server does not pass path info)
* MCP endpoint: `https://example.com/local/sitemanager/mcp.php` (Streamable HTTP, JSON-RPC 2.0)
* Header: `Authorization: Bearer YOUR_TOKEN` (or `X-SiteManager-Token: YOUR_TOKEN`)
* Writes accept `dry_run` (see exactly what would change) and `confirm` (the code of a two-step confirmation).
* Position: *Read* lists and reads; *Write* adds and changes; *Modify* also deletes.

## Contents

* [Always available](#always-available)
* [Site information](#site-information)
* [Health check](#health-check)
* [Cache](#cache)
* [Reports](#reports)
* [Course categories](#course-categories)
* [Courses](#courses)
* [Course content](#course-content)
* [Enrolments and groups](#enrolments-and-groups)
* [Cohorts](#cohorts)
* [Files](#files)
* [Scheduled tasks](#scheduled-tasks)
* [Users](#users)
* [Role assignments](#role-assignments)
* [Site settings](#site-settings)
* [Plugins](#plugins)
* [Maintenance mode](#maintenance-mode)
* [Database](#database)
* [Command-line scripts](#command-line-scripts)

## Always available

Every user who can connect has these tools.

### `describe_site`

`GET site` · needs **read**

Describe this Moodle site and what you may do on it: your permissions (off, read, write, modify), what each is limited to, which changes need approval, and how long the API stays on. Call this first.

```bash
curl "$SM/site" -H "Authorization: Bearer $TOKEN"
```

### `log_list`

`GET log` · needs **read**

Your own lines of the Site Manager activity log, newest first.

| Parameter | Type | Required | Description |
|---|---|---|---|
| `action` | string |  | Only this action. |
| `result` | string |  | Only this result. One of: `ok`, `dry_run`, `refused`, `error`, `confirm`. |
| `limit` | integer |  | Most items to return (default 50, at most 500). |
| `offset` | integer |  | Items to skip. |

```bash
curl "$SM/log" -H "Authorization: Bearer $TOKEN"
```

### `log_get`

`GET log/:id` · needs **read**

One line of your activity log, with what undoing it would do.

| Parameter | Type | Required | Description |
|---|---|---|---|
| `id` | integer | yes | Log id. |

```bash
curl "$SM/log/{id}" -H "Authorization: Bearer $TOKEN"
```

### `log_restore`

`POST log/:id/restore` · needs **write**

Undo one of your own changes: put back everything that was backed up before it (records and settings). Changes that cannot be backed up, such as deleting a course, have no backups and cannot be undone.

| Parameter | Type | Required | Description |
|---|---|---|---|
| `id` | integer | yes | Log id of the change to undo. |
| `dry_run` | boolean |  | Return exactly what would change, without changing anything. |
| `confirm` | string |  | Confirmation code returned by the first call, for changes that need two-step confirmation. |

```bash
curl -X POST "$SM/log/{id}/restore" -H "Authorization: Bearer $TOKEN"
```

## Site information

Versions, PHP, database, plugins, disk space and cron. Risk: **low**. Highest position: **read**. Limited to: sections.

### `siteinfo_get`

`GET siteinfo` · needs **read**

Information about the site. Sections: summary (versions, counts), php (version, extensions, limits), database (type, version, size), plugins (counts per type, add-ons that are not part of Moodle), storage (free disk space, size of the files), cron (last run). Without section: every section you may read.

| Parameter | Type | Required | Description |
|---|---|---|---|
| `section` | string |  | One section. One of: `summary`, `php`, `database`, `plugins`, `storage`, `cron`. |

```bash
curl "$SM/siteinfo" -H "Authorization: Bearer $TOKEN"
```

## Health check

Moodle's status, security and performance checks; failing tasks. Risk: **low**. Highest position: **read**. Limited to: actions.

### `health_checks`

`GET health/checks` · needs **read**

Run Moodle's own checks (Site administration > Reports): status, security or performance. Returns each check with its result (ok, info, notice, warning, error, critical, na, unknown) and summary.

| Parameter | Type | Required | Description |
|---|---|---|---|
| `type` | string |  | Kind of checks (default status). One of: `status`, `security`, `performance`. |
| `problems_only` | boolean |  | Only checks that are not ok. |

```bash
curl "$SM/health/checks" -H "Authorization: Bearer $TOKEN"
```

### `health_tasks`

`GET health/tasks` · needs **read**

State of cron and the tasks: last cron run, failing scheduled tasks, failing and waiting ad hoc tasks.

```bash
curl "$SM/health/tasks" -H "Authorization: Bearer $TOKEN"
```

## Cache

Purge caches. Risk: **low**. Highest position: **write**. Limited to: caches.

### `cache_list`

`GET cache` · needs **read**

The caches you may purge.

```bash
curl "$SM/cache" -H "Authorization: Bearer $TOKEN"
```

### `cache_purge`

`POST cache/purge` · needs **write**

Purge a cache. "all" purges every cache of the site, like Site administration > Development > Purge caches.

| Parameter | Type | Required | Description |
|---|---|---|---|
| `cache` | string | yes | Which cache. One of: `all`, `theme`, `lang`, `js`, `template`, `courses`, `muc`, `filters`. |
| `dry_run` | boolean |  | Return exactly what would change, without changing anything. |
| `confirm` | string |  | Confirmation code returned by the first call, for changes that need two-step confirmation. |

```bash
curl -X POST "$SM/cache/purge" -H "Authorization: Bearer $TOKEN"
```

## Reports

Moodle's standard log, configuration changes and activity counts. Risk: **medium**. Highest position: **read**. Limited to: actions.

### `reports_logs`

`GET reports/logs` · needs **read**

Moodle's standard log (the events of the site), newest first.

| Parameter | Type | Required | Description |
|---|---|---|---|
| `userid` | integer |  | Only this user. |
| `courseid` | integer |  | Only this course. |
| `component` | string |  | Only this component, e.g. mod_forum. |
| `eventname` | string |  | Only this event class, e.g. \core\event\user_loggedin. |
| `crud` | string |  | Only creates, reads, updates or deletes. One of: `c`, `r`, `u`, `d`. |
| `since` | integer |  | From this Unix time. |
| `until` | integer |  | Up to this Unix time. |
| `limit` | integer |  | Most items to return (default 50, at most 500). |
| `offset` | integer |  | Items to skip. |

```bash
curl "$SM/reports/logs" -H "Authorization: Bearer $TOKEN"
```

### `reports_config_changes`

`GET reports/configchanges` · needs **read**

Changes of site settings (Site administration > Reports > Config changes), newest first. Secret values are masked.

| Parameter | Type | Required | Description |
|---|---|---|---|
| `search` | string |  | Only settings whose name contains this. |
| `limit` | integer |  | Most items to return (default 50, at most 500). |
| `offset` | integer |  | Items to skip. |

```bash
curl "$SM/reports/configchanges" -H "Authorization: Bearer $TOKEN"
```

### `reports_activity`

`GET reports/activity` · needs **read**

Activity of the site in the last days: logins, active users, new users, new enrolments, course views.

| Parameter | Type | Required | Description |
|---|---|---|---|
| `days` | integer |  | Number of days (default 30, at most 365). |

```bash
curl "$SM/reports/activity" -H "Authorization: Bearer $TOKEN"
```

## Course categories

List, create, change and delete course categories. Risk: **medium**. Highest position: **modify**. Limited to: categories.

### `categories_list`

`GET categories` · needs **read**

Course categories you may reach, with their path, number of courses and subcategories.

| Parameter | Type | Required | Description |
|---|---|---|---|
| `parent` | integer |  | Only direct children of this category (0 = top level). |
| `search` | string |  | Name or idnumber contains. |
| `limit` | integer |  | Most items to return (default 50, at most 500). |
| `offset` | integer |  | Items to skip. |

```bash
curl "$SM/categories" -H "Authorization: Bearer $TOKEN"
```

### `categories_get`

`GET categories/:id` · needs **read**

One course category.

| Parameter | Type | Required | Description |
|---|---|---|---|
| `id` | integer | yes | Category id. |

```bash
curl "$SM/categories/{id}" -H "Authorization: Bearer $TOKEN"
```

### `categories_create`

`POST categories` · needs **write** · can be undone

Create a course category. A top-level category needs the permission without a limit.

| Parameter | Type | Required | Description |
|---|---|---|---|
| `data` | object | yes | Fields: name, idnumber, description, descriptionformat (0 Moodle, 1 HTML, 2 plain text), parent (category id, 0 = top level), visible (0/1). |
| `dry_run` | boolean |  | Return exactly what would change, without changing anything. |
| `confirm` | string |  | Confirmation code returned by the first call, for changes that need two-step confirmation. |

```bash
curl -X POST "$SM/categories" -H "Authorization: Bearer $TOKEN" \
  -H "Content-Type: application/json" -d '{"data": {…}}'
```

### `categories_update`

`PATCH categories/:id` · needs **write** · can be undone

Change a course category (only the fields you send). Moving it needs the new parent too.

| Parameter | Type | Required | Description |
|---|---|---|---|
| `id` | integer | yes | Category id. |
| `data` | object | yes | Fields: name, idnumber, description, descriptionformat (0 Moodle, 1 HTML, 2 plain text), parent (category id, 0 = top level), visible (0/1). |
| `dry_run` | boolean |  | Return exactly what would change, without changing anything. |
| `confirm` | string |  | Confirmation code returned by the first call, for changes that need two-step confirmation. |

```bash
curl -X PATCH "$SM/categories/{id}" -H "Authorization: Bearer $TOKEN" \
  -H "Content-Type: application/json" -d '{"data": {…}}'
```

### `categories_delete`

`DELETE categories/:id` · needs **modify** · risky (approval by default)

Delete a course category. A category with courses or subcategories needs move_to (where its content goes) or delete_content: true, which deletes every course in it and cannot be undone.

| Parameter | Type | Required | Description |
|---|---|---|---|
| `id` | integer | yes | Category id. |
| `move_to` | integer |  | Category that receives the content. |
| `delete_content` | boolean |  | Delete the courses and subcategories too. |
| `dry_run` | boolean |  | Return exactly what would change, without changing anything. |
| `confirm` | string |  | Confirmation code returned by the first call, for changes that need two-step confirmation. |

```bash
curl -X DELETE "$SM/categories/{id}" -H "Authorization: Bearer $TOKEN"
```

## Courses

List, create, change, hide and delete courses. Risk: **medium**. Highest position: **modify**. Limited to: categories.

### `courses_list`

`GET courses` · needs **read**

Courses in the categories you may reach.

| Parameter | Type | Required | Description |
|---|---|---|---|
| `category` | integer |  | Only this category (not its subcategories). |
| `search` | string |  | Full name, short name or idnumber contains. |
| `visible` | boolean |  | Only visible (true) or hidden (false) courses. |
| `limit` | integer |  | Most items to return (default 50, at most 500). |
| `offset` | integer |  | Items to skip. |

```bash
curl "$SM/courses" -H "Authorization: Bearer $TOKEN"
```

### `courses_get`

`GET courses/:id` · needs **read**

One course with its settings, format options, number of sections, activities and participants.

| Parameter | Type | Required | Description |
|---|---|---|---|
| `id` | integer | yes | Course id. |

```bash
curl "$SM/courses/{id}" -H "Authorization: Bearer $TOKEN"
```

### `courses_create`

`POST courses` · needs **write** · can be undone

Create a course. fullname, shortname and category are required.

| Parameter | Type | Required | Description |
|---|---|---|---|
| `data` | object | yes | Fields: fullname, shortname, idnumber, category, summary, summaryformat, format, visible, startdate, enddate, numsections, lang, showgrades, newsitems, showreports, maxbytes, groupmode, groupmodeforce, enablecompletion, theme, relativedatesmode, showactivitydates, showcompletionconditions. Dates are Unix times; category is a category id. |
| `dry_run` | boolean |  | Return exactly what would change, without changing anything. |
| `confirm` | string |  | Confirmation code returned by the first call, for changes that need two-step confirmation. |

```bash
curl -X POST "$SM/courses" -H "Authorization: Bearer $TOKEN" \
  -H "Content-Type: application/json" -d '{"data": {…}}'
```

### `courses_update`

`PATCH courses/:id` · needs **write** · can be undone

Change a course (only the fields you send). Hide or show it with visible. Moving it needs the new category too.

| Parameter | Type | Required | Description |
|---|---|---|---|
| `id` | integer | yes | Course id. |
| `data` | object | yes | Fields: fullname, shortname, idnumber, category, summary, summaryformat, format, visible, startdate, enddate, numsections, lang, showgrades, newsitems, showreports, maxbytes, groupmode, groupmodeforce, enablecompletion, theme, relativedatesmode, showactivitydates, showcompletionconditions. Dates are Unix times; category is a category id. |
| `dry_run` | boolean |  | Return exactly what would change, without changing anything. |
| `confirm` | string |  | Confirmation code returned by the first call, for changes that need two-step confirmation. |

```bash
curl -X PATCH "$SM/courses/{id}" -H "Authorization: Bearer $TOKEN" \
  -H "Content-Type: application/json" -d '{"data": {…}}'
```

### `courses_delete`

`DELETE courses/:id` · needs **modify** · risky (approval by default)

Delete a course with all its content, enrolments and grades. This cannot be undone.

| Parameter | Type | Required | Description |
|---|---|---|---|
| `id` | integer | yes | Course id. |
| `dry_run` | boolean |  | Return exactly what would change, without changing anything. |
| `confirm` | string |  | Confirmation code returned by the first call, for changes that need two-step confirmation. |

```bash
curl -X DELETE "$SM/courses/{id}" -H "Authorization: Bearer $TOKEN"
```

## Course content

Sections and activities of courses: add, change, move, delete. Risk: **medium**. Highest position: **modify**. Limited to: categories.

### `content_sections`

`GET courses/:courseid/sections` · needs **read**

The sections of a course with their activities.

| Parameter | Type | Required | Description |
|---|---|---|---|
| `courseid` | integer | yes | Course id. |

```bash
curl "$SM/courses/{courseid}/sections" -H "Authorization: Bearer $TOKEN"
```

### `content_section_update`

`PATCH courses/:courseid/sections/:section` · needs **write** · can be undone

Change a section of a course (only the fields you send).

| Parameter | Type | Required | Description |
|---|---|---|---|
| `courseid` | integer | yes | Course id. |
| `section` | integer | yes | Section number (0 is the general section). |
| `data` | object | yes | Fields: name, summary, summaryformat (0 Moodle, 1 HTML, 2 plain text), visible (0/1). |
| `dry_run` | boolean |  | Return exactly what would change, without changing anything. |
| `confirm` | string |  | Confirmation code returned by the first call, for changes that need two-step confirmation. |

```bash
curl -X PATCH "$SM/courses/{courseid}/sections/{section}" -H "Authorization: Bearer $TOKEN" \
  -H "Content-Type: application/json" -d '{"data": {…}}'
```

### `content_section_add`

`POST courses/:courseid/sections` · needs **write** · can be undone

Add a section to a course, at the end or at a position.

| Parameter | Type | Required | Description |
|---|---|---|---|
| `courseid` | integer | yes | Course id. |
| `position` | integer |  | Section number where it goes (default: at the end). |
| `data` | object |  | Fields: name, summary, summaryformat (0 Moodle, 1 HTML, 2 plain text), visible (0/1). |
| `dry_run` | boolean |  | Return exactly what would change, without changing anything. |
| `confirm` | string |  | Confirmation code returned by the first call, for changes that need two-step confirmation. |

```bash
curl -X POST "$SM/courses/{courseid}/sections" -H "Authorization: Bearer $TOKEN" \
  -H "Content-Type: application/json" -d '{"data": {…}}'
```

### `content_section_delete`

`DELETE courses/:courseid/sections/:section` · needs **modify** · risky (approval by default)

Delete a section and every activity in it. Cannot be undone.

| Parameter | Type | Required | Description |
|---|---|---|---|
| `courseid` | integer | yes | Course id. |
| `section` | integer | yes | Section number (not 0). |
| `dry_run` | boolean |  | Return exactly what would change, without changing anything. |
| `confirm` | string |  | Confirmation code returned by the first call, for changes that need two-step confirmation. |

```bash
curl -X DELETE "$SM/courses/{courseid}/sections/{section}" -H "Authorization: Bearer $TOKEN"
```

### `content_activities`

`GET courses/:courseid/activities` · needs **read**

The activities and resources of a course.

| Parameter | Type | Required | Description |
|---|---|---|---|
| `courseid` | integer | yes | Course id. |
| `modname` | string |  | Only this type, e.g. forum, page, quiz. |

```bash
curl "$SM/courses/{courseid}/activities" -H "Authorization: Bearer $TOKEN"
```

### `content_activity_get`

`GET activities/:id` · needs **read**

One activity with the fields of its own table (e.g. the text of a page).

| Parameter | Type | Required | Description |
|---|---|---|---|
| `id` | integer | yes | Course module id (cmid). |

```bash
curl "$SM/activities/{id}" -H "Authorization: Bearer $TOKEN"
```

### `content_activity_create`

`POST courses/:courseid/activities` · needs **write** · can be undone

Add an activity or resource to a course. fields holds the columns of the module's own table, for example for a page {"content": "<p>Text</p>", "contentformat": 1}, for a URL {"externalurl": "https://…"}, for a label only intro. Read an existing activity of the same type with content_activity_get to see its fields.

| Parameter | Type | Required | Description |
|---|---|---|---|
| `courseid` | integer | yes | Course id. |
| `section` | integer | yes | Section number. |
| `modname` | string | yes | Module, e.g. page, url, label, forum. |
| `name` | string |  | Name. |
| `intro` | string |  | Description (HTML). |
| `visible` | boolean |  | Visible to students (default true). |
| `fields` | object |  | Module fields. |
| `dry_run` | boolean |  | Return exactly what would change, without changing anything. |
| `confirm` | string |  | Confirmation code returned by the first call, for changes that need two-step confirmation. |

```bash
curl -X POST "$SM/courses/{courseid}/activities" -H "Authorization: Bearer $TOKEN"
```

### `content_activity_update`

`PATCH activities/:id` · needs **write** · can be undone

Change an activity: name, intro, visible, and fields of the module's own table.

| Parameter | Type | Required | Description |
|---|---|---|---|
| `id` | integer | yes | Course module id. |
| `data` | object | yes | name, intro, introformat, visible (0/1), fields (object of module columns). |
| `dry_run` | boolean |  | Return exactly what would change, without changing anything. |
| `confirm` | string |  | Confirmation code returned by the first call, for changes that need two-step confirmation. |

```bash
curl -X PATCH "$SM/activities/{id}" -H "Authorization: Bearer $TOKEN" \
  -H "Content-Type: application/json" -d '{"data": {…}}'
```

### `content_activity_move`

`POST activities/:id/move` · needs **write** · can be undone

Move an activity to another section of its course, optionally before another activity.

| Parameter | Type | Required | Description |
|---|---|---|---|
| `id` | integer | yes | Course module id. |
| `section` | integer | yes | Section number. |
| `before` | integer |  | Course module id it goes before. |
| `dry_run` | boolean |  | Return exactly what would change, without changing anything. |
| `confirm` | string |  | Confirmation code returned by the first call, for changes that need two-step confirmation. |

```bash
curl -X POST "$SM/activities/{id}/move" -H "Authorization: Bearer $TOKEN"
```

### `content_activity_delete`

`DELETE activities/:id` · needs **modify** · risky (approval by default)

Delete an activity with its data (submissions, posts, grades). Cannot be undone.

| Parameter | Type | Required | Description |
|---|---|---|---|
| `id` | integer | yes | Course module id. |
| `dry_run` | boolean |  | Return exactly what would change, without changing anything. |
| `confirm` | string |  | Confirmation code returned by the first call, for changes that need two-step confirmation. |

```bash
curl -X DELETE "$SM/activities/{id}" -H "Authorization: Bearer $TOKEN"
```

## Enrolments and groups

Enrol and unenrol users (manual enrolment), groups and their members. Risk: **medium**. Highest position: **modify**. Limited to: categories.

### `enrolments_list`

`GET courses/:courseid/enrolments` · needs **read**

Participants of a course with their enrolment method, status, dates, roles and groups.

| Parameter | Type | Required | Description |
|---|---|---|---|
| `courseid` | integer | yes | Course id. |
| `role` | string |  | Only users with this role (short name, e.g. student). |
| `limit` | integer |  | Most items to return (default 50, at most 500). |
| `offset` | integer |  | Items to skip. |

```bash
curl "$SM/courses/{courseid}/enrolments" -H "Authorization: Bearer $TOKEN"
```

### `enrolments_enrol`

`POST courses/:courseid/enrolments` · needs **write** · can be undone

Enrol a user in a course with the manual enrolment method, with a role (default student). Protected roles (manager and roles with site-wide powers) cannot be given.

| Parameter | Type | Required | Description |
|---|---|---|---|
| `courseid` | integer | yes | Course id. |
| `userid` | integer | yes | User id. |
| `role` | string |  | Role short name (default student). |
| `timestart` | integer |  | Start (Unix time). |
| `timeend` | integer |  | End (Unix time, 0 = none). |
| `dry_run` | boolean |  | Return exactly what would change, without changing anything. |
| `confirm` | string |  | Confirmation code returned by the first call, for changes that need two-step confirmation. |

```bash
curl -X POST "$SM/courses/{courseid}/enrolments" -H "Authorization: Bearer $TOKEN"
```

### `enrolments_update`

`PATCH courses/:courseid/enrolments/:userid` · needs **write** · can be undone

Change a manual enrolment: suspend or reactivate it, or change its dates.

| Parameter | Type | Required | Description |
|---|---|---|---|
| `courseid` | integer | yes | Course id. |
| `userid` | integer | yes | User id. |
| `data` | object | yes | status (active or suspended), timestart, timeend. |
| `dry_run` | boolean |  | Return exactly what would change, without changing anything. |
| `confirm` | string |  | Confirmation code returned by the first call, for changes that need two-step confirmation. |

```bash
curl -X PATCH "$SM/courses/{courseid}/enrolments/{userid}" -H "Authorization: Bearer $TOKEN" \
  -H "Content-Type: application/json" -d '{"data": {…}}'
```

### `enrolments_unenrol`

`DELETE courses/:courseid/enrolments/:userid` · needs **modify**

Unenrol a user from a course (every enrolment method of the course). Their grades and activity data in the course are kept by Moodle's rules but the enrolment cannot be undone through Site Manager.

| Parameter | Type | Required | Description |
|---|---|---|---|
| `courseid` | integer | yes | Course id. |
| `userid` | integer | yes | User id. |
| `dry_run` | boolean |  | Return exactly what would change, without changing anything. |
| `confirm` | string |  | Confirmation code returned by the first call, for changes that need two-step confirmation. |

```bash
curl -X DELETE "$SM/courses/{courseid}/enrolments/{userid}" -H "Authorization: Bearer $TOKEN"
```

### `groups_list`

`GET courses/:courseid/groups` · needs **read**

Groups of a course with their members.

| Parameter | Type | Required | Description |
|---|---|---|---|
| `courseid` | integer | yes | Course id. |

```bash
curl "$SM/courses/{courseid}/groups" -H "Authorization: Bearer $TOKEN"
```

### `groups_create`

`POST courses/:courseid/groups` · needs **write** · can be undone

Create a group in a course.

| Parameter | Type | Required | Description |
|---|---|---|---|
| `courseid` | integer | yes | Course id. |
| `name` | string | yes | Name. |
| `idnumber` | string |  | ID number. |
| `description` | string |  | Description (HTML). |
| `dry_run` | boolean |  | Return exactly what would change, without changing anything. |
| `confirm` | string |  | Confirmation code returned by the first call, for changes that need two-step confirmation. |

```bash
curl -X POST "$SM/courses/{courseid}/groups" -H "Authorization: Bearer $TOKEN"
```

### `groups_add_member`

`POST groups/:id/members` · needs **write** · can be undone

Add an enrolled user to a group.

| Parameter | Type | Required | Description |
|---|---|---|---|
| `id` | integer | yes | Group id. |
| `userid` | integer | yes | User id. |
| `dry_run` | boolean |  | Return exactly what would change, without changing anything. |
| `confirm` | string |  | Confirmation code returned by the first call, for changes that need two-step confirmation. |

```bash
curl -X POST "$SM/groups/{id}/members" -H "Authorization: Bearer $TOKEN"
```

### `groups_remove_member`

`DELETE groups/:id/members/:userid` · needs **modify**

Remove a user from a group.

| Parameter | Type | Required | Description |
|---|---|---|---|
| `id` | integer | yes | Group id. |
| `userid` | integer | yes | User id. |
| `dry_run` | boolean |  | Return exactly what would change, without changing anything. |
| `confirm` | string |  | Confirmation code returned by the first call, for changes that need two-step confirmation. |

```bash
curl -X DELETE "$SM/groups/{id}/members/{userid}" -H "Authorization: Bearer $TOKEN"
```

### `groups_delete`

`DELETE groups/:id` · needs **modify**

Delete a group.

| Parameter | Type | Required | Description |
|---|---|---|---|
| `id` | integer | yes | Group id. |
| `dry_run` | boolean |  | Return exactly what would change, without changing anything. |
| `confirm` | string |  | Confirmation code returned by the first call, for changes that need two-step confirmation. |

```bash
curl -X DELETE "$SM/groups/{id}" -H "Authorization: Bearer $TOKEN"
```

## Cohorts

Cohorts and their members. Risk: **medium**. Highest position: **modify**. Limited to: cohorts.

### `cohorts_list`

`GET cohorts` · needs **read**

Cohorts you may reach, with their number of members.

| Parameter | Type | Required | Description |
|---|---|---|---|
| `search` | string |  | Name or idnumber contains. |
| `limit` | integer |  | Most items to return (default 50, at most 500). |
| `offset` | integer |  | Items to skip. |

```bash
curl "$SM/cohorts" -H "Authorization: Bearer $TOKEN"
```

### `cohorts_get`

`GET cohorts/:id` · needs **read**

One cohort with its members.

| Parameter | Type | Required | Description |
|---|---|---|---|
| `id` | integer | yes | Cohort id. |
| `limit` | integer |  | Most items to return (default 50, at most 500). |
| `offset` | integer |  | Items to skip. |

```bash
curl "$SM/cohorts/{id}" -H "Authorization: Bearer $TOKEN"
```

### `cohorts_create`

`POST cohorts` · needs **write** · can be undone

Create a cohort. Needs the permission without a limit.

| Parameter | Type | Required | Description |
|---|---|---|---|
| `data` | object | yes | Fields: name, idnumber, description, visible (0/1), categoryid (0 = system cohort). |
| `dry_run` | boolean |  | Return exactly what would change, without changing anything. |
| `confirm` | string |  | Confirmation code returned by the first call, for changes that need two-step confirmation. |

```bash
curl -X POST "$SM/cohorts" -H "Authorization: Bearer $TOKEN" \
  -H "Content-Type: application/json" -d '{"data": {…}}'
```

### `cohorts_update`

`PATCH cohorts/:id` · needs **write** · can be undone

Change a cohort (only the fields you send).

| Parameter | Type | Required | Description |
|---|---|---|---|
| `id` | integer | yes | Cohort id. |
| `data` | object | yes | Fields: name, idnumber, description, visible (0/1), categoryid (0 = system cohort). |
| `dry_run` | boolean |  | Return exactly what would change, without changing anything. |
| `confirm` | string |  | Confirmation code returned by the first call, for changes that need two-step confirmation. |

```bash
curl -X PATCH "$SM/cohorts/{id}" -H "Authorization: Bearer $TOKEN" \
  -H "Content-Type: application/json" -d '{"data": {…}}'
```

### `cohorts_delete`

`DELETE cohorts/:id` · needs **modify** · risky (approval by default)

Delete a cohort. Users enrolled in courses through it lose those enrolments.

| Parameter | Type | Required | Description |
|---|---|---|---|
| `id` | integer | yes | Cohort id. |
| `dry_run` | boolean |  | Return exactly what would change, without changing anything. |
| `confirm` | string |  | Confirmation code returned by the first call, for changes that need two-step confirmation. |

```bash
curl -X DELETE "$SM/cohorts/{id}" -H "Authorization: Bearer $TOKEN"
```

### `cohorts_add_member`

`POST cohorts/:id/members` · needs **write** · can be undone

Add a user to a cohort.

| Parameter | Type | Required | Description |
|---|---|---|---|
| `id` | integer | yes | Cohort id. |
| `userid` | integer | yes | User id. |
| `dry_run` | boolean |  | Return exactly what would change, without changing anything. |
| `confirm` | string |  | Confirmation code returned by the first call, for changes that need two-step confirmation. |

```bash
curl -X POST "$SM/cohorts/{id}/members" -H "Authorization: Bearer $TOKEN"
```

### `cohorts_remove_member`

`DELETE cohorts/:id/members/:userid` · needs **modify**

Remove a user from a cohort.

| Parameter | Type | Required | Description |
|---|---|---|---|
| `id` | integer | yes | Cohort id. |
| `userid` | integer | yes | User id. |
| `dry_run` | boolean |  | Return exactly what would change, without changing anything. |
| `confirm` | string |  | Confirmation code returned by the first call, for changes that need two-step confirmation. |

```bash
curl -X DELETE "$SM/cohorts/{id}/members/{userid}" -H "Authorization: Bearer $TOKEN"
```

## Files

Files of Moodle's file storage (course, activity and block files). Risk: **medium**. Highest position: **modify**. Limited to: components.

### `files_areas`

`GET files/areas` · needs **read**

The file areas that hold files in a context, with the number of files and their size.

| Parameter | Type | Required | Description |
|---|---|---|---|
| `contextid` | integer | yes | Context id. |

```bash
curl "$SM/files/areas" -H "Authorization: Bearer $TOKEN"
```

### `files_list`

`GET files` · needs **read**

Files in a file area.

| Parameter | Type | Required | Description |
|---|---|---|---|
| `contextid` | integer | yes | Context id (e.g. the contextid of a course or activity). |
| `component` | string | yes | Component, e.g. course, mod_resource, mod_folder, block_html. |
| `filearea` | string | yes | File area, e.g. overviewfiles, content, intro. |
| `itemid` | integer |  | Item id (usually 0). |
| `filepath` | string |  | Folder, e.g. / (default every folder). |

```bash
curl "$SM/files" -H "Authorization: Bearer $TOKEN"
```

### `files_read`

`GET files/:id` · needs **read**

Read a file. Text files come back as text; other files as base64 (or as the file itself with download=1).

| Parameter | Type | Required | Description |
|---|---|---|---|
| `id` | integer | yes | File id. |
| `download` | boolean |  | Send the file itself (REST). |

```bash
curl "$SM/files/{id}" -H "Authorization: Bearer $TOKEN"
```

### `files_write`

`PUT files` · needs **write**

Create or replace a file in a file area. Send content (text) or content_base64.

| Parameter | Type | Required | Description |
|---|---|---|---|
| `contextid` | integer | yes | Context id (e.g. the contextid of a course or activity). |
| `component` | string | yes | Component, e.g. course, mod_resource, mod_folder, block_html. |
| `filearea` | string | yes | File area, e.g. overviewfiles, content, intro. |
| `itemid` | integer |  | Item id (usually 0). |
| `filepath` | string |  | Folder, starting and ending with / (default /). |
| `filename` | string | yes | File name. |
| `content` | string |  | Text content. |
| `content_base64` | string |  | Binary content, base64. |
| `overwrite` | boolean |  | Replace an existing file. |
| `dry_run` | boolean |  | Return exactly what would change, without changing anything. |
| `confirm` | string |  | Confirmation code returned by the first call, for changes that need two-step confirmation. |

```bash
curl -X PUT "$SM/files" -H "Authorization: Bearer $TOKEN"
```

### `files_delete`

`DELETE files/:id` · needs **modify**

Delete a file. Cannot be undone.

| Parameter | Type | Required | Description |
|---|---|---|---|
| `id` | integer | yes | File id. |
| `dry_run` | boolean |  | Return exactly what would change, without changing anything. |
| `confirm` | string |  | Confirmation code returned by the first call, for changes that need two-step confirmation. |

```bash
curl -X DELETE "$SM/files/{id}" -H "Authorization: Bearer $TOKEN"
```

## Scheduled tasks

Change the schedule of tasks, enable, disable, run at the next cron. Risk: **medium**. Highest position: **write**. Limited to: tasks.

### `tasks_list`

`GET tasks` · needs **read**

Scheduled tasks you may reach, with their schedule and state.

| Parameter | Type | Required | Description |
|---|---|---|---|
| `component` | string |  | Only tasks of this component. |
| `failing` | boolean |  | Only failing tasks. |

```bash
curl "$SM/tasks" -H "Authorization: Bearer $TOKEN"
```

### `tasks_get`

`GET tasks/:classname` · needs **read**

One scheduled task.

| Parameter | Type | Required | Description |
|---|---|---|---|
| `classname` | string | yes | Task class, e.g. \core\task\send_new_user_passwords_task. |

```bash
curl "$SM/tasks/{classname}" -H "Authorization: Bearer $TOKEN"
```

### `tasks_update`

`PATCH tasks/:classname` · needs **write** · can be undone

Change the schedule of a task or enable/disable it. Fields: minute, hour, day, month, dayofweek (cron syntax), disabled (true/false), reset (true = back to the default schedule).

| Parameter | Type | Required | Description |
|---|---|---|---|
| `classname` | string | yes | Task class, e.g. \core\task\send_new_user_passwords_task. |
| `data` | object | yes | minute, hour, day, month, dayofweek, disabled, reset. |
| `dry_run` | boolean |  | Return exactly what would change, without changing anything. |
| `confirm` | string |  | Confirmation code returned by the first call, for changes that need two-step confirmation. |

```bash
curl -X PATCH "$SM/tasks/{classname}" -H "Authorization: Bearer $TOKEN" \
  -H "Content-Type: application/json" -d '{"data": {…}}'
```

### `tasks_run_next`

`POST tasks/:classname/run` · needs **write** · can be undone

Run a task at the next cron run (it is not run inside this request).

| Parameter | Type | Required | Description |
|---|---|---|---|
| `classname` | string | yes | Task class, e.g. \core\task\send_new_user_passwords_task. |
| `dry_run` | boolean |  | Return exactly what would change, without changing anything. |
| `confirm` | string |  | Confirmation code returned by the first call, for changes that need two-step confirmation. |

```bash
curl -X POST "$SM/tasks/{classname}/run" -H "Authorization: Bearer $TOKEN"
```

## Users

User accounts: create, change, suspend, delete. Administrators are never changed. Risk: **high**. Highest position: **modify**. Limited to: auths.

### `users_list`

`GET users` · needs **read**

User accounts you may reach.

| Parameter | Type | Required | Description |
|---|---|---|---|
| `search` | string |  | Username, name, e-mail or idnumber contains. |
| `auth` | string |  | Only this method. |
| `suspended` | boolean |  | Only suspended (true) or active (false) accounts. |
| `limit` | integer |  | Most items to return (default 50, at most 500). |
| `offset` | integer |  | Items to skip. |

```bash
curl "$SM/users" -H "Authorization: Bearer $TOKEN"
```

### `users_get`

`GET users/:id` · needs **read**

One user account with its system roles, cohorts and courses.

| Parameter | Type | Required | Description |
|---|---|---|---|
| `id` | integer | yes | User id. |

```bash
curl "$SM/users/{id}" -H "Authorization: Bearer $TOKEN"
```

### `users_create`

`POST users` · needs **write** · can be undone

Create a user account.

| Parameter | Type | Required | Description |
|---|---|---|---|
| `data` | object | yes | Fields: username, firstname, lastname, email, auth, password, idnumber, institution, department, phone1, phone2, address, city, country, lang, timezone, description, suspended, firstnamephonetic, lastnamephonetic, middlename, alternatename, maildisplay, emailstop, calendartype. Without password a new user gets a random one and an e-mail to set their own (create only). |
| `dry_run` | boolean |  | Return exactly what would change, without changing anything. |
| `confirm` | string |  | Confirmation code returned by the first call, for changes that need two-step confirmation. |

```bash
curl -X POST "$SM/users" -H "Authorization: Bearer $TOKEN" \
  -H "Content-Type: application/json" -d '{"data": {…}}'
```

### `users_update`

`PATCH users/:id` · needs **write** · can be undone

Change a user account (only the fields you send). Suspend it with suspended: 1.

| Parameter | Type | Required | Description |
|---|---|---|---|
| `id` | integer | yes | User id. |
| `data` | object | yes | Fields: username, firstname, lastname, email, auth, password, idnumber, institution, department, phone1, phone2, address, city, country, lang, timezone, description, suspended, firstnamephonetic, lastnamephonetic, middlename, alternatename, maildisplay, emailstop, calendartype. Without password a new user gets a random one and an e-mail to set their own (create only). |
| `dry_run` | boolean |  | Return exactly what would change, without changing anything. |
| `confirm` | string |  | Confirmation code returned by the first call, for changes that need two-step confirmation. |

```bash
curl -X PATCH "$SM/users/{id}" -H "Authorization: Bearer $TOKEN" \
  -H "Content-Type: application/json" -d '{"data": {…}}'
```

### `users_delete`

`DELETE users/:id` · needs **modify** · risky (approval by default)

Delete a user account (Moodle keeps a stub; their enrolments, grades and data go). Cannot be undone.

| Parameter | Type | Required | Description |
|---|---|---|---|
| `id` | integer | yes | User id. |
| `dry_run` | boolean |  | Return exactly what would change, without changing anything. |
| `confirm` | string |  | Confirmation code returned by the first call, for changes that need two-step confirmation. |

```bash
curl -X DELETE "$SM/users/{id}" -H "Authorization: Bearer $TOKEN"
```

## Role assignments

Give and take roles in the system, categories and courses. Protected roles never. Risk: **high**. Highest position: **modify**. Limited to: roles.

### `roles_list`

`GET roles` · needs **read**

Roles of the site with where they can be assigned and whether they are protected.

```bash
curl "$SM/roles" -H "Authorization: Bearer $TOKEN"
```

### `roles_assignments`

`GET roles/assignments` · needs **read**

Role assignments of a context, or of a user in every context.

| Parameter | Type | Required | Description |
|---|---|---|---|
| `contextid` | integer |  | Context id (system, a category or a course). |
| `courseid` | integer |  | Course id (instead of contextid). |
| `categoryid` | integer |  | Category id (instead of contextid). |
| `userid` | integer |  | Only this user. |
| `roleid` | integer |  | Only this role. |
| `limit` | integer |  | Most items to return (default 50, at most 500). |
| `offset` | integer |  | Items to skip. |

```bash
curl "$SM/roles/assignments" -H "Authorization: Bearer $TOKEN"
```

### `roles_assign`

`POST roles/assignments` · needs **write** · can be undone

Give a user a role in the system, a category or a course.

| Parameter | Type | Required | Description |
|---|---|---|---|
| `contextid` | integer |  | Context id (system, a category or a course). |
| `courseid` | integer |  | Course id (instead of contextid). |
| `categoryid` | integer |  | Category id (instead of contextid). |
| `userid` | integer | yes | User id. |
| `roleid` | integer | yes | Role id. |
| `dry_run` | boolean |  | Return exactly what would change, without changing anything. |
| `confirm` | string |  | Confirmation code returned by the first call, for changes that need two-step confirmation. |

```bash
curl -X POST "$SM/roles/assignments" -H "Authorization: Bearer $TOKEN"
```

### `roles_unassign`

`DELETE roles/assignments` · needs **modify** · can be undone

Take a role from a user in the system, a category or a course.

| Parameter | Type | Required | Description |
|---|---|---|---|
| `contextid` | integer |  | Context id (system, a category or a course). |
| `courseid` | integer |  | Course id (instead of contextid). |
| `categoryid` | integer |  | Category id (instead of contextid). |
| `userid` | integer | yes | User id. |
| `roleid` | integer | yes | Role id. |
| `dry_run` | boolean |  | Return exactly what would change, without changing anything. |
| `confirm` | string |  | Confirmation code returned by the first call, for changes that need two-step confirmation. |

```bash
curl -X DELETE "$SM/roles/assignments" -H "Authorization: Bearer $TOKEN"
```

## Site settings

Read and change the settings of Site administration, page by page. Protected settings never. Risk: **high**. Highest position: **write**. Limited to: settings.

### `config_pages`

`GET config/pages` · needs **read**

Settings pages you may reach (Site administration), with their number of settings.

```bash
curl "$SM/config/pages" -H "Authorization: Bearer $TOKEN"
```

### `config_list`

`GET config` · needs **read**

Settings of one page, of one plugin, or matching a search, with their value, default and description.

| Parameter | Type | Required | Description |
|---|---|---|---|
| `page` | string |  | Settings page name, e.g. sitepolicies, frontpagesettings, themesettingboost. |
| `plugin` | string |  | Plugin, e.g. mod_forum; "core" for core settings. |
| `search` | string |  | Name or title contains. |
| `limit` | integer |  | Most items to return (default 50, at most 500). |
| `offset` | integer |  | Items to skip. |

```bash
curl "$SM/config" -H "Authorization: Bearer $TOKEN"
```

### `config_get`

`GET config/:plugin/:name` · needs **read**

One setting.

| Parameter | Type | Required | Description |
|---|---|---|---|
| `name` | string | yes | Setting name, e.g. forcetimezone. |
| `plugin` | string |  | Plugin, e.g. mod_forum or theme_boost; "core" or empty for core settings. |

```bash
curl "$SM/config/{plugin}/{name}" -H "Authorization: Bearer $TOKEN"
```

### `config_set`

`PUT config/:plugin/:name` · needs **write** · can be undone

Change a setting. The value is checked like on the settings page. For multi-choice settings send an object or a list as Moodle expects it (read the setting first).

| Parameter | Type | Required | Description |
|---|---|---|---|
| `name` | string | yes | Setting name, e.g. forcetimezone. |
| `plugin` | string |  | Plugin, e.g. mod_forum or theme_boost; "core" or empty for core settings. |
| `value` | string|number|boolean|array|object|null | yes | New value. |
| `dry_run` | boolean |  | Return exactly what would change, without changing anything. |
| `confirm` | string |  | Confirmation code returned by the first call, for changes that need two-step confirmation. |

```bash
curl -X PUT "$SM/config/{plugin}/{name}" -H "Authorization: Bearer $TOKEN"
```

## Plugins

Enable, disable and uninstall plugins. Risk: **high**. Highest position: **modify**. Limited to: plugintypes.

### `plugins_list`

`GET plugins` · needs **read**

Installed plugins with their version, whether they are enabled, part of Moodle or an add-on.

| Parameter | Type | Required | Description |
|---|---|---|---|
| `type` | string |  | Only this plugin type, e.g. mod, block, theme. |
| `addons_only` | boolean |  | Only plugins that are not part of Moodle. |

```bash
curl "$SM/plugins" -H "Authorization: Bearer $TOKEN"
```

### `plugins_get`

`GET plugins/:component` · needs **read**

One plugin.

| Parameter | Type | Required | Description |
|---|---|---|---|
| `component` | string | yes | Plugin, e.g. mod_forum, block_html, filter_mathjaxloader. |

```bash
curl "$SM/plugins/{component}" -H "Authorization: Bearer $TOKEN"
```

### `plugins_enable`

`POST plugins/:component/enable` · needs **write**

Enable a plugin (for plugin types that can be enabled and disabled). To undo it, call plugins_disable.

| Parameter | Type | Required | Description |
|---|---|---|---|
| `component` | string | yes | Plugin, e.g. mod_forum, block_html, filter_mathjaxloader. |
| `dry_run` | boolean |  | Return exactly what would change, without changing anything. |
| `confirm` | string |  | Confirmation code returned by the first call, for changes that need two-step confirmation. |

```bash
curl -X POST "$SM/plugins/{component}/enable" -H "Authorization: Bearer $TOKEN"
```

### `plugins_disable`

`POST plugins/:component/disable` · needs **write** · risky (approval by default)

Disable a plugin. To undo it, call plugins_enable.

| Parameter | Type | Required | Description |
|---|---|---|---|
| `component` | string | yes | Plugin, e.g. mod_forum, block_html, filter_mathjaxloader. |
| `dry_run` | boolean |  | Return exactly what would change, without changing anything. |
| `confirm` | string |  | Confirmation code returned by the first call, for changes that need two-step confirmation. |

```bash
curl -X POST "$SM/plugins/{component}/disable" -H "Authorization: Bearer $TOKEN"
```

### `plugins_uninstall`

`DELETE plugins/:component` · needs **modify** · risky (approval by default)

Uninstall an add-on: its data and tables are deleted. The code folder stays on the server. Cannot be undone.

| Parameter | Type | Required | Description |
|---|---|---|---|
| `component` | string | yes | Plugin, e.g. mod_forum, block_html, filter_mathjaxloader. |
| `dry_run` | boolean |  | Return exactly what would change, without changing anything. |
| `confirm` | string |  | Confirmation code returned by the first call, for changes that need two-step confirmation. |

```bash
curl -X DELETE "$SM/plugins/{component}" -H "Authorization: Bearer $TOKEN"
```

## Maintenance mode

Turn maintenance mode on and off. Risk: **high**. Highest position: **write**. Limited to: actions.

### `maintenance_status`

`GET maintenance` · needs **read**

Whether maintenance mode is on, and its message.

```bash
curl "$SM/maintenance" -H "Authorization: Bearer $TOKEN"
```

### `maintenance_enable`

`POST maintenance/enable` · needs **write** · can be undone · risky (approval by default)

Turn maintenance mode on: only administrators can use the site.

| Parameter | Type | Required | Description |
|---|---|---|---|
| `message` | string |  | Message shown to visitors (HTML). |
| `dry_run` | boolean |  | Return exactly what would change, without changing anything. |
| `confirm` | string |  | Confirmation code returned by the first call, for changes that need two-step confirmation. |

```bash
curl -X POST "$SM/maintenance/enable" -H "Authorization: Bearer $TOKEN"
```

### `maintenance_disable`

`POST maintenance/disable` · needs **write** · can be undone

Turn maintenance mode off.

| Parameter | Type | Required | Description |
|---|---|---|---|
| `dry_run` | boolean |  | Return exactly what would change, without changing anything. |
| `confirm` | string |  | Confirmation code returned by the first call, for changes that need two-step confirmation. |

```bash
curl -X POST "$SM/maintenance/disable" -H "Authorization: Bearer $TOKEN"
```

## Database

Read and change records of Moodle's tables (no SQL text). Protected tables never. Risk: **critical**. Highest position: **modify**. Limited to: tables. Every change needs approval.

### `db_tables`

`GET db/tables` · needs **read**

Tables you may reach, with their number of rows.

| Parameter | Type | Required | Description |
|---|---|---|---|
| `search` | string |  | Name contains. |

```bash
curl "$SM/db/tables" -H "Authorization: Bearer $TOKEN"
```

### `db_describe`

`GET db/tables/:table` · needs **read**

Columns of a table.

| Parameter | Type | Required | Description |
|---|---|---|---|
| `table` | string | yes | Table name without prefix, e.g. course, forum_posts. |

```bash
curl "$SM/db/tables/{table}" -H "Authorization: Bearer $TOKEN"
```

### `db_select`

`GET db/tables/:table/rows` · needs **read**

Read records of a table.

| Parameter | Type | Required | Description |
|---|---|---|---|
| `table` | string | yes | Table name without prefix, e.g. course, forum_posts. |
| `where` | object |  | Conditions, all must match: {"column": value} for equality, or {"column": {"op": ">=", "value": 5}}; op is one of =, <>, <, <=, >, >=, like, in (value is a list), null, notnull. |
| `fields` | array |  | Columns to return (default all). |
| `sort` | string |  | Sort, e.g. "id DESC". |
| `limit` | integer |  | Most items to return (default 50, at most 500). |
| `offset` | integer |  | Items to skip. |

```bash
curl "$SM/db/tables/{table}/rows" -H "Authorization: Bearer $TOKEN"
```

### `db_count`

`GET db/tables/:table/count` · needs **read**

Count records of a table.

| Parameter | Type | Required | Description |
|---|---|---|---|
| `table` | string | yes | Table name without prefix, e.g. course, forum_posts. |
| `where` | object |  | Conditions, all must match: {"column": value} for equality, or {"column": {"op": ">=", "value": 5}}; op is one of =, <>, <, <=, >, >=, like, in (value is a list), null, notnull. |

```bash
curl "$SM/db/tables/{table}/count" -H "Authorization: Bearer $TOKEN"
```

### `db_insert`

`POST db/tables/:table/rows` · needs **write** · can be undone

Insert a record.

| Parameter | Type | Required | Description |
|---|---|---|---|
| `table` | string | yes | Table name without prefix, e.g. course, forum_posts. |
| `data` | object | yes | Column values (no id). |
| `dry_run` | boolean |  | Return exactly what would change, without changing anything. |
| `confirm` | string |  | Confirmation code returned by the first call, for changes that need two-step confirmation. |

```bash
curl -X POST "$SM/db/tables/{table}/rows" -H "Authorization: Bearer $TOKEN" \
  -H "Content-Type: application/json" -d '{"data": {…}}'
```

### `db_update`

`PATCH db/tables/:table/rows/:id` · needs **write** · can be undone

Change one record by id.

| Parameter | Type | Required | Description |
|---|---|---|---|
| `table` | string | yes | Table name without prefix, e.g. course, forum_posts. |
| `id` | integer | yes | Record id. |
| `data` | object | yes | Column values to change. |
| `dry_run` | boolean |  | Return exactly what would change, without changing anything. |
| `confirm` | string |  | Confirmation code returned by the first call, for changes that need two-step confirmation. |

```bash
curl -X PATCH "$SM/db/tables/{table}/rows/{id}" -H "Authorization: Bearer $TOKEN" \
  -H "Content-Type: application/json" -d '{"data": {…}}'
```

### `db_delete`

`DELETE db/tables/:table/rows/:id` · needs **modify** · can be undone

Delete one record by id.

| Parameter | Type | Required | Description |
|---|---|---|---|
| `table` | string | yes | Table name without prefix, e.g. course, forum_posts. |
| `id` | integer | yes | Record id. |
| `dry_run` | boolean |  | Return exactly what would change, without changing anything. |
| `confirm` | string |  | Confirmation code returned by the first call, for changes that need two-step confirmation. |

```bash
curl -X DELETE "$SM/db/tables/{table}/rows/{id}" -H "Authorization: Bearer $TOKEN"
```

## Command-line scripts

Run a fixed list of maintenance scripts of admin/cli. Risk: **critical**. Highest position: **write**. Limited to: scripts. Every change needs approval.

### `cli_scripts`

`GET cli` · needs **read**

The command-line scripts you may run, with their options.

```bash
curl "$SM/cli" -H "Authorization: Bearer $TOKEN"
```

### `cli_run`

`POST cli/run` · needs **write**

Run a command-line script with options, e.g. {"script": "scheduled_task", "options": {"execute": "\\core\\task\\session_cleanup_task"}}. Returns the exit code and the output.

| Parameter | Type | Required | Description |
|---|---|---|---|
| `script` | string | yes | Script. One of: `purge_caches`, `checks`, `check_database_schema`, `fix_course_sequence`, `fix_orphaned_calendar_events`, `fix_deleted_users`, `scheduled_task`, `adhoc_task`, `build_theme_css`. |
| `options` | object |  | Options without the dashes: {"name": "value"} or {"name": true}. |
| `dry_run` | boolean |  | Return exactly what would change, without changing anything. |
| `confirm` | string |  | Confirmation code returned by the first call, for changes that need two-step confirmation. |

```bash
curl -X POST "$SM/cli/run" -H "Authorization: Bearer $TOKEN"
```

