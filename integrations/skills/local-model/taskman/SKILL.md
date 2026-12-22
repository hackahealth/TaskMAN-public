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

<!-- taskman-core:start (generated from integrations/common/core.md) -->
## TaskMAN 2.3 — shared rules (same for Claude, ChatGPT, Gemini and local models)
The server's guide (`get_agent_guide`, also sent when the connector starts) is the single source of truth; this block only repeats the essentials.

**Memory — use it like your own memory, without being asked**
- Before answering or working on anything that may depend on earlier facts, decisions or preferences: `recall` (query = the question or the work, `project_id`). `get_project_context` with `focus` gives the memories relevant to your work; task tools (`get_task`, `claim_task`, `create_task`, `start_work_run`, `ask_project`) attach `related_memories` — read and follow them. `standing_memories` are rules to always follow.
- When the user states a decision, preference, fact, correction or instruction: `remember` ONE self-contained sentence, with `kind`, and a `topic` slot for values that change (e.g. `foundation.depth`). Repeating is harmless (deduplicated); the same sentence with new numbers or the same topic replaces the older memory. If the user confirmed it live: `user_confirmed: true`.
- Answers may list `possible_conflicts`: if the new memory changes an earlier one use `supersedes`; if they contradict, ask the user.

**Write-back — the server enforces it (2.3)**
- An edit that stays in your chat does not exist for the user or the other AIs. Before you edit a document, the project brief or the description: `checkout_document` (returns the current text and `base_version`).
- Then save the COMPLETE edited version back: `write_file` with `base_version` and a `message`, `update_project_brief` with `base_brief_updated_at`, `update_project` for the description, or the upload API with the same path for binary files. If nothing needed changing: `release_checkout` with a reason.
- Until you do, every answer carries `writeback_required`, and `finish_work_run`, `complete_task` and `unlock_file` are refused. A report saying you changed something while you saved nothing is refused too.
- Keep the Markdown headings, lists and normal spaces between words. Never compress, abbreviate or write "rest unchanged". Damaging writes are refused (422) and kept in quarantine for the user; `project_text_history` / `restore_project_text` roll a damaged brief back.

**Files**
- Read any project file inside the answer with `get_file_content`: text, PDF pages (`pages: "2-4"`), pages or images as images (`as_image: true`), or the bytes in base64 pieces (`mode: "bytes"`). No download link or other domain is needed.
- A file the user attached in the chat → `import_attachment` (ChatGPT passes the attachment itself). From a code sandbox with internet: `get_api_token` + the file API. Otherwise `create_upload_link` for the user.
- Transfer errors say `kind` (dns / connect / timeout / tls / http_…), `stage` and `correlation_id`: report them as they are; your own sandbox's network limits are not a TaskMAN failure.

**Voice**
- In a voice conversation give what the user said to `voice_command`; read its `reply` aloud. Keep spoken answers to 1–3 short sentences, no tables or lists.

**Updating TaskMAN itself**
- Only when the user asks in the conversation: `check_server_update`, tell them the version and main changes, `apply_server_update` with exactly that version, then `check_server_update` again until `current` is the new version. The apps and connector files come with the server.

**Documents**
- Before engineering output: `get_design_paradigm`, `get_project_standards`, `get_document_signers`. Issue / revise / transmit through TaskMAN: the MDL, MDR, project status and memory are updated together (`check_document_sync` shows anything behind).
- New project: ask the parties (client, consultant, contractor, our company, supervisor) and set them with `set_project_parties` (companies from `list_companies` / `save_company`).
<!-- taskman-core:end -->
