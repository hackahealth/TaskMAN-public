<?php

declare(strict_types=1);

namespace TaskMan;

/**
 * Single registry of operations. Exposed as:
 *  - MCP tools          (POST /mcp)
 *  - REST               (POST /api/tools/{name}, JSON body = arguments)
 *  - OpenAPI 3.1 spec   (GET /api/openapi.json) for GPT Actions, Gemini function calling, scripts
 *  - batch              (POST /api/batch) for models without any tool support (paste JSON output)
 */
final class Tools
{
    private static ?array $defs = null;

    private static function s(string $type, string $desc, array $extra = []): array
    {
        return ['type' => $type, 'description' => $desc] + $extra;
    }

    private static function obj(array $props, array $required = []): array
    {
        $o = ['type' => 'object', 'properties' => (object)$props, 'additionalProperties' => false];
        if ($required) {
            $o['required'] = $required;
        }
        return $o;
    }

    /** @return array<string, array{description:string, input:array, read:bool, run:callable}> */
    public static function all(): array
    {
        if (self::$defs !== null) {
            return self::$defs;
        }
        $uuid = fn (string $d) => self::s('string', $d, ['format' => 'uuid']);
        $pid = $uuid('Project id (UUID).');
        $tid = $uuid('Task id (UUID).');
        $client = self::s('string', 'Skill / instructions you follow and their version, exactly as written in them, e.g. '
            . '"claude-skill.zip/1a2b3c4d5e" (lets TaskMAN warn when they are old).');
        $fileRef = [
            'file_id' => $uuid('File id. Either file_id, or project_id + path.'),
            'project_id' => $uuid('Project id (with path).'),
            'path' => self::s('string', 'File path inside the project, e.g. "docs/spec.md".'),
        ];

        $defs = [
            // ---------- orientation ----------
            'get_agent_guide' => [
                'description' => 'How to work with TaskMAN. Read once at the start of a session.',
                'input' => self::obj(['_client' => $client]), 'read' => true,
                'run' => fn (Actor $a, array $i) => ['guide' => Guide::text(), 'server' => Guide::server()],
            ],
            'get_pending_work' => [
                'description' => 'Work waiting for an AI: inbox items without a project (calls, SMS, shared messages), '
                    . 'task notes not yet turned into sub-tasks, and projects whose brief is out of date. '
                    . 'Check this at the start of a session and tell the user what is pending.',
                'input' => self::obj(['limit' => self::s('integer', 'Max items per list (default 10, max 100). counts has the full totals, has_more which lists were cut.'), '_client' => $client]), 'read' => true,
                'run' => fn (Actor $a, array $i) => Pending::get($a, $i),
            ],
            'list_projects' => [
                'description' => 'List projects with open/total task counts.',
                'input' => self::obj(['include_archived' => self::s('boolean', 'Include archived projects.')]), 'read' => true,
                'run' => fn (Actor $a, array $i) => ['projects' => Projects::list($a, !empty($i['include_archived']))],
            ],
            'get_project_context' => [
                'description' => 'Everything about one project in a single call: brief (living summary), whether the brief is '
                    . 'stale, open task tree, the relevant memories (pass focus), standing rules, contacts, files, recent activity. '
                    . 'Call before working on a project.',
                'input' => self::obj(['project_id' => $pid,
                    'files_limit' => self::s('integer', 'Most recent official files to list (default 50, max 300; AI workspace excluded).'),
                    'memories_limit' => self::s('integer', 'Memories to list (default 30, max 100).'),
                    'focus' => self::s('string', 'What you are about to do / the question: memories are ranked for it (recommended).'),
                    'detail' => self::s('string', 'compact (default: short task texts, ranked memories) or full.', ['enum' => ['compact', 'full']])], ['project_id']), 'read' => true,
                'run' => fn (Actor $a, array $i) => Projects::context($a, Util::id($i, 'project_id'), $i),
            ],
            'search' => [
                'description' => 'Global search by words (Persian or English) over projects (name, description, brief), tasks, '
                    . 'memories, file paths, the TEXT INSIDE files (contents: PDF, Word, Excel, e-mails …, with a snippet), contacts and the '
                    . 'activity history. ی/ي، ک/ك and Persian/Latin digits match each other.',
                'input' => self::obj([
                    'query' => self::s('string', 'Words to search for.'),
                    'project_id' => $uuid('Limit to one project (optional).'),
                    'types' => self::s(
                        'array',
                        'Subset of projects, tasks, memories, files, contents, contacts, history (default all).',
                        ['items' => ['type' => 'string', 'enum' => Search::TYPES]]
                    ),
                    'limit' => self::s('integer', 'Max results per type (default 20).'),
                ], ['query']), 'read' => true,
                'run' => fn (Actor $a, array $i) => Search::run($a, $i),
            ],
            'get_history' => [
                'description' => 'Activity log (who did what, humans and AIs) for a project, a task, or everything.',
                'input' => self::obj([
                    'project_id' => $uuid('Project id (optional).'), 'task_id' => $uuid('Task id (optional).'),
                    'limit' => self::s('integer', 'Page size: default 50, max 500.'),
                    'offset' => self::s('integer', 'Skip this many entries (next page = offset + limit).'),
                ]), 'read' => true,
                'run' => function (Actor $a, array $i) {
                    $limit = max(1, min(500, (int)($i['limit'] ?? 50)));
                    $offset = max(0, (int)($i['offset'] ?? 0));
                    $rows = History::list(
                        $a,
                        Util::id($i, 'project_id', false),
                        Util::id($i, 'task_id', false),
                        $limit + 1,
                        null,
                        $offset
                    );
                    $more = count($rows) > $limit;
                    return ['history' => array_slice($rows, 0, $limit), 'has_more' => $more,
                        'next_offset' => $more ? $offset + $limit : null];
                },
            ],
            // ---------- projects ----------
            'create_project' => [
                'description' => 'Create a project.',
                'input' => self::obj([
                    'name' => self::s('string', 'Project name.'), 'description' => self::s('string', 'Description.'),
                    'type' => self::s('string', 'Project type.', ['enum' => Projects::TYPES]),
                ], ['name']), 'read' => false,
                'run' => fn (Actor $a, array $i) => Projects::create($a, $i),
            ],
            'update_project' => [
                'description' => 'Rename, re-describe, change type, archive/unarchive a project, or edit its profile '
                    . '(شناسنامه): internal code, client code, client name, companies, people, contact details.',
                'input' => self::obj([
                    'project_id' => $pid, 'name' => self::s('string', 'New name.'),
                    'description' => self::s('string', 'New description.'),
                    'code' => self::s('string', 'Internal project code.'),
                    'client_code' => self::s('string', "Client's (employer's) project code."),
                    'client_name' => self::s('string', 'Client / employer name.'),
                    'profile' => self::s('object', 'Profile: {companies:[{name,role,phone,email,code}], people:[{name,role,'
                        . 'company,phone,email}], address, phone, email, location, capacity, logo_file_id, notes}. Replaces the '
                        . 'whole profile: read it from get_project_context first and send it back complete.'),
                    'type' => self::s('string', 'Type.', ['enum' => Projects::TYPES]),
                    'status' => self::s('string', 'active or archived.', ['enum' => ['active', 'archived']]),
                ], ['project_id']), 'read' => false,
                'run' => fn (Actor $a, array $i) => Projects::update($a, $i),
            ],
            'update_project_brief' => [
                'description' => 'Replace the project brief: the living summary every AI reads first. Write it in the '
                    . "user's language (usually Persian). Include: goal and current state, key decisions, open issues and "
                    . 'next steps, important people. Previous versions are kept.',
                'input' => self::obj(['project_id' => $pid, 'brief' => self::s('string', 'Full new brief (Markdown).'),
                    'base_brief_updated_at' => self::s('integer', 'brief_updated_at from get_project_context (the version you '
                        . 'read). Required for AIs when a brief exists; if the brief changed since, the update is refused (409) '
                        . 'so you can merge instead of overwriting.'),
                ], ['project_id', 'brief']), 'read' => false,
                'run' => fn (Actor $a, array $i) => Projects::updateBrief($a, $i),
            ],
            'add_contact' => [
                'description' => "Add a phone number to a project's contacts. Calls/SMS from this number will then go to "
                    . 'this project automatically.',
                'input' => self::obj([
                    'project_id' => $pid, 'phone' => self::s('string', 'Phone number.'),
                    'name' => self::s('string', 'Person name.'), 'role' => self::s('string', 'Role, e.g. client, supervisor.'),
                ], ['project_id', 'phone']), 'read' => false,
                'run' => fn (Actor $a, array $i) => Projects::addContact($a, $i),
            ],
            // ---------- tasks ----------
            'list_tasks' => [
                'description' => 'Task tree of a project, or of the tasks without a project (inbox + general tasks you can see) '
                    . 'when project_id is omitted; kind narrows that to inbox or general. For filters across projects use query_tasks.',
                'input' => self::obj([
                    'project_id' => $uuid('Project id; omit for tasks without a project.'),
                    'kind' => self::s('string', 'Without project_id: inbox or general (default both).', ['enum' => ['inbox', 'general']]),
                    'include_done' => self::s('boolean', 'Include completed and cancelled tasks (default false).'),
                ]), 'read' => true,
                'run' => fn (Actor $a, array $i) => ['tasks' => Tasks::tree($a, Util::id($i, 'project_id', false), !empty($i['include_done']),
                    500, isset($i['kind']) ? (string)$i['kind'] : null)],
            ],
            'get_task' => [
                'description' => 'One task with sub-tasks, attachments and history.',
                'input' => self::obj(['task_id' => $tid], ['task_id']), 'read' => true,
                'run' => fn (Actor $a, array $i) => Tasks::detail($a, Util::id($i, 'task_id')),
            ],
            'create_task' => [
                'description' => 'Create a task in a project, under a parent task (sub-task), in the Inbox (unsorted) or as a '
                    . 'general task without a project (kind general; visibility private or team). Assign people with assignee_ids.',
                'input' => self::obj([
                    'title' => self::s('string', 'Short title.'), 'description' => self::s('string', 'Details.'),
                    'project_id' => $uuid('Project (omit for Inbox; ignored when parent_id is given).'),
                    'parent_id' => $uuid('Parent task for a sub-task.'),
                    'priority' => self::s('integer', '0 low, 1 normal, 2 high, 3 urgent.'),
                    'due_at' => self::s('string', 'Due date, e.g. 2026-11-20 or 2026-11-20 14:00.'),
                    'status' => self::s('string', 'Initial status (default todo).', ['enum' => ['todo', 'doing', 'blocked', 'review']]),
                    'allow_duplicate' => self::s('boolean', 'Create even when an open task with a near-identical title exists in the same '
                        . 'project / inbox (default false: such a call creates nothing and returns duplicate_of).'),
                ] + TaskTools::fieldProps(), ['title']), 'read' => false, 'task_access' => true,
                'run' => fn (Actor $a, array $i) => Tasks::createUnique($a, $i),
            ],
            'create_subtasks' => [
                'description' => 'Create several sub-tasks under one task at once: the follow-ups / deliverables found in a request '
                    . 'or its notes. Keep them in working order; use depends_on for prerequisites and missing_info for data '
                    . 'that must be asked for. Sub-tasks whose title already exists under the parent, or matches an open task of the '
                    . 'project (near-identical title), are skipped and reported in skipped_duplicates. '
                    . 'Set mark_parent_processed=true when extracting from the parent\'s notes.',
                'input' => self::obj([
                    'parent_id' => $tid,
                    'subtasks' => self::s('array', 'Sub-tasks.', ['items' => self::obj([
                        'title' => self::s('string', 'Title.'), 'description' => self::s('string', 'Details.'),
                        'priority' => self::s('integer', '0-2.'), 'due_at' => self::s('string', 'Due date.'),
                        'depends_on' => self::s(
                            'array',
                            'Indexes (0-based) of earlier items in this list that must be done first.',
                            ['items' => ['type' => 'integer']]
                        ),
                        'missing_info' => self::s('string', 'Information that is missing or unclear and must be asked.'),
                        'allow_duplicate' => self::s('boolean', 'Create this item even if a near-identical open task exists.'),
                    ], ['title'])]),
                    'mark_parent_processed' => self::s('boolean', 'Mark the parent notes as processed.'),
                    'allow_duplicate' => self::s('boolean', 'Create all items even if near-identical open tasks exist in the project.'),
                ], ['parent_id', 'subtasks']), 'read' => false,
                'run' => fn (Actor $a, array $i) => Tasks::createSubtasks($a, $i),
            ],
            'update_task' => [
                'description' => 'Change a task: title, description, status, priority, due date and the task-manager fields '
                    . '(assignees, watchers, start, estimate, starred, checklist, tags, visibility). Done cascades to sub-tasks; '
                    . 'blocked needs blocked_reason; with assign_mode all, an assignee marking done only finishes their part. '
                    . 'Assignees may change status and checklist even with view-only project access.',
                'input' => self::obj([
                    'task_id' => $tid, 'title' => self::s('string', 'Title.'), 'description' => self::s('string', 'Description.'),
                    'status' => self::s('string', 'Status.', ['enum' => TaskSchema::STATUSES]),
                    'priority' => self::s('integer', '0 low, 1 normal, 2 high, 3 urgent.'), 'due_at' => self::s('string', 'Due date or empty to clear.'),
                ] + TaskTools::fieldProps(), ['task_id']), 'read' => false, 'task_access' => true,
                'run' => fn (Actor $a, array $i) => Tasks::update($a, $i),
            ],
            'delete_task' => [
                'description' => 'Delete a task and its sub-tasks.',
                'input' => self::obj(['task_id' => $tid], ['task_id']), 'read' => false, 'task_access' => true,
                'run' => fn (Actor $a, array $i) => Tasks::delete($a, $i),
            ],
            'assign_project' => [
                'description' => 'Move a task (usually from the Inbox) into a project. Optionally add the caller/sender number '
                    . 'as a project contact so future calls/SMS go there automatically — only with the user\'s consent.',
                'input' => self::obj([
                    'task_id' => $tid, 'project_id' => $pid,
                    'add_contact' => self::obj([
                        'name' => self::s('string', 'Person name.'), 'role' => self::s('string', 'Role.'),
                        'phone' => self::s('string', 'Phone (defaults to the task\'s call/SMS number).'),
                    ]),
                ], ['task_id', 'project_id']), 'read' => false,
                'run' => fn (Actor $a, array $i) => Tasks::assignProject($a, $i),
            ],
            'mark_processed' => [
                'description' => 'Mark a task\'s notes as processed (nothing more to extract).',
                'input' => self::obj(['task_id' => $tid], ['task_id']), 'read' => false,
                'run' => fn (Actor $a, array $i) => Tasks::markProcessed($a, $i),
            ],
            'claim_task' => [
                'description' => 'Take a task to work on it yourself. Others cannot claim it until the lease ends. Say which '
                    . 'model you are (model) and what you are running (doing): the user sees it live on the project page.',
                'input' => self::obj(['task_id' => $tid, 'lease_minutes' => self::s('integer', 'Default 60, max 1440.'),
                    'model' => self::s('string', 'Your exact model/version, e.g. "claude-opus-5-5" or "gemini-2.5-pro".'),
                    'doing' => self::s('string', 'What you are doing / testing now, one line.'),
                ], ['task_id']), 'read' => false,
                'run' => fn (Actor $a, array $i) => Tasks::claim($a, $i),
            ],
            'complete_task' => [
                'description' => 'Mark a task done and record what was done. AIs must give a result (refused without one) '
                    . 'and should fill changes / remaining / blockers, plus input_tokens / output_tokens you used. When review is on '
                    . '(default) AI work goes to status "review" until another model or the user approves it (review_task).',
                'input' => self::obj(['task_id' => $tid, 'result' => self::s('string', 'What was done / outcome.'),
                    'changes' => self::s('string', 'What was created or changed (files, tasks, decisions).'),
                    'remaining' => self::s('string', 'What is still left, if anything.'),
                    'blockers' => self::s('string', 'What blocked you or needs the user, if anything.'),
                ], ['task_id']), 'read' => false, 'task_access' => true,
                'run' => fn (Actor $a, array $i) => Tasks::complete($a, $i),
            ],
            // ---------- memory ----------
            'remember' => [
                'description' => 'Save something to shared memory so every AI and the user can use it later: a fact, a '
                    . 'decision, a preference, an instruction. Omit project_id for global memory. Save on your own, like a '
                    . 'memory: when the user states a decision, preference, fact or correction, remember it (one self-contained '
                    . 'sentence each). The server dedupes: the same thing again returns the existing memory; the same sentence '
                    . 'with new numbers, or the same topic, replaces the older memory (history kept). The answer lists similar '
                    . 'memories and possible_conflicts with earlier decisions.',
                'input' => self::obj([
                    'content' => self::s('string', 'What to remember (self-contained sentence).'),
                    'project_id' => $uuid('Project (optional).'),
                    'kind' => self::s('string', 'Kind.', ['enum' => Memories::KINDS]),
                    'tags' => self::s('array', 'Tags.', ['items' => ['type' => 'string']]),
                    'pinned' => self::s('boolean', 'Always show first.'),
                    'topic' => self::s('string', 'Optional slot key, e.g. "foundation.depth" or "client.contact": a newer memory with the same topic replaces the older one.'),
                    'expires_at' => self::s('string', 'Optional date/time after which the memory is no longer current (temporary facts).'),
                    'on_duplicate' => self::s('string', 'auto (default: dedupe/replace) or keep_both.', ['enum' => ['auto', 'keep_both']]),
                    'user_confirmed' => self::s('boolean', 'The user confirmed this in the live conversation: it is saved as confirmed knowledge (recorded as a live confirmation).'),
                ], ['content']), 'read' => false,
                'run' => fn (Actor $a, array $i) => Memories::remember($a, $i),
            ],
            'recall' => [
                'description' => 'Recall what TaskMAN remembers about a question or a piece of work — ranked by relevance, '
                    . 'trust (confirmed > proposed), freshness and importance; only CURRENT memories (replaced, expired ones '
                    . 'need include_history). Global memories (preferences, instructions) are included. Call it before '
                    . 'answering or working on anything that may depend on earlier facts or decisions. Fast (one index lookup).',
                'input' => self::obj([
                    'query' => self::s('string', 'The question, task or topic in natural words (Persian or English).'),
                    'project_id' => $uuid('Project (optional; omit for global memory only).'),
                    'task_id' => $uuid('Or: recall for this task (its title and description are the query).'),
                    'limit' => self::s('integer', 'Max memories (default 8, max 50).'),
                    'kinds' => self::s('array', 'Only these kinds.', ['items' => ['type' => 'string', 'enum' => Memories::KINDS]]),
                    'include_history' => self::s('boolean', 'Also replaced / expired memories (marked).'),
                    'include_global' => self::s('boolean', 'Include global memories (default true).'),
                ]), 'read' => true,
                'run' => function (Actor $a, array $i) {
                    Policy::module($a, 'memories');
                    $pid = Util::id($i, 'project_id', false);
                    $q = (string)($i['query'] ?? '');
                    if (!empty($i['task_id'])) {
                        $t = Tasks::get($a, Util::id($i, 'task_id'));
                        $pid ??= $t['project_id'];
                        $q = trim($q . ' ' . $t['title'] . ' ' . mb_substr((string)($t['description'] ?? ''), 0, 1500));
                    }
                    if (trim($q) === '') {
                        throw new HttpError(400, 'pass query or task_id');
                    }
                    $a->requireProject($pid);
                    $r = MemoryEngine::recall($a, $q, ['project_id' => $pid, 'limit' => $i['limit'] ?? 8, 'kinds' => $i['kinds'] ?? null,
                        'include_history' => !empty($i['include_history']), 'include_global' => $i['include_global'] ?? true, 'semantic' => true]);
                    return $r + ['standing' => MemoryEngine::standing($a, $pid, 6)];
                },
            ],
            'consolidate_memories' => [
                'description' => 'Find duplicate memories of a project (or global memory) and show which copy is kept. apply=true '
                    . '(people only) removes the extra copies; history is kept.',
                'input' => self::obj(['project_id' => $uuid('Project (optional; omit for global memory).'),
                    'apply' => self::s('boolean', 'Remove the duplicates (people only; default preview).')]), 'read' => true,
                'run' => fn (Actor $a, array $i) => MemoryEngine::consolidate($a, $i),
            ],
            'reindex_memories' => [
                'description' => 'Build the memory index for memories saved before 2.2 or by the app (normally automatic).',
                'input' => self::obj(['all' => self::s('boolean', 'Rebuild everything (admin).')]), 'read' => false,
                'run' => fn (Actor $a, array $i) => MemoryEngine::reindex($a, $i),
            ],
            'list_memories' => [
                'description' => 'List memories of a project, or global memories when project_id is omitted.',
                'input' => self::obj([
                    'project_id' => $uuid('Project (optional).'),
                    'kind' => self::s('string', 'Filter by kind.', ['enum' => Memories::KINDS]),
                ]), 'read' => true,
                'run' => fn (Actor $a, array $i) => Memories::page($a, $i),
            ],
            'update_memory' => [
                'description' => 'Correct or pin/unpin a memory (needs base_version from list_memories/recall/memory_history).',
                'input' => self::obj([
                    'memory_id' => $uuid('Memory id.'), 'content' => self::s('string', 'New content.'),
                    'topic' => self::s('string', 'Slot key (see remember).'), 'expires_at' => self::s('string', 'No longer current after this date.'),
                    'kind' => self::s('string', 'Kind.', ['enum' => Memories::KINDS]), 'pinned' => self::s('boolean', 'Pinned.'),
                ], ['memory_id']), 'read' => false,
                'run' => fn (Actor $a, array $i) => Memories::update($a, $i),
            ],
            'forget' => [
                'description' => 'Delete a memory that is wrong or obsolete.',
                'input' => self::obj(['memory_id' => $uuid('Memory id.')], ['memory_id']), 'read' => false,
                'run' => fn (Actor $a, array $i) => Memories::forget($a, $i),
            ],
            // ---------- files ----------
            'list_files' => [
                'description' => 'Files of a project (latest version, lock state).',
                'input' => self::obj(['project_id' => $pid, 'prefix' => self::s('string', 'Folder prefix filter.'),
                    'limit' => self::s('integer', 'Page size: default 200, max 1000.'),
                    'offset' => self::s('integer', 'Skip this many files (next page = offset + limit).'),
                ], ['project_id']), 'read' => true,
                'run' => function (Actor $a, array $i) {
                    $limit = max(1, min(1000, (int)($i['limit'] ?? 200)));
                    $offset = max(0, (int)($i['offset'] ?? 0));
                    $rows = FileStore::list(
                        $a,
                        Util::id($i, 'project_id'),
                        isset($i['prefix']) ? (string)$i['prefix'] : null,
                        $limit + 1,
                        $offset
                    );
                    $more = count($rows) > $limit;
                    return ['files' => array_slice($rows, 0, $limit), 'has_more' => $more,
                        'next_offset' => $more ? $offset + $limit : null];
                },
            ],
            'read_file' => [
                'description' => 'Read any project file (latest or a given version), wherever the project keeps its files — the '
                    . 'server fetches it for you. Text files: content (1 MB pieces: offset / next_offset). Other files (pdf, docx, '
                    . 'xlsx, dwg, images, zip, audio): their extracted text when there is any, a download_url that needs no '
                    . 'Authorization header (fetch it from your code sandbox). To move the bytes use get_api_token + the file API '
                    . '(encoding "base64" works only when the user turned base64 on).',
                'input' => self::obj($fileRef + ['version' => self::s('integer', 'Version number (default latest).'),
                    'encoding' => self::s('string', 'auto (default), text, or base64 (only when the user turned base64 on).', ['enum' => ['auto', 'text', 'base64']]),
                    'offset' => self::s('integer', 'Start at this byte (for the next piece use next_offset).'),
                    'length' => self::s('integer', 'Bytes to return (text max 1 MB, base64 max 4 MB, default 2 MB).')]),
                'read' => true,
                'run' => fn (Actor $a, array $i) => FileStore::read($a, $i),
            ],
            'get_download_link' => [
                'description' => 'A link to download any project file (or a version) from your code sandbox or a browser, with NO '
                    . 'Authorization header — for AIs connected with OAuth / a web connector / the relay. The server fetches the file '
                    . 'from wherever the project keeps it. Valid 2 h by default (max 24 h); may be fetched again while valid.',
                'input' => self::obj($fileRef + ['version' => self::s('integer', 'Version number (default latest).'),
                    'expires_minutes' => self::s('integer', 'Link lifetime in minutes (default 120, max 1440).')]),
                'read' => true,
                'run' => fn (Actor $a, array $i) => DownloadLink::create($a, $i),
            ],
            'get_api_token' => [
                'description' => 'DEFAULT way to move files for AIs connected with OAuth / a web connector / the relay: a permanent '
                    . 'Bearer token with exactly your rights (valid until the user revokes it) for your code sandbox. Then download '
                    . 'GET {base_url}/api/files/{file_id}/download, upload POST {base_url}/api/files/upload (multipart file, '
                    . 'project_id, path) or /api/upload/chunk + /api/upload/finish. Keep it in your sandbox; never write it into '
                    . 'files, tasks or chat.',
                'input' => self::obj(['expires_minutes' => self::s('integer', 'Optional lifetime in minutes (default: permanent).')]),
                'read' => true,
                'run' => fn (Actor $a, array $i) => SandboxToken::create($a, $i),
            ],
            'write_file' => [
                'description' => 'Create or update a TEXT file (md, txt, csv, json, code); each write is a new version. Fails if '
                    . 'another agent holds the lock (lock_file → write_file → unlock_file). Do NOT use for binary or large files '
                    . '(xlsx, docx, pdf, dxf, images): use upload_local_file from the TaskMAN desktop extension; without disk access '
                    . '(web connectors, relay, OAuth) use get_api_token and the upload API from your code sandbox.',
                'input' => self::obj([
                    'project_id' => $pid, 'path' => self::s('string', 'Path, e.g. "docs/spec.md".'),
                    'content' => self::s('string', 'Text content.'),
                    'content_base64' => self::s('string', 'Binary content as base64 (only when the user turned base64 on; use get_api_token + /api/files/upload instead).'),
                    'message' => self::s('string', 'What changed.'),
                ], ['project_id', 'path']), 'read' => false,
                'run' => fn (Actor $a, array $i) => FileStore::write($a, $i),
            ],
            'create_upload_link' => [
                'description' => 'Fallback for storing a binary or large file when your code sandbox cannot use get_api_token + the '
                    . 'upload API (the default), e.g. to let the user pick the file in a browser. Returns a one-time '
                    . 'upload_url (valid 2 h, no Authorization header needed). Then, from your code sandbox, send the file: '
                    . 'curl -T FILE "upload_url?name=FILE"  or  requests.put(upload_url, params={"name": FILE}, data=open(FILE,"rb")). '
                    . 'Large files: POST 1 MB pieces to upload_url/chunk?index=0,1,2… then POST {"total":N,"name":…} to upload_url/finish. '
                    . 'If your sandbox has no internet, give upload_url to the user: it opens a page to pick the file. '
                    . 'Do not send big files as base64 in tool arguments. target "file" (default) = project file (project_id, path); '
                    . '"attachment" = task attachment (task_id).',
                'input' => self::obj([
                    'target' => self::s('string', 'file or attachment.', ['enum' => ['file', 'attachment']]),
                    'project_id' => $pid, 'path' => self::s('string', 'Path or folder/ inside the project (default: the file name).'),
                    'name' => self::s('string', 'File name, e.g. "report.xlsx" (can also be given as ?name= when uploading).'),
                    'message' => self::s('string', 'What this file is / what changed.'),
                    'task_id' => $tid,
                    'doc_code' => self::s('string', 'Optional document code.'), 'doc_title' => self::s('string', 'Optional document title.'),
                    'revision' => self::s('string', 'Optional revision.'), 'doc_status' => self::s('string', 'Optional document status.'),
                    'category' => self::s('string', 'Optional category (document, drawing, letter, report …).'),
                    'expires_minutes' => self::s('integer', 'Link lifetime in minutes (default 120, max 1440).'),
                ]), 'read' => false,
                'run' => fn (Actor $a, array $i) => UploadLink::create($a, $i),
            ],
            'upload_from_url' => [
                'description' => 'Store a binary or large file (xlsx, docx, pdf, dxf, dwg, images, zip) that is reachable at a public '
                    . 'http(s) URL: the server downloads it. For AIs without disk access (web connectors, the relay). '
                    . 'target "file" (default) = project file (project_id, path); "attachment" = task attachment (task_id).',
                'input' => self::obj([
                    'url' => self::s('string', 'Public http(s) URL of the file.'),
                    'name' => self::s('string', 'File name (default: from the server response or URL).'),
                    'target' => self::s('string', 'file or attachment.', ['enum' => ['file', 'attachment']]),
                    'project_id' => $pid, 'path' => self::s('string', 'Path or folder/ inside the project (default: name).'),
                    'message' => self::s('string', 'What this file is / what changed.'),
                    'task_id' => $tid, 'sha256' => self::s('string', 'Optional SHA-256 to verify.'),
                ], ['url']), 'read' => false,
                'run' => fn (Actor $a, array $i) => Upload::fromUrl($a, $i),
            ],
            'upload_chunk' => [
                'description' => 'Works only when the user turned base64 on (default off: use get_api_token + the upload API). '
                    . 'Upload a binary file in pieces as base64 in the tool arguments. Split the file into chunks of at most 2 MB, send each as base64 with the same '
                    . 'upload_id (16-64 hex chars) and index 0,1,2…, then call finish_upload. Chunks can be retried.',
                'input' => self::obj([
                    'upload_id' => self::s('string', 'Random 16-64 hex characters, same for all chunks of one file.'),
                    'index' => self::s('integer', '0-based chunk number.'),
                    'data_base64' => self::s('string', 'Chunk bytes as base64 (max 2 MB decoded).'),
                ], ['upload_id', 'index', 'data_base64']), 'read' => false,
                'run' => fn (Actor $a, array $i) => Upload::chunkBase64($a, $i),
            ],
            'finish_upload' => [
                'description' => 'Assemble the chunks sent with upload_chunk, verify them and store the file. '
                    . 'target "file" (default) = project file (project_id, path); "attachment" = task attachment (task_id).',
                'input' => self::obj([
                    'upload_id' => self::s('string', 'Same upload_id as the chunks.'),
                    'total' => self::s('integer', 'Number of chunks.'),
                    'name' => self::s('string', 'File name, e.g. "report.xlsx".'),
                    'size' => self::s('integer', 'Total size in bytes (verified).'),
                    'sha256' => self::s('string', 'Optional SHA-256 of the whole file (verified).'),
                    'target' => self::s('string', 'file or attachment.', ['enum' => ['file', 'attachment']]),
                    'project_id' => $pid, 'path' => self::s('string', 'Path or folder/ inside the project (default: name).'),
                    'message' => self::s('string', 'What this file is / what changed.'),
                    'task_id' => $tid,
                ], ['upload_id', 'total', 'name']), 'read' => false,
                'run' => fn (Actor $a, array $i) => Upload::finish($a, $i),
            ],
            'file_history' => [
                'description' => 'Versions of a file with author and message.',
                'input' => self::obj($fileRef), 'read' => true,
                'run' => fn (Actor $a, array $i) => FileStore::history($a, $i),
            ],
            'restore_file' => [
                'description' => 'Restore an older version (creates a new version with that content).',
                'input' => self::obj($fileRef + ['version' => self::s('integer', 'Version to restore.')]), 'read' => false,
                'run' => fn (Actor $a, array $i) => FileStore::restore($a, $i),
            ],
            'lock_file' => [
                'description' => 'Lock a file for editing so other agents cannot write it.',
                'input' => self::obj($fileRef + ['minutes' => self::s('integer', 'Lock duration, default 60.')]), 'read' => false,
                'run' => fn (Actor $a, array $i) => FileStore::lock($a, $i),
            ],
            'unlock_file' => [
                'description' => 'Release your lock on a file.',
                'input' => self::obj($fileRef), 'read' => false,
                'run' => fn (Actor $a, array $i) => FileStore::unlock($a, $i),
            ],
            'delete_file' => [
                'description' => 'Delete a file (versions are kept on the server).',
                'input' => self::obj($fileRef), 'read' => false,
                'run' => fn (Actor $a, array $i) => FileStore::delete($a, $i),
            ],
            // ---------- documents, letters, MDL / MDR ----------
            'set_file_info' => [
                'description' => 'Classify / register a project file. category: document, drawing, letter, minutes, report, '
                    . 'calculation, datasheet, contract, invoice, photo, other. Documents: internal code (unique per project), '
                    . 'client code, title, discipline, revision (00, 01 … on the current version), status, planned date; '
                    . 'give transmittal (+ note) when a document is sent. Letters: direction in/out/internal, party (from/to), '
                    . 'doc_date, letter_state open/closed (open = needs an answer), reply_due. Every change is kept in the MDR.',
                'input' => self::obj($fileRef + [
                    'category' => self::s('string', 'Category.', ['enum' => Documents::CATEGORIES]),
                    'doc_code' => self::s('string', 'Internal document code / letter number.'),
                    'client_doc_code' => self::s('string', "Client's document code."),
                    'doc_title' => self::s('string', 'Document title / letter subject.'),
                    'doc_lang' => self::s('string', 'Document language fa or en (decides which signer names are written; '
                        . 'empty = from the title).', ['enum' => ['fa', 'en', '']]),
                    'discipline' => self::s('string', 'Discipline, e.g. electrical, civil, mechanical, general.'),
                    'revision' => self::s('string', 'Revision label, e.g. 00, 01, 02.'),
                    'version' => self::s('integer', 'File version the revision belongs to (default latest).'),
                    'doc_status' => self::s('string', 'Status.', ['enum' => Documents::STATUSES]),
                    'planned_at' => self::s('string', 'Planned issue date (MDL), e.g. 2026-12-01.'),
                    'transmittal' => self::s('string', 'Transmittal / letter number this revision was sent with.'),
                    'note' => self::s('string', 'Note recorded in the document history.'),
                    'direction' => self::s('string', 'Letters: in, out or internal.', ['enum' => Documents::DIRECTIONS]),
                    'party' => self::s('string', 'Letters: sender (in) or recipient (out).'),
                    'doc_date' => self::s('string', 'Letters: letter date.'),
                    'letter_state' => self::s('string', 'Letters: open (needs action/answer) or closed.', ['enum' => Documents::LETTER_STATES]),
                    'reply_due' => self::s('string', 'Letters: answer due date.'),
                ]), 'read' => false,
                'run' => fn (Actor $a, array $i) => Documents::setInfo($a, $i),
            ],
            'list_documents' => [
                'description' => 'Project files with their register fields, filtered: category (one or comma list), view '
                    . '(letters_open, letters_in, letters_out, documents, with_open_comments), q (path/code/title/party), folder.',
                'input' => self::obj(['project_id' => $pid,
                    'category' => self::s('string', 'Category or comma list (' . implode(', ', Documents::CATEGORIES)
                        . '); "uncategorized" = files nobody has categorized yet ("other" set on purpose is not uncategorized).'),
                    'view' => self::s('string', 'Special view.', ['enum' => ['letters_open', 'letters_in', 'letters_out', 'documents',
                        'with_open_comments']]),
                    'q' => self::s('string', 'Search text.'), 'folder' => self::s('string', 'Folder prefix.'),
                    'sort' => self::s('string', 'code (default), recent or date.', ['enum' => ['code', 'recent', 'date']]),
                    'include_planned' => self::s('boolean', 'Include MDL rows that have no file yet.'),
                    'limit' => self::s('integer', 'Default 200, max 500.'), 'offset' => self::s('integer', 'Skip this many.'),
                ], ['project_id']), 'read' => true,
                'run' => fn (Actor $a, array $i) => Documents::list($a, $i),
            ],
            'files_overview' => [
                'description' => 'File manager summary of a project: file count per category, open/overdue letters, open review '
                    . 'comments, documents, planned MDL rows (no file yet, not in "files") and uncategorized files (never categorized; '
                    . 'a file set to "other" on purpose is counted under other only).',
                'input' => self::obj(['project_id' => $pid], ['project_id']), 'read' => true,
                'run' => fn (Actor $a, array $i) => Documents::overview($a, $i),
            ],
            'auto_categorize_files' => [
                'description' => "Put the project's uncategorized files into categories guessed from their names and extensions.",
                'input' => self::obj(
                    ['project_id' => $pid, 'dry_run' => self::s('boolean', 'Only show what would change.')],
                    ['project_id']
                ), 'read' => false,
                'run' => fn (Actor $a, array $i) => Documents::autoCategorize($a, $i),
            ],
            'list_project_comments' => [
                'description' => 'Review comments of all files of a project with their document (default only open ones).',
                'input' => self::obj(['project_id' => $pid,
                    'status' => self::s('string', 'open (default), resolved or all.', ['enum' => ['open', 'resolved', 'all']]),
                    'limit' => self::s('integer', 'Default 200.'), 'offset' => self::s('integer', 'Skip this many.')], ['project_id']),
                'read' => true,
                'run' => fn (Actor $a, array $i) => Documents::projectComments($a, $i),
            ],
            'get_mdl' => [
                'description' => 'MDL (master document list) of a project: every document with its latest state: codes, title, '
                    . 'discipline, revision, status, version, planned/first/last issue dates, last transmittal, open comments, '
                    . 'last event and whether it is late.',
                'input' => self::obj(['project_id' => $pid, 'discipline' => self::s('string', 'Only this discipline.'),
                    'status' => self::s('string', 'Only this status.', ['enum' => Documents::STATUSES])], ['project_id']),
                'read' => true,
                'run' => fn (Actor $a, array $i) => Documents::mdl($a, $i),
            ],
            'get_mdr' => [
                'description' => 'MDR (document register history), newest first: every version upload, revision and status '
                    . 'change, transmittal, note and review comment — for one document (file_id) or the whole project.',
                'input' => self::obj(['project_id' => $pid, 'file_id' => $uuid('One document (optional).'),
                    'limit' => self::s('integer', 'Default 200.'), 'offset' => self::s('integer', 'Skip this many.')]),
                'read' => true,
                'run' => fn (Actor $a, array $i) => Documents::mdr($a, $i),
            ],
            'plan_document' => [
                'description' => 'Add a planned document to the MDL before its file exists. When a file later gets the same '
                    . 'internal code (set_file_info), it takes over this row and its history.',
                'input' => self::obj(
                    ['project_id' => $pid, 'doc_code' => self::s('string', 'Internal code.'),
                    'doc_title' => self::s('string', 'Title.'), 'client_doc_code' => self::s('string', 'Client code.'),
                    'discipline' => self::s('string', 'Discipline.'),
                    'category' => self::s('string', 'Category (default document).', ['enum' => Documents::MDL_CATEGORIES]),
                    'planned_at' => self::s('string', 'Planned issue date.'), 'note' => self::s('string', 'Note.')],
                    ['project_id', 'doc_code']
                ), 'read' => false,
                'run' => fn (Actor $a, array $i) => Documents::plan($a, $i),
            ],
            'find_document' => [
                'description' => 'Find documents by internal or client code (full or partial), in one project or all.',
                'input' => self::obj(
                    ['code' => self::s('string', 'Code or part of it.'), 'project_id' => $uuid('Project (optional).')],
                    ['code']
                ), 'read' => true,
                'run' => fn (Actor $a, array $i) => Documents::find($a, $i),
            ],
            'get_document' => [
                'description' => 'One document: codes, all versions with their revision labels, and review comments.',
                'input' => self::obj($fileRef), 'read' => true,
                'run' => fn (Actor $a, array $i) => Documents::detail($a, $i),
            ],
            'add_document_comment' => [
                'description' => 'Add a review comment to a document (on its current version unless version is given).',
                'input' => self::obj($fileRef + ['body' => self::s('string', 'Comment text.'),
                    'version' => self::s('integer', 'Version (default latest).')]), 'read' => false,
                'run' => fn (Actor $a, array $i) => Documents::addComment($a, $i),
            ],
            'set_document_comment_status' => [
                'description' => 'Mark a document comment resolved or open again.',
                'input' => self::obj(['comment_id' => $uuid('Comment id.'),
                    'status' => self::s('string', 'Status.', ['enum' => ['open', 'resolved']])], ['comment_id', 'status']),
                'read' => false,
                'run' => fn (Actor $a, array $i) => Documents::setCommentStatus($a, $i),
            ],
            // ---------- which AI does what ----------
            'get_ai_activity' => [
                'description' => 'What the AIs are doing in a project now: tasks they hold (model, what they run, since/until), '
                    . 'scheduled jobs running or planned, recent AI actions and the connected models.',
                'input' => self::obj(
                    ['project_id' => $pid, 'limit' => self::s('integer', 'Recent actions (default 20).')],
                    ['project_id']
                ), 'read' => true,
                'run' => fn (Actor $a, array $i) => Ai::activity($a, $i),
            ],
            'list_connected_models' => [
                'description' => 'Connected AI models (agents): kind, reported model/version, MCP client, last seen; plus the '
                    . 'model catalog used for suggestions.',
                'input' => self::obj([]), 'read' => true,
                'run' => fn (Actor $a, array $i) => ['agents' => Ai::connected($a), 'catalog' => Ai::catalog(), 'efforts' => Ai::EFFORTS],
            ],
            'report_model' => [
                'description' => 'AIs: tell TaskMAN which exact model/version you are (shown to the user). The user can set '
                    . 'it for an agent with agent_id.',
                'input' => self::obj(['model' => self::s('string', 'Model id, e.g. "claude-sonnet-5-5".'),
                    'agent_id' => self::s('integer', 'User only: which agent.')], ['model']), 'read' => false,
                'run' => fn (Actor $a, array $i) => Ai::setAgentModel($a, $i),
            ],
            'set_model_catalog' => [
                'description' => 'User only: models suggested per kind and tier: {claude:{top,balanced,fast}, gpt:{…}, gemini:{…}, local:{…}}.',
                'input' => self::obj(['catalog' => self::s('object', 'Catalog.')], ['catalog']), 'read' => false,
                'run' => fn (Actor $a, array $i) => Ai::setCatalog($a, $i),
            ],
            'get_my_tasks' => [
                'description' => 'For AIs: the tasks the user permitted you to do on your own — reserved for you, or for any AI '
                    . '(first to claim gets it). Check at the start of a session (also in get_pending_work) and work only on '
                    . 'these unless the user asks otherwise. Never touch tasks reserved for another AI.',
                'input' => self::obj(['project_id' => $uuid('Only this project (optional).'),
                    'limit' => self::s('integer', 'Default 50.')]), 'read' => true,
                'run' => fn (Actor $a, array $i) => Ai::myTasks($a, $i),
            ],
            'set_ai_permission' => [
                'description' => 'User only: allow an AI to do a task on its own. mode none (not allowed), any (any AI, first '
                    . 'come), agent (only the named connection, see list_connected_models).',
                'input' => self::obj(['task_id' => $tid, 'mode' => self::s('string', 'Permission.', ['enum' => Ai::PERMITS]),
                    'agent' => self::s('string', 'AI connection name when mode = agent.')], ['task_id', 'mode']), 'read' => false,
                'run' => fn (Actor $a, array $i) => Ai::setPermit($a, $i),
            ],
            'get_ai_suggestion' => [
                'description' => 'Which AI model, version and effort (low/medium/high/max) is suggested for a task, why, and '
                    . 'the connected models. Uses the value set with set_ai_suggestion, otherwise a computed one.',
                'input' => self::obj(['task_id' => $tid], ['task_id']), 'read' => true,
                'run' => fn (Actor $a, array $i) => Ai::getSuggestion($a, $i),
            ],
            'set_ai_suggestion' => [
                'description' => 'Set the suggested model and effort for a task (empty model and effort = back to automatic).',
                'input' => self::obj(
                    ['task_id' => $tid, 'model' => self::s('string', 'Model, e.g. "claude-opus-5-5".'),
                    'effort' => self::s('string', 'Effort.', ['enum' => Ai::EFFORTS]), 'reason' => self::s('string', 'Why.')],
                    ['task_id']
                ), 'read' => false,
                'run' => fn (Actor $a, array $i) => Ai::setSuggestion($a, $i),
            ],
            // ---------- scheduled AI jobs ----------
            'list_agent_jobs' => [
                'description' => 'Scheduled AI jobs (what runs automatically, how often, last result).',
                'input' => self::obj([]), 'read' => true,
                'run' => fn (Actor $a, array $i) => AgentJobs::list($a),
            ],
            'save_agent_job' => [
                'description' => 'Create or change a scheduled AI job (user only). kind: process_all, triage_inbox, '
                    . 'extract_subtasks, refresh_briefs or custom (with prompt).',
                'input' => self::obj([
                    'job_id' => $uuid('Job to change (omit to create).'), 'name' => self::s('string', 'Name.'),
                    'kind' => self::s('string', 'What to do.', ['enum' => AgentJobs::KINDS]),
                    'prompt' => self::s('string', 'Instructions for custom jobs, or extra instructions.'),
                    'project_id' => $uuid('Only this project (omit for all).'),
                    'interval_minutes' => self::s('integer', 'Run every N minutes (5 … 10080).'),
                    'runner' => self::s('string', 'Which runner takes it (default "local").'),
                    'enabled' => self::s('boolean', 'Active.'),
                ]), 'read' => false,
                'run' => fn (Actor $a, array $i) => AgentJobs::save($a, $i),
            ],
            'delete_agent_job' => [
                'description' => 'Delete a scheduled AI job (user only).',
                'input' => self::obj(['job_id' => $uuid('Job id.')], ['job_id']), 'read' => false,
                'run' => fn (Actor $a, array $i) => AgentJobs::delete($a, $i),
            ],
            'run_agent_job_now' => [
                'description' => 'Make a scheduled job due now (the runner takes it at its next poll).',
                'input' => self::obj(['job_id' => $uuid('Job id.')], ['job_id']), 'read' => false,
                'run' => fn (Actor $a, array $i) => AgentJobs::runNow($a, $i),
            ],
            'claim_due_job' => [
                'description' => 'For runners: take the next due scheduled job (job=null if none). Returns the instructions '
                    . 'to execute. Then call finish_agent_job.',
                'input' => self::obj(['runner' => self::s('string', 'Runner name (default "local").'),
                    'model' => self::s('string', 'Model the runner uses, e.g. "qwen3-14b".')]), 'read' => false,
                'run' => fn (Actor $a, array $i) => AgentJobs::claimDue($a, $i),
            ],
            'finish_agent_job' => [
                'description' => 'For runners: report a job run (status ok/error, result = short report). Schedules the next run.',
                'input' => self::obj(['job_id' => $uuid('Job id.'),
                    'status' => self::s('string', 'ok or error.', ['enum' => ['ok', 'error']]),
                    'result' => self::s('string', 'What was done / the error.')], ['job_id', 'status']), 'read' => false,
                'run' => fn (Actor $a, array $i) => AgentJobs::finish($a, $i),
            ],
            // ---------- where files are kept ----------
            'list_storages' => [
                'description' => 'Places project files can be kept besides this server (FTP/SFTP, WebDAV, S3, Google Drive, Dropbox, '
                    . 'the user\'s computer through the storage app): status, files kept and waiting, projects using each, cache size.',
                'input' => self::obj([]), 'read' => true,
                'run' => fn (Actor $a, array $i) => Storages::list($a),
            ],
            'save_storage' => [
                'description' => 'User only: add (kind + config) or change (id) a storage place. kind: ftp {host, port, user, pass, '
                    . 'secure none|ftps, root}, sftp {host, port, user, pass, root}, webdav {url, user, pass}, s3 {endpoint, region, '
                    . 'bucket, access_key, secret_key, prefix}, gdrive {client_id, client_secret}, dropbox {app_key, app_secret}, '
                    . 'agent (the user\'s computer; returns a pairing code for the storage app).',
                'input' => self::obj(['id' => self::s('integer', 'Storage to change.'), 'name' => self::s('string', 'Name.'),
                    'kind' => self::s('string', 'Kind.', ['enum' => Remote::KINDS]), 'config' => self::s('object', 'Settings.')]),
                'read' => false,
                'run' => fn (Actor $a, array $i) => Storages::save($a, $i),
            ],
            'test_storage' => [
                'description' => 'Check a storage place: writes, reads back and removes a small file (computer: is the app connected).',
                'input' => self::obj(['id' => self::s('integer', 'Storage id.')], ['id']), 'read' => false,
                'run' => fn (Actor $a, array $i) => Storages::test($a, $i),
            ],
            'delete_storage' => [
                'description' => 'User only: remove a storage place (only when no project uses it and no file is kept there).',
                'input' => self::obj(['id' => self::s('integer', 'Storage id.')], ['id']), 'read' => false,
                'run' => fn (Actor $a, array $i) => Storages::delete($a, $i),
            ],
            'storage_pair_code' => [
                'description' => 'User only: a new 30-minute code to connect the storage app on the user\'s computer.',
                'input' => self::obj(['id' => self::s('integer', 'Storage id (kind agent).')], ['id']), 'read' => false,
                'run' => fn (Actor $a, array $i) => Storages::pairCode($a, $i),
            ],
            'storage_oauth_link' => [
                'description' => 'User only: link to sign in to Google Drive / Dropbox for a storage place.',
                'input' => self::obj(['id' => self::s('integer', 'Storage id.')], ['id']), 'read' => true,
                'run' => fn (Actor $a, array $i) => Storages::oauthLink($a, $i),
            ],
            'get_project_storage' => [
                'description' => 'Where a project keeps its files, and how many versions are waiting to move.',
                'input' => self::obj(['project_id' => $pid], ['project_id']), 'read' => true,
                'run' => fn (Actor $a, array $i) => Storages::forProject($a, $i),
            ],
            'set_project_storage' => [
                'description' => 'User only: keep this project\'s files in a storage place (storage_id; 0 = this server). Existing '
                    . 'files are moved in the background (move_existing, default true).',
                'input' => self::obj(['project_id' => $pid, 'storage_id' => self::s('integer', 'Storage id; 0 = this server.'),
                    'move_existing' => self::s('boolean', 'Move existing files too (default true).')], ['project_id', 'storage_id']),
                'read' => false,
                'run' => fn (Actor $a, array $i) => Storages::setProject($a, $i),
            ],
            'storage_sync_now' => [
                'description' => 'Move waiting files to their storage places now and trim the server cache.',
                'input' => self::obj([]), 'read' => false,
                'run' => fn (Actor $a, array $i) => Storages::syncNow($a, $i),
            ],
            'storage_report' => [
                'description' => 'Storage report: per project the number and size of files (latest versions), old versions, '
                    . 'deleted files kept on disk and task attachments, plus totals and free disk space.',
                'input' => self::obj(['project_id' => $uuid('One project (optional; default all).')]), 'read' => true,
                'run' => fn (Actor $a, array $i) => Reports::storage($a, $i),
            ],
            // ---------- activity ----------
            'log_activity' => [
                'description' => 'Record what you did (for the user and other AIs).',
                'input' => self::obj([
                    'message' => self::s('string', 'What was done.'),
                    'project_id' => $uuid('Project (optional).'), 'task_id' => $uuid('Task (optional).'),
                ], ['message']), 'read' => false,
                'run' => function (Actor $a, array $i) {
                    $a->require('write');
                    $pid = Util::id($i, 'project_id', false);
                    $tid = Util::id($i, 'task_id', false);
                    if ($tid !== null) {
                        $pid = Tasks::get($a, $tid)['project_id'];
                    } elseif ($pid !== null) {
                        Projects::get($a, $pid);
                    }
                    History::log($a, $pid, $tid, 'note', Util::str($i, 'message', 2000, true));
                    return ['ok' => true];
                },
            ],
            // ---------- people and access ----------
            'whoami' => [
                'description' => 'Who you are in TaskMAN: user / member / agent, role and project access levels.',
                'input' => self::obj([]), 'read' => true,
                'run' => fn (Actor $a, array $i) => Members::me($a) + ['server' => Guide::server()],
            ],
            'list_users' => [
                'description' => 'Owner/admin: people of the workspace with role and project access (viewer / editor / manager).',
                'input' => self::obj([]), 'read' => true,
                'run' => fn (Actor $a, array $i) => Members::list($a),
            ],
            'save_user' => [
                'description' => 'Owner/admin: create a user (username, password, role admin|member) or update one (user_id: '
                    . 'display_name, password, role, disabled). Optional projects: [{project_id, level}].',
                'input' => self::obj(['user_id' => self::s('integer', 'User to update (omit to create).'),
                    'username' => self::s('string', 'New user name.'), 'password' => self::s('string', 'Password (min 8).'),
                    'display_name' => self::s('string', 'Name shown.'), 'role' => self::s('string', 'admin or member.', ['enum' => Members::ROLES]),
                    'disabled' => self::s('boolean', 'Block login.'),
                    'first_name' => self::s('string', 'First name (signer).'), 'last_name' => self::s('string', 'Last name.'),
                    'title' => self::s('string', 'Job title.'), 'name_en' => self::s('string', 'Name in English documents.'),
                    'title_en' => self::s('string', 'Job title in English.'), 'initials' => self::s('string', 'Abbreviation, e.g. Y.T.'),
                    'projects' => self::s('array', 'Access: [{project_id, level: viewer|editor|manager|none}].', ['items' => ['type' => 'object']])]),
                'read' => false,
                'run' => fn (Actor $a, array $i) => Members::save($a, $i),
            ],
            'set_project_access' => [
                'description' => 'Owner/admin: give a member access to a project (viewer = read, editor = work on tasks/files, '
                    . 'manager = also settings, deletes, AI permissions) or remove it (none).',
                'input' => self::obj(
                    ['user_id' => self::s('integer', 'Member.'), 'project_id' => $pid,
                    'level' => self::s('string', 'viewer, editor, manager or none.', ['enum' => ['viewer', 'editor', 'manager', 'none']])],
                    ['user_id', 'project_id', 'level']
                ), 'read' => false,
                'run' => fn (Actor $a, array $i) => Members::setAccess($a, $i),
            ],
            'list_project_members' => [
                'description' => 'People who have access to a project, with their level.',
                'input' => self::obj(['project_id' => $pid], ['project_id']), 'read' => true,
                'run' => fn (Actor $a, array $i) => Members::projectMembers($a, $i),
            ],
            // ---------- settings ----------
            'get_settings' => [
                'description' => 'Owner/admin: workspace settings — default AI per kind of work, review, daily report, bots, mailbox.',
                'input' => self::obj([]), 'read' => true,
                'run' => fn (Actor $a, array $i) => Settings::all($a),
            ],
            'save_settings' => [
                'description' => 'Owner/admin: save settings. ai_rules = {kind: {agent, effort, auto}} (kinds from get_settings, '
                    . 'or "doc:<category>"); ai_review; digest {enabled, hour, channels}; bale {token}; telegram {token, relay_url}; '
                    . 'mail {enabled, host, port, ssl, user, pass, folder}; letters {reply_days}.',
                'input' => ['type' => 'object', 'properties' => (object)[], 'additionalProperties' => true], 'read' => false,
                'run' => fn (Actor $a, array $i) => Settings::save($a, $i),
            ],
            // ---------- tokens ----------
            'report_usage' => [
                'description' => 'Report tokens you used on a task, document or project (if you did not give input_tokens / '
                    . 'output_tokens on the tool call that finished the work).',
                'input' => self::obj(['task_id' => $tid, 'file_id' => $uuid('Document.'), 'project_id' => $pid,
                    'model' => self::s('string', 'Model, e.g. claude-opus-5-5.'),
                    'input_tokens' => self::s('integer', 'Input tokens.'), 'output_tokens' => self::s('integer', 'Output tokens.')]),
                'read' => false,
                'run' => fn (Actor $a, array $i) => Usage::report($a, $i),
            ],
            'get_token_usage' => [
                'description' => 'Tokens used in a project: total, per model, per AI, top documents and tasks, per day.',
                'input' => self::obj(['project_id' => $pid], ['project_id']), 'read' => true,
                'run' => fn (Actor $a, array $i) => Usage::project($a, $i),
            ],
            'get_model_scores' => [
                'description' => 'How each AI connection did: tasks done, approved / rejected in review, approval rate, tokens per task.',
                'input' => self::obj([]), 'read' => true,
                'run' => fn (Actor $a, array $i) => Ai::scores($a),
            ],
            // ---------- review ----------
            'review_task' => [
                'description' => 'Review AI work waiting for review (see get_pending_work.to_review): approve, or reject with a note '
                    . 'saying what to fix. You cannot review your own work.',
                'input' => self::obj(['task_id' => $tid, 'verdict' => self::s('string', 'approve or reject.', ['enum' => ['approve', 'reject']]),
                    'note' => self::s('string', 'Why / what to fix (required to reject).')], ['task_id', 'verdict']), 'read' => false,
                'run' => fn (Actor $a, array $i) => Tasks::review($a, $i),
            ],
            // ---------- documents: revisions, links, transmittals, replies ----------
            'get_revision_diff' => [
                'description' => 'Changed lines between two versions of a document (default previous → latest) and its open comments.',
                'input' => self::obj($fileRef + ['from_version' => self::s('integer', 'Older version.'),
                    'to_version' => self::s('integer', 'Newer version.')]), 'read' => true,
                'run' => fn (Actor $a, array $i) => Revisions::get($a, $i),
            ],
            'record_revision_summary' => [
                'description' => 'Save your summary of what changed in a revision (shown in the document history) and the comment ids '
                    . 'this version resolves.',
                'input' => self::obj(
                    $fileRef + ['version' => self::s('integer', 'Version (default latest).'),
                    'summary' => self::s('string', 'What changed (Persian).'),
                    'resolved_comment_ids' => self::s('array', 'Comments fixed by this version.', ['items' => ['type' => 'string']])],
                    ['summary']
                ), 'read' => false,
                'run' => fn (Actor $a, array $i) => Revisions::recordSummary($a, $i),
            ],
            'get_document_signers' => [
                'description' => 'Who prepares (author), checks (reviewer) and approves (approver) documents, letters and transmittals '
                    . 'of a project (its defaults), or of one document (file_id: its own, else the project default). These names '
                    . 'appear on documents, transmittals and letters instead of any AI. missing=true: ask the user and set them.',
                'input' => self::obj(['project_id' => $pid] + $fileRef), 'read' => true,
                'run' => fn (Actor $a, array $i) => Signers::get($a, $i),
            ],
            'set_document_signers' => [
                'description' => 'Set signers. Without file_id: the project defaults per kind (document, letter, transmittal); with '
                    . 'file_id: that document only. signer = {type: ai, id (agent id) | agent (connection name)} or {type: user, id} '
                    . 'or {type: name, name, title, name_en?, title_en?, initials?} or null (remove). Ask the user who should sign; '
                    . 'never decide it yourself. In a document write the name in its language (resolved signers give in_document: '
                    . 'English name for English documents) and the initials where the document uses abbreviations.',
                'input' => self::obj(['project_id' => $pid] + $fileRef + ['signers' => self::s(
                    'array',
                    'List of {kind (document|letter|transmittal, project defaults only), role (author|reviewer|approver), signer}.',
                    ['items' => ['type' => 'object']]
                )], ['signers']), 'read' => false,
                'run' => fn (Actor $a, array $i) => Signers::set($a, $i),
            ],
            'set_ai_name' => [
                'description' => 'Owner/admin: the person\'s name an AI signs documents with (first name, last name, job title; English name/title '
                    . 'for English documents; initials for documents that use abbreviations). '
                    . 'Give agent_id or agent (connection name).',
                'input' => self::obj(['agent_id' => self::s('integer', 'Agent id (list_connected_models).'),
                    'agent' => self::s('string', 'Or the connection name.'), 'first_name' => self::s('string', 'First name.'),
                    'last_name' => self::s('string', 'Last name.'), 'title' => self::s('string', 'Job title, e.g. کارشناس برق.'),
                    'name_en' => self::s('string', 'Name in English documents, e.g. Yaghoob Tayyebi.'),
                    'title_en' => self::s('string', 'Job title in English, e.g. Electrical Engineer.'),
                    'initials' => self::s('string', 'Abbreviation used in some documents (title blocks, short signatures), e.g. Y.T.')]),
                'read' => false,
                'run' => fn (Actor $a, array $i) => Signers::nameAi($a, $i),
            ],
            // ---------- client / consultant portal ----------
            'portal_get_settings' => [
                'description' => 'Client portal setup of a project: review codes (each client uses its own, e.g. A/B/C, and they may change), '
                    . 'brand on the portal and transmittals (company name, logo, phone, e-mail, address) and accepted upload types. '
                    . 'missing lists what to ask the user.',
                'input' => self::obj(['project_id' => $pid], ['project_id']), 'read' => true,
                'run' => fn (Actor $a, array $i) => PortalAdmin::settings($a, $i),
            ],
            'portal_save_settings' => [
                'description' => 'Save the client portal setup the USER gave you: review_codes = [{code, label, effect: approved | '
                    . 'approved_with_comments | revise | rejected | info}], brand = {company, logo_file_id (an image file of the project), '
                    . 'phone, email, address, website}, uploads = {extra_ext: [..], any: bool}. Ask the user; never invent these.',
                'input' => self::obj(['project_id' => $pid, 'review_codes' => self::s('array', 'Review codes.', ['items' => ['type' => 'object']]),
                    'brand' => self::s('object', 'Brand.'), 'uploads' => self::s('object', 'Upload rules.')], ['project_id']), 'read' => false,
                'run' => fn (Actor $a, array $i) => PortalAdmin::saveSettings($a, $i),
            ],
            'portal_overview' => [
                'description' => 'The client portal of a project as the team sees it: setup, portal users, issued documents, published '
                    . 'transmittals, comment sheets with their rows and draft replies, files waiting for approval, download log.',
                'input' => self::obj(['project_id' => $pid], ['project_id']), 'read' => true,
                'run' => fn (Actor $a, array $i) => PortalAdmin::overview($a, $i),
            ],
            'portal_add_sheet_items' => [
                'description' => 'Rows read from a comment-sheet FILE a client uploaded: items = [{location (clause/page/sheet), text, '
                    . 'code}]. They show on the portal under that sheet.',
                'input' => self::obj(['sheet_id' => $uuid('Comment sheet id (portal_overview).'), 'items' => self::s(
                    'array',
                    'Rows.',
                    ['items' => ['type' => 'object']]
                )], ['sheet_id', 'items']), 'read' => false,
                'run' => fn (Actor $a, array $i) => PortalAdmin::addSheetItems($a, $i),
            ],
            'portal_save_reply' => [
                'description' => 'Draft replies to a client comment sheet: items = [{n (row number) or item_id, reply, status: accepted '
                    . '(will be fixed) | explained | not_accepted, revision (where it is fixed)}], reply_note. The user reviews and '
                    . 'publishes them (publish=true is for the user only). Write as the document\'s preparer; never mention AI or models.',
                'input' => self::obj(
                    ['sheet_id' => $uuid('Comment sheet id.'), 'items' => self::s('array', 'Replies.', ['items' => ['type' => 'object']]),
                    'reply_note' => self::s('string', 'General reply.'), 'publish' => self::s('boolean', 'User only: show on the portal and e-mail the sender.')],
                    ['sheet_id']
                ), 'read' => false,
                'run' => fn (Actor $a, array $i) => PortalAdmin::saveReply($a, $i),
            ],
            'portal_publish' => [
                'description' => 'User only: issue documents on the client portal — a transmittal (its documents at the sent versions) '
                    . 'and/or file_ids (latest version). notify e-mails the project\'s portal users (default true).',
                'input' => self::obj(['project_id' => $pid, 'transmittal_id' => $uuid('Transmittal id.'),
                    'file_ids' => self::s('array', 'Documents.', ['items' => ['type' => 'string']]), 'version' => self::s('integer', 'Version (with file_ids).'),
                    'note' => self::s('string', 'Note shown with the issue.'), 'notify' => self::s('boolean', 'E-mail portal users.')], ['project_id']),
                'read' => false,
                'run' => fn (Actor $a, array $i) => PortalAdmin::publish($a, $i),
            ],
            'portal_unpublish' => [
                'description' => 'User only: take an issued revision off the portal.',
                'input' => self::obj(['release_id' => $uuid('Release id (portal_overview).')], ['release_id']), 'read' => false,
                'run' => fn (Actor $a, array $i) => PortalAdmin::unpublish($a, $i),
            ],
            'portal_decide_upload' => [
                'description' => 'User only: a client file of a type outside the allowed list — allow (allow_type: accept this type in this '
                    . 'project from now on) or reject.',
                'input' => self::obj(['sheet_id' => $uuid('Comment sheet id.'), 'allow' => self::s('boolean', 'Allow the file.'),
                    'allow_type' => self::s('boolean', 'Also accept this type from now on.')], ['sheet_id', 'allow']), 'read' => false,
                'run' => fn (Actor $a, array $i) => PortalAdmin::decideUpload($a, $i),
            ],
            'portal_list_users' => [
                'description' => 'Owner/admin: portal users (client / consultant people), their organization and projects.',
                'input' => self::obj(['project_id' => $uuid('Only users of this project.')]), 'read' => true,
                'run' => fn (Actor $a, array $i) => PortalAdmin::users($a, $i),
            ],
            'portal_save_user' => [
                'description' => 'User only: create / edit a portal user: email, first_name, last_name, title, phone, organization, org_kind '
                    . '(client|consultant|other), password, disabled, access = [{project_id, role (viewer|reviewer|approver|none), '
                    . 'disciplines}] or project_id + role, invite (e-mail a sign-in link).',
                'input' => self::obj(['id' => self::s('integer', 'Portal user id (edit).'), 'email' => self::s('string', 'E-mail.'),
                    'first_name' => self::s('string', 'First name.'), 'last_name' => self::s('string', 'Last name.'), 'title' => self::s('string', 'Title.'),
                    'phone' => self::s('string', 'Mobile (for SMS codes).'), 'organization' => self::s('string', 'Organization name.'),
                    'org_kind' => self::s('string', 'client | consultant | other.'), 'password' => self::s('string', 'Password (min 10).'),
                    'disabled' => self::s('boolean', 'Disable.'), 'access' => self::s('array', 'Projects.', ['items' => ['type' => 'object']]),
                    'project_id' => $pid, 'role' => self::s('string', 'viewer | reviewer | approver | none.'),
                    'disciplines' => self::s('array', 'Only these disciplines.', ['items' => ['type' => 'string']]),
                    'sections' => self::s('array', 'Extra parts of the portal in project_id (or per item of access); omitted = unchanged.', ['items' => ['type' => 'string', 'enum' => array_keys(PortalContracts::SECTIONS)]]),
                    'invite' => self::s('boolean', 'E-mail a sign-in link.')]), 'read' => false,
                'run' => fn (Actor $a, array $i) => PortalAdmin::saveUser($a, $i),
            ],
            'portal_invite' => [
                'description' => 'User only: a new 7-day sign-in link for a portal user (send = e-mail it).',
                'input' => self::obj(['id' => self::s('integer', 'Portal user id.'), 'send' => self::s('boolean', 'E-mail it.')], ['id']), 'read' => false,
                'run' => fn (Actor $a, array $i) => PortalAdmin::invite($a, $i),
            ],
            'portal_test_email' => [
                'description' => 'User only: send a test e-mail with the SMTP settings.',
                'input' => self::obj(['to' => self::s('string', 'Address.')], ['to']), 'read' => false,
                'run' => fn (Actor $a, array $i) => PortalAdmin::testEmail($a, $i),
            ],
            'portal_delete_user' => [
                'description' => 'User only: remove a portal user (disabled; their sent sheets stay).',
                'input' => self::obj(['id' => self::s('integer', 'Portal user id.')], ['id']), 'read' => false,
                'run' => fn (Actor $a, array $i) => PortalAdmin::deleteUser($a, $i),
            ],
            'set_document_dependencies' => [
                'description' => 'Documents this one depends on (e.g. a drawing on a calculation). A new version of any of them flags '
                    . 'this one «needs re-check».',
                'input' => self::obj(
                    $fileRef + ['depends_on' => self::s('array', 'File ids.', ['items' => ['type' => 'string']])],
                    ['depends_on']
                ), 'read' => false,
                'run' => fn (Actor $a, array $i) => Insights::setLinks($a, $i),
            ],
            'create_transmittal' => [
                'description' => 'Send documents with a numbered transmittal: logs it on every document (MDR) and sets their status. '
                    . 'Returns a printable page.',
                'input' => self::obj(
                    ['project_id' => $pid, 'file_ids' => self::s('array', 'Documents.', ['items' => ['type' => 'string']]),
                    'to_party' => self::s('string', 'Recipient.'), 'subject' => self::s('string', 'Subject.'),
                    'purpose' => self::s('string', 'Purpose.', ['enum' => array_keys(Transmittals::PURPOSES)]),
                    'note' => self::s('string', 'Note.'), 'number' => self::s('string', 'Number (default TR-<code>-NNN).'),
                    'reply_due' => self::s('string', 'Reply expected by.'),
                    'set_status' => self::s('boolean', 'Set document status from the purpose (default true).'),
                    'portal' => self::s('boolean', 'User only: also issue it on the client portal (e-mails the portal users).')],
                    ['project_id', 'file_ids']
                ), 'read' => false,
                'run' => fn (Actor $a, array $i) => Transmittals::create($a, $i),
            ],
            'list_transmittals' => [
                'description' => 'Transmittals of a project.',
                'input' => self::obj(['project_id' => $pid], ['project_id']), 'read' => true,
                'run' => fn (Actor $a, array $i) => Transmittals::list($a, $i),
            ],
            'save_reply_draft' => [
                'description' => 'Save a draft reply to an incoming letter (the user edits and approves it in the app).',
                'input' => self::obj($fileRef + ['draft' => self::s('string', 'Reply text (Persian, formal).')], ['draft']),
                'read' => false,
                'run' => fn (Actor $a, array $i) => Insights::saveReplyDraft($a, $i),
            ],
            'approve_reply_draft' => [
                'description' => 'User: approve the reply draft (optionally edited text) → an outgoing letter; the incoming letter is closed.',
                'input' => self::obj($fileRef + ['text' => self::s('string', 'Final text (default: the saved draft).')]), 'read' => false,
                'run' => fn (Actor $a, array $i) => Insights::approveReplyDraft($a, $i),
            ],
            'reindex_file_text' => [
                'description' => 'Read the text of files that have none yet (search inside files, diffs). Run until more=false. '
                    . 'recheck ["pdf","dxf"] also re-reads files of those types indexed before (raw PDF bytes, CAD data); pass back '
                    . 'checked_before from the answer on the next calls.',
                'input' => self::obj(['project_id' => $pid, 'limit' => self::s('integer', 'Files per call (default 200).'),
                    'recheck' => ['type' => 'array', 'items' => ['type' => 'string', 'enum' => ['pdf', 'dxf']],
                        'description' => 'File types to read again.'],
                    'checked_before' => self::s('integer', 'From the first recheck answer (ms).')]),
                'read' => false,
                'run' => fn (Actor $a, array $i) => TextIndex::reindex($a, $i),
            ],
            // ---------- insights ----------
            'ask_project' => [
                'description' => 'Ask a question about a project (or all): returns the passages of documents, decisions and tasks that '
                    . 'answer it, with their source (code, revision, version). Answer from them and cite.',
                'input' => self::obj(['question' => self::s('string', 'The question.'), 'project_id' => $pid,
                    'limit' => self::s('integer', 'Max passages (default 12).')], ['question']), 'read' => true,
                'run' => fn (Actor $a, array $i) => Insights::ask($a, $i),
            ],
            'ask_project_ai' => [
                'description' => 'User: hand a question about a project to the default AI as a task (answer arrives as its result).',
                'input' => self::obj(['project_id' => $pid, 'question' => self::s('string', 'The question.')], ['project_id', 'question']),
                'read' => false,
                'run' => fn (Actor $a, array $i) => Insights::askAi($a, $i),
            ],
            'record_commitments' => [
                'description' => 'Record commitments from a letter / minutes: [{text, owed_by: us|them, party?, due_at?}]. '
                    . 'Ours become tasks; the daily report reminds of both.',
                'input' => self::obj(['file_id' => $uuid('Source document.'), 'project_id' => $pid,
                    'items' => self::s('array', 'Commitments.', ['items' => ['type' => 'object']])], ['items']), 'read' => false,
                'run' => fn (Actor $a, array $i) => Insights::recordCommitments($a, $i),
            ],
            'list_commitments' => [
                'description' => 'Commitments of a project (status open (default), done, cancelled or all).',
                'input' => self::obj(['project_id' => $pid, 'status' => self::s('string', 'open, done, cancelled, all.')], ['project_id']),
                'read' => true,
                'run' => fn (Actor $a, array $i) => Insights::listCommitments($a, $i),
            ],
            'update_commitment' => [
                'description' => 'Change a commitment: status (open / done / cancelled), due_at or text.',
                'input' => self::obj(['commitment_id' => $uuid('Commitment.'), 'status' => self::s('string', 'open, done, cancelled.'),
                    'due_at' => self::s('string', 'Due date.'), 'text' => self::s('string', 'Text.')], ['commitment_id']), 'read' => false,
                'run' => fn (Actor $a, array $i) => Insights::updateCommitment($a, $i),
            ],
            'get_forecast' => [
                'description' => 'Delay forecast from the MDL: S-curve (planned vs issued per week) and per discipline the rate and '
                    . 'forecast finish.',
                'input' => self::obj(['project_id' => $pid], ['project_id']), 'read' => true,
                'run' => fn (Actor $a, array $i) => Insights::forecast($a, $i),
            ],
            'flag_conflict' => [
                'description' => 'Two decisions contradict each other: creates a high-priority task for the user.',
                'input' => self::obj(['memory_id' => $uuid('The new decision.'), 'other_memory_id' => $uuid('The earlier decision.'),
                    'note' => self::s('string', 'What contradicts what.')], ['memory_id', 'other_memory_id', 'note']), 'read' => false,
                'run' => fn (Actor $a, array $i) => Insights::flagConflict($a, $i),
            ],
            'read_attachment' => [
                'description' => 'Bytes of a task attachment (voice note, photo, file) as base64, max 8 MB — e.g. to transcribe a voice note.',
                'input' => self::obj(['attachment_id' => $uuid('Attachment.')], ['attachment_id']), 'read' => true,
                'run' => fn (Actor $a, array $i) => Attachments::readBase64($a, $i),
            ],
            // ---------- daily report and bots ----------
            'get_daily_digest' => [
                'description' => 'Today\'s report: letters to answer, overdue / due / stuck tasks, AI work to review, commitments, '
                    . 'late MDL documents, documents to re-check, decision conflicts (all projects or one).',
                'input' => self::obj(['project_id' => $pid]), 'read' => true,
                'run' => fn (Actor $a, array $i) => Digest::build($a, $i),
            ],
            'bot_link_code' => [
                'description' => 'User: a one-time code to send to the Bale / Telegram bot to link this person\'s chat.',
                'input' => self::obj([]), 'read' => false,
                'run' => fn (Actor $a, array $i) => Bot::linkCode($a),
            ],
            'bot_unlink' => [
                'description' => 'User: unlink this person\'s Bale or Telegram chat.',
                'input' => self::obj(['platform' => self::s('string', 'bale or telegram.', ['enum' => Bot::PLATFORMS])], ['platform']),
                'read' => false,
                'run' => fn (Actor $a, array $i) => Bot::unlink($a, $i),
            ],
            'bot_setup' => [
                'description' => 'Owner/admin: register the bot webhook with Bale / Telegram (after saving the token).',
                'input' => self::obj(['platform' => self::s('string', 'bale or telegram.', ['enum' => Bot::PLATFORMS])], ['platform']),
                'read' => false,
                'run' => fn (Actor $a, array $i) => Bot::setup($a, $i),
            ],
            'send_daily_digest_now' => [
                'description' => 'Owner/admin: send today\'s report to all linked bot chats now.',
                'input' => self::obj([]), 'read' => false,
                'run' => function (Actor $a, array $i) {
                    $a->requireAdmin();
                    return ['sent' => Digest::sendAll($a->userId)];
                },
            ],
            'mail_test' => [
                'description' => 'Owner/admin: test the mailbox connection (returns the number of unread e-mails).',
                'input' => self::obj([]), 'read' => true,
                'run' => fn (Actor $a, array $i) => Mail::test($a),
            ],
            'mail_check_now' => [
                'description' => 'Owner/admin: read new e-mails now (each becomes a letter in its project, or an Inbox item).',
                'input' => self::obj([]), 'read' => false,
                'run' => fn (Actor $a, array $i) => Mail::checkNow($a),
            ],
        ];
        // Tools that finish a piece of work also take the tokens spent on it (attributed to its document / task / project).
        foreach (self::USAGE_TOOLS as $name) {
            if (!isset($defs[$name])) {
                continue;
            }
            $props = (array)$defs[$name]['input']['properties'];
            $props['input_tokens'] = self::s('integer', 'Input tokens you used for this work (optional, for cost tracking).');
            $props['output_tokens'] = self::s('integer', 'Output tokens you used for this work (optional).');
            $props['model'] ??= self::s('string', 'Your model, e.g. claude-opus-5-5 (optional).');
            $defs[$name]['input']['properties'] = (object)$props;
        }
        $mp = (array)$defs['list_memories']['input']['properties'];
        $mp['limit'] = self::s('integer', 'Page size, max 500');
        $mp['offset'] = self::s('integer', 'Page offset');
        $defs['list_memories']['input']['properties'] = (object)$mp;
        $defs += Collaboration::tools();
        // 1.7: task-manager tools (server core) and scheduling tools (reminders, recurrence, templates, calendar)
        foreach (['TaskMan\\TaskTools', 'TaskMan\\ScheduleTools', 'TaskMan\\ProposalHub', 'TaskMan\\Contracts', 'TaskMan\\ContractPricing', 'TaskMan\\Finance', 'TaskMan\\DocRequests', 'TaskMan\\DocNumbers', 'TaskMan\\DocRevisions', 'TaskMan\\DocList', 'TaskMan\\MemoryGraphTools', 'TaskMan\\AiEngine', 'TaskMan\\WorkflowV2', 'TaskMan\\DocumentV2Tools', 'TaskMan\\DocRules', 'TaskMan\\ProjectReorganize', 'TaskMan\\DocIdentity', 'TaskMan\\Companies', 'TaskMan\\V22Tools', 'TaskMan\\DesignParadigm', 'TaskMan\\VoiceIntent', 'TaskMan\\WriteBack', 'TaskMan\\ServerUpdate'] as $extra) {
            if (class_exists($extra)) {
                $defs += $extra::tools();
            }
        }
        // 2.1 document identity: upload placement opt-out (people only when paths are enforced), delete with parts
        foreach (['write_file', 'finish_upload', 'upload_from_url'] as $tool) {
            $props = (array)$defs[$tool]['input']['properties'];
            $props['place'] = self::s('string', 'auto (default): the server places the file by the project document rules (get_doc_rules). as_given: keep the path exactly — for people only when the project enforces paths.', ['enum' => ['auto', 'as_given']]);
            $defs[$tool]['input']['properties'] = (object)$props;
        }
        $props = (array)$defs['delete_file']['input']['properties'];
        $props['with_parts'] = self::s('boolean', 'Also delete the parts (native files, sheets) of a document primary file; without it the delete is refused while parts exist.');
        $defs['delete_file']['input']['properties'] = (object)$props;
        foreach (['remember','update_memory'] as $tool) {
            $props = (array)$defs[$tool]['input']['properties'];
            $props += ['state' => self::s('string', 'proposed, confirmed, superseded, disputed'),'base_version' => self::s('integer', 'Required version for edits'),'evidence' => self::s('array', 'Source file/task references', ['items' => ['type' => 'object']]),'supersedes' => self::s('string', 'Memory being replaced')];
            $defs[$tool]['input']['properties'] = (object)$props;
        }
        $jp = (array)$defs['save_agent_job']['input']['properties'];
        $jp['agent_id'] = ['type' => ['integer','null'],'description' => 'Specific AI connection allowed to run this job; null for any permitted connection'];
        $defs['save_agent_job']['input']['properties'] = (object)$jp;
        $props = (array)$defs['save_user']['input']['properties'];
        $props['permissions'] = self::s('object', 'create_project, modules, agents (connection IDs; null all)');
        $defs['save_user']['input']['properties'] = (object)$props;
        foreach ([
            'complete_task' => ['approval_mode' => self::s('string', 'Approval classification', ['enum'=>['user_confirmed','draft_or_review','autonomous']]), 'execution_source' => self::s('string','Execution origin',['enum'=>['interactive','scheduled','autonomous']]), 'confirmation_id'=>self::s('string','One-use human confirmation for this exact output')],
            'record_commitments' => ['version'=>self::s('integer','Exact source file version')],
            'browse_files' => ['sort'=>self::s('string','Sort order',['enum'=>['recent','name','code','size']]),'pinned'=>self::s('boolean','Only pinned files'),'workspace_role'=>self::s('string','Explicit file role',['enum'=>['official','working_draft']]),'ext'=>self::s('string','File extension')],
            'generate_document'=>['standard_version'=>self::s('integer','Exact project standard version')],
            'set_file_info'=>['proposal_id'=>self::s('string','Explicit proposal identity for a canonical PF/PR file',['format'=>'uuid'])],
            'plan_document'=>['proposal_id'=>self::s('string','Explicit proposal identity for a canonical PF/PR file',['format'=>'uuid'])],
            // 2.1 (group B): paging / compact MDL, workspace browsing, parts
            'get_mdl'=>['limit'=>self::s('integer','Rows per page, default 200, max 1000'),'offset'=>self::s('integer','Skip this many rows'),
                'compact'=>self::s('boolean','Small rows (code, title, discipline, type, revision, status, version, path, parts_count, late); default true for AIs')],
            'browse_files'=>['workspace'=>self::s('boolean','Show only the AI workspace / working drafts (by path); they are hidden otherwise')],
            'list_documents'=>['include_parts'=>self::s('boolean','Also list part rows (native files, sheets) of documents')],
        ] as $name=>$props) {
            $defs[$name]['input']['properties']=(object)((array)$defs[$name]['input']['properties']+$props);
        }
        $defs = WriteBack::patch($defs); // 2.3: base_version, damage guard, write-back on finish
        $defs['browse_files']['input']['properties']->view['enum']=['auto','mdl','category','path','daily','monthly','yearly','flat'];
        foreach ($defs as &$definition) {
            if (!$definition['read']) {
                $props = (array)$definition['input']['properties'];
                $props['work_run_id'] = self::s('string', 'Optional explicit run UUID for parallel work');
                $definition['input']['properties'] = (object)$props;
            }
        }
        unset($definition);
        return self::$defs = $defs;
    }

