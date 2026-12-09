# TaskMAN 1.7 — build contract (shared by every work group)

Plan (Persian, user-approved): https://claude.ai/artifact/Jb9xHibWc9tLcvdbrrKFwP
Base: 1.6 (schema 13, app 1.6.0+12). Target: server 1.7.0, schema **14**, app **1.7.0+13**.

Foundation already committed (do not rewrite, extend only):
- `server/src/TaskSchema.php` — migration 14 (columns + tables below), constants `KINDS`, `VISIBILITY`, `ASSIGN_MODES`, `STATUSES`, `PRIORITY_MAX`.
- `server/src/TaskEvents.php` — hook points: `created`, `changed`, `status`, `assigned`, `deleted`. Listener classes (optional, add the static methods you need): `TaskLinks`, `Recurrence`, `Reminders`, `Notify`, `GoogleCalendar`.
- `server/src/Tools.php` merges `TaskTools::tools()` and `ScheduleTools::tools()` when those classes exist.
- `server/public/index.php` calls `TaskRoutes::handle($path,$method)` and `ScheduleRoutes::handle($path,$method)` before the main switch (call `Http::json(...)` to answer; return to pass).

## Rules for everyone
- Never hardcode a domain or server address. Use `Http::$baseUrl` / config.
- User-facing text is Persian. App strings: Persian in code with `.tr`, English in `app/lib/l10n_en.dart`; run `python3 app/tool/l10n_check.py`.
- Commit only inside your worktree branch; do not push, do not open PRs, do not run GitHub Actions. Integration is done by the lead.
- Times are ms epoch (BIGINT) everywhere, like 1.6. Week starts Saturday. Persian (Jalali) calendar for display, monthly recurrence and quick-add dates.
- Keep backward compatibility: old app versions keep syncing (unknown columns are ignored, defaults are safe).
- Write tests for what you build (server: a new `server/tests/v17_<group>_test.py` in the style of `upgrade16_test.py`; app: `app/test/*_test.dart`).

## Data model (schema 14)

### tasks — new columns
| column | meaning |
|---|---|
| `kind` | `inbox` (unsorted, project_id NULL) · `general` (no project, a real task) · `project` |
| `visibility` | general tasks only: `private` (default: creator, assignees, watchers) · `team` (every member of the workspace) |
| `assignee_ids` | JSON list of `users.id` (people). Private tasks: at most 1. AIs keep using `assignee_type/assignee_name` + claim. |
| `assign_mode` | `first` (default: the first assignee who finishes closes it) · `all` (each assignee must finish; `done_ids` collects them) |
| `done_ids` | JSON list of `users.id` who finished their part |
| `watcher_ids` | JSON list of `users.id` |
| `created_by_id`, `assigned_by_id` | `users.id` (person) |
| `start_at`, `estimate_min` | start date (ms), estimate in minutes |
| `starred` | 0/1 — "important" flag, independent of priority |
| `blocked_reason` | text when status = blocked |
| `recurrence` | JSON `{"freq":"daily|weekly|monthly|interval","every":1,"weekdays":[0..6],"month_day":1..31,"mode":"calendar|completion","until":ms|null,"count":n|null}`. weekdays: 0 = Saturday … 6 = Friday. month_day = Jalali day of month. Default mode `calendar`. |
| `recur_from_id` | the task this instance was generated from |
| `remind_offsets` | JSON list of minutes before `due_at`, e.g. `[1440,60]`; NULL = the person's default (settings `remind.default`, default `[1440,60]`) |
| `remind_at` | one manual reminder (ms) |
| `checklist` | JSON `[{"id":"<short id>","t":"text","d":false}]` |
| `tags` | comma list |
| `time_spent_sec` | server-maintained sum of `time_entries.seconds` (read-only for clients) |
| `template_id` | template that created it |
| `gcal_event_id` | Google Calendar event id (server-managed) |
| `delay_risk` | server-managed: projected finish (ms) when an upstream dependency makes this task late; NULL = fine |

Statuses: `todo, doing, blocked, review, done, cancelled` (1.6 had the first four + review). Priority 0 low · 1 normal · 2 high · 3 urgent.

