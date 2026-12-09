# اتصال هوش مصنوعی‌ها به TaskMAN

همهٔ فایل‌های آماده در خروجی GitHub Actions ← **`TaskMAN-integrations`** هستند.

| هوش مصنوعی | روش | از کجا وصل می‌شود |
|---|---|---|
| **Claude Desktop** | افزونهٔ `taskman.mcpb` + اسکیل `taskman-claude-skill.zip` | از کامپیوتر خودتان ✅ |
| **Gemini CLI** | افزونهٔ `taskman-gemini-cli.zip` (ورود با صفحهٔ TaskMAN) | از کامپیوتر خودتان ✅ |
| **مدل لوکال / ایجنت‌ها / اسکریپت** | اسکیل `taskman-local-skill.zip` یا API مستقیم | از کامپیوتر خودتان ✅ |
| **Gemini وب، claude.ai، ChatGPT** | Connector با ورود OAuth | از سرورهای خارج از ایران — نیاز به **رله** ([RELAY.md](RELAY.md)) |
| **Gemini وب بدون اتصال** | Gem با دستورالعمل `GEM-INSTRUCTIONS.md` + کپی/چسباندن | بدون اتصال |

## Claude Desktop
1. در اپ TaskMAN: هوش مصنوعی ← **کلید جدید** (نام: Claude Desktop، اجازهٔ نوشتن روشن). کلید را کپی کنید.
2. فایل `taskman.mcpb` را دوبار کلیک کنید (یا Claude Desktop ← Settings ← Extensions ← Install Extension) و **Install** را بزنید.
3. آدرس سرور (`https://task.example.com`) و کلید را وارد کنید و افزونه را روشن کنید.
4. اسکیل: Settings ← Capabilities ← Skills ← Upload skill ← فایل `taskman-claude-skill.zip`.
5. در یک گفتگوی جدید بنویسید: «کارهای معوق TaskMAN رو انجام بده».

**فایل‌های حجیم (xlsx، docx، pdf، dxf، dwg، عکس …):** افزونه خودش فایل را از روی دیسک برمی‌دارد و تکه‌تکه (۱ مگابایتی، با کنترل سالم بودن) آپلود می‌کند؛ فایل از متن گفتگو رد نمی‌شود. کافی است به Claude بگویید: «فایل `D:\Projects\villa\plan.dxf` را به پروژهٔ ویلا اضافه کن». پوشه‌هایی که افزونه اجازهٔ دسترسی دارد در تنظیمات افزونه قابل تغییر است (پیش‌فرض: Documents، Desktop، Downloads).

این افزونه روی کامپیوتر شما اجرا می‌شود و مستقیم به سرور وصل می‌شود، پس مشکل دسترسی سرویس‌های خارجی را ندارد. (Connectorهای سفارشی Claude از سرورهای Anthropic وصل می‌شوند؛ خطای شبکه به همین دلیل بود.)

## Gemini CLI
```bash
gemini extensions install taskman-gemini-cli
```
(بعد از Extract کردن `taskman-gemini-cli.zip`، مسیر پوشه را بدهید.) اولین بار دستور `/mcp auth taskman` صفحهٔ ورود TaskMAN را باز می‌کند؛ نام کاربری و رمز را بزنید.

## Gemini وب / claude.ai / ChatGPT (Connector)
این سرویس‌ها از سرورهای خودشان (خارج از ایران) وصل می‌شوند. اگر هاست شما از خارج در دسترس نیست، اول **رله** را بسازید ([RELAY.md](RELAY.md)) و به‌جای `https://task.example.com/mcp` آدرس رله را بدهید (مثلاً `https://taskman-relay.NAME.workers.dev/mcp`).

- **Gemini وب:** Settings ← Connectors / Apps ← Add custom MCP ← آدرس `/mcp`. صفحهٔ ورود TaskMAN باز می‌شود ← نام کاربری و رمز ← «ورود و اجازه».
  اگر Client ID و Secret خواست: اپ TaskMAN ← هوش مصنوعی ← «Client ID و Secret».
- **claude.ai:** Settings ← Connectors ← Add custom connector ← آدرس `/mcp` ← Connect ← صفحهٔ ورود TaskMAN.
- **ChatGPT:** Settings ← Connectors ← Create ← آدرس `/mcp` ← Authentication: OAuth.

هر اتصال در اپ (هوش مصنوعی ← ایجنت‌ها) با نام همان سرویس دیده می‌شود و با «ابطال» قطع می‌شود.

## Gemini وب بدون اتصال (Gem)
1. gemini.google.com ← Gems ← New Gem ← متن `GEM-INSTRUCTIONS.md` را در Instructions بچسبانید.
2. در اپ TaskMAN: هوش مصنوعی ← «کپی متن زمینه» ← در گفتگو با Gem بچسبانید و درخواستتان را بنویسید.
3. JSONی که Gem می‌دهد را در اپ ← «اعمال خروجی AI» بچسبانید.

## مدل لوکال / ایجنت‌ها
`taskman-local-skill.zip` را باز کنید، `token.txt.example` را به `token.txt` تغییر نام دهید و کلید ایجنت را داخلش بگذارید.
- فهرست ابزارها: `GET /api/tools` — اجرای ابزار: `POST /api/tools/{name}` — چند عملیات: `POST /api/batch`
- هدر: `Authorization: Bearer <کلید>`
- MCP مستقیم (Cursor و …): آدرس `https://task.example.com/mcp` با همان هدر.

## اجرای خودکار با LM Studio (Task Scheduler ویندوز)
فایل **`taskman-local-runner.zip`** از همان خروجی. کارهای خودکار را در اپ (هوش مصنوعی ← کارهای خودکار) تعریف کنید؛ اجراکنندهٔ ویندوز هر چند دقیقه کارهای سررسیده را با مدل LM Studio انجام می‌دهد و نتیجه را در اپ ثبت می‌کند. راهنما: `integrations/local-runner/README.md`.

## فهرست ابزارها
`get_agent_guide`, `get_pending_work`, `list_projects`, `get_project_context`, `search`, `get_history`,
`create_project`, `update_project`, `update_project_brief`, `add_contact`,
`list_tasks`, `get_task`, `create_task`, `create_subtasks`, `update_task`, `delete_task`, `assign_project`, `mark_processed`, `claim_task`, `complete_task`,
`remember`, `list_memories`, `update_memory`, `forget`,
`list_files`, `read_file`, `write_file`, `file_history`, `restore_file`, `lock_file`, `unlock_file`, `delete_file`,
`log_activity`
