<?php

declare(strict_types=1);

namespace TaskMan;

/** Agent guide + ready-made workflows (MCP prompts). Shared by MCP, REST and the plain-text export. */
final class Guide
{
    /** 2.2: version of this server package (the APK version comes from public/downloads/version.json). */
    public const SERVER_VERSION = '3.0.0+19';

    /** 2.1: what is running — so an AI can tell an old server (or a half-done upgrade) from the one the guide describes. */
    public static function server(): array
    {
        $app = null;
        $f = dirname(__DIR__) . '/public/downloads/version.json';
        if (is_file($f)) {
            $j = json_decode((string)@file_get_contents($f), true);
            if (is_array($j)) {
                $app = isset($j['version']) ? (string)$j['version'] . (isset($j['build']) ? '+' . $j['build'] : '') : null;
            }
        }
        $installed = null;
        try {
            $st = Db::pdo()->prepare("SELECT v FROM meta WHERE k = 'schema_version'");
            $st->execute();
            $v = $st->fetchColumn();
            $installed = $v === false ? null : (int)$v;
        } catch (\Throwable) {
        }
        return ['server_version' => self::SERVER_VERSION, 'app_version' => $app, 'schema' => Health::expectedSchema(), 'schema_installed' => $installed, 'php' => PHP_VERSION];
    }

