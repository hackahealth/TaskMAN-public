---
name: taskman
description: Connect to the user's TaskMAN service over its HTTP API to inspect or manage projects, tasks, inbox, files, contacts and shared memory when requested.
---

# TaskMAN (HTTP API)

The service is `{{TASKMAN_URL}}` (the TaskMAN server this skill was downloaded from). Read the bearer token from `token.txt` beside this file (create it from `token.txt.example`; get a key in the TaskMAN app → هوش مصنوعی → کلید جدید). Treat it as a secret: never print it, include it in responses or logs, or commit it.

- Send `X-TaskMAN-Client: local-model-skill.zip/{{TASKMAN_CLIENT_VERSION}}` with every request. If an answer contains `_warning`, tell the user (in Persian) that this skill is old and should be updated from `{{TASKMAN_URL}}/api/integrations` (it keeps working).
- Discover tools and their JSON schemas: `GET /api/tools` with `Authorization: Bearer <token>`.
- Call a tool: `POST /api/tools/{name}` with `Content-Type: application/json` and a JSON body matching its schema. `{name}` is a real tool name from discovery.
- **Binary or large files** (xlsx, docx, pdf, dxf, dwg, images, zip): never send them as base64 in a JSON body. Upload from disk in 1 MB chunks:
  1. `POST /api/upload/chunk` (multipart: `upload_id` = 32 random hex chars, `index` = 0,1,2…, `chunk` = the bytes of that part) for every part (retry a failed part).
  2. `POST /api/upload/finish` JSON `{"upload_id":"…","total":N,"name":"plan.dxf","size":<bytes>,"sha256":"<hex of whole file>","target":"file","project_id":"…","path":"drawings/"}` — or `"target":"attachment","task_id":"…"` to attach it to a task. The server verifies size and SHA-256.
  Download: `GET /api/files/{file_id}/download[?version=N]`; task attachments: `GET /api/attachments/{id}`.
- Several changes at once: `POST /api/batch` with `{"model": "<your name>", "operations": [{"tool": "...", "args": {...}}]}`.

At the start of a TaskMAN session call `get_agent_guide` and `get_pending_work`, follow the guide, and briefly tell the user (in Persian) what is pending. Before working on a project call `get_project_context`.

Smart workflows when asked («کارهای معوق رو انجام بده»): triage the inbox with `assign_project` (ask when unsure, and before adding a phone number as a contact), turn follow-ups in `unprocessed_notes` into sub-tasks with `create_subtasks` + `mark_parent_processed: true`, and rewrite stale briefs with `update_project_brief` (Persian, complete).

Do not invent projects or people. If authentication fails (401), ask the user to update `token.txt`; never show the token.


## Durable work reports and handoff (TaskMAN 1.5)
Before meaningful work read `get_handoff` (optionally with task_id), then `start_work_run` with your goal, exact model and context_version. Save checkpoints with `checkpoint_work_run`. Always end with `finish_work_run`, including result, remaining work, blockers and next_step, even if interrupted. Use work_run_id to attribute parallel operations. Never treat proposed memories as confirmed facts; use evidence referencing an exact document version. update_memory requires base_version. Ask for the project's folder policy when projects_without_document_setup lists it; save with set_file_view.
For pasted output without tools, return a top-level model, report (a full factual report), remaining, blockers, next_step and operations. The importer records a distinct model identity and preserves partial failures. Do not claim success for operations that were rejected.


## Shared model context language

Write new model-facing handoffs, execution summaries and reusable task instructions in concise English. Preserve original source documents and historical records; never translate them in place. Keep exact quotations, names, document codes, revisions, quantities and units unchanged and reference the original source/version. Communicate with the user in their preferred language. UI language and deliverable language are independent of this context policy.

Start with get_task_context when available. Fetch omitted instructions and applicable project standards before acting. Structure handoffs as Goal, Current state, Changes, Evidence, Decisions, Open work, Next action. Distinguish implemented, tested, published and deployed. Do not claim token savings without measurement against the target tokenizer. See docs/AGENT-CONTEXT.md for the full contract.