### projects — new columns
`folder_id` (project_folders.id or NULL), `sort_order` (manual order, ascending; migration seeds today's newest-first order), `pinned`.

### new synced tables (all have `id CHAR(36), user_id, created_at, updated_at, deleted, rev`)
- `project_folders (parent_id, name, color, sort_order)`
- `task_comments (task_id, project_id, body, kind text|voice|photo, attachment_id, author_id, author_name)`
- `time_entries (task_id, project_id, person_id, started_at, ended_at NULL = running, seconds, note)`
- `task_links (task_id, depends_on_id, project_id, lag_days)` — task_id waits for depends_on_id
- `task_templates (project_id NULL, name, body JSON)` body: `{"title","description","priority","tags","checklist":[…],"subtasks":[{"title","offset_days","assignee_ids"}],"due_offset_days","remind_offsets","recurrence","assignee_ids","assign_mode","visibility"}`

Non-synced: `task_reminders_sent (task_id, person_id, fire_at, channel, sent_at)`.

## Access rules (server core owns the implementation in Actor/Tasks/Sync)
- Project tasks: as 1.6 (project level). **New:** a person in `assignee_ids` may change status, checklist, comments, time entries and attachments of that task even as viewer.
- General/inbox tasks (`project_id` NULL): owner/admin see all. A member sees one when `visibility='team'`, or when they are creator, an assignee or a watcher. Edit: creator, assignees, admin (team tasks: also any member may comment). Inbox items stay private to their creator (+ owner/admin).
- Project-restricted AI tokens still cannot see project-less tasks.
- Assigning: only people who can see the project (or anyone in the workspace for general team tasks); private general task → max one assignee.
- Sync pull filters these per row; push enforces them.

## Server API (REST, all JSON, bearer auth)
Server core (`TaskRoutes`):
- `GET /api/dashboard?scope=me|all` → `{today:[], overdue:[], week:[], important_by_project:[{project_id,name,tasks:[]}], general:[], delegated:[], review:[], blocked:[], workload:[{person_id,name,open,overdue}], eisenhower:{do:[],plan:[],delegate:[],drop:[]}, counts:{…}}`. Task item = brief task incl. project name, assignees (ids+names), due/start, priority, starred, status, delay_risk, time_spent_sec, tokens. Important ordering: overdue → priority desc → due asc → starred.
  Eisenhower: urgent = due within 2 days or priority 3; important = priority ≥ 2 or starred.
- `GET /api/tasks/query?status=&project_id=&kind=&assignee=me|<id>&priority_min=&due_from=&due_to=&tag=&q=&starred=&limit=&offset=` → `{tasks:[], total}`
- `POST /api/tasks/{id}/assign {assignee_ids:[], assign_mode?, watcher_ids?}`
- `POST /api/tasks/{id}/timer/start` · `/timer/stop {note?}` · `POST /api/tasks/{id}/time {seconds|started_at+ended_at, note}` → time_entries; `GET /api/tasks/{id}/time` → entries + totals + AI tokens (from `ai_usage.task_id`).
- `POST /api/tasks/{id}/links {depends_on_id, lag_days}` · `DELETE /api/tasks/links/{id}`
- `POST /api/projects/order {folders:[{id,sort_order,parent_id}], projects:[{id,folder_id,sort_order,pinned}]}`
- `GET /api/people` → workspace people any member may assign to (id, name, initials) filtered by project when `?project_id=`.
- `GET /api/health` (admin) → see Health below (implemented by the scheduling group in `ScheduleRoutes`, server core does not touch it).

Scheduling group (`ScheduleRoutes`):
- `POST /api/tasks/{id}/reminders {remind_offsets?, remind_at?}`
- `POST /api/tasks/{id}/recurrence {recurrence|null}`
- `GET/POST /api/templates`, `POST /api/templates/{id}/apply {project_id?, due_at?, assignee_ids?}` → created task ids
- `GET/POST /api/settings/notify` (per person: channels bale/telegram/email/app, morning digest time, default offsets)
- `GET/POST /api/integrations/gcal` (+ OAuth start/callback) — **off by default**
- `GET /api/health` (admin)

## MCP / AI connector tools
Server core (`TaskTools`): `get_dashboard`, `query_tasks`, `assign_task`, `add_task_comment`, `list_task_comments`, `log_time`, `start_timer`, `stop_timer`, `link_tasks`, `unlink_tasks`, `set_project_order`, `plan_my_day` (returns ordered suggestion for a person from the dashboard data; no LLM call). Extend `create_task`/`update_task`/`list_tasks` inputs with the new fields (kind, visibility, assignee_ids, assign_mode, watcher_ids, start_at, estimate_min, starred, blocked_reason, checklist, tags; status/priority ranges).
Scheduling (`ScheduleTools`): `set_reminder`, `set_recurrence`, `snooze_task`, `list_templates`, `save_template`, `apply_template`, `system_health`.

## Bots (scheduling group, `Bot.php`)
Commands: `/today`, `/overdue`, `/mine`, `/done N`, `/snooze N [days]`, `/health` (admin). Task notifications carry inline buttons (Telegram `inline_keyboard`; Bale supports the same Bot API shape): «انجام شد», «یک روز بعد», «باز کن» (link to `{baseUrl}/app#/task/{id}`). Handle `callback_query`. Personal morning digest per linked person (their tasks today/overdue) at their chosen time via Cron.
`Notify::toPeople(int $owner, array $personIds, string $text, ?string $taskId)` — sends through each person's chosen channels (bot/email; app notices are read from sync).

## Health page (scheduling group server + app UI group screen)
`GET /api/health` returns `{checks:[{id,label,status:ok|warn|error,detail,at}]}` for: cron last run, bale/telegram webhook info, mail (IMAP/SMTP last check), storages + Windows agent last seen, reminder queue (due-but-unsent count), schema version vs expected, PHP version/extensions, disk free in storage_dir, recent PHP errors (last 20 lines of a log if configured), app version published.

## App (Flutter: Android + web)
Data layer & mobile group owns: `app/lib/models.dart`, `db.dart`, `sync.dart`, `store.dart`, `api.dart`, Android native code, widgets, notifications, attachments capture.
UI group owns: everything new under `app/lib/ui/` for dashboard/kanban/eisenhower/calendar/quick-add/task form/timer/health/project folders, plus edits to `task_page.dart`, `projects_page.dart`, `project_page.dart`, `main.dart` navigation.

Store API the UI codes against (data group implements it with exactly these names; UI group may stub temporarily in its own branch but must not edit store.dart):
```dart
// Task gets fields: kind, visibility, assigneeIds (List<int>), assignMode, doneIds, watcherIds, createdById,
// assignedById, startAt, estimateMin, starred (bool), blockedReason, recurrence (Map?), recurFromId,
// remindOffsets (List<int>?), remindAt, checklist (List<ChecklistItem>), tags (List<String>), timeSpentSec,
// templateId, delayRisk. Project gets folderId, sortOrder, pinned.
// New models: ProjectFolder, TaskComment, TimeEntry, TaskLink, TaskTemplate, ChecklistItem {id,t,d}, Person {id,name,initials}.
List<Task> dashboardToday(), dashboardOverdue(), dashboardWeek(), generalTasks(), delegatedByMe(), reviewTasks(), blockedTasks();
Map<String, List<Task>> importantByProject({int perProject = 5});
Map<String, List<Task>> eisenhower(); // keys do, plan, delegate, drop
List<Task> queryTasks({String? projectId, String? kind, int? assignee, int? priorityMin, int? dueFrom, int? dueTo, String? tag, String? status, String? q, bool? starred});
List<Person> people({String? projectId});   // cached from GET /api/people, works offline
int? myPersonId;
Future<void> saveTask(Task t);               // existing pattern: local write + queue for sync
Future<void> setStatus(Task t, String status);
Future<void> assign(Task t, List<int> ids, {String? mode});
Future<void> toggleChecklist(Task t, String itemId);
List<ProjectFolder> folders(); List<Project> orderedProjects(); // by pinned desc, sort_order, folder
Future<void> reorderProjects(List<Project> ordered, {String? folderId}); Future<void> saveFolder(ProjectFolder f);
TimeEntry? runningTimer(); Future<void> startTimer(Task t); Future<void> stopTimer({String? note}); List<TimeEntry> timeEntries(String taskId);
List<TaskComment> comments(String taskId); Future<void> addComment(String taskId, String body, {String kind = 'text', String? attachmentId});
List<TaskLink> links(String taskId); Future<void> addLink(String taskId, String dependsOnId);
List<TaskTemplate> templates(); Future<List<String>> applyTemplate(String templateId, {String? projectId, int? dueAt});
QuickAddResult parseQuickAdd(String text); // in app/lib/quick_add.dart (UI group owns this pure function + tests)
```
Everything must work offline: reads from SQLite, writes queued and synced; server-only results (dashboard API, health) are optional enrichments.

### Mobile specifics (data & mobile group)
- Android home-screen widgets (native, `home_widget` package or plain AppWidgetProvider): (1) task list — today + overdue with a checkbox to finish; (2) quick add — text, record voice, take photo. Saved offline into the inbox (`kind=inbox`, source `widget`) and synced; voice goes to the existing voice-to-task AI flow which assigns project/task later.
- Attachments on tasks and comments: text, voice, photo (camera/gallery) — from the app and the widget.
- Weak internet: retry queue with backoff, chunked uploads resume (server already has `/api/upload/chunk`), sync status indicator, nothing lost when offline.
- Local notifications for reminders (scheduled on device from due/remind fields, works offline).
- Offline scenario tests (Dart, `app/test/offline_*_test.dart`): create/edit offline then sync, connection drops mid-sync, two devices editing the same task (conflict path), half-uploaded chunked file resumes, widget-created voice/photo item syncs.

## Version bump (lead does it at integration)
`app/pubspec.yaml` 1.7.0+13, server version constants, `docs/upgrades/upgrade-1.7.md`, `server/public/downloads/version.json` if present.
