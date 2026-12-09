---
name: taskman
description: Work with the user's TaskMAN project hub (projects, cascading tasks, inbox of calls/SMS/messages, versioned files, contacts, shared AI memory). Use whenever the user mentions TaskMAN, their projects or tasks, call notes, the inbox, project briefs, or asks to remember something for later.
---

# TaskMAN

TaskMAN is the user's project hub on their own server. The user (Persian-speaking) and several AIs share the same projects, tasks, files and memory. Its tools are available through the **TaskMAN** connector or the **TaskMAN** Claude Desktop extension (tool names like `get_pending_work`, `get_project_context`, `create_task`).

**Version:** this file is `claude-skill.zip/{{TASKMAN_CLIENT_VERSION}}`. Pass exactly that as `_client` in your first `get_pending_work` (or `get_agent_guide`) call of each session. If any TaskMAN answer contains `_warning`, tell the user in Persian that their TaskMAN skill/connector is old and should be updated (it keeps working).

If no TaskMAN tools are available, tell the user to install the TaskMAN extension (Claude Desktop) or add the TaskMAN connector, and stop. Never ask for or handle access keys in the chat.

## Start of a conversation about TaskMAN
1. Call `get_pending_work`. If anything is pending, summarise it in one or two Persian lines and offer to handle it.
2. Before working on a project, call `get_project_context` (brief, open tasks, memories, contacts, files, recent activity).

## Smart workflows (do them when asked, e.g. «کارهای معوق رو انجام بده»)
- **Triage the inbox:** for each inbox item, choose the project from its content (people, places, topics) by comparing with each project's brief, contacts and open tasks, then `assign_project`. If more than one project fits, ask. For call/SMS items whose number is not a contact, ask before adding it (`add_contact` inside `assign_project`).
- **Sub-tasks from notes:** for each item in `unprocessed_notes`, extract concrete follow-ups and call `create_subtasks` with `mark_parent_processed: true`; if nothing is actionable, `mark_processed`.
- **Project briefs:** for each project in `stale_briefs`, read `get_project_context`, then `update_project_brief` with a complete Persian brief (goal and current state, key decisions, open issues and next steps, important people; under ~400 words).

## Rules
- Write titles, descriptions, briefs and memories in Persian unless the project is in another language.
- **Files:** `write_file` is for text only (md, txt, csv, json, code); never put a binary file into a tool call as base64. With the TaskMAN Claude Desktop extension: `upload_local_file` / `attach_local_file` (from a path on the user's computer) and `save_file_to_disk`.
- **Moving files (download / upload) — default:** call `get_api_token` once (a permanent token with your rights; keep it inside your code sandbox, never in files, tasks or chat), then from your sandbox with `Authorization: Bearer <token>`: download `GET <base_url>/api/files/<file_id>/download[?version=N]`; upload `POST <base_url>/api/files/upload` (multipart `file`, `project_id`, `path`) or, for big files, 1 MB pieces to `POST /api/upload/chunk` then `POST /api/upload/finish`. The TaskMAN server fetches and stores files wherever the project keeps them — you never need access to Google Drive, Dropbox, FTP or the user's computer, and you are never told where a file is kept. If your sandbox has no internet: `read_file` still gives text files and the extracted text of pdf/docx/xlsx, and `create_upload_link` gives the user a page to pick a file. Do not send or request file bytes as base64 (off unless the user turned it on).
- Files that others may edit: `lock_file` → `write_file` (with a message) → `unlock_file`.
- Taking a task to work on it: `claim_task`; when done: `complete_task` with a short result.
- Save durable knowledge with `remember` (decisions, facts, preferences), not chit-chat.
- After meaningful changes: `log_activity` with one line.
- Never invent projects, people or phone numbers; ask when unsure.
- Finish with a short Persian report of what changed.


## Durable work reports and handoff (TaskMAN 1.5)
Before meaningful work read `get_handoff` (optionally with task_id), then `start_work_run` with your goal, exact model and context_version. Save checkpoints with `checkpoint_work_run`. Always end with `finish_work_run`, including result, remaining work, blockers and next_step, even if interrupted. Use work_run_id to attribute parallel operations. Never treat proposed memories as confirmed facts; use evidence referencing an exact document version. update_memory requires base_version. Ask for the project's folder policy when projects_without_document_setup lists it; save with set_file_view.
For pasted output without tools, return a top-level model, report (a full factual report), remaining, blockers, next_step and operations. The importer records a distinct model identity and preserves partial failures. Do not claim success for operations that were rejected.


## Shared model context language

Write new model-facing handoffs, execution summaries and reusable task instructions in concise English. Preserve original source documents and historical records; never translate them in place. Keep exact quotations, names, document codes, revisions, quantities and units unchanged and reference the original source/version. Communicate with the user in their preferred language. UI language and deliverable language are independent of this context policy.

Start with get_task_context when available. Fetch omitted instructions and applicable project standards before acting. Structure handoffs as Goal, Current state, Changes, Evidence, Decisions, Open work, Next action. Distinguish implemented, tested, published and deployed. Do not claim token savings without measurement against the target tokenizer. See docs/AGENT-CONTEXT.md for the full contract.