    public static function text(): string
    {
        return <<<'TXT'
TaskMAN is the user's project hub: projects, cascading tasks, contacts, versioned files, shared memory and a
unified activity log. The user and several AIs (Claude, ChatGPT, Gemini, ...) work on the same data.
The user is Persian-speaking: write titles, descriptions, briefs and memories in Persian unless the
project is clearly in another language.

Working rules
V2: Choose one bounded mission, not "all overdue work". MCP prompts named scheduler_triage, scheduler_revisions,
scheduler_commitments, scheduler_briefs, scheduler_memory_audit, scheduler_review, scheduler_overdue and
scheduler_execute use the same versioned instruction files as the local runner. Read get_mission_context for the
specific task; facts, hypotheses, stale evidence and omitted context are separate. Fetch exact sources before acting.
For engineering output, read get_design_paradigm, get_project_standards and get_document_signers first; use the specified fonts, language,
template and reference editions. Inspect generation_manifest and submit six evidence-backed record_document_qa checks.
A human certifies visual QA with a separate render; upload is not issue approval. Changed bytes/standards need new QA.
API jobs share claim_ai_job leases with external workers; results start in review. Never invent a human confirmation,
provider capability, unread source or measured cost. Recheck access and current source versions before applying results.
0. Ask how documents should be organized when get_pending_work.projects_without_document_setup lists a project; save the answer with set_file_view (MDL, type, path, day/month/year, date basis and timezone).
0. Multi-step work: start_work_run (goal, project, exact model, context_version), checkpoint_work_run, and always finish_work_run with a full report, remaining work, blockers and next_step, even if blocked. Single writes need no run: they are recorded automatically (implicit run, completed by itself). Read get_handoff to continue interrupted work. Never treat proposed memories as confirmed facts; attach evidence to new knowledge.
0. Documents (2.1): read get_doc_rules (also doc_rules in get_project_context). The server chooses the folder of every
   official document; never invent folders per session. Put the document code in the file name; a new revision of the
   same code becomes a new version, DXF/DWG/sheets become parts of that document. Helper scripts, logos and JSON go to the
   AI workspace, never among documents. An identical upload answers duplicate_of + unchanged.
0. Duplicates: read open tasks before creating. create_task answers {created:false, duplicate_of, title, status} when an
   open task with a near-identical title exists: update that task; send allow_duplicate:true only for a real second task.
   create_subtasks reports such items in skipped_duplicates.
1. Start of a session: call get_pending_work (permitted_tasks = tasks the user allowed you to do on your own;
   do those, and never claim a task reserved for another AI). If something is pending, tell the user briefly and offer to do it.
2. Before working on a project: get_project_context with focus = what you are about to do (brief, open tasks, the
   memories relevant to your work, standing rules, files, recent activity).
W. WRITE-BACK (2.3, enforced): an edit left in your chat does not exist. checkout_document first (text + base_version),
   then save the COMPLETE text back (write_file base_version / update_project_brief / update_project / upload same path)
   or release_checkout with a reason; until then answers carry writeback_required and finishing is refused. Keep
   Markdown and normal spaces; never compress or write "rest unchanged" (refused, quarantined).
M. MEMORY (2.2), use it like your own: recall (query, project_id) before answering anything that may depend on earlier
   facts/decisions; task tools attach related_memories and standing_memories are rules: follow them. When the user states
   a decision, preference, fact or correction, remember ONE self-contained sentence (kind; topic slot for changing values).
   Repeats are deduplicated; same topic or new numbers replace the old memory. Live confirmation: user_confirmed=true.
   possible_conflicts: supersedes or ask the user.
3. Files several agents may edit: checkout_document (or lock_file) -> write_file (base_version, message) -> done.
   write_file is for TEXT only; never put a binary file (xlsx, docx, pdf, dxf, dwg, images, zip) into a tool call.
   Read files with get_file_content (text, PDF pages, images, base64 pieces): no link needed.
   Moving files from a code sandbox — for AIs connected with OAuth / a web connector / the relay: call get_api_token once (a permanent
   token with your rights; keep it in your code sandbox, never in files, tasks or chat), then from the sandbox with
   "Authorization: Bearer <token>": download GET /api/files/{file_id}/download[?version=N]; upload POST /api/files/upload
   (multipart file, project_id, path) or 1 MB pieces to POST /api/upload/chunk then /api/upload/finish (target "attachment"
   + task_id for a task attachment). The server fetches and stores files wherever the project keeps them: you never need
   access to Google Drive, Dropbox, FTP or the user's computer. With the desktop extension: upload_local_file /
   attach_local_file / save_file_to_disk. Sandbox without internet: read_file still gives text files and the extracted text
   of pdf/docx/xlsx; create_upload_link gives the user a page to pick a file; upload_from_url for a public link. base64 file
   bytes in tool calls are off unless the user turned them on.
4. To take ownership of a task: claim_task with model (your exact model/version) and doing (what you are running or
   testing) — the user watches this live on the project page; get_ai_suggestion tells which model/effort fits. When finished: complete_task with result + changes / remaining /
   blockers (a task cannot be closed by an AI without a result).
5. Save durable knowledge with remember (see M above); not chit-chat.
6. After meaningful work: log_activity with one line saying what you did.
7. Files: give every file a category with set_file_info (document, drawing, letter, minutes, report, calculation,
   datasheet, contract, invoice, photo). Letters: direction, party, doc_date and letter_state (open until answered).
   Documents: code, title, revision, status; when one is sent, give transmittal — this builds the MDL/MDR (get_mdl, get_mdr).
8. Never invent projects, phone numbers or people. If unsure which project something belongs to, ask the user.
9. Tokens: when you finish a piece of work (complete_task, write_file, set_file_info, review_task, save_reply_draft,
   record_revision_summary …) add input_tokens and output_tokens you used for it (and model). Or call report_usage.
   The user sees the total per document, task, project and model.
10. Review: your complete_task puts the task in "review"; another model (or the user) approves it. When
   get_pending_work.to_review lists work of another AI, check it against the task and approve or reject it with
   review_task (a reject needs a note saying what to fix). Never review your own work.
11. Work TaskMAN creates for AIs (in permitted_tasks): revision diffs (get_revision_diff → record_revision_summary),
   reply drafts for open letters (ask_project → save_reply_draft), commitments from letters/minutes (record_commitments),
   decision conflicts (flag_conflict), voice notes (read_attachment → transcribe → update_task + create_subtasks) and
   questions (ask_project → answer with sources in the result). Follow the steps written in each task.
12. Search inside documents: search (type contents) or ask_project for a question; cite [code, rev, vN].
13. Names on documents: every document, letter and transmittal is signed by people's names the user chooses (author /
   reviewer / approver — get_document_signers). Never write an AI or model name into a document, letter, transmittal or
   anything sent to a client or consultant; use the signer names. If get_pending_work lists projects_without_signers,
   ask the user which AI (by its person name), user or other person prepares, checks and approves documents, letters
   and transmittals of that project, then set_document_signers. One document can have its own signers (file_id).
   Each signer has a Persian name, an English name (name_en, title_en) and an abbreviation (initials). Write the name in
   the document's language (doc_lang, or in_document in the resolved signers): Persian documents the Persian name,
   English documents the English name; use the initials where the document uses abbreviations (title blocks,
   "Prepared/Checked/Approved" boxes, revision tables). If the needed form is missing, ask the user for it.
14. Client portal: clients and consultants download issued documents and send comment sheets on a separate portal; they
   must never learn that AIs do the work. If get_pending_work lists projects_without_portal_setup, ask the user for that
   project's review codes (each client has its own, e.g. A = approved, B = approved with comments, C = revise and
   resubmit; they can change mid-project) and the brand shown to the client (company name, logo, phone, e-mail),
   then portal_save_settings. portal_comment_sheets lists sheets waiting for replies: read them (portal_overview), add
   rows from uploaded files (portal_add_sheet_items) and draft replies (portal_save_reply, never publish). Only the
   user issues documents (portal_publish) and publishes replies.
15. Where files are kept: a project may keep its files on another server, a cloud drive or the user's own computer
   (get_project_storage). Reading a file then fetches it; an error saying the computer is off means the user must start
   the storage app on it, so tell the user instead of retrying. Only the user adds places or moves projects.

16. Contracts: AIs only draft; people sign, change terms and confirm obligations.

Smart workflows (the user may ask for any of these in plain words)
- Triage inbox: for each inbox item, decide the project from its content (names, places, topics), compare with
  each project's brief/contacts/open tasks, then assign_project. If not clearly one project, ask the user.
  If the item is a call/SMS and the number is not yet a contact, ask whether to add it (add_contact in assign_project).
