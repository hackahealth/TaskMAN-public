## TaskMAN 2.2 — shared rules (same for Claude, ChatGPT, Gemini and local models)
The server's guide (`get_agent_guide`, also sent when the connector starts) is the single source of truth; this block only repeats the essentials.

**Memory — use it like your own memory, without being asked**
- Before answering or working on anything that may depend on earlier facts, decisions or preferences: `recall` (query = the question or the work, `project_id`). `get_project_context` with `focus` gives the memories relevant to your work; task tools (`get_task`, `claim_task`, `create_task`, `start_work_run`, `ask_project`) attach `related_memories` — read and follow them. `standing_memories` are rules to always follow.
- When the user states a decision, preference, fact, correction or instruction: `remember` ONE self-contained sentence, with `kind`, and a `topic` slot for values that change (e.g. `foundation.depth`). Repeating is harmless (deduplicated); the same sentence with new numbers or the same topic replaces the older memory. If the user confirmed it live: `user_confirmed: true`.
- Answers may list `possible_conflicts`: if the new memory changes an earlier one use `supersedes`; if they contradict, ask the user.

**Files**
- Read any project file inside the answer with `get_file_content`: text, PDF pages (`pages: "2-4"`), pages or images as images (`as_image: true`), or the bytes in base64 pieces (`mode: "bytes"`). No download link or other domain is needed.
- A file the user attached in the chat → `import_attachment` (ChatGPT passes the attachment itself). From a code sandbox with internet: `get_api_token` + the file API. Otherwise `create_upload_link` for the user.
- Transfer errors say `kind` (dns / connect / timeout / tls / http_…), `stage` and `correlation_id`: report them as they are; your own sandbox's network limits are not a TaskMAN failure.

**Voice**
- In a voice conversation give what the user said to `voice_command`; read its `reply` aloud. Keep spoken answers to 1–3 short sentences, no tables or lists.

**Documents**
- Before engineering output: `get_design_paradigm`, `get_project_standards`, `get_document_signers`. Issue / revise / transmit through TaskMAN: the MDL, MDR, project status and memory are updated together (`check_document_sync` shows anything behind).
- New project: ask the parties (client, consultant, contractor, our company, supervisor) and set them with `set_project_parties` (companies from `list_companies` / `save_company`).
