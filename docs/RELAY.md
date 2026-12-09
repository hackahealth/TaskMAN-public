# رله: دسترسی نسخه‌های وب هوش مصنوعی به سرور داخل ایران

Gemini وب، claude.ai و ChatGPT از سرورهای خارج از ایران به TaskMAN وصل می‌شوند. اگر هاست شما از خارج در دسترس نیست،
یک رلهٔ رایگان روی Cloudflare می‌سازید؛ آن‌ها به رله وصل می‌شوند و رله درخواست‌ها را به سرور شما می‌رساند.
فقط مسیرهای MCP، API و ورود از رله رد می‌شوند؛ وب‌اپ از رله باز نمی‌شود.

## ساخت (یک بار، حدود ۱۰ دقیقه)
1. در https://dash.cloudflare.com ثبت‌نام کنید (رایگان).
2. **Workers & Pages ← Create ← Create Worker** ← یک نام بدهید (مثلاً `taskman-relay`) ← **Deploy**.
3. **Edit code** ← همهٔ کد را پاک کنید و محتوای فایل `relay-worker.js` (در `TaskMAN-integrations`) را بچسبانید ← **Deploy**.
4. **Settings ← Variables and Secrets**:
   - `ORIGIN` (نوع Text): `https://task.example.com`
   - `RELAY_SECRET` (نوع **Secret**): از اپ TaskMAN ← هوش مصنوعی ← دکمهٔ «رله (Cloudflare)»
5. آدرس Worker را باز کنید (مثلاً `https://taskman-relay.NAME.workers.dev/relay-check`):
   - `"origin_status":"ok"` ← آماده است. در Gemini/claude.ai/ChatGPT آدرس `https://taskman-relay.NAME.workers.dev/mcp` را بدهید.
   - غیر از ok ← هاست شما اتصال از Cloudflare را هم نمی‌پذیرد. از پشتیبانی هاست بخواهید دسترسی خارجی (یا IPهای Cloudflare) را برای این زیردامنه باز کند.

## امنیت
- رله فقط با `RELAY_SECRET` درست، آدرس خودش را به سرور معرفی می‌کند؛ هر درخواست همچنان کلید یا ورود TaskMAN لازم دارد.
- محدودیت تلاش‌های ناموفق ورود، با IP واقعی کاربر (نه IP رله) حساب می‌شود.