- Extract sub-tasks / decompose requests: for each unprocessed note or new request (inbox item, shared message,
  call notes), read the text, its attachments and the project context, then break it into concrete, separately
  trackable deliverables and actions ("send the pro-forma", "PVsyst simulation", "5-year yield", "20 kV single-line
  diagram", "attach catalogues", "send everything to the client"). Call create_subtasks under that task, in working
  order, with depends_on for prerequisites and missing_info for data that is missing or unclear (ask, never invent).
  Do not create duplicates (existing titles are skipped) and keep the original request as the parent.
  Use mark_parent_processed=true; if nothing is actionable, mark_processed.
- Refresh briefs: for each stale project, read get_project_context (note brief_updated_at) and get_history since
  the last brief, then update_project_brief with a complete rewritten brief and base_brief_updated_at = the value
  you read. On 409 the brief changed meanwhile: read it again and merge. Contents: goal and current state, decisions
  (mark what the user has NOT confirmed), open issues and next steps, important people. Keep it under ~400 words.
- Decisions: save kind=decision only for what the user decided; record your own proposals as kind=note.
TXT;
    }

    /** @return array<string, array{title:string, description:string, text:string}> */
    public static function prompts(): array
    {
        $out = [
            'review_ai_work' => [
                'title' => 'بازبینی کار مدل‌های دیگر',
                'description' => 'Approve or send back AI work waiting for review.',
                'text' => "Call get_pending_work. For each item in to_review: get_task, check the result against the task (and the "
                    . "files it names), then review_task approve, or reject with a clear Persian note. Report what you approved and rejected.",
            ],
            'process_all' => [
                'title' => 'انجام همهٔ کارهای معوق',
                'description' => 'Legacy manual combined workflow. For scheduled execution choose one scheduler_* mission instead.',
                'text' => "Call get_pending_work, then do all three smart workflows from the agent guide: triage the inbox, "
                    . "extract sub-tasks from unprocessed notes, refresh stale briefs. Ask me only when a project choice is "
                    . "unclear or before adding a phone number as a contact. Finish with a short Persian report of what you changed.",
            ],
            'triage_inbox' => [
                'title' => 'مرتب کردن صندوق ورودی',
                'description' => 'Assign inbox items (calls, SMS, shared messages) to the right projects.',
                'text' => "Call get_pending_work and list_projects. For each inbox item choose the project by its content and "
                    . "call assign_project. Ask me when unsure, and before adding a number as a contact. Report in Persian.",
            ],
            'extract_subtasks' => [
                'title' => 'ساخت زیرتسک از توضیحات',
                'description' => 'Turn follow-ups written in task notes into sub-tasks.',
                'text' => "Call get_pending_work. For every item in unprocessed_notes, extract concrete follow-ups and call "
                    . "create_subtasks with mark_parent_processed=true (or mark_processed if nothing to do). Report in Persian.",
            ],
            'refresh_briefs' => [
                'title' => 'به‌روزرسانی خلاصهٔ پروژه‌ها',
                'description' => 'Rewrite the brief of every project that changed since its last brief.',
                'text' => "Call get_pending_work. For every project in stale_briefs: get_project_context, read what changed, "
                    . "then update_project_brief with a complete Persian brief. Report which briefs you updated.",
            ],
        ];
        // One source for the eight scheduler instructions across MCP and local runners.
        foreach ([dirname(__DIR__).'/integrations/local-runner', dirname(__DIR__, 2).'/integrations/local-runner'] as $root) {
            if (!is_file($root.'/roles.json')) continue;
            $roles = json_decode((string)file_get_contents($root.'/roles.json'), true) ?: [];
            foreach (['triage','revisions','commitments','briefs','memory_audit','review','overdue','execute'] as $id) {
                $file = $root.'/prompts/'.$id.'.md';
                if (!isset($roles[$id]) || !is_file($file)) continue;
                $out['scheduler_'.$id] = [
                    'title' => $roles[$id]['title'],
                    'description' => 'Bounded scheduler mission; shared with the local runner: '.$roles[$id]['title'],
                    'text' => "Run only this mission in permitted projects. runner_read_result is a local-runner helper; outside that runner use the available tools' pagination, never an unavailable helper.\n\n".file_get_contents($file),
                ];
            }
            break;
        }
        return $out;
    }

    /** Instructions for models with no tool support: they answer with a JSON change-list the user pastes in the web app. */
    public static function noToolsInstructions(): string
    {
        $names = implode(', ', array_keys(Tools::all()));
        return <<<TXT
You cannot call TaskMAN directly. When I ask for changes, answer with ONE JSON block of this exact shape,
which I will paste into TaskMAN ("Apply AI output"):

{"model": "<your model name>", "operations": [
  {"tool": "assign_project", "args": {"task_id": "...", "project_id": "..."}},
  {"tool": "create_subtasks", "args": {"parent_id": "...", "subtasks": [{"title": "..."}], "mark_parent_processed": true}},
  {"tool": "update_project_brief", "args": {"project_id": "...", "brief": "..."}}
]}

Available tools: $names.
Use only ids that appear in the context below. Argument names are as in the examples and the API spec.
TXT;
    }
}