    private const USAGE_TOOLS = ['complete_task', 'write_file', 'set_file_info', 'add_document_comment', 'finish_agent_job',
        'review_task', 'record_revision_summary', 'save_reply_draft', 'record_commitments', 'log_activity', 'create_subtasks',
        'update_task', 'update_project_brief', 'remember', 'flag_conflict'];

    /** Tools that change project settings, delete or hand work to an AI: manager level for members. */
    private const MANAGER_TOOLS = ['set_file_view','run_agent_job_now','update_project', 'delete_task', 'delete_file', 'restore_file', 'set_ai_permission',
        'set_ai_suggestion', 'save_agent_job', 'delete_agent_job', 'set_document_dependencies', 'approve_reply_draft',
        'portal_save_settings', 'portal_publish', 'portal_unpublish', 'portal_decide_upload'];

    public static function call(Actor $a, string $name, array $args): array
    {
        $def = self::all()[$name] ?? null;
        if ($def === null) {
            throw new HttpError(404, "unknown tool: $name");
        }
        if ($a->isAgent() && !$def['read'] && !in_array($name, ['complete_task','finish_agent_job','finish_work_run','checkpoint_work_run','log_activity','report_usage'], true)) {
            WorkRuns::limits($a, false);
        }
        if ($module = Policy::moduleFor($name)) {
            if ($name !== 'list_projects' || !Policy::projectSelector($a)) {
                Policy::module($a, $module);
            }
        }
        if (array_key_exists('_client', $args)) {
            ClientVersion::noteToolArg($args['_client']);
            unset($args['_client']);
        }
        if (!$def['read'] && $a->levels !== null && empty($def['task_access'])) {
            // (task_access tools check per-task rights themselves: assignees, general tasks — 1.7)
            $pid = self::projectOf($a, $args);
            if ($pid !== false) {
                $a->requireLevel($pid, in_array($name, self::MANAGER_TOOLS, true) ? 'manager' : 'editor');
            }
        }
        $execute = function () use ($def, $a, $args, $name) {
            $out = ($def['run'])($a, $args);
            if (!$def['read'] && $a->isAgent()) {
                $runPid = self::projectOf($a, $args);
                if ($runPid === false && !empty($out['project_id'])) {
                    $runPid = $out['project_id'];
                }
                if ($runPid === false && $a->canProject(null)) {
                    $runPid = null;
                }
                if ($runPid !== false && $a->canProject($runPid)) {
                    WorkRuns::record($a, $name, $args, $out, $runPid);
                }
            }
            return $out;
        };
        $atomicTools = ['create_project','update_project','update_project_brief','add_contact','create_task','create_subtasks','update_task','delete_task','assign_project','mark_processed','claim_task','complete_task','review_task','remember','update_memory','forget','log_activity','write_file','set_file_info','lock_file','unlock_file','delete_file','restore_file','save_agent_job','delete_agent_job','run_agent_job_now','finish_agent_job','start_work_run','checkpoint_work_run','finish_work_run','set_file_view','set_ai_permission','set_ai_suggestion','add_document_comment','set_document_comment_status','checkout_document','release_checkout','resolve_quarantine','restore_project_text'];
        $out = in_array($name, $atomicTools, true) ? Atomic::run($a->userId, $execute) : $execute();
        if ($a->isAgent() && is_array($out) && ($out === [] || !array_is_list($out)) && ($wb = WriteBack::notice($a))) {
            $out['writeback_required'] = $wb; // 2.3: every answer reminds an AI of edits it has not saved back
        }
        if ($a->isAgent() && isset(self::AUTO_RECALL[$name]) && is_array($out) && !array_is_list($out)) {
            $out = self::withMemory($a, $name, $args, $out);
        }
        if (!$def['read'] && $name !== 'report_usage' && (isset($args['input_tokens']) || isset($args['output_tokens']))) {
            Usage::fromTool($a, $name, $args, $out);
        } else {
            Usage::estimate($a, $name, $args, $out);
        }
        return $out;
    }

