# TaskMAN 2.3: write-back enforced by the server

**خلاصه:** از این نسخه ذخیره‌کردن تغییرات در TaskMAN به رعایت مدل بستگی ندارد. هر مدلی که سندی، خلاصه پروژه یا توضیح پروژه را برای ویرایش برمی‌دارد، باید نسخه کامل اصلاح‌شده را برگرداند یا با دلیل آزادش کند. تا آن موقع پایان کار و تسک رد می‌شود. نوشته‌ای که متن را خراب کند (حذف فاصله‌ها، ازبین‌رفتن ساختار Markdown، «بقیه بدون تغییر»، کدگذاری خراب) پذیرفته نمی‌شود و در قرنطینه برای تصمیم کاربر می‌ماند. خلاصه و توضیح پروژه تاریخچه دارند و برگشت‌پذیرند.

Schema 18, server `2.3.0+17`. Migration runs by itself on the first request (adds `edit_checkouts`, `write_quarantine` and `brief_versions.field`).

## What was seen live
- ChatGPT rewrote a structured Markdown brief (written by Gemini) into one line with the spaces between Persian words removed, and squeezed descriptions, profile notes and run reports the same way (project «اکانتینگ و مدیریت مصرف کاربران - میکروتیک», 2026-11-26).
- Models edited documents in their own chat and reported "fixed" without saving a new version back.

## Server rules (AIs only; people are not restricted)
| Rule | Where |
|---|---|
| `checkout_document` (file / brief / description): holds it, returns the current text and `base_version`, records a write-back owed. `lock_file` by an AI is a checkout too. | `WriteBack::checkout` |
| Every tool answer of an AI with an unsaved checkout carries `writeback_required`. | `Tools::call` |
| `unlock_file` without a new version needs `no_change_reason`. | `FileStore::unlock` |
| `finish_work_run`, `finish_agent_job`, `complete_task` are refused (409) while the AI holds unsaved checkouts in the project, or when the report says a document was changed and the AI saved nothing to the project since it started. `no_writeback_reason` overrides. | `WriteBack::guardFinish` |
| `write_file` over an existing file needs `base_version` (or a checkout); a newer version → 409, none → 428. | `WriteBack::requireBase` |
| Damage guard on the brief, the description and md/txt files: `spaces_removed`, `encoding_broken`, `placeholder` are always refused; `large_deletion`, `structure_lost` pass with `confirm_restructure` + `change_reason`. Refused text goes to quarantine. | `TextGuard` |
| Checkouts that expire unsaved → `writeback_missed` in the activity log and `missed_writebacks` in `get_pending_work`. | `WriteBack::sweep` |

## New tools
`checkout_document`, `release_checkout`, `list_writebacks`, `resolve_quarantine` (people only), `project_text_history` (flags suspect versions), `restore_project_text` (manager).

## After installing
Use `project_text_history` on each project to find the damaged briefs/descriptions (the `suspect` column) and `restore_project_text` to roll them back. Descriptions only have history from 2.3 on: the first change keeps the old text as version "(before 2.3)".
