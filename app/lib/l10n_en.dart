// Interface text in English, keyed by the Persian source text. Keep the keys identical to the strings in the source.
const l10nEn = <String, String>{
  "آخرین بازگشت: {0}": "Last rollback: {0}",
  "آخرین بررسی: {0}": "Last checked: {0}",
  "آخرین به‌روزرسانی: {0} ← {1}": "Last update: {0} → {1}",
  "با به‌روزرسانی سرور، نسخهٔ متناظر اپ از همان سرور یا از گیت‌هاب نصب می‌شود": "When the server is updated, the matching app version is installed from that server or from GitHub",
  "بازگشت": "Roll back",
  "بازگشت به نسخهٔ قبلی": "Roll back to the previous version",
  "بررسی گیت‌هاب ناموفق بود": "Checking GitHub failed",
  "به‌روزرسانی سرور": "Server update",
  "جزئیات و به‌روزرسانی": "Details and update",
  "در حال دریافت از گیت‌هاب… {0}٪": "Downloading from GitHub… {0}%",
  "دریافت از سرور ناموفق بود؛ دریافت از گیت‌هاب…": "Download from the server failed; downloading from GitHub…",
  "سرور به نسخهٔ {0} به‌روز شد": "The server was updated to {0}",
  "ذخیره نشد: {0}": "Not saved: {0}",
  "سرور به‌روز است": "The server is up to date",
  "نصب خودکار نسخه‌های جدید": "Install new versions automatically",
  "نسخهٔ جدید گیت‌هاب با پشتیبان‌گیری نصب می‌شود؛ اگر اجرا نشود نسخهٔ قبلی برمی‌گردد.": "A new GitHub release is installed after a backup; if it does not run, the previous version comes back.",
  "به‌روزرسانی با کانکتور هوش مصنوعی": "Update through an AI connector",
  "هوش مصنوعی متصل به حساب مالک یا مدیر با درخواست شما سرور را به‌روز می‌کند.": "An AI connected with the owner's or an admin's account updates the server when you ask.",
  "به‌روزرسانی در حال اجراست…": "An update is running…",
  "آخرین تلاش برای نصب ناموفق بود": "The last installation attempt failed",
  "فقط مالک یا مدیر فضای کاری‌ای که سرور را نصب کرده می‌تواند آن را به‌روز کند.": "Only the owner or an admin of the workspace that installed the server can update it.",
  "قابلیت‌های جدید و رفع اشکال‌ها": "New features and fixes",
  "منبع: گیت‌هاب {0}": "Source: GitHub {0}",
  "نسخهٔ {0} منتشر شده است (نسخهٔ فعلی سرور: {1}).": "Version {0} has been released (this server runs {1}).",
  "نسخهٔ جدید از گیت‌هاب، فهرست تغییرات و نصب با تأیید شما": "New versions from GitHub, the list of changes, installed only when you confirm",
  "نسخهٔ جدید سرور TaskMAN": "New TaskMAN server version",
  "نسخهٔ جدید: {0}": "New version: {0}",
  "نسخهٔ فعلی سرور: {0}": "Server version: {0}",
  "نسخهٔ قبلی برگردانده شد": "The previous version was restored",
  "کد سرور از آخرین پشتیبان برگردانده شود؟": "Restore the server code from the last backup?",
  "یادداشتی برای این نسخه نیست.": "This version has no release notes.",
  "سرور به نسخهٔ {0} به‌روز شود؟ از کد فعلی پشتیبان گرفته می‌شود و تنظیمات و فایل‌ها دست نمی‌خورند.": "Update the server to {0}? The current code is backed up first; settings and files are not touched.",
  "این سرور نمی‌تواند خودش را به‌روز کند ({0}). بستهٔ TaskMAN-server.zip را از صفحهٔ انتشار دستی نصب کنید.": "This server cannot update itself ({0}). Install TaskMAN-server.zip from the release page by hand.",
  "جستجو محدود است؛ همه فایل‌ها یا متن کامل پرسش بررسی نشده‌اند.": "Search is bounded; not every file or the full query has been checked.",
  "تطابق متن · نسخه {0}: {1}": "Content match · version {0}: {1}",
  "فایل ذخیره شد: {0}": "File saved: {0}",
  "فایل ذخیره شد؛ محتوای یکسان در این مسیرها هم وجود دارد: {0}": "File saved; identical content also exists at: {0}",
  "مشاهده فایل": "View file",
  "عنوان تسک از متن صوت": "Task title from transcript",
  "توضیحات تسک": "Task description",
  "تسک ساخته شد": "Task created",
  "پرسش از پروژه": "Ask the project",
  "پاسخ‌های مستند پروژه": "Project source passages",
  "منبعی برای پاسخ پیدا نشد.": "No source was found to answer this question.",
  "ساخت تسک از متن صوت": "Create task from transcript",
  "منابع و نتیجه کامل اجرا": "Sources and complete job result",
  "ارث‌بری از فضای کاری": "Inherit workspace policy",
  "استخراج تعهدات": "Extract commitments",
  "اعمال نتیجه بررسی‌شده": "Apply reviewed result",
  "افزودن کار به صف": "Queue a job",
  "بازبینی گروهی": "Bulk review",
  "بدون اجرای خودکار": "No automatic execution",
  "برای تحلیل اثر تغییر، یک گره را انتخاب کنید.": "Select a node to inspect change impact.",
  "تحلیل اثر تغییر": "Change impact",
  "ثبت در صف": "Add to queue",
  "حداکثر ۵۰ تسک را برای بازبینی انتخاب کنید.": "Select at most 50 tasks to review.",
  "خلاصه از وضعیت و منابع فعلی پروژه ساخته می‌شود.": "The brief is generated from current project state and sources.",
  "خلاصه ریویژن": "Revision summary",
  "خلاصه پروژه": "Project brief",
  "دستور سفارشی": "Custom instructions",
  "دستور یا توضیح تکمیلی": "Instructions or additional guidance",
  "سند مبنا": "Source document",
  "سیاست پیش‌فرض فضای کاری": "Workspace default policy",
  "سیاست پیش‌فرض پروژه": "Project default policy",
  "علت رد بازبینی": "Reason for rejecting review",
  "فقط مدل محلی": "Local model only",
  "مجوز اختصاصی تسک و محدودیت اتصال همواره رعایت می‌شوند.": "Task-specific permissions and connection restrictions always apply.",
  "مجوز پیش‌فرض هوش مصنوعی": "Default AI permission",
  "ممیزی حافظه": "Memory audit",
  "نام اتصال هوش مصنوعی": "AI connection name",
  "نام اتصال هوش مصنوعی را وارد کنید.": "Enter an AI connection name.",
  "نتیجه بازبینی گروهی": "Bulk review results",
  "نتیجه بررسی‌شده روی داده‌های پروژه اعمال شود؟": "Apply the reviewed result to project data?",
  "نتیجه محدود است؛ همه روابط بررسی نشده‌اند.": "Results are bounded; not every relation was scanned.",
  "نمای تعاملی گراف": "Interactive graph",
  "نوع کار": "Job type",
  "همه اتصال‌های مجاز": "All permitted connections",
  "همه موارد بررسی شدند.": "All selected items were reviewed.",
  "وابستگی ثبت‌شده‌ای پیدا نشد.": "No recorded dependencies were found.",
  "پروژه و ورودی‌های لازم را انتخاب کنید.": "Select a project and all required inputs.",
  "یک اتصال مشخص": "One named connection",
  "پروژه آزمون اتصال": "Project for connection test",
  "اجرای خودکار صف با API": "Run queued jobs automatically using API",
  "در هر نوبت زمان‌بند سرور حداکثر یک کار اجرا می‌شود.": "At most one job runs per server scheduler tick.",
  "اجازه اتصال به شبکه خصوصی": "Allow private network endpoint",
  "تبدیل گفتار به متن": "Speech to text",
  "تأیید رابطه": "Confirm relation",
  "ثبت اختلاف": "Mark disputed",
  "منابع و مفروضات": "Sources and assumptions",
  "هویت و مشخصات سند": "Document identity",
  "فونت‌ها": "Fonts",
  "راست‌به‌چپ و دوزبانگی": "RTL and bilingual text",
  "صفحه‌بندی و سرریز": "Pagination and overflow",
  "بازبینی بصری": "Visual review",
  "برای تأیید بصری، شناسه و نسخه فایل رندر را وارد کنید.": "Enter the rendered file ID and version before passing visual review.",
  "کنترل کیفیت سند": "Document quality assurance",
  "کنترل کیفیت این نسخه تأیید شده است.": "Quality assurance passed for this version.",
  "این نسخه هنوز تأیید کیفیت ندارد.": "This version has not passed quality assurance.",
  "شواهد کنترل‌ها به همین نسخه و محتوای فایل متصل هستند.": "Check evidence is bound to this exact file version and content.",
  "بررسی نشده": "Not checked",
  "قبول": "Pass",
  "شاهد و توضیح بررسی": "Evidence and review notes",
  "شناسه فایل رندر بازبینی‌شده": "Reviewed render file ID",
  "نسخه فایل رندر": "Render file version",
  "ثبت نتیجه کنترل کیفیت": "Save quality review",
  "متن استخراج‌شده را با صوت تطبیق دهید؛ ثبت در تسک پس از تأیید شما انجام می‌شود.": "Compare the transcript with the audio. It is attached to the task after your approval.",
  "درخواست تبدیل صوت": "Request transcription",
  "تأیید متن و ثبت در تسک": "Approve transcript and attach to task",
  "فقط ۱۰۰ کار اخیر بررسی شده است.": "Only the latest 100 jobs were checked.",
  "آخرین تغییر": "Last modified",
  "آدرس پایه API": "API base URL",
  "اتصال API سازگار با OpenAI": "OpenAI-compatible API connection",
  "اتصال برقرار است": "Connection succeeded",
  "اتصالی تعریف نشده است.": "No connections configured.",
  "اتصال‌ها و بودجه": "Connections and budgets",
  "اتصال‌های مدل، بودجه و صف مشترک کارها": "Model connections, budgets and shared job queue",
  "اجازه پردازش داده خصوصی": "Allow processing private data",
  "اجرای یک کار": "Run one job",
  "استانداردهای فنی و ویرایش (هر مورد یک خط)": "Technical standards and editions (one per line)",
  "اسناد رسمی": "Official documents",
  "اعتبار حافظه": "Memory validity",
  "افزودن اتصال": "Add connection",
  "انتقال به اسناد رسمی": "Move to official documents",
  "انتقال به فضای موقت": "Move to temporary workspace",
  "اندازه تیتر": "Heading size",
  "اندازه متن جدول": "Table text size",
  "این فیلد الزامی است.": "This field is required.",
  "بازیابی در محدوده درخواستی کامل است.": "Retrieval is complete within the requested scope.",
  "بعدی": "Next",
  "تبدیل به پروژه": "Convert to project",
  "ترتیب انتخاب": "Routing priority",
  "تست اتصال": "Test connection",
  "حجم": "Size",
  "حداقل یک قابلیت انتخاب کنید.": "Select at least one capability.",
  "حداکثر اجرای هم‌زمان": "Maximum concurrent jobs",
  "حذف‌شده از زمینه": "Omitted from context",
  "در حال مذاکره": "Negotiating",
  "ردشده": "Rejected",
  "روابط مستند": "Evidence-backed relations",
  "زمینه متناسب با مأموریت": "Mission-specific context",
  "زمینه محدود است؛ موارد حذف‌شده را بررسی کنید.": "Context is bounded; review omitted items.",
  "سقف توکن روزانه": "Daily token limit",
  "سنجاق کردن": "Pin",
  "سنجاق‌شده‌ها": "Pinned",
  "شماره پیشنهاد در کل فضای کاری یکتا است؛ پیشنهاد موفق به پروژه مستقل متصل می‌شود.": "Proposal numbers are unique across the workspace; successful proposals link to a separate project.",
  "شناسه مدل": "Model ID",
  "صادرشده": "Issued",
  "صف مشترک کارها": "Shared job queue",
  "عدد معتبر وارد کنید.": "Enter a valid number.",
  "فضای کار موقت": "Temporary workspace",
  "فونت جایگزین مجاز": "Allowed fallback font",
  "فونت فرمول": "Formula font",
  "قبلی": "Previous",
  "مأموریت را بنویسید تا منابع مرتبط بازیابی شوند.": "Describe a mission to retrieve relevant sources.",
  "مأموریت یا پرسش": "Mission or question",
  "مبلغ": "Amount",
  "منقضی": "Expired",
  "موتور API هوش مصنوعی": "AI API engine",
  "موردی یافت نشد.": "No items found.",
  "نام اتصال": "Connection name",
  "نمایه معنایی": "Semantic embeddings",
  "نوع پیشنهاد": "Proposal type",
  "همه فایل‌ها": "All files",
  "واحد پول": "Currency",
  "پردازش متن": "Text processing",
  "پردازش محلی": "Local processing",
  "پروژه مرتبط": "Linked project",
  "پیشنهاد مالی": "Financial proposal",
  "پیشنهاد مالی جدید": "New financial proposal",
  "پیشنهادات مالی": "Financial proposals",
  "پیش‌فاکتور": "Pro forma invoice",
  "کاری در صف نیست": "No queued jobs",
  "کلید API": "API key",
  "کلید API فقط هنگام ذخیره ارسال می‌شود؛ برای حفظ کلید قبلی، فیلد را خالی بگذارید.": "API keys are sent only when saving. Leave blank to keep the existing key.",
  "گراف دانش و اعتبار حافظه": "Knowledge graph and memory validity",
  "۵۰ اجرای اخیر؛ اجرای API می‌تواند هزینه داشته باشد.": "Latest 50 jobs; API execution may incur charges.",
  "\nحجم: {0} — داده‌ها حفظ می‌شوند.":
      "\nSize: {0} — the data is kept.",
  " (محدود به پروژه)":
      " (limited to project)",
  " (همهٔ پروژه‌ها)":
      " (all projects)",
  " (گذشته)":
      " (overdue)",
  " · آخرین اتصال {0}":
      " · last connection {0}",
  " · آخرین اجرا {0}":
      " · last run {0}",
  " · در انتظار انتقال: {0} ({1})":
      " · waiting to move: {0} ({1})",
  " · قفل: {0}":
      " · lock: {0}",
  " · مهلت پاسخ {0}":
      " · reply due {0}",
  " · وضعیت: {0}":
      " · status: {0}",
  " — ایمیل به {0} نفر":
      " — emailed to {0} people",
  " — منتظر تأیید شما":
      " — waiting for your approval",
  "(ربات {0} تنظیم نشده)":
      "({0} bot is not set up)",
  "API (هر مدل/اسکریپت)":
      "API (any model/script)",
  "ChatGPT (GPT Actions ← Import from URL؛ احراز هویت: API Key ← Bearer با کلید بالا)":
      "ChatGPT (GPT Actions → Import from URL; authentication: API Key → Bearer with the key above)",
  "Client ID و Secret (اگر سرویس خواست)":
      "Client ID and Secret (if the service asks)",
  "FTP / FTPS (هاست یا سرور دیگر)":
      "FTP / FTPS (another host or server)",
  "FTP ساده":
      "Plain FTP",
  "JSON نامعتبر: {0}":
      "Invalid JSON: {0}",
  "JSON پیدا نشد":
      "No JSON found",
  "MDL — آخرین وضعیت":
      "MDL — latest status",
  "MDR — تاریخچه":
      "MDR — history",
  "RELAY_SECRET (به‌صورت Secret)":
      "RELAY_SECRET (as a Secret)",
  "Skill / پلاگین":
      "Skill / plugin",
  "UTC یا Asia/Tehran":
      "UTC or Asia/Tehran",
  "WebDAV (Nextcloud، ownCloud، NAS…)":
      "WebDAV (Nextcloud, ownCloud, NAS…)",
  "effort پیش‌فرض":
      "Default effort",
  "{\"model\": \"...\", \"report\": \"گزارش کار\", \"operations\": [...]}":
      "{\"model\": \"...\", \"report\": \"work report\", \"operations\": [...]}",
  "{0}\n{1} · نسخهٔ {2}{3} · {4}":
      "{0}\n{1} · version {2}{3} · {4}",
  "{0} (بدون نام!)":
      "{0} (no name!)",
  "{0} · {1} · نسخه {2}":
      "{0} · {1} · version {2}",
  "{0} · {1} · نسخهٔ {2} · {3} · {4}{5}":
      "{0} · {1} · version {2} · {3} · {4}{5}",
  "{0} · {1} · هر {2} دقیقه{3}":
      "{0} · {1} · every {2} minutes{3}",
  "{0} · برنامه‌ریزی‌شده در MDL، هنوز فایلی ندارد":
      "{0} · planned in the MDL, no file yet",
  "{0} · نسخهٔ {1}":
      "{0} · version {1}",
  "{0} · نسخهٔ {1} · {2}":
      "{0} · version {1} · {2}",
  "{0} آخرین بار گزارش داده روی {1} کار می‌کند.":
      "{0} last reported working on {1}.",
  "{0} ادغام‌شده":
      "{0} merged",
  "{0} بایت":
      "{0} bytes",
  "{0} تخمینی (از متن ردوبدل‌شده؛ حداقل مصرف)":
      "{0} estimated (from exchanged text; minimum use)",
  "{0} تسک باز از {1}":
      "{0} open tasks of {1}",
  "{0} تغییر نیازمند بررسی همگام‌سازی است":
      "{0} changes need a sync review",
  "{0} تماس منتظر توضیحات شماست":
      "{0} calls are waiting for your notes",
  "{0} حذف شود؟":
      "Delete {0}?",
  "{0} در انتظار انتقال":
      "{0} waiting to move",
  "{0} در سرور":
      "{0} on the server",
  "{0} درخواست منتظر":
      "{0} requests waiting",
  "{0} دقیقه پیش":
      "{0} minutes ago",
  "{0} ردیف":
      "{0} rows",
  "{0} روز پیش":
      "{0} days ago",
  "{0} ساعت پیش":
      "{0} hours ago",
  "{0} سند":
      "{0} documents",
  "{0} عملیات انجام شد":
      "{0} operations done",
  "{0} فایل · {1}":
      "{0} files · {1}",
  "{0} فایل دسته‌بندی شد":
      "{0} files categorized",
  "{0} مدرک":
      "{0} documents",
  "{0} منتقل شده":
      "{0} moved",
  "{0} مورد جدید ثبت شد":
      "{0} new items saved",
  "{0} نسخه ({1})":
      "{0} versions ({1})",
  "{0} نسخه در حال برگشت به سرور":
      "{0} versions returning to the server",
  "{0} نسخه در صف انتقال":
      "{0} versions queued to move",
  "{0} ویس/فایل منتظر اتصال برای ارسال":
      "{0} voice notes/files waiting for a connection to send",
  "{0} پروژه":
      "{0} projects",
  "{0} کامنت‌شیت منتظر پاسخ":
      "{0} comment sheets waiting for a reply",
  "{0} کپی موقت روی سرور":
      "{0} temporary copies on the server",
  "{0} — {1} از {2}":
      "{0} — {1} of {2}",
  "{0} — هنوز نامی ندارد":
      "{0} — no name yet",
  "{0}/api/openapi.json?profile=gpt&token=<یک کلید فقط‌خواندنی>":
      "{0}/api/openapi.json?profile=gpt&token=<a read-only key>",
  "{0}٪":
      "{0}%",
  "«{0}» حذف شود؟":
      "Delete \"{0}\"?",
  "«هیچ‌کس» برای این سند = برگشت به پیش‌فرض پروژه.":
      "\"Nobody\" for this document = back to the project default.",
  "، ":
      ", ",
  "آخرین":
      "Latest",
  "آخرین اجرا {0}: {1}{2}":
      "Last run {0}: {1}{2}",
  "آخرین ارسال":
      "Last issue",
  "آخرین استفاده: {0}":
      "Last used: {0}",
  "آخرین بارگذاری: نسخهٔ {0}":
      "Latest upload: version {0}",
  "آخرین بررسی: {0} — {1}":
      "Last check: {0} — {1}",
  "آخرین به‌روزرسانی: {0} · {1}":
      "Last update: {0} · {1}",
  "آخرین رویداد":
      "Last event",
  "آخرین فعالیت: {0}":
      "Last activity: {0}",
  "آخرین نسخهٔ این سند در درگاه کارفرما منتشر و به کاربران درگاه ایمیل شود؟":
      "Publish the latest version of this document in the client portal and email the portal users?",
  "آخرین نسخه‌ها":
      "Latest versions",
  "آخرین همگام‌سازی: {0}":
      "Last sync: {0}",
  "آخرین ورود {0}":
      "Last sign-in {0}",
  "آخرین کارهای هوش مصنوعی در این پروژه":
      "Latest AI work in this project",
  "آدرس":
      "Address",
  "آدرس Cron":
      "Cron address",
  "آدرس درگاه، سرور ایمیل (SMTP) و سامانه پیامک":
      "Portal address, email server (SMTP) and SMS service",
  "آدرس رله (اختیاری)":
      "Relay address (optional)",
  "آدرس سرور":
      "Server address",
  "آدرس سرور TaskMAN خود را وارد کنید (مثلاً https://task.example.com)":
      "Enter the address of your TaskMAN server (e.g. https://task.example.com)",
  "آدرس پایه embedding (سازگار با OpenAI)":
      "Embedding base URL (OpenAI-compatible)",
  "آزمایش":
      "Test",
  "آزمایش اتصال":
      "Test connection",
  "آزموده نشده":
      "Not tested",
  "آماده":
      "Ready",
  "آپلود":
      "Upload",
  "آپلود {0} از {1}: {2}":
      "Uploading {0} of {1}: {2}",
  "آپلود {0} فایل":
      "Upload {0} files",
  "آپلود فایل (چندتایی)":
      "Upload files (multiple)",
  "آپلود نشد: {0}":
      "Upload failed: {0}",
  "ابتدا وارد حساب شوید":
      "Sign in first",
  "ابری":
      "Cloud",
  "ابزار":
      "Tools",
  "ابطال":
      "Revoke",
  "اتصال برقرار است — ایمیل خوانده‌نشده: {0}":
      "Connected — unread emails: {0}",
  "اتصال بله / تلگرام":
      "Bale / Telegram link",
  "اتصال به حساب":
      "Link to account",
  "اتصال به ربات بله / تلگرام":
      "Link to the Bale / Telegram bot",
  "اتصال به سرور ممکن نشد":
      "Could not connect to the server",
  "اتصال رایانه":
      "Computer connection",
  "اتصال فایل به ردیف MDL":
      "Link file to an MDL row",
  "اتصال قطع شد؛ دوباره امتحان کنید":
      "Connection lost; try again",
  "اتصال مدل اجراکننده":
      "Runner model connection",
  "اتصال نسخه‌های وب (Gemini، claude.ai، ChatGPT)":
      "Connecting web versions (Gemini, claude.ai, ChatGPT)",
  "اتصال هوش مصنوعی":
      "AI connection",
  "اثر روی سند":
      "Effect on the document",
  "اثر روی سند: {0}":
      "Effect on the document: {0}",
  "اجازه ساخت پروژه":
      "May create projects",
  "اجازهٔ میکروفون داده نشد":
      "Microphone permission was not granted",
  "اجازهٔ نصب برنامه داده نشد (تنظیمات ← نصب برنامه‌های ناشناس برای TaskMAN).":
      "Permission to install apps was not granted (Settings → Install unknown apps for TaskMAN).",
  "اجازهٔ نوشتن":
      "Write permission",
  "اجرا در اولین فرصت":
      "Run at the first opportunity",
  "اجرا هنوز گزارش نهایی ندارد.":
      "The run has no final report yet.",
  "اجرای بعدی: {0}":
      "Next run: {0}",
  "اجرای کار خودکار":
      "Automatic job run",
  "ادغام با نسخه سرور":
      "Merge with the server version",
  "ادغام تغییر محلی با نسخه سرور":
      "Merge the local change with the server version",
  "ادغام ممکن نشد: {0}":
      "Merge failed: {0}",
  "ادمین (همهٔ پروژه‌ها و تنظیمات)":
      "Admin (all projects and settings)",
  "ادمین به همهٔ پروژه‌ها دسترسی کامل دارد.":
      "An admin has full access to all projects.",
  "ارزیابی نشده":
      "Not evaluated",
  "ارسال":
      "Send",
  "ارسال (ترنسمیتال)":
      "Issue (transmittal)",
  "ارسال خودکار هر روز":
      "Send automatically every day",
  "ارسال شد":
      "Sent",
  "ارسال همین حالا":
      "Send now",
  "ارسال‌شده":
      "Issued",
  "ارسال‌شده: {0} ({1})":
      "Issued: {0} ({1})",
  "ارقام":
      "Digits",
  "از {0}":
      "From {0}",
  "از آخرین حضور شما":
      "Since your last visit",
  "از حساب خارج شوید؟ همهٔ داده‌های ذخیره‌شده روی این دستگاه پاک می‌شود.":
      "Sign out? All data stored on this device will be erased.",
  "از طریق: {0}":
      "Via: {0}",
  "از: ":
      "From: ",
  "استاندارد اسناد پروژه":
      "Project document standard",
  "استاندارد نسخهٔ {0}":
      "Standard version {0}",
  "استاندارد، صدور و ساخت سند":
      "Standard, issue and document generation",
  "استثنا: {0}":
      "Exception: {0}",
  "استخراج زیرتسک از یادداشت‌ها":
      "Extract subtasks from notes",
  "استدلال":
      "Reasoning",
  "اسناد پروژه چگونه پوشه‌بندی شوند؟":
      "How should the project documents be organized into folders?",
  "اصلاح و ارسال مجدد":
      "Revise and resubmit",
  "اصلی":
      "Main",
  "اطلاعات OAuth (فقط همین یک بار)":
      "OAuth details (shown only this once)",
  "اعلانی که توضیحات تماس را می‌خواهد":
      "Notification asking for call notes",
  "اعمال":
      "Apply",
  "اعمال خروجی AI":
      "Apply AI output",
  "افراد":
      "People",
  "افزودن":
      "Add",
  "افزودن شماره":
      "Add number",
  "افزودن شماره به پروژه":
      "Add number to project",
  "افزودن محل":
      "Add place",
  "افزودن محل جدید…":
      "Add a new place…",
  "افزودن مخاطب":
      "Add contact",
  "افزودن مدرک برنامه‌ریزی‌شده به MDL":
      "Add a planned document to the MDL",
  "افزودن کد":
      "Add code",
  "افزونه‌ها و اسکیل‌ها (با آدرس همین سرور)":
      "Plugins and skills (with this server's address)",
  "اقتصادی":
      "Economic",
  "الان هوش مصنوعی چه می‌کند؟":
      "What is the AI doing right now?",
  "الگوی شمارهٔ نامه":
      "Letter number pattern",
  "امضاکنندگان":
      "Signers",
  "امضاکنندگان اسناد":
      "Document signers",
  "امضاکنندگان اسناد (تهیه، کنترل، تأیید)":
      "Document signers (prepared, checked, approved)",
  "امضاکنندگان این سند":
      "Signers of this document",
  "امضاکنندگان — {0}":
      "Signers — {0}",
  "امنیت":
      "Security",
  "انتخاب برای ترنسمیتال ({0})":
      "Select for transmittal ({0})",
  "انتخاب لوگو":
      "Choose logo",
  "انتخاب پروژه":
      "Choose project",
  "انتشار":
      "Publish",
  "انتشار {0} مدرک":
      "Publish {0} documents",
  "انتشار در درگاه":
      "Publish in portal",
  "انتشار در درگاه کارفرما":
      "Publish in the client portal",
  "انتشار دوباره":
      "Publish again",
  "انتشار مدارک":
      "Publish documents",
  "انتشار پاسخ":
      "Publish reply",
  "انتقال انجام شد":
      "Move done",
  "انتقال به پروژه":
      "Move to project",
  "انتقال به پروژهٔ دیگر":
      "Move to another project",
  "انتقال تسک":
      "Move task",
  "انتقال فایل با base64 در ابزارها":
      "File transfer as base64 in tools",
  "انتقال همین حالا":
      "Move now",
  "انجام شد":
      "Done",
  "انجام شده":
      "Done",
  "انجام نشده":
      "Not done",
  "انجام‌شده":
      "Done",
  "انجام‌شده: {0}":
      "Done: {0}",
  "اندازهٔ صفحه":
      "Page size",
  "اندازهٔ فونت":
      "Font size",
  "اندازهٔ کپی موقت":
      "Temporary copy size",
  "اندازهٔ کپی موقت روی سرور (مگابایت)":
      "Size of temporary copies on the server (MB)",
  "انصراف":
      "Cancel",
  "انواع کار":
      "Work types",
  "انگلیسی":
      "English",
  "اول تصویر لوگو را در فایل‌های پروژه بارگذاری کنید (PNG یا JPG).":
      "First upload the logo image to the project files (PNG or JPG).",
  "اول مراحل صدور را در استاندارد اسناد پروژه تعریف کنید.":
      "First define the issue stages in the project document standard.",
  "اولویت بالا":
      "High priority",
  "اولویت عادی":
      "Normal priority",
  "اولویت کم":
      "Low priority",
  "اولین ارسال":
      "First issue",
  "اگر سرویس اتصال برقرار نکرد (سرور داخل ایران از خارج در دسترس نیست)، از «رله» استفاده کنید و به‌جای آدرس بالا، آدرس رله + /mcp را بدهید.":
      "If the service cannot connect (a server inside Iran is not reachable from abroad), use the \"relay\" and give the relay address + /mcp instead of the address above.",
  "اگر یکی از آن‌ها نسخهٔ جدید بگیرد، این سند «نیاز به بازنگری» می‌شود.":
      "If one of them gets a new version, this document becomes \"needs review\".",
  "ایجنت‌ها و کلیدها":
      "Agents and keys",
  "ایمیل":
      "Email",
  "ایمیل (SMTP) هنوز تنظیم نشده: کد ورود، دعوت‌نامه و خبر انتشار مدارک ایمیل نمی‌شود (تنظیمات ← درگاه و ایمیل).":
      "Email (SMTP) is not set up yet: sign-in codes, invitations and document publication notices are not emailed (Settings → Portal and email).",
  "ایمیل (نام کاربری)":
      "Email (username)",
  "ایمیل آزمایشی":
      "Test email",
  "ایمیل آزمایشی به":
      "Send test email to",
  "ایمیل خروجی (SMTP)":
      "Outgoing email (SMTP)",
  "ایمیل فرستاده شد":
      "Email sent",
  "ایمیل فرستنده":
      "Sender email",
  "ایمیل → نامه":
      "Email → letter",
  "این تغییرات ارسال نشده‌اند و نسخه محلی نگهداری شده است. ابتدا نسخه محلی را ذخیره کنید؛ سپس می‌توانید نسخه سرور را دریافت کنید.":
      "These changes were not sent and the local version was kept. Save the local version first; then you can fetch the server version.",
  "این حافظه حذف شود؟":
      "Delete this memory?",
  "این ریویژن از درگاه برداشته شود؟":
      "Remove this revision from the portal?",
  "این سند بر مبنای این مدارک است":
      "This document is based on these documents",
  "این شماره در پروژهٔ «{0}» هم ثبت است.":
      "This number is also registered in project \"{0}\".",
  "این فقط پیشنهاد است؛ چیزی واگذار یا خرج نمی‌شود.":
      "This is only a suggestion; nothing is assigned or spent.",
  "این مدرک برنامه‌ریزی شده ولی هنوز فایلی ندارد. وقتی به یک فایل همین کد داخلی داده شود، این ردیف و تاریخچه‌اش به آن فایل منتقل می‌شود.":
      "This document is planned but has no file yet. When a file is given the same internal code, this row and its history move to that file.",
  "این مدرک هنوز فایلی ندارد":
      "This document has no file yet",
  "این مدل از فهرست حذف شود؟":
      "Remove this model from the list?",
  "این نام به جای نام مدل روی اسناد، نامه‌ها و ترنسمیتال‌ها می‌آید.":
      "This name appears on documents, letters and transmittals instead of the model name.",
  "این پیام را به ربات بفرستید:\nبله: {0}\nتلگرام: {1}":
      "Send this message to the bot:\nBale: {0}\nTelegram: {1}",
  "این پیوند را برای کاربر بفرستید:":
      "Send this link to the user:",
  "این کارها را «اجراکنندهٔ ویندوز» با مدل LM Studio روی کامپیوتر شما در زمان‌های تعیین‌شده انجام می‌دهد (integrations/local-runner). نتیجهٔ هر اجرا اینجا و در هیستوری پروژه ثبت می‌شود.":
      "These jobs are run by the \"Windows runner\" with an LM Studio model on your computer at the set times (integrations/local-runner). The result of each run is recorded here and in the project history.",
  "این کلید باطل شود؟":
      "Revoke this key?",
  "باز":
      "Open",
  "باز (نیاز به اقدام/پاسخ)":
      "Open (needs action/reply)",
  "باز کردن قفل":
      "Unlock",
  "باز کردن مدرک":
      "Open document",
  "باز کردن نامه":
      "Reopen letter",
  "باز{0}":
      "Open{0}",
  "بازبین (کامنت و کد)":
      "Reviewer (comments and code)",
  "بازبینی و تأیید":
      "Review and approval",
  "بازیابی پشتیبان در پروژه جدید":
      "Restore a backup into a new project",
  "بازیابی کدام نسخه؟":
      "Restore which version?",
  "باطل شده":
      "Revoked",
  "باقی‌مانده":
      "Remaining",
  "باکت":
      "Bucket",
  "بایگانی":
      "Archive",
  "بخش‌ها":
      "Sections",
  "بخش‌ها (خطی که با # شروع شود عنوان بخش است)":
      "Sections (a line starting with # is a section heading)",
  "بدنهٔ POST (اختیاری؛ JSON یا فرم با {to} و {text})":
      "POST body (optional; JSON or form with {to} and {text})",
  "بدون توضیح":
      "No description",
  "بدون دسترسی":
      "No access",
  "بدون دیسیپلین":
      "No discipline",
  "بدون رمزنگاری":
      "No encryption",
  "بدون سند":
      "No document",
  "بدون لوگو":
      "No logo",
  "بدون وضعیت":
      "No status",
  "بدون پروژه":
      "No project",
  "بدون پروژه (صندوق ورودی)":
      "No project (Inbox)",
  "بدون پروژه: {0} · توضیحات پردازش‌نشده: {1} · خلاصهٔ قدیمی: {2}\nاز هر مدل متصل بخواهید: «کارهای معوق TaskMAN رو انجام بده»":
      "No project: {0} · unprocessed notes: {1} · stale briefs: {2}\nAsk any connected model: \"Do the pending TaskMAN work\"",
  "بر اساس MDL":
      "By MDL",
  "برآورد توکن: ورودی {0} · خروجی {1}":
      "Token estimate: input {0} · output {1}",
  "برای «{0}» تعیین کنید چه کسی (کدام مدل با نامی که داده‌اید، خودتان یا شخص دیگری) اسناد، نامه‌ها و ترنسمیتال‌ها را تهیه، کنترل و تأیید می‌کند؟":
      "For \"{0}\", set who (which model by the name you gave it, yourself or someone else) prepares, checks and approves documents, letters and transmittals.",
  "برای اسناد انگلیسی و اسنادی که نام را مخفف می‌نویسند:":
      "For English documents and documents that write the name abbreviated:",
  "برای اصلاح برگشت":
      "Returned for correction",
  "برای اصلاح برگشت{0}":
      "Returned for correction{0}",
  "برای این بخش ابتدا در تنظیمات وارد حساب شوید.":
      "Sign in from Settings first to use this section.",
  "برای این پروژه تعیین نشده چه کسی اسناد را تهیه، کنترل و تأیید می‌کند":
      "It is not set who prepares, checks and approves documents for this project",
  "برای هر نوع کار، مدل پیش‌فرض را انتخاب کنید. «خودکار» یعنی آن مدل بدون اجازهٔ جداگانه کار را برمی‌دارد. هر جا خودتان برای تسکی مدل یا اجازه تعیین کرده باشید، همان اجرا می‌شود و این قانون روی آن اثر ندارد.":
      "Choose the default model for each type of work. \"Automatic\" means that model takes the work without separate permission. Wherever you set a model or permission for a task yourself, that applies and this rule does not affect it.",
  "برای ویرایش خلاصه اتصال به سرور لازم است: {0}":
      "A server connection is needed to edit the brief: {0}",
  "برای کد ورود، دعوت‌نامه، خبر انتشار مدارک و پاسخ کامنت‌ها. اطلاعات را از بخش ایمیل کنترل پنل هاست بردارید (مثلاً mail.example.com، پورت 465 با SSL یا 587 با TLS).":
      "For sign-in codes, invitations, document publication notices and comment replies. Take the details from the email section of your hosting control panel (e.g. mail.example.com, port 465 with SSL or 587 with TLS).",
  "برداشتن از درگاه":
      "Remove from portal",
  "برداشتن تسک":
      "Claim task",
  "برداشته شده":
      "Withdrawn",
  "بررسی":
      "Review",
  "بررسی تغییرات ارسال‌نشده":
      "Review unsent changes",
  "بررسی قیمت: {0}":
      "Price checked: {0}",
  "بررسی نسخهٔ جدید برنامه":
      "Check for a new app version",
  "بررسی همین حالا":
      "Check now",
  "برنامه":
      "Plan",
  "برنامه به‌روز است":
      "The app is up to date",
  "برنامهٔ ارسال":
      "Issue plan",
  "برنامه‌ریزی":
      "Planning",
  "برنامه‌ریزی‌شده":
      "Planned",
  "برند روی درگاه و ترنسمیتال‌ها":
      "Branding on the portal and transmittals",
  "برگشت برای اصلاح":
      "Return for correction",
  "برگشت به خودکار":
      "Back to automatic",
  "برگشتی: {0}":
      "Returned: {0}",
  "بستن":
      "Close",
  "بستن نامه (پاسخ داده شد)":
      "Close letter (answered)",
  "بسته":
      "Closed",
  "بعد از اتصال: /report گزارش امروز، /tasks تسک‌های من، /ask سؤال از اسناد؛ هر متن یا ویس هم تسک می‌شود (با #کد_پروژه در پروژهٔ مربوط).":
      "After linking: /report today's report, /tasks my tasks, /ask a question about documents; any text or voice note also becomes a task (with #project_code in that project).",
  "بعد از اجازهٔ دسترسی در مرورگر، «آزمایش» را بزنید":
      "After allowing access in the browser, press \"Test\"",
  "بعد از ذخیره یک کد اتصال می‌گیرید. برنامهٔ TaskMAN-Storage را روی رایانه اجرا کنید و نشانی سرور، کد و پوشهٔ ذخیره را وارد کنید. تا وقتی برنامه روشن است فایل‌های پروژه‌هایی که این محل را دارند روی آن رایانه ذخیره می‌شوند.":
      "After saving you get a pairing code. Run the TaskMAN-Storage program on the computer and enter the server address, the code and the storage folder. While the program is running, files of the projects that use this place are stored on that computer.",
  "بعد از همگام‌سازی نمایش داده می‌شود.":
      "Shown after sync.",
  "بعداً":
      "Later",
  "بله":
      "Yes",
  "بله ✓":
      "Bale ✓",
  "بله، منتقل شود":
      "Yes, move it",
  "به {0}":
      "To {0}",
  "به ایمیل کاربر فرستاده شد. می‌توانید خودتان هم بفرستید:":
      "Sent to the user's email. You can also send it yourself:",
  "به تفکیک دیسیپلین":
      "By discipline",
  "به تفکیک مدل":
      "By model",
  "به تفکیک هوش مصنوعی":
      "By AI",
  "به: ":
      "To: ",
  "به‌روز کردن":
      "Update",
  "به‌روزرسانی":
      "Update",
  "به‌روزرسانی خلاصه":
      "Brief update",
  "به‌روزرسانی خلاصهٔ پروژه‌ها":
      "Update project briefs",
  "به‌روزرسانی ناموفق: {0}":
      "Update failed: {0}",
  "به‌روزرسانی ناموفق: {0} {1}":
      "Update failed: {0} {1}",
  "به‌روزرسانی نمایه معنایی اسناد":
      "Update the semantic index of documents",
  "به‌روزرسانی هر ۳۰ ثانیه":
      "Refreshes every 30 seconds",
  "بودجه‌ها بر اساس مصرف ثبت‌شده یا تخمینی هستند؛ این اعداد صورت‌حساب تأییدشده ارائه‌دهنده نیستند.":
      "Budgets are based on recorded or estimated use; these numbers are not a confirmed provider invoice.",
  "بپذیر":
      "Accept",
  "بپذیر و این پسوند مجاز شود":
      "Accept and allow this extension",
  "بپرس از {0}":
      "Ask {0}",
  "بپرس از اسناد":
      "Ask the documents",
  "بپرس از پروژه":
      "Ask the project",
  "بیشتر":
      "More",
  "بیشترین: {0}":
      "Most: {0}",
  "بیننده (فقط دانلود)":
      "Viewer (download only)",
  "تأیید":
      "Approve",
  "تأیید با اعمال نظرات":
      "Approved with comments",
  "تأیید دانسته":
      "Confirm knowledge",
  "تأیید شد":
      "Approved",
  "تأیید شده":
      "Approved",
  "تأیید صدور — یادداشت (اختیاری)":
      "Approve issue — note (optional)",
  "تأیید و بستن":
      "Approve and close",
  "تأیید و ثبت نامهٔ صادره":
      "Approve and register the outgoing letter",
  "تأیید: {0}":
      "Approved: {0}",
  "تأییدکننده":
      "Approver",
  "تأییدکننده (کامنت و کد)":
      "Approver (comments and code)",
  "تأیید‌شده":
      "Approved",
  "تا {0}{1}":
      "Until {0}{1}",
  "تاریخ":
      "Date",
  "تاریخ بارگذاری":
      "Upload date",
  "تاریخ بررسی قیمت (YYYY-MM-DD)":
      "Price check date (YYYY-MM-DD)",
  "تاریخ برنامه‌ای ارسال":
      "Planned issue date",
  "تاریخ برنامه‌ای ارسال (MDL)":
      "Planned issue date (MDL)",
  "تاریخ خود سند":
      "The document's own date",
  "تاریخ نامه":
      "Letter date",
  "تاریخچه ({0})":
      "History ({0})",
  "تاریخچه تماس‌ها":
      "Call history",
  "تاریخچه کامل":
      "Full history",
  "تاریخچه، ریویژن‌ها و کامنت‌ها":
      "History, revisions and comments",
  "تاریخچهٔ تماس‌ها و توضیحات":
      "Call history and notes",
  "تازه‌سازی":
      "Refresh",
  "تازه‌سازی پیش‌نمایش":
      "Refresh preview",
  "تحویل کار و گزارش مدل‌ها":
      "Handoffs and model reports",
  "تخمینی: {0} / {1}":
      "Estimated: {0} / {1}",
  "ترجیح":
      "Preference",
  "ترنسمیتال":
      "Transmittal",
  "ترنسمیتال {0} ساخته شد":
      "Transmittal {0} created",
  "ترنسمیتال {0} ساخته شد؛ درگاه: {1}":
      "Transmittal {0} created; portal: {1}",
  "ترنسمیتال {0} ساخته و در درگاه منتشر شد ({1} ایمیل)":
      "Transmittal {0} created and published in the portal ({1} emails)",
  "ترنسمیتال {0} مدرک":
      "Transmittal of {0} documents",
  "ترنسمیتال {0} و مدارکش در درگاه منتشر و به کارفرما ایمیل شود؟":
      "Publish transmittal {0} and its documents in the portal and email the client?",
  "ترنسمیتال‌ها":
      "Transmittals",
  "تسک «{0}» و همهٔ زیرتسک‌هایش حذف شود؟":
      "Delete task \"{0}\" and all its subtasks?",
  "تسک باز":
      "Open tasks",
  "تسک ثبت شد ولی فایل‌ها آپلود نشدند (اتصال به سرور)":
      "The task was saved but the files were not uploaded (server connection)",
  "تسک جدید":
      "New task",
  "تسک جدید در {0}":
      "New task in {0}",
  "تسک سریع (بدون پروژه)":
      "Quick task (no project)",
  "تسک مبنا":
      "Based on task",
  "تسک مرتبط با گزارش":
      "Task related to the report",
  "تسک پیدا نشد":
      "Task not found",
  "تسک: {0}":
      "Task: {0}",
  "تسکی نیست":
      "No tasks",
  "تسک‌ها":
      "Tasks",
  "تسک‌ها و ورودی":
      "Tasks and inbox",
  "تسک‌های مجاز برای هوش مصنوعی (در صف)":
      "Tasks allowed for AI (queued)",
  "تصمیم":
      "Decision",
  "تصویر":
      "Vision",
  "تعداد تلاش‌های ناموفق زیاد بود؛ ۱۵ دقیقهٔ دیگر دوباره امتحان کنید":
      "Too many failed attempts; try again in 15 minutes",
  "تعریف کاربر، نقش، و سطح دسترسی هر کاربر به هر پروژه":
      "Define users, roles and each user's access level to each project",
  "تعهد {0}":
      "Commitment {0}",
  "تعهد ما":
      "Our commitment",
  "تعهدات":
      "Commitments",
  "تعهدی ثبت نشده.":
      "No commitments recorded.",
  "تعیین":
      "Set",
  "تعیین‌شده توسط {0}":
      "Set by {0}",
  "تغییر":
      "Change",
  "تغییر آدرس سرور":
      "Change server address",
  "تغییر دسته":
      "Category change",
  "تغییر ریویژن":
      "Revision change",
  "تغییر محلی کنار گذاشته شود و نسخه سرور دریافت شود؟":
      "Discard the local change and fetch the server version?",
  "تغییر وضعیت":
      "Status change",
  "تغییر پروژه":
      "Project change",
  "تغییرات نیازمند بررسی":
      "Changes needing review",
  "تقویم":
      "Calendar",
  "تلفن":
      "Phone",
  "تلگرام":
      "Telegram",
  "تلگرام از سرور ایران در دسترس نیست؛ پیام‌ها از رلهٔ Cloudflare (همان رلهٔ هوش مصنوعی‌ها) عبور می‌کنند. آدرس رله را بدهید (https://….workers.dev).":
      "Telegram is not reachable from a server in Iran; messages go through the Cloudflare relay (the same relay as the AIs). Give the relay address (https://….workers.dev).",
  "تلگرام ✓":
      "Telegram ✓",
  "تماس":
      "Call",
  "تماس با شماره‌های پروژه، تسک در همان پروژه می‌سازد":
      "Calls with project numbers create a task in that project",
  "تماس بی‌پاسخ":
      "Missed call",
  "تماس خروجی":
      "Outgoing call",
  "تماس ردشده":
      "Rejected call",
  "تماس ورودی":
      "Incoming call",
  "تماسی در گزارش تماس‌های گوشی پیدا نشد":
      "No call found in the phone's call log",
  "تماسی در ۳۰ روز گذشته نیست (یا اجازهٔ دسترسی به تماس‌ها داده نشده)":
      "No calls in the last 30 days (or call log access was not granted)",
  "تماس‌ها":
      "Calls",
  "تماس‌ها، پیامک‌ها و ضبط‌های جدید":
      "New calls, SMS and recordings",
  "تنظیم دسته‌بندی اسناد پروژه":
      "Set up document categories for the project",
  "تنظیم نشده":
      "Not set",
  "تنظیمات":
      "Settings",
  "تنظیمات ذخیره شد":
      "Settings saved",
  "تنظیمات رله — راهنما: docs/RELAY.md":
      "Relay settings — guide: docs/RELAY.md",
  "تنظیمات، کاربران و کارهای مدیر":
      "Settings, users and admin work",
  "تهیه‌کننده":
      "Prepared by",
  "توضیح":
      "Description",
  "توضیح اضافه (اختیاری)":
      "Extra note (optional)",
  "توضیح لازم نیست":
      "No notes needed",
  "توضیحات":
      "Notes",
  "توضیحات تماس":
      "Call notes",
  "توضیحات تماس با {0}":
      "Notes of the call with {0}",
  "توقف اجرای اتصال":
      "Pause this connection",
  "توکن":
      "Tokens",
  "توکن در ۲۴ ساعت؛ صفر یعنی نامحدود":
      "Tokens per 24 hours; zero means unlimited",
  "توکن ربات بله":
      "Bale bot token",
  "توکن ربات تلگرام":
      "Telegram bot token",
  "توکن مصرفی این پروژه":
      "Tokens used by this project",
  "توکن مصرفی برای این سند: {0}":
      "Tokens used for this document: {0}",
  "توکن: {0}":
      "Tokens: {0}",
  "توکن‌های {0}":
      "Tokens of {0}",
  "ثبت":
      "Save",
  "ثبت تماس‌ها":
      "Log calls",
  "ثبت توضیحات":
      "Add notes",
  "ثبت دانسته یا تصمیم":
      "Record a fact or decision",
  "ثبت در حافظه پروژه":
      "Save to project memory",
  "ثبت درخواست":
      "Submit request",
  "ثبت شد":
      "Saved",
  "ثبت وب‌هوک":
      "Register webhook",
  "ثبت پاسخ":
      "Submit reply",
  "ثبت پیام به‌عنوان تسک":
      "Save message as a task",
  "ثبت پیامک‌ها":
      "Log SMS",
  "ثبت کامنت":
      "Add comment",
  "ثبت‌نشده":
      "Not recorded",
  "جایگزین‌شده":
      "Superseded",
  "جایگزین‌ها: {0}":
      "Replacements: {0}",
  "جزئیات، توضیحات تماس، کارهای بعدی…":
      "Details, call notes, next steps…",
  "جستجو":
      "Search",
  "جستجو در اسناد و تصمیم‌ها":
      "Search documents and decisions",
  "جستجو در نام، کد، عنوان، فرستنده/گیرنده":
      "Search in name, code, title, sender/recipient",
  "جستجو در پروژه‌ها، تسک‌ها، حافظه، مخاطبین…":
      "Search projects, tasks, memory, contacts…",
  "جستجوی معنایی از مدل embedding انتخابی شما استفاده می‌کند. متن اسناد برای همین اتصال ارسال می‌شود؛ برای نگهداری داده داخل سازمان، مدل محلی را وارد کنید.":
      "Semantic search uses the embedding model you choose. Document text is sent to that connection; to keep data inside your organization, enter a local model.",
  "جمع: {0} توکن":
      "Total: {0} tokens",
  "جهت اجرا":
      "For construction",
  "جهت اطلاع":
      "For information",
  "جهت اطلاع / بدون نظر":
      "For information / no comment",
  "جهت بررسی":
      "For review",
  "جهت تأیید":
      "For approval",
  "جواب کامل از هوش مصنوعی":
      "Full answer from the AI",
  "حاشیهٔ صفحه (میلی‌متر)":
      "Page margin (mm)",
  "حافظه":
      "Memory",
  "حافظه هوشمند و محدودیت اتصال مدل‌ها":
      "Smart memory and model connection limits",
  "حافظه هوشمند و محدودیت مدل‌ها":
      "Smart memory and model limits",
  "حافظه و تحویل کار":
      "Memory and handoffs",
  "حافظهٔ جدید":
      "New memory",
  "حافظهٔ سراسری":
      "Global memory",
  "حافظه‌های جدیدتر":
      "Newer memories",
  "حافظه‌های قدیمی‌تر":
      "Older memories",
  "حجم فایل‌ها، نسخه‌های قدیمی، حذف‌شده‌ها و پیوست‌ها به تفکیک پروژه":
      "Size of files, old versions, deleted items and attachments per project",
  "حداکثر":
      "Maximum",
  "حداکثر اجرای هم‌زمان؛ صفر یعنی نامحدود":
      "Maximum parallel runs; zero means unlimited",
  "حداکثر حجم هر فایل (مگابایت)":
      "Maximum size of each file (MB)",
  "حذف":
      "Delete",
  "حذف از این پروژه":
      "Remove from this project",
  "حذف تسک":
      "Task deleted",
  "حذف حافظه":
      "Memory deleted",
  "حذف شد":
      "Deleted",
  "حذف فایل":
      "File deleted",
  "حذف مخاطب":
      "Contact removed",
  "حذف پروژه":
      "Project deleted",
  "حذف‌شده‌ها":
      "Deleted items",
  "حل‌شده":
      "Resolved",
  "خاموش (پیشنهادی): هوش مصنوعی‌ها فایل را با توکن API از سندباکس خود می‌فرستند و می‌گیرند. یادداشت‌های صوتی تحت تأثیر نیستند.":
      "Off (recommended): AIs send and fetch files with an API token from their own sandbox. Voice notes are not affected.",
  "خاموش / بی‌اتصال":
      "Off / not connected",
  "خاموش = فقط خواندن":
      "Off = read only",
  "خاموش = فقط خواندن (برای لینک مدل‌های بدون ابزار)":
      "Off = read only (for links of models without tools)",
  "خاموش = فقط پروژه‌های انتخاب‌شده":
      "Off = selected projects only",
  "خروج از بایگانی":
      "Unarchive",
  "خروج از حساب":
      "Sign out",
  "خروجی Excel (CSV)":
      "Excel export (CSV)",
  "خروجی JSON مدل را اینجا بچسبانید":
      "Paste the model's JSON output here",
  "خروجی ثبت‌شده":
      "Recorded output",
  "خطا":
      "Error",
  "خطا: {0}":
      "Error: {0}",
  "خطای {0}":
      "Error {0}",
  "خلاصه":
      "Summary",
  "خلاصهٔ پروژه":
      "Project brief",
  "خلاصهٔ پروژه را هوش مصنوعی‌ها (یا خودتان) می‌نویسند و هر مدلی قبل از کار اول آن را می‌خواند.\nاز هر مدل متصل بخواهید: «خلاصهٔ این پروژه رو به‌روز کن».":
      "The project brief is written by the AIs (or by you) and every model reads it before its first work.\nAsk any connected model: \"Update this project's brief\".",
  "خواندم":
      "Read",
  "خواندن متن صفحه اول (OCR)":
      "Read the first page text (OCR)",
  "خواندن و نوشتن":
      "Read and write",
  "خودکار (MDL در اولویت)":
      "Automatic (MDL first)",
  "خودکار (از روی عنوان)":
      "Automatic (from the title)",
  "خودکار (از روی نام فایل)":
      "Automatic (from the file name)",
  "خودکار انجام دهد":
      "Do it automatically",
  "خودکار؛ MDL در اولویت":
      "Automatic; MDL first",
  "خیر":
      "No",
  "داخلی":
      "Internal",
  "دانسته‌ها و تصمیم‌ها":
      "Facts and decisions",
  "دانلود":
      "Download",
  "دانلودها":
      "Downloads",
  "در Dropbox App Console یک اپ (Scoped access، App folder یا Full Dropbox) بسازید، دسترسی files.content.write و files.content.read را بدهید و این نشانی را در Redirect URIs بگذارید:":
      "In the Dropbox App Console create an app (Scoped access, App folder or Full Dropbox), grant files.content.write and files.content.read, and put this address in Redirect URIs:",
  "در Google Cloud Console یک OAuth client از نوع Web application بسازید، Google Drive API را فعال کنید و این نشانی را در Authorized redirect URIs بگذارید:":
      "In Google Cloud Console create an OAuth client of type Web application, enable the Google Drive API, and put this address in Authorized redirect URIs:",
  "در اسناد، نامه‌ها و ترنسمیتال‌ها به جای نام مدل همین نام دیده می‌شود":
      "This name is shown on documents, letters and transmittals instead of the model name",
  "در این دسته فایلی نیست.":
      "No files in this category.",
  "در این لحظه هیچ مدلی روی این پروژه کار نمی‌کند.":
      "No model is working on this project right now.",
  "در بخش Connectors / MCP آن سرویس، این آدرس را بدهید. صفحهٔ ورود TaskMAN باز می‌شود؛ نام کاربری و رمز را وارد کنید و «اجازه» را بزنید. اتصال در فهرست ایجنت‌ها دیده و قابل ابطال است.":
      "In that service's Connectors / MCP section, give this address. The TaskMAN sign-in page opens; enter your username and password and press \"Allow\". The connection is shown in the agents list and can be revoked.",
  "در بررسی":
      "Under review",
  "در بله به @BotFather پیام دهید، رباتی بسازید و توکنش را اینجا بگذارید. بعد «ثبت وب‌هوک» و سپس از «اتصال حساب من» کد بگیرید.":
      "In Bale, message @BotFather, create a bot and put its token here. Then \"Register webhook\", then get a code from \"Link my account\".",
  "در حال انجام":
      "In progress",
  "در حال ثبت…":
      "Saving…",
  "در حال دریافت…":
      "Downloading…",
  "در حال دریافت… {0}٪":
      "Downloading… {0}%",
  "در حال ضبط… اگر اینترنت نباشد، ویس روی گوشی می‌ماند و در اولین اتصال ارسال می‌شود.":
      "Recording… If there is no internet, the voice note stays on the phone and is sent at the next connection.",
  "در حال محاسبه…":
      "Calculating…",
  "در حال همگام‌سازی…":
      "Syncing…",
  "در حال ورود…":
      "Signing in…",
  "در درگاه منتشر نشده":
      "Not published in the portal",
  "در ریویژن":
      "In revision",
  "در صندوق ورودی، تا شما یا هوش مصنوعی پروژه‌اش را تعیین کنید":
      "In the Inbox, until you or the AI set its project",
  "در فایل‌های پروژه ذخیره شد (_portal/comment-sheets)":
      "Saved in the project files (_portal/comment-sheets)",
  "در هر مدل متصل (Claude، ChatGPT، Gemini، …) بنویسید:":
      "In any connected model (Claude, ChatGPT, Gemini, …) write:",
  "در ۸ هفتهٔ اخیر ارسالی نبوده":
      "Nothing was issued in the last 8 weeks",
  "درخواست صدور":
      "Request issue",
  "درخواست صدور ثبت شد و منتظر تأیید مدیر پروژه است.":
      "The issue request was submitted and is waiting for the project manager's approval.",
  "درخواست‌ها":
      "Requests",
  "درگاه":
      "Portal",
  "درگاه کارفرما":
      "Client portal",
  "درگاه کارفرما برای «{0}»: کدهای بررسی کارفرما/مشاور، نام و لوگوی شرکت، تلفن و ایمیل را الان تعیین می‌کنید؟":
      "Client portal for \"{0}\": set the client/consultant review codes, company name and logo, phone and email now?",
  "درگاه کارفرما و ایمیل":
      "Client portal and email",
  "درگاه کارفرما و مشاورین":
      "Client and consultants portal",
  "درگاه کارفرما — {0}":
      "Client portal — {0}",
  "درگاه کارفرما: کدهای بازبینی و برند این پروژه تعیین نشده":
      "Client portal: the review codes and branding of this project are not set",
  "درگاه کارفرما، ایمیل و پیامک":
      "Client portal, email and SMS",
  "دریافت از سرور ممکن نشد: {0}":
      "Could not fetch from the server: {0}",
  "دریافت فهرست از سرور ممکن نشد: {0}\nاتصال را بررسی کنید و دوباره بزنید.":
      "Could not fetch the list from the server: {0}\nCheck the connection and try again.",
  "دریافت وضعیت از سرور ممکن نشد: {0}":
      "Could not fetch the status from the server: {0}",
  "دسترسی":
      "Access",
  "دسترسی {0}":
      "Access of {0}",
  "دسترسی {0} به پروژه‌ها":
      "Access of {0} to projects",
  "دسترسی به سرور برای بررسی نسخه ممکن نشد":
      "Could not reach the server to check the version",
  "دسترسی به همه اتصال‌های مدل":
      "Access to all model connections",
  "دسترسی ذخیره شد":
      "Access saved",
  "دسترسی‌ها ذخیره شد":
      "Access saved",
  "دسته":
      "Category",
  "دسته و مشخصات":
      "Category and details",
  "دسته و مشخصات فایل":
      "File category and details",
  "دسته‌بندی خودکار فایل‌های دسته‌بندی‌نشده":
      "Auto-categorize uncategorized files",
  "دسته‌بندی صندوق ورودی":
      "Sort the Inbox",
  "دسته‌بندی‌نشده":
      "Uncategorized",
  "دستور (لازم)":
      "Instruction (required)",
  "دستور دلخواه":
      "Custom instruction",
  "دستورالعمل":
      "Instruction",
  "دستی":
      "Manual",
  "دقیق":
      "Precise",
  "دلیل (اختیاری)":
      "Reason (optional)",
  "دلیل رد شدن از مرحلهٔ قبلی (فقط در صورت استثنا)":
      "Reason for skipping the previous stage (exceptions only)",
  "دلیل: {0}":
      "Reason: {0}",
  "دوزبانه":
      "Bilingual",
  "دیتاشیت/کاتالوگ":
      "Datasheet/catalog",
  "دیسیپلین":
      "Discipline",
  "دیسیپلین (برق، سیویل، …)":
      "Discipline (electrical, civil, …)",
  "ذخیره":
      "Save",
  "ذخیره ادغام":
      "Save merge",
  "ذخیره به‌عنوان نمای پیش‌فرض پروژه":
      "Save as the project's default view",
  "ذخیره تنظیمات جستجوی معنایی":
      "Save semantic search settings",
  "ذخیره شد":
      "Saved",
  "ذخیره شد: {0}":
      "Saved: {0}",
  "ذخیره نسخه محلی":
      "Save local version",
  "ذخیره و آزمایش شد":
      "Saved and tested",
  "ذخیرهٔ پیش‌نویس":
      "Save draft",
  "رایانه الان خاموش است":
      "The computer is off right now",
  "رایانهٔ من (لپ‌تاپ / کامپیوتر)":
      "My computer (laptop / PC)",
  "ربات بله":
      "Bale bot",
  "ربات تلگرام":
      "Telegram bot",
  "رد":
      "Reject",
  "رد شده":
      "Rejected",
  "رد صدور — دلیل":
      "Reject issue — reason",
  "ردیفی ثبت نشده (اگر فایل فرستاده، هوش مصنوعی ردیف‌ها را از فایل استخراج می‌کند).":
      "No rows recorded (if a file was sent, the AI extracts the rows from the file).",
  "رد‌شده":
      "Rejected",
  "رله (Cloudflare)":
      "Relay (Cloudflare)",
  "رمز":
      "Password",
  "رمز (اختیاری، دست‌کم ۱۰ حرف)":
      "Password (optional, at least 10 characters)",
  "رمز (حداقل ۸ حرف)":
      "Password (at least 8 characters)",
  "رمز (رمز برنامه)":
      "Password (app password)",
  "رمز (یا رمز برنامه)":
      "Password (or app password)",
  "رمز جدید (اختیاری)":
      "New password (optional)",
  "رمز جدید (خالی = بدون تغییر)":
      "New password (empty = unchanged)",
  "رمز عبور":
      "Password",
  "رمزنگاری":
      "Encryption",
  "روزانه":
      "Daily",
  "روش":
      "Method",
  "روشن و وصل":
      "On and connected",
  "رونوشت":
      "Cc",
  "روی این هاست پشتیبانی نمی‌شود":
      "Not supported on this host",
  "روی هر سند، نامه و ترنسمیتال این پروژه همین نام‌ها دیده می‌شود (نه نام مدل‌ها). برای یک سند خاص می‌توانید در جزئیات همان سند نام دیگری بگذارید.":
      "These names are shown on every document, letter and transmittal of this project (not the model names). For a specific document you can set another name in that document's details.",
  "رویدادی ثبت نشده.":
      "No events recorded.",
  "ریویژن":
      "Revision",
  "ریویژن نسخهٔ {0} (مثلاً 00، 01)":
      "Revision of version {0} (e.g. 00, 01)",
  "ریویژن‌ها ({0})":
      "Revisions ({0})",
  "ریویژن‌های منتشرشده":
      "Published revisions",
  "زبان OCR: eng یا fas یا fas+eng":
      "OCR language: eng or fas or fas+eng",
  "زبان استاندارد":
      "Standard's language",
  "زبان اسناد":
      "Document language",
  "زبان رابط":
      "Interface language",
  "زبان سند (نام امضاکنندگان به همین زبان نوشته می‌شود)":
      "Document language (signer names are written in this language)",
  "زبان و نمایش":
      "Language and display",
  "زمان‌بند (Cron)":
      "Scheduler (Cron)",
  "زیاد":
      "High",
  "زیرتسک":
      "Subtask",
  "زیرتسک برای «{0}»":
      "Subtask for \"{0}\"",
  "زیرتسک جدید":
      "New subtask",
  "زیرتسک‌ها":
      "Subtasks",
  "زیردامنه (مثلاً portal.example.com) را در کنترل پنل هاست بسازید و ریشهٔ آن را همان پوشهٔ TaskMAN بگذارید. روی آن نشانی فقط درگاه باز می‌شود و هیچ بخش دیگری از برنامه در دسترس نیست. اگر خالی بماند درگاه زیر /portal همین سرور است.":
      "Create the subdomain (e.g. portal.example.com) in the hosting control panel and set its root to the same TaskMAN folder. Only the portal opens on that address and no other part of the app is reachable. If left empty, the portal is under /portal of this server.",
  "سؤال به هوش مصنوعی سپرده شد؛ جواب با ارجاع به اسناد در نتیجهٔ همین تسک می‌آید":
      "The question was handed to the AI; the answer, with references to documents, comes in the result of this task",
  "ساخت":
      "Create",
  "ساخت ترنسمیتال":
      "Create transmittal",
  "ساخت ترنسمیتال {0} مدرک":
      "Create transmittal of {0} documents",
  "ساخت فایل":
      "Generate file",
  "ساخت نامه و سند":
      "Generate letter or document",
  "ساخت پروژه":
      "Project created",
  "ساختار نامعتبر":
      "Invalid structure",
  "سازمان (مثلاً نام شرکت کارفرما)":
      "Organization (e.g. the client company name)",
  "ساعت ارسال (تهران): ":
      "Send time (Tehran): ",
  "ساعت گزارش، ربات بله و تلگرام، صندوق ایمیل → نامه":
      "Report time, Bale and Telegram bots, mailbox → letter",
  "سالانه":
      "Yearly",
  "سالم":
      "Healthy",
  "سالم است":
      "Healthy",
  "سایر":
      "Other",
  "سرعت":
      "Speed",
  "سرعت: {0} مدرک در هفته":
      "Speed: {0} documents per week",
  "سرور":
      "Server",
  "سرور IMAP":
      "IMAP server",
  "سرور SMTP":
      "SMTP server",
  "سرور قدیمی است؛ نسخهٔ جدید سرور را نصب کنید.":
      "The server is old; install the new server version.",
  "سریع":
      "Fast",
  "سمت":
      "Position",
  "سمت (اختیاری)":
      "Position (optional)",
  "سمت (برای امضای اسناد)":
      "Position (for signing documents)",
  "سمت (مثلاً کارشناس برق)":
      "Position (e.g. electrical engineer)",
  "سمت به انگلیسی":
      "Position in English",
  "سند":
      "Document",
  "سند مبنا (اختیاری)":
      "Base document (optional)",
  "سند مبنا · نسخه {0}":
      "Base document · version {0}",
  "سند مبنا تغییر کرده":
      "Base document changed",
  "سند مبنا تغییر کرده؛ بازنگری لازم است":
      "The base document changed; a review is needed",
  "شاهد ارزیابی (چه چیزی و کی آزمایش شد)":
      "Evaluation evidence (what was tested and when)",
  "شرکت":
      "Company",
  "شرکت‌ها":
      "Companies",
  "شماره":
      "Number",
  "شماره {0}{1}":
      "Number {0}{1}",
  "شماره: {0}":
      "Number: {0}",
  "شمارهٔ {0} به مخاطبین «{1}» اضافه شود؟\nاز این به بعد تماس‌هایش خودکار در این پروژه ثبت می‌شود.":
      "Add number {0} to the contacts of \"{1}\"?\nFrom now on its calls are logged in this project automatically.",
  "شمارهٔ ترنسمیتال / نامهٔ ارسال (اگر ارسال شد)":
      "Transmittal / cover letter number (if issued)",
  "شمارهٔ نامه":
      "Letter number",
  "شمارهٔ نامه (خالی = شمارهٔ بعدی طبق استاندارد)":
      "Letter number (empty = next number per the standard)",
  "شماره‌های این پروژه را اضافه کنید تا تماس‌ها و پیامک‌هایشان خودکار در این پروژه ثبت شود.":
      "Add this project's numbers so their calls and SMS are logged in this project automatically.",
  "شماره‌های ناشناس هم ثبت شوند":
      "Also log unknown numbers",
  "شمسی":
      "Jalali (Solar Hijri)",
  "شناسنامه":
      "Profile",
  "شناسنامهٔ {0}":
      "Profile of {0}",
  "شناسنامهٔ پروژه خالی است: کد پروژه، کارفرما، شرکت‌ها، افراد، آدرس و … را اینجا ثبت کنید. هوش مصنوعی‌ها هم آن را در get_project_context می‌بینند.":
      "The project profile is empty: record the project code, client, companies, people, address and so on here. The AIs also see it in get_project_context.",
  "شناسه":
      "ID",
  "شناسهٔ مرحله":
      "Stage ID",
  "صادره":
      "Outgoing",
  "صدور اسناد":
      "Document issues",
  "صندوق ایمیل تنظیم نشده":
      "Mailbox is not set up",
  "صندوق ورودی":
      "Inbox",
  "صندوق ورودی (بدون پروژه)":
      "Inbox (no project)",
  "صندوق ورودی خالی است.\nتماس‌ها، پیامک‌ها و پیام‌های فورواردشده‌ای که پروژه ندارند اینجا می‌آیند.":
      "The Inbox is empty.\nCalls, SMS and forwarded messages that have no project come here.",
  "صورتجلسه":
      "Minutes",
  "ضبط ممکن نشد: {0}":
      "Recording failed: {0}",
  "ضبط مکالمه — {0}":
      "Call recording — {0}",
  "ضبط ویس":
      "Record voice note",
  "طبق برنامه تا امروز: {0} ({1})":
      "Planned to date: {0} ({1})",
  "طرف مقابل":
      "Counterpart",
  "طرف نامه":
      "Letter party",
  "ظرفیت / مشخصهٔ اصلی":
      "Capacity / main specification",
  "عدم اتصال به سرور":
      "No connection to the server",
  "عضو (فقط پروژه‌های داده‌شده)":
      "Member (assigned projects only)",
  "عطف":
      "Reference",
  "عقب از برنامه: {0}":
      "Behind schedule: {0}",
  "عمومی":
      "General",
  "عنوان":
      "Title",
  "عنوان صفحهٔ ورود (نام شرکت شما)":
      "Sign-in page title (your company name)",
  "عنوان نقش‌ها":
      "Role titles",
  "عنوان همان‌طور که کارفرما می‌گوید":
      "Title as the client says it",
  "عکس":
      "Photo",
  "غیرفعال":
      "Inactive",
  "غیرفعال (ورود ممکن نیست)":
      "Inactive (cannot sign in)",
  "فارسی":
      "Persian",
  "فاکتور/صورت‌وضعیت":
      "Invoice/statement",
  "فایل":
      "File",
  "فایل {0} حذف شود؟":
      "Delete file {0}?",
  "فایل جدید":
      "New file",
  "فایل در بخش فایل‌های پروژه است.":
      "The file is in the project's files section.",
  "فایل ساخته شد":
      "File generated",
  "فایل صوتی":
      "Audio file",
  "فایل: {0}":
      "File: {0}",
  "فایل: {0}{1}":
      "File: {0}{1}",
  "فایلی نیست. هر بار که فایل عوض شود نسخهٔ قبلی نگه داشته می‌شود.":
      "No files. Each time a file changes, the previous version is kept.",
  "فایل‌ها (آخرین نسخه)":
      "Files (latest version)",
  "فایل‌ها / {0}":
      "Files / {0}",
  "فایل‌ها و اسناد":
      "Files and documents",
  "فایل‌ها و نامه‌ها":
      "Files and letters",
  "فایل‌های این پروژه کجا نگه‌داری شود؟":
      "Where should this project's files be kept?",
  "فایل‌های حذف‌شده (روی دیسک)":
      "Deleted files (on disk)",
  "فایل‌های فعلی این پروژه هم در پس‌زمینه به محل جدید منتقل شوند؟ (فایل‌های جدید همیشه به آنجا می‌روند)":
      "Also move this project's current files to the new place in the background? (New files always go there)",
  "فایل‌های هر پروژه اول روی همین سرور ذخیره می‌شوند و بعد خودکار به محلی که برای آن پروژه انتخاب کرده‌اید منتقل می‌شوند. سرور فقط کپی موقت فایل‌های اخیر را نگه می‌دارد. نسخه‌ها، MDL و جستجو همیشه در TaskMAN می‌ماند. محل هر پروژه را در صفحهٔ پروژه ← فایل‌ها ← «فضای ذخیره‌سازی» انتخاب کنید.":
      "Each project's files are first stored on this server and then moved automatically to the place you chose for that project. The server keeps only a temporary copy of recent files. Versions, the MDL and search always stay in TaskMAN. Choose each project's place in the project page → Files → \"Storage\".",
  "فایل‌هایی که مدتی باز نشده‌اند از سرور پاک و هنگام نیاز دوباره آورده می‌شوند":
      "Files that have not been opened for a while are removed from the server and fetched again when needed",
  "فایل‌هایی که کارفرما می‌تواند بارگذاری کند":
      "Files the client may upload",
  "فرستنده / طرف نامه":
      "Sender / letter party",
  "فضای آزاد دیسک سرور: {0}":
      "Free server disk space: {0}",
  "فضای ابری S3 (آروان‌کلود، MinIO، AWS…)":
      "S3 cloud storage (ArvanCloud, MinIO, AWS…)",
  "فعال":
      "Active",
  "فعالیت ثبت‌شده":
      "Recorded activity",
  "فقط {0}":
      "Only {0}",
  "فقط این دیسیپلین‌ها (خالی = همه)":
      "Only these disciplines (empty = all)",
  "فقط خواندن":
      "Read only",
  "فقط در اندروید":
      "Android only",
  "فقط مدل‌های ارزیابی‌شده و مجاز در پیشنهادها می‌آیند. قیمت‌ها برای هر میلیون توکن است.":
      "Only evaluated and permitted models appear in suggestions. Prices are per million tokens.",
  "فقط مدیر پروژه می‌تواند استاندارد را تغییر دهد.":
      "Only the project manager can change the standard.",
  "فقط مشاهده":
      "View only",
  "فقط: {0}":
      "Only: {0}",
  "فهرست مدل‌ها (نسخهٔ {0})":
      "Model list (version {0})",
  "فهرست مدل‌ها ذخیره شد":
      "Model list saved",
  "فهرست مدل‌ها، قیمت و کیفیت، مصرف توکن":
      "Model list, price and quality, token use",
  "فونت انگلیسی":
      "English font",
  "فونت فارسی":
      "Persian font",
  "قالب خروجی":
      "Output format",
  "قدم بعدی":
      "Next step",
  "قرارداد":
      "Contract",
  "قرارداد اجرای تسک":
      "Task execution contract",
  "قفل":
      "Lock",
  "قفل فایل":
      "File locked",
  "قیمت خروجی (هر میلیون توکن)":
      "Output price (per million tokens)",
  "قیمت ورودی (هر میلیون توکن)":
      "Input price (per million tokens)",
  "لغو":
      "Cancel",
  "لوگو از فایل‌های تصویری پروژه":
      "Logo from the project's image files",
  "لوگو انتخاب شده":
      "Logo selected",
  "لپ‌تاپ (برنامهٔ ویندوزی)، FTP، WebDAV، S3، Google Drive، Dropbox":
      "Laptop (Windows program), FTP, WebDAV, S3, Google Drive, Dropbox",
  "لپ‌تاپ من":
      "My laptop",
  "لپ‌تاپ، FTP، WebDAV، S3، Google Drive، Dropbox — برای هر پروژه جدا":
      "Laptop, FTP, WebDAV, S3, Google Drive, Dropbox — separately for each project",
  "لینک زمینه برای مدل‌هایی که فقط لینک باز می‌کنند":
      "Context link for models that can only open links",
  "مالک":
      "Owner",
  "مانده: {0}":
      "Remaining: {0}",
  "مانع":
      "Blocker",
  "ماهانه":
      "Monthly",
  "ماژولی از این پروژه برای شما فعال نیست.":
      "No module of this project is enabled for you.",
  "ماژول‌ها و اتصال مدل‌ها":
      "Modules and model connections",
  "مبنای تاریخ پوشه‌ها":
      "Date basis for folders",
  "متن":
      "Text",
  "متن زمینه کپی شد":
      "Context text copied",
  "متن طولانی":
      "Long context",
  "متن‌هایی که خودتان نوشته‌اید ترجمه نمی‌شوند":
      "Text you wrote yourself is not translated",
  "متوسط":
      "Medium",
  "متوقف":
      "Stopped",
  "مثلاً letters/":
      "e.g. letters/",
  "مثلاً «کنترل‌کننده» را «بازبین» یا «Checked by» بنویسید. خالی = پیش‌فرض.":
      "For example write \"Checked by\" as \"Reviewer\". Empty = default.",
  "مثلاً: سطح مقطع کابل اصلی در آخرین ریویژن چند است؟":
      "e.g. What is the main cable cross-section in the latest revision?",
  "مجاز در همهٔ پروژه‌ها: {0}. فایل با پسوند دیگر تا تأیید شما نگه داشته می‌شود.":
      "Allowed in all projects: {0}. A file with another extension is held until you approve it.",
  "مجموع: {0}":
      "Total: {0}",
  "مجوز اجرا توسط هوش مصنوعی:":
      "Permission for the AI to do this:",
  "محاسبات":
      "Calculation",
  "محاسبهٔ خودکار":
      "Automatic calculation",
  "محتوا":
      "Content",
  "محتوای اسناد (بر اساس دستهٔ فایل)":
      "Document content (by file category)",
  "محتوای مستقل و روشن":
      "Self-contained, clear content",
  "محدودیت‌ها (هر خط یک مورد)":
      "Constraints (one per line)",
  "محرمانه (فقط مدل‌های محلی)":
      "Confidential (local models only)",
  "محل اجرا":
      "Runs on",
  "محل جدید":
      "New place",
  "محل نگهداری فایل‌ها":
      "File storage place",
  "محل نگهداری فایل‌ها: {0}":
      "File storage place: {0}",
  "محلی":
      "Local",
  "مخاطبان":
      "Contacts",
  "مخاطبین":
      "Contacts",
  "مخصوص این سند":
      "For this document only",
  "مخفف نام":
      "Abbreviated name",
  "مدارک برای کارفرما/مشاور قابل مشاهده می‌شود و ایمیل اطلاع‌رسانی می‌رود":
      "The documents become visible to the client/consultant and a notification email is sent",
  "مدارک فنی (نقشه، محاسبات، گزارش…)":
      "Technical documents (drawings, calculations, reports…)",
  "مدارک مبنا":
      "Base documents",
  "مدارک منتشرشده":
      "Published documents",
  "مدارکی که به این سند وابسته‌اند":
      "Documents that depend on this document",
  "مدت: {0}:{1}":
      "Duration: {0}:{1}",
  "مدرک":
      "Document",
  "مدرک برنامه‌ریزی‌شده (MDL)":
      "Planned document (MDL)",
  "مدرک در MDL":
      "Document in the MDL",
  "مدل تهیه‌کننده خروجی را انتخاب کنید":
      "Choose the model that produced the output",
  "مدل جدید":
      "New model",
  "مدل دوم (کار «بازبینی») یا خودتان تأیید می‌کنید؛ هیچ مدلی کار خودش را تأیید نمی‌کند.":
      "A second model (the \"review\" work type) or you approve; no model approves its own work.",
  "مدل محلی":
      "Local model",
  "مدل و effort این تسک":
      "Model and effort for this task",
  "مدل و نسخه":
      "Model and version",
  "مدل واجد شرایطی نیست":
      "No eligible model",
  "مدل پیشنهادی":
      "Suggested model",
  "مدل پیشنهادی: {0}":
      "Suggested model: {0}",
  "مدل پیش‌فرض برای هر نوع کار و محتوا، و بازبینی با مدل دوم":
      "Default model for each type of work and content, and review by a second model",
  "مدل: {0}":
      "Model: {0}",
  "مدل‌های بدون ابزار (فقط چت)":
      "Models without tools (chat only)",
  "مدل‌های متصل":
      "Connected models",
  "مدیر پروژه":
      "Project manager",
  "مدیریت":
      "Administration",
  "مراحل صدور (به ترتیب)":
      "Issue stages (in order)",
  "مرحله":
      "Stage",
  "مسئول اقدام":
      "Action owner",
  "مسئول: {0}":
      "Owner: {0}",
  "مسیر پوشه":
      "Folder path",
  "مسیر پوشهٔ ضبط مکالمه":
      "Call recordings folder path",
  "مسیریابی مدل‌ها":
      "Model routing",
  "مشاهده (متن)":
      "View (text)",
  "مشاهدهٔ گزارش امروز":
      "View today's report",
  "مشاور":
      "Consultant",
  "مشخصات مدرک":
      "Document details",
  "مصرف توکن ۳۰ روز اخیر":
      "Token use in the last 30 days",
  "مصرفی ثبت نشده است.":
      "No use recorded.",
  "معتبر: نسخهٔ {0} ({1})":
      "Valid: version {0} ({1})",
  "معمولی":
      "Normal",
  "معیارهای پذیرش (هر خط یک مورد)":
      "Acceptance criteria (one per line)",
  "مقدار ندارد: {0}":
      "Missing value: {0}",
  "من":
      "Me",
  "منابع":
      "Sources",
  "منتشر شد":
      "Published",
  "منتشر شد{0}":
      "Published{0}",
  "منتشر شده {0}":
      "Published {0}",
  "منتظر اینترنت برای ارسال":
      "Waiting for internet to send",
  "منتظر بازبینی":
      "Waiting for review",
  "منتظر بازبینی: کار {0} تمام شده":
      "Waiting for review: the work of {0} is finished",
  "منتظر تأیید":
      "Waiting for approval",
  "منحنی S (تجمعی، هفتگی)":
      "S-curve (cumulative, weekly)",
  "منطقه زمانی":
      "Time zone",
  "مهلت تا {0}":
      "Due by {0}",
  "مهلت پاسخ":
      "Reply due",
  "مهلت پیش‌فرض پاسخ به نامهٔ وارده (روز)":
      "Default deadline to answer an incoming letter (days)",
  "موبایل (برای کد پیامکی)":
      "Mobile (for SMS codes)",
  "موضوع":
      "Subject",
  "موضوع نامه":
      "Letter subject",
  "موعد":
      "Due date",
  "موعد (YYYY-MM-DD)":
      "Due date (YYYY-MM-DD)",
  "موعد: {0}":
      "Due: {0}",
  "موفق":
      "Succeeded",
  "موقتاً کنار گذاشته شود":
      "Set aside temporarily",
  "موقعیت / ساختگاه":
      "Location / site",
  "میلادی":
      "Gregorian",
  "ناحیه (region)":
      "Region",
  "نام":
      "Name",
  "نام (مثلاً Claude Code لپ‌تاپ)":
      "Name (e.g. Claude Code laptop)",
  "نام {0}":
      "Name of {0}",
  "نام انگلیسی":
      "English name",
  "نام خانوادگی":
      "Last name",
  "نام دقیق مدل":
      "Exact model name",
  "نام دیگر…":
      "Another name…",
  "نام شرکت":
      "Company name",
  "نام فرستنده":
      "Sender name",
  "نام مدل embedding":
      "Embedding model name",
  "نام مدل تهیه‌کننده خروجی لازم است.":
      "The name of the model that produced the output is required.",
  "نام نمایشی":
      "Display name",
  "نام و نام خانوادگی":
      "Full name",
  "نام و نام خانوادگی (برای امضای اسناد)":
      "Full name (for signing documents)",
  "نام پروژه":
      "Project name",
  "نام پوشه در Drive":
      "Folder name in Drive",
  "نام کاربری":
      "Username",
  "نام کاربری (انگلیسی)":
      "Username (Latin letters)",
  "نام کاربری / ایمیل":
      "Username / email",
  "نام کاربری یا رمز عبور اشتباه است":
      "Wrong username or password",
  "نامه":
      "Letter",
  "نامه: {0} · صندوق ورودی: {1}":
      "Letters: {0} · Inbox: {1}",
  "نامهٔ باز":
      "Open letter",
  "نامهٔ بازی نیست. نامهٔ وارده تا وقتی «بسته» نشود باز می‌ماند.":
      "No open letters. An incoming letter stays open until it is \"closed\".",
  "نامه‌ها":
      "Letters",
  "نامه‌های باز":
      "Open letters",
  "نامه‌های منتظر پاسخ، تسک‌های عقب‌افتاده و گیرکرده، کار منتظر بازبینی، تعهدات، مدارک عقب از برنامه":
      "Letters waiting for a reply, overdue and stuck tasks, work waiting for review, commitments, documents behind schedule",
  "نام‌های قبلی":
      "Previous names",
  "نتیجه":
      "Result",
  "نتیجه را بخوانید و تأیید کنید، یا یک مدل دیگر آن را بازبینی کند (کار «بازبینی» در تنظیمات هوش مصنوعی).":
      "Read the result and approve it, or have another model review it (the \"review\" work type in AI settings).",
  "نتیجهٔ آخرین اجرا ({0}):\n{1}":
      "Result of the last run ({0}):\n{1}",
  "ندارد (فقط وقتی خودم بخواهم)":
      "None (only when I ask)",
  "نرخ تأیید: {0}٪":
      "Approval rate: {0}%",
  "نرم‌افزار":
      "Software",
  "نسخه":
      "Version",
  "نسخه {0}":
      "Version {0}",
  "نسخه {0} · {1}":
      "Version {0} · {1}",
  "نسخهٔ {0}":
      "Version {0}",
  "نسخهٔ {0} ({1})":
      "Version {0} ({1})",
  "نسخهٔ {0} · {1} · {2}":
      "Version {0} · {1} · {2}",
  "نسخهٔ {0} · {1} · {2}{3}":
      "Version {0} · {1} · {2}{3}",
  "نسخهٔ {0} استاندارد ذخیره شد":
      "Version {0} of the standard was saved",
  "نسخهٔ {0} روی سرور آماده است (نسخهٔ فعلی: {1}).":
      "Version {0} is ready on the server (current version: {1}).",
  "نسخهٔ {0} قرارداد تسک ذخیره شد":
      "Version {0} of the task contract was saved",
  "نسخهٔ جدید TaskMAN":
      "New TaskMAN version",
  "نسخهٔ جدید فایل":
      "New file version",
  "نسخهٔ فعلی: {0}":
      "Current version: {0}",
  "نسخهٔ معتبر برای استفاده":
      "Version valid for use",
  "نسخهٔ چاپی":
      "Print version",
  "نسخه‌ها":
      "Versions",
  "نسخه‌ها و بازیابی":
      "Versions and restore",
  "نسخه‌های خلاصه":
      "Brief versions",
  "نسخه‌های قدیمی":
      "Old versions",
  "نسخه‌های پیشین حافظه":
      "Previous versions of the memory",
  "نشانی":
      "Address",
  "نشانی (endpoint)":
      "Address (endpoint)",
  "نشانی WebDAV":
      "WebDAV address",
  "نشانی درگاه":
      "Portal address",
  "نشانی وب‌سرویس":
      "Web service address",
  "نشانی وب‌سرویس پنل پیامک با {to} و {text}؛ مثلاً https://api.kavenegar.com/v1/KEY/sms/send.json?receptor={to}&message={text}":
      "SMS panel web service address with {to} and {text}; e.g. https://api.kavenegar.com/v1/KEY/sms/send.json?receptor={to}&message={text}",
  "نصب…":
      "Installing…",
  "نقش":
      "Role",
  "نقش (کارفرما، مشاور، پیمانکار…)":
      "Role (client, consultant, contractor…)",
  "نقش (کارفرما، ناظر، …)":
      "Role (client, supervisor, …)",
  "نقش در «{0}»":
      "Role in \"{0}\"",
  "نقشه":
      "Drawing",
  "نمای PDF صفحه‌بندی‌شده":
      "Paginated PDF view",
  "نمای محتوای ورد":
      "Word content view",
  "نمای کلی":
      "Overview",
  "نمایش آنلاین سند":
      "Online document view",
  "نمایش انجام‌شده‌ها":
      "Show done items",
  "نمایش کامنت‌های حل‌شده هم":
      "Show resolved comments too",
  "نمایه اسناد به‌روز شد":
      "Document index updated",
  "نوع":
      "Type",
  "نوع دانسته":
      "Knowledge type",
  "نوع سازمان":
      "Organization type",
  "نوع سند":
      "Document type",
  "نوع نامه":
      "Letter type",
  "نوع: {0}":
      "Type: {0}",
  "نگه‌داری‌شده: {0} نسخه ({1}){2}":
      "Stored: {0} versions ({1}){2}",
  "نیاز به بازنگری (سند مبنا تغییر کرده): {0}":
      "Needs review (base document changed): {0}",
  "نیاز به بازنگری: {0}":
      "Needs review: {0}",
  "نیازمند بررسی":
      "Needs review",
  "هدف":
      "Goal",
  "هدف ارسال":
      "Purpose of issue",
  "هر {0} دقیقه · اجراکننده: {1}":
      "Every {0} minutes · runner: {1}",
  "هر اتصال مجاز":
      "Any permitted connection",
  "هر مدلی":
      "Any model",
  "هر مدلی که اول بردارد":
      "Whichever model takes it first",
  "هر چند دقیقه صندوق ایمیل خوانده می‌شود: ایمیل هر پروژه (بر اساس فرستنده، کد پروژه یا عنوان) به‌صورت نامهٔ وارده با پیوست‌ها در همان پروژه ثبت می‌شود؛ بقیه به صندوق ورودی می‌روند.":
      "The mailbox is read every few minutes: each project's email (by sender, project code or subject) is saved as an incoming letter with its attachments in that project; the rest go to the Inbox.",
  "هر چند دقیقه یک‌بار (۵ تا ۱۰۰۸۰)":
      "Every how many minutes (5 to 10080)",
  "هر کاربر با نام کاربری و رمز خودش وارد اپ و وب می‌شود و فقط پروژه‌هایی را می‌بیند که به او داده‌اید: مشاهده (فقط خواندن)، ویرایش (تسک، فایل، کامنت) یا مدیر پروژه (تنظیمات پروژه، حذف، واگذاری به هوش مصنوعی). ادمین همه‌چیز را می‌بیند و تنظیمات را تغییر می‌دهد. هوش مصنوعی‌ای که یک کاربر وصل کند، همان دسترسی کاربر را دارد.":
      "Each user signs in to the app and the web with their own username and password and sees only the projects you gave them: view (read only), edit (tasks, files, comments) or project manager (project settings, delete, assigning to AI). An admin sees everything and changes the settings. An AI connected by a user has that user's access.",
  "هر کارفرما کدهای خودش را دارد و ممکن است وسط پروژه عوض شود؛ هر وقت عوض شد همین‌جا اصلاح کنید.":
      "Each client has its own codes and they may change mid-project; whenever they change, correct them here.",
  "هرگز":
      "Never",
  "هزینهٔ تخمینی {0} {1}":
      "Estimated cost {0} {1}",
  "همه":
      "All",
  "همهٔ تغییرات (نسخه، ریویژن، وضعیت، ارسال، کامنت) با نام انجام‌دهنده و زمان ثبت می‌شود.":
      "All changes (version, revision, status, issue, comment) are recorded with who did them and when.",
  "همهٔ تماس‌ها توضیح دارند 👌":
      "All calls have notes 👌",
  "همهٔ تماس‌های ۳۰ روز اخیر؛ برای هر کدام می‌توانید توضیح بنویسید":
      "All calls of the last 30 days; you can write notes for each",
  "همهٔ فایل‌ها دسته‌بندی شده‌اند.":
      "All files are categorized.",
  "همهٔ وضعیت‌ها":
      "All statuses",
  "همهٔ پروژه‌ها":
      "All projects",
  "همهٔ پسوندها مجاز باشد (به جز فایل‌های اجرایی)":
      "Allow all extensions (except executable files)",
  "همهٔ کارهای معوق":
      "All pending work",
  "همگام‌سازی کامل نشد؛ اتصال یا ذخیره‌سازی محلی را بررسی کنید.":
      "Sync did not finish; check the connection or local storage.",
  "همین الان":
      "Just now",
  "همین سرور":
      "This server",
  "هنوز استانداردی ذخیره نشده است.":
      "No standard has been saved yet.",
  "هنوز به حساب وصل نشده: «اتصال به حساب» را بزنید.":
      "Not linked to an account yet: press \"Link to account\".",
  "هنوز ترنسمیتالی ساخته نشده.\nدر MDL مدارک را انتخاب کنید و «ترنسمیتال» بزنید.":
      "No transmittal has been created yet.\nSelect documents in the MDL and press \"Transmittal\".",
  "هنوز خلاصه‌ای نوشته نشده.":
      "No brief has been written yet.",
  "هنوز درخواستی برای صدور ثبت نشده است.":
      "No issue request has been submitted yet.",
  "هنوز رویدادی برای مدارک ثبت نشده.":
      "No document events recorded yet.",
  "هنوز سندی در درگاه منتشر نشده است.":
      "No document has been published in the portal yet.",
  "هنوز قراردادی برای این تسک نوشته نشده است.":
      "No contract has been written for this task yet.",
  "هنوز محلی اضافه نشده؛ همهٔ فایل‌ها روی همین سرور است.":
      "No place has been added yet; all files are on this server.",
  "هنوز مدرکی در MDL نیست.\nفایل‌های مدرک/نقشه/گزارش/محاسبات خودکار اینجا می‌آیند؛ برای هر کدام از «دسته و مشخصات» کد، ریویژن و وضعیت بدهید.\nمدارکی که هنوز فایل ندارند را با دکمهٔ + برنامه‌ریزی کنید.":
      "No documents in the MDL yet.\nDocument/drawing/report/calculation files come here automatically; give each a code, revision and status from \"Category and details\".\nPlan documents that have no file yet with the + button.",
  "هنوز مدرکی در MDL نیست. برای مدارک تاریخ برنامه‌ای ارسال بدهید تا منحنی S ساخته شود.":
      "No documents in the MDL yet. Give documents a planned issue date to build the S-curve.",
  "هنوز مدلی ثبت نشده است.":
      "No model has been registered yet.",
  "هنوز وارد نشده":
      "Not signed in yet",
  "هنوز وصل نشده":
      "Not connected yet",
  "هنوز پروژه‌ای به این کاربر داده نشده.":
      "No project has been given to this user yet.",
  "هنوز چیزی ثبت نشده":
      "Nothing recorded yet",
  "هنوز کاری تعریف نشده.":
      "No job has been defined yet.",
  "هنوز کاری ثبت نشده.":
      "No work recorded yet.",
  "هنوز کسی از کارفرما یا مشاور به این پروژه دسترسی ندارد.":
      "Nobody from the client or consultant has access to this project yet.",
  "هنوز کسی وارد نشده است.":
      "Nobody has signed in yet.",
  "هنوز گزارشی ثبت نشده است.":
      "No report has been recorded yet.",
  "هوش مصنوعی":
      "AI",
  "هوش مصنوعی از هر نامه و صورتجلسهٔ جدید تعهدات («تا فلان تاریخ ارسال می‌کنیم…») را بیرون می‌کشد.":
      "The AI extracts commitments (\"we will send it by such a date…\") from every new letter and minutes.",
  "هوش مصنوعی‌ها":
      "AIs",
  "هوش مصنوعی‌ها (با نامی که داده‌اید)":
      "AIs (by the name you gave them)",
  "هیستوری":
      "History",
  "هیچ ماژولی برای این حساب فعال نیست.":
      "No module is enabled for this account.",
  "هیچ مدلی وصل نیست. از صفحهٔ «هوش مصنوعی» یک مدل را وصل کنید.":
      "No model is connected. Connect a model from the \"AI\" page.",
  "هیچ نسخه‌ای برای استفاده تأیید نشده":
      "No version has been approved for use",
  "هیچ‌کس":
      "Nobody",
  "وابستگی و توکن ({0})":
      "Dependencies and tokens ({0})",
  "وارده":
      "Incoming",
  "واقعی":
      "Actual",
  "واقعیت":
      "Fact",
  "وب‌سایت":
      "Website",
  "وب‌هوک":
      "Webhook",
  "وب‌هوک بله ثبت شد":
      "Bale webhook registered",
  "وب‌هوک تلگرام ثبت شد":
      "Telegram webhook registered",
  "ورود":
      "Sign in",
  "ورودی":
      "Inbox",
  "ورودی {0} · خروجی {1}":
      "Input {0} · output {1}",
  "ورودی {0} · خروجی {1} · {2}":
      "Input {0} · output {1} · {2}",
  "ورودی {0} · خروجی {1} · {2} گزارش\nهر مدل با کاری که انجام می‌دهد تعداد توکن‌هایش را گزارش می‌کند.":
      "Input {0} · output {1} · {2} reports\nEach model reports its token count with the work it does.",
  "ورودی‌هایی که هنوز نیست (هر خط یک مورد)":
      "Inputs still missing (one per line)",
  "وصل نشده":
      "Not connected",
  "وضعیت":
      "Status",
  "وضعیت صدور این فایل":
      "Issue status of this file",
  "وضعیت مدارک در MDL به‌روز شود":
      "Update the documents' status in the MDL",
  "وضعیت نامه":
      "Letter status",
  "وضعیت پاسخ":
      "Reply status",
  "ویرایش":
      "Edit",
  "ویرایش / رمز":
      "Edit / password",
  "ویرایش {0}":
      "Edit {0}",
  "ویرایش تسک":
      "Task edited",
  "ویرایش حافظه":
      "Memory edited",
  "ویرایش شناسنامه":
      "Edit profile",
  "ویرایش مدل":
      "Edit model",
  "ویرایش مشخصات":
      "Edit details",
  "ویرایش پروژه":
      "Project edited",
  "ویرایش کار خودکار":
      "Edit automatic job",
  "ویس (به متن و تسک تبدیل می‌شود)":
      "Voice note (turned into text and a task)",
  "ویس {0} ({1} ثانیه)":
      "Voice note {0} ({1} seconds)",
  "ویس اضافه شد":
      "Voice note added",
  "ویس ثبت شد؛ هوش مصنوعی آن را به متن و تسک تبدیل می‌کند":
      "Voice note saved; the AI turns it into text and a task",
  "ویس ضبط شد ({0} ثانیه)":
      "Voice note recorded ({0} seconds)",
  "ویس → تسک":
      "Voice → task",
  "پاسخ":
      "Reply",
  "پاسخ به کامنت":
      "Reply to comment",
  "پاسخ ثبت شد: {0}":
      "Reply saved: {0}",
  "پاسخ داده نشده":
      "Not answered",
  "پاسخ منتشر شد":
      "Reply published",
  "پاسخ نامعتبر از سرور ({0})":
      "Invalid response from the server ({0})",
  "پاسخ کلی":
      "General reply",
  "پاسخی ثبت نشده است.":
      "No reply has been recorded.",
  "پاسخ‌ها با نام تهیه‌کنندهٔ سند در درگاه دیده می‌شوند. پیش‌نویس هوش مصنوعی تا وقتی شما منتشر نکنید دیده نمی‌شود.":
      "Replies are shown in the portal under the document preparer's name. An AI draft is not visible until you publish it.",
  "پاسخ‌ها در درگاه دیده و به فرستنده ایمیل شود؟":
      "Show the replies in the portal and email them to the sender?",
  "پایان برنامه: {0}":
      "Planned finish: {0}",
  "پخش ممکن نشد: {0}":
      "Playback failed: {0}",
  "پذیرفتن نسخه سرور":
      "Accept the server version",
  "پذیرفته شد":
      "Accepted",
  "پذیرفته نشد":
      "Not accepted",
  "پرسیدن توضیحات بعد از هر تماس":
      "Ask for notes after each call",
  "پرمصرف‌ترین اسناد":
      "Documents using the most tokens",
  "پرمصرف‌ترین تسک‌ها":
      "Tasks using the most tokens",
  "پروژه":
      "Project",
  "پروژه پیدا نشد":
      "Project not found",
  "پروژهٔ «{0}» با همهٔ تسک‌ها حذف شود؟":
      "Delete project \"{0}\" with all its tasks?",
  "پروژهٔ جدید":
      "New project",
  "پروژهٔ مهندسی":
      "Engineering project",
  "پروژه‌ای نیست. با دکمهٔ پایین پروژه بسازید.":
      "No projects. Create one with the button below.",
  "پروژه‌ها":
      "Projects",
  "پروژه‌ها و سطح دسترسی":
      "Projects and access level",
  "پروژه‌ها: {0}":
      "Projects: {0}",
  "پروژه‌های بایگانی":
      "Archived projects",
  "پروژه‌های فعال":
      "Active projects",
  "پسوند این فایل در فهرست مجاز نیست و تا تأیید شما نگه داشته شده است.":
      "This file's extension is not in the allowed list and it is held until you approve it.",
  "پسوندهای اضافه برای این پروژه (مثلاً dwg, rvt)":
      "Extra extensions for this project (e.g. dwg, rvt)",
  "پسوندهای مجاز بارگذاری کارفرما":
      "Extensions the client may upload",
  "پشتیبان در پروژه جدید بازیابی شد":
      "Backup restored into a new project",
  "پشتیبان کامل پروژه":
      "Full project backup",
  "پنهان کردن":
      "Hide",
  "پورت":
      "Port",
  "پوشه":
      "Folder",
  "پوشه بالاتر":
      "Parent folder",
  "پوشه در Dropbox":
      "Folder in Dropbox",
  "پوشه در پروژه (اختیاری)":
      "Folder in the project (optional)",
  "پوشه روی سرور":
      "Folder on the server",
  "پوشهٔ ضبط مکالمه":
      "Call recordings folder",
  "پوشه‌های مسیر":
      "Path folders",
  "پیام":
      "Message",
  "پیامک":
      "SMS",
  "پیامک (کد ورود پیامکی)":
      "SMS (sign-in code by SMS)",
  "پیامک از شماره‌های پروژه، تسک می‌سازد":
      "SMS from project numbers creates a task",
  "پیامک جدید":
      "New SMS",
  "پیامک — {0}":
      "SMS — {0}",
  "پیام‌رسان":
      "Messenger",
  "پیشرفت مدارک و پیش‌بینی":
      "Document progress and forecast",
  "پیشرفت و پیش‌بینی (S-curve)":
      "Progress and forecast (S-curve)",
  "پیشنهاد اجرا با هوش مصنوعی":
      "Suggested for AI execution",
  "پیشنهاد خودکار: {0} · effort {1} — {2}":
      "Automatic suggestion: {0} · effort {1} — {2}",
  "پیشنهاد مدل برای این تسک":
      "Suggest a model for this task",
  "پیشوند مسیر (اختیاری)":
      "Path prefix (optional)",
  "پیش‌بینی پایان: {0}":
      "Forecast finish: {0}",
  "پیش‌فرض پروژه":
      "Project default",
  "پیش‌نمایش آنلاین":
      "Online preview",
  "پیش‌نمایش سند":
      "Document preview",
  "پیش‌نمایش ممکن نشد: {0}":
      "Preview failed: {0}",
  "پیش‌نویس":
      "Draft",
  "پیش‌نویس ساخته شد (مقادیر لازم کامل نیست)":
      "A draft was generated (required values are incomplete)",
  "پیش‌نویس پاسخ":
      "Reply draft",
  "پیش‌نویس پاسخ آماده است":
      "The reply draft is ready",
  "پیمانکار":
      "Contractor",
  "پیوست تسک‌ها":
      "Task attachments",
  "پیوست فایل ضبط مکالمه":
      "Attach the call recording file",
  "پیوست: {0}":
      "Attachment: {0}",
  "پیوست‌ها":
      "Attachments",
  "پیوست‌ها (هر خط یک مورد)":
      "Attachments (one per line)",
  "پیوند ورود (۷ روز)":
      "Sign-in link (7 days)",
  "پیوند ورود ایمیل شود":
      "Email the sign-in link",
  "پیوند ورود تازه":
      "New sign-in link",
  "چه چیزی باید اصلاح شود؟":
      "What must be corrected?",
  "چه کاری":
      "What work",
  "چه گفته شد؟ چه کاری باید انجام شود؟":
      "What was said? What needs to be done?",
  "چون‌ساخت":
      "As-built",
  "چیزی بنویسید":
      "Write something",
  "چیزی در اسناد، تصمیم‌ها و تسک‌ها پیدا نشد.":
      "Nothing found in documents, decisions and tasks.",
  "چیزی پیدا نشد":
      "Nothing found",
  "کار «{0}» حذف شود؟":
      "Delete job \"{0}\"?",
  "کار جدید":
      "New job",
  "کار خودکار جدید":
      "New automatic job",
  "کار زمان‌بندی‌شده":
      "Scheduled job",
  "کار زمان‌بندی‌شده: {0}{1} · شروع {2}":
      "Scheduled job: {0}{1} · starts {2}",
  "کار نیمه‌تمام، نتیجه مدل‌ها، تصمیم‌های معتبر و تغییرات اخیر در این بخش نگهداری می‌شوند.":
      "Unfinished work, model results, valid decisions and recent changes are kept in this section.",
  "کار هوش مصنوعی قبل از بستن بازبینی شود":
      "Review AI work before closing",
  "کاربر جدید":
      "New user",
  "کاربر جدید درگاه":
      "New portal user",
  "کاربر کارفرما / مشاور":
      "Client / consultant user",
  "کاربران":
      "Users",
  "کاربران و دسترسی به پروژه‌ها":
      "Users and project access",
  "کاربران و دسترسی‌ها":
      "Users and access",
  "کارفرما":
      "Client",
  "کارفرما و مشاورین از این نشانی وارد می‌شوند. هیچ اثری از هوش مصنوعی، توکن، تسک یا حافظه به آن‌ها نمی‌رسد.":
      "The client and consultants sign in from this address. No trace of AI, tokens, tasks or memory reaches them.",
  "کارفرما: {0}":
      "Client: {0}",
  "کارفرمای این پروژه چه کدهایی (مثلاً A/B/C) به کار می‌برد؟ نام شرکت، لوگو، تلفن و ایمیل روی درگاه و ترنسمیتال‌ها چه باشد؟":
      "Which codes (e.g. A/B/C) does this project's client use? What company name, logo, phone and email should be on the portal and transmittals?",
  "کارنامهٔ مدل‌ها (برای انتخاب بهتر)":
      "Model track record (for better choices)",
  "کارها و تست‌های زمان‌بندی‌شده":
      "Scheduled jobs and tests",
  "کارهای خودکار (زمان‌بندی‌شده)":
      "Automatic jobs (scheduled)",
  "کارهای معوق":
      "Pending work",
  "کارهای معوق TaskMAN رو انجام بده":
      "Do the pending TaskMAN work",
  "کارهای معوق هوش مصنوعی":
      "Pending AI work",
  "کامنت":
      "Comment",
  "کامنت باز":
      "Open comments",
  "کامنت بازی نیست.":
      "No open comments.",
  "کامنت بسته شد":
      "Comment closed",
  "کامنت بسته شود":
      "Close the comment",
  "کامنت جدید":
      "New comment",
  "کامنت دوباره باز شد":
      "Comment reopened",
  "کامنت مدرک":
      "Document comment",
  "کامنتی نیست.":
      "No comments.",
  "کامنت‌دار":
      "With comments",
  "کامنت‌شیت":
      "Comment sheet",
  "کامنت‌شیت {0} Rev {1}":
      "Comment sheet {0} Rev {1}",
  "کامنت‌شیتی نرسیده است.":
      "No comment sheet has arrived.",
  "کامنت‌شیت‌ها":
      "Comment sheets",
  "کامنت‌شیت‌ها ({0})":
      "Comment sheets ({0})",
  "کامنت‌ها ({0} باز)":
      "Comments ({0} open)",
  "کامنت‌های باز":
      "Open comments",
  "کد":
      "Code",
  "کد (مثلاً A یا 1)":
      "Code (e.g. A or 1)",
  "کد {0}{1}":
      "Code {0}{1}",
  "کد اتصال رایانه":
      "Computer pairing code",
  "کد بازبینی":
      "Review code",
  "کد بازبینی: {0} {1}":
      "Review code: {0} {1}",
  "کد داخلی":
      "Internal code",
  "کد داخلی (یکتا در پروژه)":
      "Internal code (unique in the project)",
  "کد داخلی *":
      "Internal code *",
  "کد مدرک":
      "Document code",
  "کد هر مرحله برای هر طرف جدا نوشته می‌شود و فقط در همین پروژه معنی دارد.":
      "Each stage's code is written separately for each party and has meaning only in this project.",
  "کد پروژه":
      "Project code",
  "کد پروژه (داخلی)":
      "Project code (internal)",
  "کد پروژه نزد کارفرما":
      "Client's project code",
  "کد کارفرما":
      "Client code",
  "کد یا عنوان":
      "Code or title",
  "کد، عنوان، دیسیپلین":
      "Code, title, discipline",
  "کدام مدل (با نامی که به آن داده‌اید)، شما یا شخص دیگری نامش روی اسناد، نامه‌ها و ترنسمیتال‌ها بیاید؟":
      "Which model (by the name you gave it), you or someone else should be named on documents, letters and transmittals?",
  "کدام هوش مصنوعی، چه کاری":
      "Which AI, what work",
  "کدنویسی":
      "Coding",
  "کدهای بازبینی این کارفرما و برند درگاه را تعیین کنید":
      "Set this client's review codes and the portal branding",
  "کدهای بازبینی کارفرما":
      "Client review codes",
  "کل مدارک: {0}":
      "Total documents: {0}",
  "کل: {0}":
      "Total: {0}",
  "کلاینت: {0}":
      "Client: {0}",
  "کلید (فقط همین یک بار نمایش داده می‌شود)":
      "Key (shown only this once)",
  "کلید اتصال؛ خالی یعنی بدون تغییر":
      "Connection key; empty means unchanged",
  "کلید ایجنت":
      "Agent key",
  "کلید جدید":
      "New key",
  "کلید جدید برای یک هوش مصنوعی":
      "New key for an AI",
  "کلید ساخته شد":
      "Key created",
  "کم":
      "Low",
  "کنار گذاشته":
      "Set aside",
  "کنار گذاشته‌شده‌ها":
      "Excluded",
  "کنترل‌کننده":
      "Checked by",
  "کند":
      "Slow",
  "کپی":
      "Copy",
  "کپی شد":
      "Copied",
  "کپی متن زمینه (همهٔ پروژه‌ها)":
      "Copy context text (all projects)",
  "کپی متن زمینهٔ یک پروژه":
      "Copy one project's context text",
  "کپی موقت روی سرور: {0} از {1} مگابایت":
      "Temporary copies on the server: {0} of {1} MB",
  "کیفیت (۰ تا ۱۰۰؛ خالی = ارزیابی نشده)":
      "Quality (0 to 100; empty = not evaluated)",
  "کیفیت {0}":
      "Quality {0}",
  "گام‌ها (هر خط یک مورد)":
      "Steps (one per line)",
  "گزارش":
      "Report",
  "گزارش امروز":
      "Today's report",
  "گزارش در دسترس نیست (اتصال به سرور لازم است): {0}":
      "The report is not available (a server connection is needed): {0}",
  "گزارش روزانه":
      "Daily report",
  "گزارش روزانه و خواندن ایمیل با هر بازدید از سرور اجرا می‌شوند. برای اجرای دقیق، این آدرس را در cPanel → Cron Jobs هر ۵ دقیقه صدا بزنید (wget -q -O- \"آدرس\").":
      "The daily report and email reading run with each visit to the server. For exact timing, call this address every 5 minutes in cPanel → Cron Jobs (wget -q -O- \"address\").",
  "گزارش روزانه، ربات‌ها و ایمیل":
      "Daily report, bots and email",
  "گزارش روزانه، سؤال از اسناد، ثبت تسک و ویس از پیام‌رسان":
      "Daily report, questions about documents, tasks and voice notes from the messenger",
  "گزارش فضای ذخیره‌سازی":
      "Storage report",
  "گزارش پیشرفت":
      "Progress report",
  "گزارش‌شده = عددی که خود مدل فرستاده؛ تخمینی = شمارش سرور از فراخوانی ابزارها.":
      "Reported = the number the model itself sent; estimated = the server's count from tool calls.",
  "گزارش‌شده: {0} / {1}":
      "Reported: {0} / {1}",
  "گزارش‌ها":
      "Reports",
  "گزارش‌های جدیدتر":
      "Newer reports",
  "گزارش‌های قدیمی‌تر":
      "Older reports",
  "گوشی (اندروید)":
      "Phone (Android)",
  "گیرنده":
      "Recipient",
  "یادداشت":
      "Note",
  "یادداشت برای تاریخچه (اختیاری)":
      "Note for the history (optional)",
  "یادداشت سریع":
      "Quick note",
  "۱. برنامهٔ TaskMAN-Storage را روی رایانه دانلود و اجرا کنید:":
      "1. Download and run the TaskMAN-Storage program on the computer:",
  "۱. متن زمینه را کپی و در چت مدل بچسبانید و درخواستتان را بنویسید.\n۲. مدل یک بلوک JSON برمی‌گرداند؛ آن را در «اعمال خروجی AI» بچسبانید.":
      "1. Copy the context text, paste it into the model's chat and write your request.\n2. The model returns a JSON block; paste it into \"Apply AI output\".",
  "۲. نشانی سرور:":
      "2. Server address:",
  "۳. کد اتصال ({0} دقیقه اعتبار دارد):":
      "3. Pairing code (valid for {0} minutes):",
  "۳۰ روز اخیر":
      "Last 30 days",
  "۴. پوشهٔ ذخیره را انتخاب کنید و «شروع با ویندوز» را تأیید کنید. تا وقتی برنامه روشن است رایانه «روشن و وصل» دیده می‌شود.":
      "4. Choose the storage folder and confirm \"Start with Windows\". While the program is running, the computer is shown as \"On and connected\".",
  "• بدون پروژه (تماس/پیامک/پیام): {0}\n• توضیحات پردازش‌نشده (برای ساخت زیرتسک): {1}\n• پروژه‌های با خلاصهٔ قدیمی: {2}":
      "• No project (calls/SMS/messages): {0}\n• Unprocessed notes (to create subtasks): {1}\n• Projects with a stale brief: {2}",
  "← من":
      "← me",
  "⏳ منتظر اینترنت برای ارسال":
      "⏳ Waiting for internet to send",
  "⏳ منتظر پردازش هوش مصنوعی (ساخت زیرتسک از کارهای بعدی)":
      "⏳ Waiting for AI processing (creating subtasks from next steps)",
  // 1.7 data layer & mobile (widgets, reminders, attachments)
  "{0} · موعد {1}":
      "{0} · due {1}",
  "{0} دقیقه دیگر":
      "in {0} minutes",
  "{0} روز دیگر":
      "in {0} days",
  "{0} ساعت دیگر":
      "in {0} hours",
  "امروز و عقب‌افتاده":
      "Today and overdue",
  "انتخاب از گالری":
      "Choose from gallery",
  "ثبت سریع در صندوق ورودی":
      "Quick add to inbox",
  "در صندوق ورودی ثبت شد":
      "Saved to the inbox",
  "سهم من انجام شد":
      "my part is done",
  "{0} انتخاب‌شده":
      "{0} selected",
  "{0} باز · {1} عقب":
      "{0} open · {1} late",
  "{0} توکن هوش مصنوعی":
      "{0} AI tokens",
  "{0} جمع":
      "{0} total",
  "{0} دقیقه":
      "{0} min",
  "{0} دقیقه قبل":
      "{0} min before",
  "{0} روز فاصله":
      "{0} days lag",
  "{0} روز قبل":
      "{0} days before",
  "{0} ساعت قبل":
      "{0} hours before",
  "{0} ساعت و {1} دقیقه":
      "{0} h {1} min",
  "{0} سالم · {1} هشدار · {2} خطا":
      "{0} ok · {1} warnings · {2} errors",
  "{0} هفته قبل":
      "{0} weeks before",
  "{0}٪ از تخمین":
      "{0}% of estimate",
  "آبان":
      "Aban",
  "آخرین فعالیت":
      "Last activity",
  "آذر":
      "Azar",
  "ارجاع‌داده‌شده توسط من":
      "Delegated by me",
  "اردیبهشت":
      "Ordibehesht",
  "از":
      "From",
  "از قالب":
      "From template",
  "اسفند":
      "Esfand",
  "امروز":
      "Today",
  "امروز من":
      "My today",
  "انتخاب افراد":
      "Choose people",
  "انتقال به پوشه":
      "Move to folder",
  "انجام فوری":
      "Do now",
  "اولویت":
      "Priority",
  "اولویت {0}":
      "Priority {0}",
  "اولین نفر که تمام کند":
      "First one to finish",
  "این تسک منتظر تسک دیگری نیست.":
      "This task does not wait for another task.",
  "این تسک منتظر کدام تسک است؟":
      "Which task does this task wait for?",
  "این هفته":
      "This week",
  "بار کاری هر نفر":
      "Workload per person",
  "باز کردن دوباره":
      "Reopen",
  "بازهٔ موعد:":
      "Due range:",
  "بالا":
      "High",
  "بالاتر":
      "Move up",
  "بدون تاریخ پایان":
      "No end date",
  "بدون تکرار":
      "No repeat",
  "بدون موعد — برای تعیین تاریخ روی یک روز بکشید":
      "No due date — drag onto a day to set it",
  "بدون پوشه":
      "No folder",
  "برای امروز کاری ثبت نشده":
      "Nothing due today",
  "برداشتن سنجاق":
      "Unpin",
  "برچسب":
      "Tag",
  "برچسب جدید":
      "New tag",
  "بهمن":
      "Bahman",
  "به‌خاطر تسکی که این تسک منتظر آن است، پایان پیش‌بینی‌شده {0} است{1}.":
      "Because of a task this one waits for, the projected finish is {0}{1}.",
  "تا":
      "To",
  "تاریخ: امروز، فردا، پس‌فردا، شنبه…جمعه، هفته بعد، ۱۵ آذر، ۱۴۰۳/۰۹/۱۵\nساعت: ساعت ۱۰، ۱۰:۳۰، صبح، عصر، شب\nپروژه: #کد یا #نام_پروژه\nشخص: @نام (یا @من)\nاولویت: !فوری !بالا !عادی !کم یا !۳ تا !۰\nمهم: *\nبرچسب: +برچسب\nتکرار: هر روز، هر هفته، هر شنبه، هر ماه، هر ۲ روز":
      "Date: today, tomorrow, monday…sunday, next week, 1403/09/15 (Persian words also work)\nTime: at 10, 10:30, 9am, 5pm\nProject: #code or #project_name\nPerson: @name (or @me)\nPriority: !urgent !high !normal !low or !3 to !0\nImportant: *\nTag: +tag\nRepeat: every day, every week, every monday, every month, every 2 days",
  "تخمین":
      "Estimate",
  "تخمین زمان":
      "Time estimate",
  "تخمین زمان (دقیقه)":
      "Time estimate (minutes)",
  "ترتیب دستی":
      "Manual order",
  "تسک":
      "Task",
  "تسک «{0}» ساخته شد":
      "Task \"{0}\" created",
  "تسک سریع: «تماس با پیمانکار فردا ساعت ۱۰ #کد @نام !فوری +برچسب»":
      "Quick task: \"Call contractor tomorrow 10am #code @name !urgent +tag\"",
  "تسک‌های عمومی":
      "General tasks",
  "تعداد دفعات":
      "Number of times",
  "تعیین مسئول":
      "Assign",
  "تعیین موعد":
      "Set due date",
  "تغییر نام":
      "Rename",
  "تغییر نام پوشه":
      "Rename folder",
  "تمام روز":
      "All day",
  "توقف":
      "Stop",
  "توقف زمان‌سنج":
      "Stop timer",
  "تکرار":
      "Repeat",
  "تکرار و یادآوری":
      "Repeat and reminders",
  "تیر":
      "Tir",
  "تیمی":
      "Team",
  "ثبت دستی":
      "Log manually",
  "ثبت دستی زمان":
      "Log time manually",
  "ج":
      "F",
  "جدیدترین":
      "Newest",
  "جمعه":
      "Friday",
  "حداقل اولویت":
      "Minimum priority",
  "حذف وابستگی":
      "Remove dependency",
  "حذف پوشه":
      "Delete folder",
  "حذف یا بعداً":
      "Drop or later",
  "خرداد":
      "Khordad",
  "خصوصی":
      "Private",
  "خطر تأخیر":
      "Delay risk",
  "د":
      "M",
  "داشبورد":
      "Dashboard",
  "در این روز تسکی نیست":
      "No tasks on this day",
  "دریافت وضعیت ممکن نشد: {0}":
      "Could not get the status: {0}",
  "دقیقه":
      "Minutes",
  "دلیل مسدود بودن":
      "Why is it blocked?",
  "دوشنبه":
      "Monday",
  "دی":
      "Dey",
  "ذخیره به‌عنوان قالب":
      "Save as template",
  "ذخیرهٔ فیلتر فعلی به‌عنوان نما":
      "Save current filter as a view",
  "راهنما":
      "Help",
  "رنگ":
      "Color",
  "رنگ پوشه":
      "Folder color",
  "روز":
      "day",
  "روز {0}":
      "day {0}",
  "روز ماه (۱ تا ۳۱)":
      "Day of month (1 to 31)",
  "زمان ثبت شد":
      "Time logged",
  "زمان صرف‌شده":
      "Time spent",
  "س":
      "T",
  "ساخت تسک از قالب":
      "New task from template",
  "ساعت":
      "Hours",
  "ساعت (اختیاری)":
      "Time (optional)",
  "سلامت سیستم":
      "System health",
  "سنجاق به بالا":
      "Pin to top",
  "سه‌شنبه":
      "Tuesday",
  "ش":
      "Sa",
  "شروع":
      "Start",
  "شروع زمان‌سنج":
      "Start timer",
  "شنبه":
      "Saturday",
  "شهریور":
      "Shahrivar",
  "طبق تقویم":
      "By calendar",
  "عادی":
      "Normal",
  "عقب‌افتاده":
      "Overdue",
  "عکس {0}":
      "Photo {0}",
  "عکس پیوست شد":
      "Photo attached",
  "عکس گرفته نشد: {0}":
      "Could not take the photo: {0}",
  "فوری":
      "Urgent",
  "قالب":
      "Template",
  "لغو شده":
      "Cancelled",
  "مسدود":
      "Blocked",
  "همین حالا":
      "now",
  "ویجت":
      "Widget",
  "چه کاری باید انجام شود؟":
      "What needs to be done?",
  "کاری برای امروز نیست":
      "Nothing for today",
  "گرفتن عکس":
      "Take a photo",
  "یادآوری":
      "Reminder",
  "یادآوری تسک‌ها":
      "Task reminders",
  "یادآوری موعد تسک‌هایی که به شما سپرده شده":
      "Due-date reminders for tasks assigned to you",
  "فروردین":
      "Farvardin",
  "فهرست":
      "List",
  "فهرست افراد هنوز دریافت نشده است.":
      "The people list has not been received yet.",
  "فوری و مهم":
      "Urgent and important",
  "فوری، کم‌اهمیت":
      "Urgent, less important",
  "فیلتر":
      "Filter",
  "قالب ذخیره شد":
      "Template saved",
  "لغو انتخاب":
      "Clear selection",
  "ماتریس آیزنهاور":
      "Eisenhower matrix",
  "ماه":
      "month",
  "ماه بعد":
      "Next month",
  "ماه قبل":
      "Previous month",
  "ماهانه (روز ماه شمسی)":
      "Monthly (Jalali day of month)",
  "مرتب‌سازی":
      "Sort",
  "مرداد":
      "Mordad",
  "مسئول":
      "Assignee",
  "مسئول (تسک خصوصی فقط یک نفر)":
      "Assignee (a private task has one person)",
  "مسئول:":
      "Assignee:",
  "مسئولان":
      "Assignees",
  "منتظر بررسی":
      "Waiting for review",
  "منتظر تسک…":
      "Waits for…",
  "مهر":
      "Mehr",
  "مهم":
      "Important",
  "مهم، غیرفوری":
      "Important, not urgent",
  "مهم‌های هر پروژه":
      "Important per project",
  "مورد جدید چک‌لیست":
      "New checklist item",
  "ناظر":
      "Watcher",
  "ناظران":
      "Watchers",
  "ناظران:":
      "Watchers:",
  "نام این نما":
      "Name of this view",
  "نام قالب":
      "Template name",
  "نشانه‌های تسک سریع":
      "Quick task tokens",
  "نما":
      "View",
  "نماهای ذخیره‌شده":
      "Saved views",
  "نه فوری نه مهم":
      "Neither urgent nor important",
  "نوبت بعد از روز انجام شمرده می‌شود.":
      "The next one is counted from the day it is done.",
  "نوبت بعد طبق تقویم ساخته می‌شود، چه انجام شده باشد چه نه.":
      "The next one is created by the calendar, done or not.",
  "نوشتن پیام…":
      "Write a message…",
  "نوع تکرار":
      "Repeat type",
  "نیاز به بررسی":
      "Needs attention",
  "هر {0}":
      "Every {0}",
  "هر {0} {1}":
      "Every {0} {1}s",
  "هر چند بار (فاصله)":
      "Every (interval)",
  "هر چند روز یک بار":
      "Every few days",
  "هفته":
      "week",
  "هفتگی":
      "Weekly",
  "همه باید تمام کنند":
      "Everyone must finish",
  "همه‌چیز سالم است":
      "Everything is healthy",
  "هنوز قالبی ذخیره نشده. از منوی یک تسک «ذخیره به‌عنوان قالب» را بزنید.":
      "No templates yet. Use \"Save as template\" in a task's menu.",
  "وابستگی‌ها":
      "Dependencies",
  "واگذاری":
      "Delegate",
  "ویرایش مورد":
      "Edit item",
  "ویس":
      "Voice",
  "پ":
      "Th",
  "پاک کردن":
      "Clear",
  "پاک کردن فیلترها":
      "Clear filters",
  "پایین‌تر":
      "Move down",
  "پروژهٔ بایگانی‌شده‌ای نیست.":
      "No archived projects.",
  "پس از انجام":
      "After completion",
  "پنجشنبه":
      "Thursday",
  "پوشهٔ «{0}» حذف شود؟ پروژه‌هایش حذف نمی‌شوند و بدون پوشه می‌مانند.":
      "Delete folder \"{0}\"? Its projects are kept, without a folder.",
  "پوشهٔ جدید":
      "New folder",
  "پیش‌فرض من":
      "My default",
  "چ":
      "W",
  "چند برچسب را با ویرگول جدا کنید":
      "Separate several tags with commas",
  "چهارشنبه":
      "Wednesday",
  "چک‌لیست":
      "Checklist",
  "کارهای من":
      "My tasks",
  "کانبان":
      "Kanban",
  "کرون، ربات‌ها، ایمیل، فضاهای ذخیره، یادآوری‌ها، نسخه‌ها":
      "Cron, bots, email, storages, reminders, versions",
  "گزارشی دریافت نشد.":
      "No report received.",
  "گفتگو":
      "Discussion",
  "ی":
      "Su",
  "یادآوری در زمان مشخص":
      "Remind at a set time",
  "یادآوری‌های «قبل از موعد» فقط وقتی موعد تعیین شده باشد کار می‌کنند.":
      "\"Before due\" reminders only work when a due date is set.",
  "یادداشت (اختیاری)":
      "Note (optional)",
  "یکشنبه":
      "Sunday",
  'تعهد': 'Commitment',
  'اتصال API هوش مصنوعی': 'AI API connection',
  'نوع API': 'API type',
  'سازگار با OpenAI': 'OpenAI-compatible',
  'بومی Claude': 'Native Claude',
  'بومی Gemini': 'Native Gemini',
  'اتصال بومی فقط پردازش متن دارد.': 'Native connections support text processing only.',
  // 2.1 files experience
  "قواعد اسناد (برای همهٔ AIها یکسان)": "Document rules (the same for every AI)",
  "الگوی مسیر اسناد رسمی": "Path template of official documents",
  "زبان نام پوشه‌ها": "Folder name language",
  "نام پوشهٔ فضای کار AI": "AI workspace folder name",
  "اسکریپت‌ها و فایل‌های کمکی AI اینجا می‌روند، نه میان اسناد.": "AI scripts and helper files go here, not among the documents.",
  "مسیر اسناد رسمی را سرور تعیین کند": "Let the server choose official document paths",
  "پوشه‌ای که AI یا کاربر هنگام آپلود می‌دهد نادیده گرفته می‌شود.": "The folder given by an AI or a user at upload is ignored.",
  "تغییر قواعد اسناد فقط برای مدیر پروژه است.": "Only a project manager can change document rules.",
  "ساماندهی پرونده": "Organize project files",
  "نماهای دیگر": "Other views",
  "تنظیمات اسناد پروژه و نمای پیش‌فرض": "Project document settings and default view",
  "پوشه‌ای": "Folders",
  "دفتر مدارک": "Document register",
  "دسته‌بندی": "Categories",
  "فضای کار AI": "AI workspace",
  "دسترسی سریع": "Quick access",
  "دسترسی سریع · {0} مورد نیازمند توجه": "Quick access · {0} need attention",
  "اخیر ({0})": "Recent ({0})",
  "نیازمند توجه:": "Needs attention:",
  "نمایش در پوشه": "Show in folder",
  "{0}: فایل‌های کمکی AI (اسکریپت، داده، لاگ)؛ جزو اسناد رسمی نیستند.": "{0}: AI helper files (scripts, data, logs); not official documents.",
  "بازگشت به اسناد": "Back to documents",
  "{0} فایل آپلود شد. آخرین: {1}": "{0} files uploaded. Last: {1}",
  "نمایش": "Show",
  "این فایل قبلاً وجود داشت": "This file already existed",
  "این فایل قبلاً وجود داشت: {0}": "This file already existed: {0}",
  "نسخهٔ جدید سند {0} شد": "Became a new version of document {0}",
  "فایل در «{0}» قرار گرفت": "File placed in “{0}”",
  "انتقال به مسیر دیگر": "Move to another path",
  "مسیر جدید فایل در پروژه": "New path of the file in the project",
  "انتقال": "Move",
  "انتقال به مسیر استاندارد": "Move to the standard path",
  "تبدیل به نسخهٔ جدید سند": "Becomes a new version of the document",
  "ادغام در سند": "Merge into document",
  "پیوستن به سند (فرمت دیگر یا شیت)": "Attach to document (other format or sheet)",
  "انتقال به فضای کار AI": "Move to the AI workspace",
  "نسخهٔ تکراری (پنهان می‌شود)": "Duplicate copy (hidden)",
  "تعیین دسته": "Set category",
  "ثبت کد مدرک": "Set document code",
  "بدون تغییر": "No change",
  "همهٔ تغییرات این ساماندهی برگردانده شود؟": "Undo every change of this reorganization?",
  "بازگردانی": "Undo",
  "بازگردانی شد: {0} مورد": "Undone: {0} items",
  "هیچ فایلی حذف نمی‌شود.": "No file is deleted.",
  "فایل‌ها فقط جابه‌جا، به سند خودشان وصل یا در فضای کار AI گذاشته می‌شوند. همهٔ نسخه‌ها و تاریخچه می‌مانند و کل کار با «بازگردانی» برمی‌گردد.": "Files are only moved, linked to their document or put in the AI workspace. All versions and history stay, and “Undo” reverts the whole change.",
  "تغییرات برگردانده شد.": "The changes were undone.",
  "{0} مورد اعمال شد.": "{0} items applied.",
  "{0} مورد انجام نشد:": "{0} items were not applied:",
  "بررسی دوباره": "Check again",
  "پرونده مرتب است؛ پیشنهادی برای ساماندهی نیست.": "The project files are in order; nothing to reorganize.",
  "فهرست کامل نیست؛ بعد از اعمال این بخش، «بررسی دوباره» بقیه را نشان می‌دهد.": "The list is not complete; after applying this part, “Check again” shows the rest.",
  "{0} از {1} انتخاب شده": "{0} of {1} selected",
  "ساماندهی پرونده — {0}": "Organize project files — {0}",
  "ساماندهی پرونده فقط برای مدیر پروژه است.": "Only a project manager can reorganize project files.",
  "پیشنهاد ساماندهی دریافت نشد: {0}": "Could not get the reorganization plan: {0}",
  "اعمال ({0})": "Apply ({0})",
  "{0} شیت": "{0} sheets",
  "شیت {0}": "Sheet {0}",
  "شیت": "Sheet",
  "فایل اصلی (نرم‌افزاری)": "Native file",
  "پیوست": "Attachment",
  "جزء سند": "Document part",
  "سند اصلی": "Main document",
  "اجزای سند دریافت نشد: {0}": "Could not load the document parts: {0}",
  "این سند جزء دیگری ندارد.": "This document has no other parts.",
  'تبدیل به نسخهٔ قبلی همان سند': 'Becomes an earlier version of the same document',
  'ثبت کد و دیسیپلین مدرک': 'Set document code and discipline',
  'نیاز به بررسی دستی': 'Needs manual review',
  "حافظهٔ تکراری پیدا نشد.": "No duplicate memories found.",
  "{0} حافظهٔ تکراری": "{0} duplicate memories",
  "حذف {0} نسخهٔ تکراری": "Remove {0} duplicate copies",
  "حذف تکراری‌ها": "Remove duplicates",
  "تکراری‌ها حذف شدند؛ تاریخچه می‌ماند.": "Duplicates removed; history is kept.",
  "از حافظهٔ پروژه بپرس": "Ask the project memory",
  "مثلاً: عمق فونداسیون چقدر تصویب شد؟": "e.g. what foundation depth was approved?",
  "حافظه‌های جایگزین‌شده و منقضی را هم نشان بده": "Also show replaced and expired memories",
  "یافتن تکراری‌ها": "Find duplicates",
  "چیزی در حافظه پیدا نشد.": "Nothing found in memory.",
  "تأییدشده": "Confirmed",
  "پیشنهاد AI": "AI proposal",
  "جایگزین شده": "Replaced",
  "سراسری": "Global",
  "شرکت خودمان": "Our company",
  "شرکت جدید": "New company",
  "ویرایش شرکت": "Edit company",
  "نام رسمی شرکت": "Official company name",
  "نام مخفف": "Abbreviation",
  "لوگو انتخاب شد": "Logo selected",
  "انتخاب لوگو (PNG/JPEG)": "Choose logo (PNG/JPEG)",
  "این شرکت از قبل در بانک بود.": "This company was already in the bank.",
  "شرکت تازه‌ای در شناسنامهٔ پروژه‌ها نبود.": "No new company in the project profiles.",
  "این {0} شرکت از شناسنامهٔ پروژه‌ها به بانک اضافه شوند؟\n{1}": "Add these {0} companies from the project profiles to the bank?\n{1}",
  "بانک شرکت‌ها": "Company bank",
  "ورود از شناسنامهٔ پروژه‌ها": "Import from project profiles",
  "جستجوی شرکت": "Search companies",
  "هنوز شرکتی در بانک نیست.": "No companies in the bank yet.",
  "{0} این پروژه": "{0} of this project",
  "شرکت جدید…": "New company…",
  "هنوز مشخص نیست": "Not known yet",
  "در این پروژه ندارد": "None in this project",
  "ارکان پروژهٔ {0}": "Parties of {0}",
  "برای هر نقش، شرکت را از بانک انتخاب کنید؛ نام و لوگوی آن در شناسنامه و سربرگ اسناد می‌آید.": "Pick a company from the bank for each role; its name and logo go into the profile and document headers.",
  "تعیین نشده": "Not set",
  "نگارش و لحن": "Writing and tone",
  "قالب ارائه، جدول و نقشه": "Presentation, tables and drawings",
  "کدگذاری، نام فایل و بازنگری": "Coding, file names and revisions",
  "ورودی‌های طراحی": "Design inputs",
  "روش محاسبه و ثبت تصمیم": "Calculation method and decision record",
  "هماهنگی بین رشته‌ها": "Interdisciplinary coordination",
  "کنترل پیش از صدور": "Pre-issue checks",
  "مرز قواعد مشترک و قراردادی": "Shared vs. contract-specific rules",
  "موارد متعارض برای تصمیم": "Conflicts to decide",
  "پارادایم طراحی": "Design paradigm",
  "پیشنهاد تازه از {0}": "New proposal from {0}",
  "تأیید و انتشار": "Approve and publish",
  "هنوز پارادایم تأییدشده‌ای نیست.": "No approved design paradigm yet.",
  "از یکی از هوش‌های مصنوعی بخواهید از آخرین اسناد تأییدشده پیش‌نویس آن را بسازد.": "Ask one of the AIs to draft it from the latest approved documents.",
  "نسخهٔ {0} · تأیید: {1}": "Version {0} · approved by {1}",
  "ارکان پروژه": "Project parties",
  "ارکان پروژهٔ «{0}» (کارفرما، مشاور، پیمانکار، شرکت خودمان، ناظر) را الان از بانک شرکت‌ها تعیین می‌کنید؟": "Set the parties of “{0}” (client, consultant, contractor, our company, supervisor) from the company bank now?",
  "نام و لوگوی کارفرماها، مشاوران و پیمانکاران برای همهٔ پروژه‌ها": "Names and logos of clients, consultants and contractors for all projects",
  "مرجع مشترک طراحی و نگارش اسناد مهندسی": "Shared reference for designing and writing engineering documents",
  "قراردادها": "Contracts",
  "قرارداد جدید": "New contract",
  "ویرایش قرارداد": "Edit contract",
  "قراردادها و سررسیدهای همهٔ پروژه‌ها": "Contracts and due dates of all projects",
  "در حال اجرا": "Active",
  "تعلیق": "Suspended",
  "خاتمه‌یافته": "Completed",
  "فسخ‌شده": "Terminated",
  "ما": "Us",
  "طرفین": "Both parties",
  "بدون مبنا": "No base date",
  "پس از امضا": "After signing",
  "پس از شروع": "After start",
  "نسبت به پایان": "Relative to the end",
  "سررسیدهای ۳۰ روز آینده": "Due in the next 30 days",
  "{0} مورد": "{0} items",
  "پایان مدت قرارداد": "End of contract",
  "قراردادی ثبت نشده است.": "No contracts yet.",
  "پایان: {0}": "Ends: {0}",
  "{0} عقب‌افتاده": "{0} overdue",
  "قرارداد فسخ شود؟ پس از فسخ دیگر قابل ویرایش نیست.": "Terminate this contract? It cannot be edited afterwards.",
  "تسک ساخته شد.": "Task created.",
  "تسک این تعهد قبلاً ساخته شده است.": "This obligation already has a task.",
  "این تعهد حذف شود؟": "Delete this obligation?",
  "پیش‌پرداخت": "Advance payment",
  "حسن انجام کار": "Retention",
  "مالیات بر ارزش افزوده": "VAT",
  "مهلت پرداخت": "Payment term",
  "{0} روز": "{0} days",
  "تاریخ امضا": "Signing date",
  "تاریخ شروع": "Start date",
  "تاریخ پایان": "End date",
  "تعهد جدید": "New obligation",
  "برای شروع اجرا، تاریخ امضا را در ویرایش قرارداد ثبت کنید.": "To activate the contract, set its signing date in the edit form.",
  "موضوع و شرح خدمات": "Scope of work",
  "تعهدی ثبت نشده است.": "No obligations yet.",
  "بند {0}": "Clause {0}",
  "موضوعیت ندارد": "Not applicable",
  "انجام: {0}": "Done: {0}",
  "تسک دارد": "Has a task",
  "ساخت تسک": "Create task",
  "ویرایش تعهد": "Edit obligation",
  "شرح تعهد": "Obligation",
  "بند قرارداد": "Contract clause",
  "مبنای موعد": "Due date base",
  "چند روز بعد (منفی = قبل)": "Days after (negative = before)",
  "روز کاری (بدون پنجشنبه و جمعه)": "Working days (Thursday and Friday off)",
  "موعد ثابت (به‌جای محاسبه)": "Fixed due date (instead of calculated)",
  "از پیشنهاد موفق": "From a won proposal",
  "نوع قرارداد": "Contract kind",
  "تعهدات اولیه بر اساس نوع قرارداد ساخته می‌شود.": "The kind decides the starting obligations.",
  "شماره قرارداد": "Contract number",
  "خالی = شماره خودکار": "Empty = automatic number",
  "کارفرما از بانک شرکت‌ها": "Client from the company bank",
  "نام کارفرما": "Client name",
  "مبلغ بدون مالیات": "Amount without VAT",
  "پیش‌پرداخت (٪)": "Advance payment (%)",
  "حسن انجام کار (٪)": "Retention (%)",
  "مالیات بر ارزش افزوده (٪)": "VAT (%)",
  "مهلت پرداخت (روز)": "Payment term (days)",
  "مدت (ماه)": "Duration (months)",
  "تمدید (روز)": "Extension (days)",
  "تاریخ پایان ثابت (به‌جای محاسبه)": "Fixed end date (instead of calculated)",
  "ثبت صدور ویرایش": "Register an issue",
  "شرح تغییرات": "What changed",
  "تاریخ صدور": "Issue date",
  "نتیجهٔ بررسی کارفرما — Rev {0}": "Client review result — Rev {0}",
  "کد بررسی": "Review code",
  "شمارهٔ نامه یا کامنت‌شیت": "Letter or comment sheet number",
  "نظرات": "Comments",
  "تاریخ پاسخ": "Reply date",
  "پیوست کامنت‌شیت": "Attach comment sheet",
  "{0} فایل ثبت‌شده": "{0} saved files",
  "دفتر ویرایش‌ها": "Revision register",
  "کد کارفرما: {0}": "Client code: {0}",
  "هنوز ویرایشی صادر نشده است. ترنسمیتال و درگاه کارفرما خودکار اینجا ثبت می‌شوند.": "Nothing issued yet. Transmittals and the client portal are registered here automatically.",
  "مهلت پاسخ گذشته": "Reply overdue",
  "در انتظار پاسخ کارفرما": "Waiting for the client's reply",
  "ویرایش قبلی": "Previous issue",
  "صدور: {0}": "Issued: {0}",
  "ترنسمیتال {0}": "Transmittal {0}",
  "مهلت پاسخ: {0}": "Reply due: {0}",
  "پاسخ: {0}": "Reply: {0}",
  "{0} پیوست": "{0} attachments",
  "ثبت نتیجهٔ بررسی": "Record review result",
  "ویرایش نتیجهٔ بررسی": "Edit review result",
  "شماره‌گذاری اسناد کارفرما": "Client document numbering",
  "الگو": "Pattern",
  "پیشوند {PREFIX}": "Prefix {PREFIX}",
  "کد پروژه نزد کارفرما {PRJ}": "Client's project code {PRJ}",
  "تعداد رقم {SEQ}": "Digits of {SEQ}",
  "{DISC} دیسیپلین، {TYP} نوع سند، {JYY} و {JMM} سال و ماه شمسی، {SEQ} شمارهٔ ردیف است. شماره‌های موجود تغییر نمی‌کنند.": "{DISC} is the discipline, {TYP} the document type, {JYY} and {JMM} the Jalali year and month, {SEQ} the serial. Existing numbers never change.",
  "همهٔ مدارک شمارهٔ کارفرما دارند.": "Every document has a client number.",
  "شمارهٔ کارفرما برای {0} مدرک": "Client numbers for {0} documents",
  "تخصیص شماره‌ها": "Assign numbers",
  "شماره‌ها ثبت شد.": "Numbers saved.",
  "تاریخ برنامه": "Planned date",
  "وزن": "Weight",
  "تعداد": "Quantity",
  "نرخ واحد": "Unit rate",
  "ساعت برآوردی": "Estimated hours",
  "تخصص": "Role",
  "ورود فهرست مدارک": "Import document list",
  "ثبت {0} مدرک": "Import {0} documents",
  "ردیف عنوان ستون‌ها": "Header row",
  "تطبیق ستون‌ها": "Match columns",
  "ندارد": "None",
  "جدید: {0} · به‌روزرسانی: {1} · خطا: {2}": "New: {0} · Update: {1} · Errors: {2}",
  "ردیف": "Row",
  "جدید": "New",
  "* شمارهٔ داخلی خودکار": "* internal number generated",
  "مقطوع (بودجهٔ CBS و وزن)": "Lump sum (CBS budget by weight)",
  "هر مدرک (تعداد × نرخ)": "Per document (quantity × rate)",
  "شناور با سقف قرارداد": "Floating under the contract ceiling",
  "ساعتی (نفر-ساعت × نرخ)": "Hourly (man-hours × rate)",
  "نظر کارفرما رسید": "Client commented",
  "اصلاحیه ارسال شد": "Resubmitted",
  "تأیید کارفرما": "Approved by client",
  "صدور جهت اجرا": "Issued for construction",
  "افزودن ردیف": "Add row",
  "مدل قیمت، CBS و قواعد پیشرفت": "Pricing model, CBS and progress rules",
  "مدل قیمت": "Pricing model",
  "ساختار شکست هزینه (CBS)": "Cost breakdown structure (CBS)",
  "شرح": "Description",
  "٪ مبلغ": "% of amount",
  "یا بودجه": "or budget",
  "نرخ نفر-ساعت": "Man-hour rates",
  "نرخ ساعتی": "Hourly rate",
  "درصد تجمعی هر مدرک بر اساس وضعیت آن": "Cumulative % of a document at each step",
  "پیشرفت دستی ٪ (خالی = از وضعیت سند)": "Manual progress % (empty = from the document)",
  "ردیف جدید": "New item",
  "ویرایش ردیف": "Edit item",
  "ثبت ساعت کار": "Log hours",
  "نام (خالی = خودم)": "Name (empty = me)",
  "شرح کار": "Work done",
  "ساعت‌های ثبت‌شده": "Logged hours",
  "ساعتی ثبت نشده است.": "No hours logged.",
  "{0} ساعت": "{0} hours",
  "این ردیف از قیمت قرارداد حذف شود؟ خود سند حذف نمی‌شود.": "Remove this item from the contract price? The document itself stays.",
  "قیمت و پیشرفت": "Price and progress",
  "مبلغ قرارداد": "Contract amount",
  "ارزش ردیف‌ها": "Value of items",
  "کارکرد": "Earned",
  "پیشرفت": "Progress",
  "ارزش ردیف‌ها از سقف قرارداد بیشتر است.": "The items exceed the contract ceiling.",
  "جمع ارزش ردیف‌ها با مبلغ قرارداد برابر نیست.": "The items do not add up to the contract amount.",
  "{0} مدرک اضافه شد.": "{0} documents added.",
  "افزودن مدارک MDL": "Add MDL documents",
  "ورود از Excel": "Import from Excel",
  "ردیف‌ها": "Items",
  "هنوز ردیفی قیمت‌گذاری نشده است.": "No priced items yet.",
  "{0} مدرک · {1}": "{0} documents · {1}",
  "برنامه: {0}": "Planned: {0}",
  "{0} از {1} ساعت": "{0} of {1} hours",
  "ارزش {0} · کارکرد {1} · {2}٪": "Value {0} · Earned {1} · {2}%",
  "ورود فهرست مدارک از Excel": "Import document list from Excel",
  "پاسخ کارفرما": "Client reply",
  "در انتظار پاسخ": "Waiting for reply",
  "CBS، ارزش مدارک و کارکرد بر اساس وضعیت سند": "CBS, value of documents and earned amount by document status",
  "باطل": "Void",
  "ارسال به کارفرما": "Sent to client",
  "رد کارفرما": "Rejected by client",
  "فاکتور شد": "Invoiced",
  "تسویه": "Paid",
  "پرداخت جزئی": "Partly paid",
  "پرداخت‌نشده": "Unpaid",
  "حواله": "Transfer",
  "نقد": "Cash",
  "چک": "Cheque",
  "کارت": "Card",
  "نزد ما": "In hand",
  "خوابانده به حساب": "Deposited",
  "وصول": "Cleared",
  "برگشتی": "Bounced",
  "عودت": "Returned",
  "ابطال‌شده": "Cancelled",
  "مهلت گذشته": "Overdue",
  "چک {0}": "Cheque {0}",
  "مالی قرارداد": "Contract finance",
  "موردی ثبت نشده است.": "Nothing here yet.",
  "فاکتورشده (بدون مالیات)": "Invoiced (without VAT)",
  "فاکتورنشده": "Not invoiced",
  "دریافت‌شده": "Received",
  "چک‌های وصول‌نشده": "Uncleared cheques",
  "ماندهٔ فاکتورها": "Open invoices",
  "حسن انجام کار نزد کارفرما": "Retention held by client",
  "پیش‌پرداخت دریافتی / مستهلک‌شده": "Advance received / recovered",
  "صورت‌وضعیت‌ها": "Statements",
  "صورت‌وضعیت جدید": "New statement",
  "صورت‌وضعیت {0}": "Statement {0}",
  "این دوره {0} · خالص {1}": "This period {0} · Net {1}",
  "فاکتورها": "Invoices",
  "فاکتور جدید": "New invoice",
  "دریافت‌ها و چک‌ها": "Receipts and cheques",
  "ثبت دریافت": "Register payment",
  "فاکتور پیش‌نویس": "Draft invoice",
  "مانده {0}": "Balance {0}",
  "مهلت {0}": "Due {0}",
  "سررسید {0}": "Due {0}",
  "تخصیص‌نیافته {0}": "Unallocated {0}",
  "چک: {0}": "Cheque: {0}",
  "باطل کردن": "Void",
  "این دریافت باطل شود؟ شماره‌اش باقی می‌ماند.": "Void this receipt? Its number stays used.",
  "ویرایش دریافت": "Edit receipt",
  "تاریخ دریافت": "Date received",
  "شمارهٔ چک": "Cheque number",
  "شمارهٔ پیگیری": "Reference number",
  "بانک": "Bank",
  "سررسید چک": "Cheque due date",
  "پیش‌پرداخت قرارداد": "Contract advance payment",
  "بابت فاکتور {0}": "For invoice {0}",
  "ویرایش فاکتور": "Edit invoice",
  "فاکتور": "Invoice",
  "مشتری": "Customer",
  "واحد": "Unit",
  "قیمت واحد": "Unit price",
  "تخفیف": "Discount",
  "مالیات ٪": "VAT %",
  "مالیات ٪ (خالی = قرارداد)": "VAT % (empty = contract)",
  "ثبت تأیید کارفرما": "Record client approval",
  "ثبت رد کارفرما": "Record client rejection",
  "پاسخ‌دهنده": "Answered by",
  "توضیح یا شمارهٔ نامه": "Note or letter number",
  "دلیل رد": "Reason for rejection",
  "ویرایش صورت‌وضعیت": "Edit statement",
  "از تاریخ": "From",
  "تا تاریخ": "To",
  "استهلاک پیش‌پرداخت (خالی = خودکار)": "Advance recovery (empty = automatic)",
  "حسن انجام کار ٪": "Retention %",
  "سایر کسورات": "Other deductions",
  "شرح سایر کسورات": "What the other deduction is",
  "کار اضافه یا تعدیل": "Extra work or adjustment",
  "صورت‌وضعیت": "Statement",
  "دوره {0} تا {1}": "Period {0} to {1}",
  "کارکرد تجمعی": "Cumulative work",
  "کارکرد قبلی": "Previous work",
  "این دوره": "This period",
  "مالیات {0}٪": "VAT {0}%",
  "استهلاک پیش‌پرداخت": "Advance recovery",
  "حسن انجام کار {0}٪": "Retention {0}%",
  "خالص قابل پرداخت": "Net payable",
  "ارسال برای تأیید کارفرما": "Send for client approval",
  "پیش‌نویس صورت‌وضعیت حذف شود؟": "Delete the draft statement?",
  "ساخت فاکتور": "Create invoice",
  "برگشت به پیش‌نویس": "Back to draft",
  "{0}٪ ← {1}٪": "{0}% → {1}%",
  "ارزش {0}": "Value {0}",
  "از قرارداد حذف شده": "Removed from the contract",
  "جمع": "Subtotal",
  "قابل پرداخت": "Payable",
  "مانده": "Balance",
  "فاکتور صادر شود؟ پس از صدور، شماره می‌گیرد و قابل ویرایش نیست.": "Issue the invoice? It gets a number and can no longer be edited.",
  "صدور فاکتور": "Issue invoice",
  "فاکتور ابطال شود؟ شماره‌اش دوباره استفاده نمی‌شود.": "Cancel the invoice? Its number is not used again.",
  "مالی": "Finance",
  "تراز مشتریان": "Customer balances",
  "سررسیدها": "Due",
  "بدهکار {0} · بستانکار {1} · چک وصول‌نشده {2}": "Debit {0} · Credit {1} · Uncleared {2}",
  "گردش حساب": "Ledger",
  "فاکتور (مالیات و مازاد بر قرارداد)": "Invoice (VAT and excess over the contract)",
  "دریافت": "Receipt",
  "بدهکار": "Debit",
  "بستانکار": "Credit",
  "تراز مشتریان، سررسیدها، فاکتورها و چک‌ها": "Customer balances, due dates, invoices and cheques",
  "صورت‌وضعیت، فاکتور، دریافت و چک": "Statements, invoices, payments and cheques",
  "فاکتور بدون قرارداد": "Invoice without a contract",
  "پروژهٔ فاکتور": "Project of the invoice",
  "دیدن قرارداد و تعهدات": "See the contract and obligations",
  "دیدن مالی": "See finance",
  "تأیید صورت‌وضعیت": "Approve statements",
  "درخواست سند": "Request documents",
  "درخواست‌های سند": "Document requests",
  "منتظر پاسخ کارفرما": "Waiting for the client",
  "پیشنهاد متقابل کارفرما": "Client counter-offer",
  "توافق شد": "Agreed",
  "رد کردیم": "Declined",
  "پس گرفته شد": "Withdrawn",
  "پیشنهاد ما": "Our offer",
  "پذیرش": "Accept",
  "پیشنهاد متقابل": "Counter-offer",
  "تازه": "New",
  "مبلغ بدون مالیات ({0})": "Amount without VAT ({0})",
  "تحویل، روز پس از توافق": "Delivery, days after agreement",
  "دلیل": "Reason",
  "افزودن به فهرست مدارک": "Add to the MDL",
  "کد سند (خالی = شمارهٔ بعدی)": "Document code (empty = next number)",
  "سند {0} اضافه شد": "Document {0} was added",
  "کارفرما سندی درخواست نکرده است.": "The client has not requested any document.",
  "در فهرست مدارک": "In the MDL",
  "نیاز: {0}": "Needed: {0}",
  "پیشنهاد مبلغ و زمان": "Offer amount and time",
  "{0} {1} × {2}": "{0} {1} × {2}",
};