    /** 2.2: tools whose answer carries the memories relevant to the work (AIs use TaskMAN memory without asking). */
    private const AUTO_RECALL = ['get_task' => 1, 'claim_task' => 1, 'get_task_context' => 1, 'create_task' => 1, 'start_work_run' => 1,
        'ask_project' => 1, 'generate_document' => 1, 'plan_document' => 1, 'save_reply_draft' => 1];

    private static function withMemory(Actor $a, string $name, array $args, array $out): array
    {
        $pid = null;
        $text = '';
        $taskId = $args['task_id'] ?? ($out['task_id'] ?? null);
        if (is_string($taskId) && Sync::validId($taskId)) {
            try {
                $t = Tasks::get($a, strtolower($taskId));
                $pid = $t['project_id'];
                $text = $t['title'] . ' ' . mb_substr((string)($t['description'] ?? ''), 0, 1200);
            } catch (\Throwable) {
            }
        }
        if ($text === '') {
            foreach (['title', 'description', 'goal', 'question', 'query', 'subject', 'instructions'] as $k) {
                if (!empty($args[$k]) && is_string($args[$k])) {
                    $text .= ' ' . mb_substr($args[$k], 0, 1200);
                }
            }
            $pid = isset($args['project_id']) && Sync::validId((string)$args['project_id']) ? strtolower((string)$args['project_id']) : null;
        }
        if ($pid !== null && !$a->canProject($pid)) {
            return $out;
        }
        $hints = MemoryEngine::hints($a, $pid, $text);
        if ($hints) {
            $out['related_memories'] = $hints;
            $out['related_memories_note'] = 'TaskMAN memory relevant to this work (ranked; proposed = saved by an AI, not yet confirmed). Use it; recall for more.';
        }
        return $out;
    }

