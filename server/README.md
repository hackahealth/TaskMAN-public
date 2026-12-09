# TaskMAN server (PHP + MySQL)

بدون هیچ وابستگی خارجی (Composer لازم نیست).

## نصب روی هاست
راهنمای ۴ مرحله‌ای: [`../docs/INSTALL.md`](../docs/INSTALL.md) — فایل `TaskMAN-server.zip` را Extract کنید و `install.php` را باز کنید؛ فقط اطلاعات MySQL پرسیده می‌شود.

مجوزهای لازم روی هاست: فایل‌ها 644 و پوشه‌ها 755 (بستهٔ ۲.۱ به بعد همین‌طور ساخته می‌شود). اگر بعد از Extract خطای 403 دیدید (مثلاً LiteSpeed با بستهٔ ۲.۰)، `find . -type d -exec chmod 755 {} +` و `find . -type f -exec chmod 644 {} +` را در پوشهٔ سایت اجرا کنید.


## مسیرها
| مسیر | کار |
|---|---|
| `POST /mcp` | سرور MCP (Streamable HTTP) |
| `GET /api/tools` · `POST /api/tools/{name}` | همان ابزارهای MCP به‌صورت REST |
| `GET /api/openapi.json[?profile=gpt]` | مشخصات OpenAPI |
| `POST /api/batch` | اجرای فهرست عملیات (خروجی مدل‌های بدون ابزار) |
| `GET /api/context.md?token=&project_id=` | متن زمینه برای مدل‌های بدون ابزار (فقط کلید فقط‌خواندنی) |
| `POST /api/login` · `/api/logout` · `/api/setup` · `GET /api/me` | ورود |
| `GET/POST /api/sync` | همگام‌سازی اپ |
| `POST /api/attachments` · `GET /api/attachments/{id}` | پیوست تسک‌ها |
| `POST /api/files/upload` · `GET /api/files/{id}/download[?version=]` | فایل‌های نسخه‌دار پروژه |
| `GET/POST /api/agents` · `POST /api/tokens/{id}/revoke` | مدیریت ایجنت‌ها و کلیدها |

راهنمای اتصال مدل‌ها: [`../docs/AI-CONNECT.md`](../docs/AI-CONNECT.md)

## تست محلی
```bash
php -S 127.0.0.1:8080 -t public public/dev-router.php
B=http://127.0.0.1:8080 bash tests/smoke.sh
```
