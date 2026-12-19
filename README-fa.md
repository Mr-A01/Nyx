<p align="center">
  <img src="docs/assets/nyx-banner.svg" alt="NYX" width="100%" />
</p>

# NYX Messenger (فارسی)

پیام‌رسان **فدریتیو** با رمزنگاری سرتاسر (E2EE)، رله روی هاست‌های معمولی، شبکه mesh، و پاداش **بر اساس فعالیت واقعی** نه پردازش بیهوده.

## شروع سریع
- کلاینت: `/client.html`
- وضعیت شبکه: `/status.html`
- سلامت: `/api/v3/ops/selftest`

## کلاینت نیتیو (دسکتاپ و اندروید)
کلاینت کراس‌پلتفرم NYX با Tauri 2 و Rust در پوشهٔ [`client/`](client/) است: پیام‌رسان وب به‌صورت محلی بسته‌بندی می‌شود، به رلهٔ انتخابی خود کاربر (API v3) از طریق لایهٔ شبکهٔ نیتیو محدودشده وصل می‌شود، توکن نشست فقط سمت Rust در vault رمزگذاری‌شده می‌ماند و ورود/خروج هویت با فایل `.nyxkey` پشتیبانی می‌شود. بسته‌های ویندوز، لینوکس (از جمله Arch) و اندروید با GitHub Actions ساخته و با تگ `vX.Y.Z` در بخش Releases همین مخزن منتشر می‌شوند؛ نسخهٔ v0.1.1 منتشر شده است و بسته‌های آن از بخش Releases همین مخزن قابل دانلود است؛ ساخت از سورس: [`docs/client/BUILD.md`](docs/client/BUILD.md). امضای اندروید با کلید ثابت پروژه است و آپدیت درجا کار می‌کند (فقط نسخهٔ 0.1.0 با کلید موقت بود و قبل از اولین نسخهٔ کلید ثابت باید حذف شود) و اینستالرهای ویندوز فعلاً بدون امضای کد هستند. مستندات: [`docs/client/README-fa.md`](docs/client/README-fa.md).

## شبکهٔ رله و امنیت
رجیستری رله‌ها در `registry/relays.json` است و هر روز ساعت 03:17 UTC با GitHub Actions از لیست بذر مورداعتماد به‌روز می‌شود؛ کلاینت آن را با HTTPS می‌گیرد (محدودیت حجم، ضد rollback، کش اتمیک)، سلامت رله‌ها را زنده بررسی می‌کند و با امتیازدهی قطعی (بار، تأخیر، سابقهٔ خطا) انتخاب می‌کند. متریک نامعلوم `null` است، نه عدد ساختگی. فدراسیون fail-closed است: پیام بدون امضا رد می‌شود و ثبت peer با challenge-response و اعتماد صریح انجام می‌شود. جزئیات: [docs/relay-registry.md](docs/relay-registry.md) و [docs/federation.md](docs/federation.md).

## ماینینگ
اعتبار `NYX` برای کار مفید رله (مثلاً رله پیام پس از ارسال واقعی) در نظر گرفته می‌شود.  
جزئیات: [docs/MINING.md](docs/MINING.md)

## مستندات
- نصب: [docs/INSTALL.md](docs/INSTALL.md)
- امنیت: [docs/SECURITY_AUDIT_49.md](docs/SECURITY_AUDIT_49.md)
- نسخه انگلیسی کامل: [README.md](README.md)

## توسعه
`Issue → Branch → Test → Pull Request → Merge`

<p align="center"><img src="docs/assets/nyx-logo.png" width="64" alt="logo" /></p>