    /** Project a tool call works on (null = Inbox, false = not tied to a project). */
    private static function projectOf(Actor $a, array $args): string|null|false
    {
        $pdo = Db::pdo();
        foreach (['job_id' => 'agent_jobs','run_id' => 'agent_runs','transmittal_id' => 'transmittals','sheet_id' => 'portal_sheets','statement_id' => 'contract_statements','invoice_id' => 'invoices','request_id' => 'doc_requests','receipt_id' => 'receipts','contract_id' => 'contracts'] as $key => $table) {
            if (!empty($args[$key])) {
                $q = $pdo->prepare("SELECT project_id FROM `$table` WHERE id=? AND user_id=?");
                $q->execute([$args[$key],$a->userId]);
                $v = $q->fetchColumn();
                if ($v !== false) {
                    return $v === null ? null : (string)$v;
                }
            }
        }
        if (!empty($args['comment_id'])) {
            $q = $pdo->prepare('SELECT f.project_id FROM file_comments c JOIN files f ON f.id=c.file_id WHERE c.id=? AND f.user_id=?');
            $q->execute([$args['comment_id'],$a->userId]);
            $v = $q->fetchColumn();
            if ($v !== false) {
                return (string)$v;
            }
        }
        foreach (['task_id', 'parent_id'] as $k) {
            if (!empty($args[$k]) && Sync::validId($args[$k])) {
                return Tasks::get($a, strtolower((string)$args[$k]))['project_id'];
            }
        }
        if (!empty($args['file_id']) && Sync::validId($args['file_id'])) {
            $st = $pdo->prepare('SELECT project_id FROM files WHERE id = ? AND user_id = ?');
            $st->execute([strtolower((string)$args['file_id']), $a->userId]);
            $p = $st->fetchColumn();
            return $p === false ? false : (string)$p;
        }
        if (!empty($args['project_id']) && Sync::validId($args['project_id'])) {
            return strtolower((string)$args['project_id']);
        }
        if (!empty($args['memory_id']) && Sync::validId($args['memory_id'])) {
            $st = $pdo->prepare('SELECT project_id FROM memories WHERE id = ? AND user_id = ?');
            $st->execute([strtolower((string)$args['memory_id']), $a->userId]);
            $p = $st->fetchColumn();
            return $p === false ? false : ($p === null ? null : (string)$p);
        }
        if (!empty($args['commitment_id']) && Sync::validId($args['commitment_id'])) {
            $st = $pdo->prepare('SELECT project_id FROM commitments WHERE id = ? AND user_id = ?');
            $st->execute([strtolower((string)$args['commitment_id']), $a->userId]);
            $p = $st->fetchColumn();
            return $p === false ? false : (string)$p;
        }
        return false;
    }

    /**
     * Run a list of operations: [{"tool": "...", "args": {...}}, ...]. Stops at the first error.
     * Used by the web app's "paste AI output" box for models without tool support.
     */
    public static function batch(Actor $a, array $body): array
    {
        $ops = $body['operations'] ?? $body;
        if (!is_array($ops) || !array_is_list($ops)) {
            throw new HttpError(400, 'expected operations list');
        }
        if (count($ops) > 200) {
            throw new HttpError(413, 'at most 200 operations per batch');
        }
        $import = !$a->isAgent() && !empty($body['model']);
        if ($import) {
            $body['_started_at'] = Auth::now();
            $a = ImportedWork::actor($a, $body);
        } elseif ($a->isAgent() && !empty($body['model'])) {
            Ai::recordModel($a, Util::str($body, 'model', 128));
        }
        $results = [];
        $projects = [];
        if ($import && !empty($body['project_id'])) {
            $project = Projects::get($a, Util::id($body, 'project_id'));
            $projects[] = $project['id'];
        }
        foreach ($ops as $n => $op) {
            $tool = is_array($op) ? (string)($op['tool'] ?? '') : '';
            $args = (array)($op['args'] ?? []);
            try {
                $out = self::call($a, $tool, $args);
                $pid = self::projectOf($a, $args);
                if ($pid === false) {
                    $pid = $out['project_id'] ?? false;
                }
                if ($pid !== false) {
                    $projects[] = $pid;
                }
                $results[] = ['tool' => $tool,'ok' => true,'result' => $out];
            } catch (HttpError $e) {
                $results[] = ['tool' => $tool,'ok' => false,'error' => $e->getMessage()];
                if ($import) {
                    ImportedWork::finish($a, $body, $projects, true);
                }
                return ['completed' => $n,'stopped_at' => $n,'results' => $results];
            }
        }
        if ($import) {
            ImportedWork::finish($a, $body, $projects, false);
        }
        return ['completed' => count($results),'results' => $results];
    }
}
