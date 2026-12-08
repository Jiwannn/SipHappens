# InfinityFree Deployment Guide — SipHappens Coffee

This guide explains how to deploy **SipHappens Coffee** to InfinityFree using the separate deployment package (`SipHappens-deployment`) while keeping your local XAMPP environment (`siphappens_db_test`) intact.

---

## Deployment Package Structure (`SipHappens-deployment`)

```text
SipHappens-deployment/
├── htdocs/        <-- Upload ONLY the contents of this folder to InfinityFree /htdocs/
├── database/      <-- Keep LOCAL ONLY (do NOT upload to InfinityFree /htdocs/)
│   ├── siphappens_db_test.sql         (Unmodified reference copy of your canonical export)
│   └── siphappens_infinityfree.sql    (IMPORT THIS FILE into InfinityFree phpMyAdmin)
└── docs/          <-- Keep LOCAL ONLY
    └── INFINITYFREE_DEPLOYMENT.md
```

---

## 1. Create the InfinityFree Hosting Account

1. Sign up or log in at [InfinityFree](https://www.infinityfree.com/).
2. Create a new hosting account (choose a free subdomain such as `siphappens.infinityfreeapp.com` or connect your custom domain).
3. Open **Control Panel (VistaPanel)** for your hosting account.
4. Go to **Select PHP Version** in VistaPanel and verify/set **PHP 8.2** (matching the codebase).

---

## 2. Create the Hosted MySQL Database

1. In VistaPanel, open **MySQL Databases**.
2. Create a new database (for example, suffix `siphappens_db`). InfinityFree automatically prefixes it with your account ID, e.g. `if0_XXXXXXXX_siphappens_db`.
3. Note all four values displayed in VistaPanel:
   - **MySQL Host Name:** `sqlXXX.infinityfree.com` (never `localhost`)
   - **MySQL User Name:** `if0_XXXXXXXX`
   - **MySQL Password:** your VistaPanel hosting/MySQL password
   - **MySQL Database Name:** `if0_XXXXXXXX_siphappens_db`

---

## 3. Import the InfinityFree-Compatible SQL File

### Which SQL file to import
- Import **`database/siphappens_infinityfree.sql`** (derived directly from your canonical `siphappens_db_test.sql` export) into your new database via **VistaPanel -> phpMyAdmin -> Import**.
- Do **not** import the raw `siphappens_db_test.sql` directly on InfinityFree free hosting: InfinityFree restricts `TRIGGER` / `SUPER` privileges on MySQL, so the `DELIMITER $$ CREATE TRIGGER ...` statements in `siphappens_db_test.sql` will fail during import.

### How original trigger behavior is preserved
`siphappens_infinityfree.sql` preserves all **16 tables**, indexes, auto-increments, foreign keys, and data from your canonical `siphappens_db_test.sql` with only the 5 `CREATE TRIGGER` blocks removed. Their behaviors are handled safely in PHP when triggers are absent:

1. **`trg_update_product_rating_insert` & `trg_update_product_rating_update` (`reviews`):**
   - Handled in [product.php](../product.php) whenever a review is submitted or updated (`UPDATE products SET average_rating = ..., total_reviews = ...`).
2. **`trg_user_registration_log` (`users`):**
   - Handled in [auth/register.php](../auth/register.php) via `hasDatabaseTrigger($conn, 'trg_user_registration_log')`; when the trigger is absent on InfinityFree, PHP inserts the `USER_REGISTERED` record into `activity_log`.
3. **`trg_product_price_history` (`products`):**
   - Handled in [admin/products.php](../admin/products.php) via `hasDatabaseTrigger($conn, 'trg_product_price_history')`; when the trigger is absent and a product's price changes, PHP inserts into `price_history`.
4. **`trg_archive_deleted_order` (`orders`):**
   - Only fires on `DELETE FROM orders`. Neither customers nor admins delete orders through the web app (cancellations set `status = 'cancelled'`). If you ever manually delete an order in phpMyAdmin on InfinityFree, it will not auto-archive into `archived_orders`.

### Test Data Review (Before Going Public)
Your canonical export (`siphappens_db_test.sql`) includes development/testing records you may want to clean up in phpMyAdmin after importing (keeping `products`, `toppings`, and your real Owner account):
- **Test accounts (`users`, IDs 1–14):** e.g., `test@gmail.com`, `beta@gmail.com`, `jamesbro@gmail.com`, `stedent@gmail.com`, `email.test@gmail.com`, `cardodalisay@gmail.com`, `test2@gmail.com`, `normal@gmail.com`, `code@gmail.com`, `owner@gmail.com`, `code2@gmail.com`, `normal2@gmail.com`, `code3@gmail.com`, `mrbeast@gmail.com`. (Promote/create your real Owner account and change default passwords before public launch.)
- **Test orders (`orders` IDs 7–14, `order_items` 7–15, `archived_orders` 1–6):** sample orders with placeholder addresses.
- **Test social/chat data:** `messages` (IDs 1–12, including test HTML/PHP snippets), `posts` (IDs 1–12), `post_comments` (1–7), `post_reactions` (1–5), `comment_reactions` (2–3).
- **Old admin invite codes (`admin_codes` IDs 3–10):** includes unused legacy bcrypt row `code_id = 3` and unused test codes `4, 5, 6, 9`.
- **Logs (`activity_log` 1–14, `admin_audit_log` 1–8, `price_history` 1–2):** development test entries.
- **Product stock note:** `Caramel Ribbon Crunch` (`product_id = 81`) has `stock = 0` in the export; restock it in Admin -> Products if it should be purchasable.

---

## 4. Configure the Hosted Database Connection

1. Inside `SipHappens-deployment/htdocs/config/`, copy `database.hosted.example.php` to **`database.hosted.php`**.
2. Fill in your private VistaPanel MySQL credentials in `config/database.hosted.php`:
   ```php
   define('DB_HOST', 'sqlXXX.infinityfree.com');
   define('DB_USER', 'if0_XXXXXXXX');
   define('DB_PASS', 'YOUR_VISTAPANEL_MYSQL_PASSWORD');
   define('DB_NAME', 'if0_XXXXXXXX_siphappens_db');
   ```
3. Do **not** edit `config/database.php` directly—it automatically detects non-localhost hosts and loads `config/database.hosted.php` when present, leaving local XAMPP (`siphappens_db_test`) untouched.
4. Keep `config/database.hosted.php` out of Git (`.gitignore` already excludes it).

---

## 5. Upload Website Files into `htdocs`

1. Connect to your InfinityFree account using FileZilla (FTP details are in VistaPanel -> **FTP Accounts**) or the online File Manager.
2. Upload **everything inside `SipHappens-deployment/htdocs/`** (including hidden `.htaccess` files and your configured `config/database.hosted.php`) directly into the server's `/htdocs/` folder so `index.php` sits at `/htdocs/index.php`.
3. Verify the uploaded `assets/` and `logs/` folders are writable (standard `755` permissions on folders, `644` on files).
4. Note that InfinityFree runs on **Linux (case-sensitive)**: preserve exact filename casing for all files in `assets/`.

---

## 6. Enable HTTPS

1. In the InfinityFree Client Area -> **Free SSL Certificates**, request and install an SSL certificate for your domain/subdomain (or enable Cloudflare SSL).
2. `config/database.php` checks both `$_SERVER['HTTPS']` and `$_SERVER['HTTP_X_FORWARDED_PROTO']` so secure session cookies work behind SSL proxies.
3. Once SSL is active and verified working, you may optionally append an HTTPS redirect at the top of `/htdocs/.htaccess`:
   ```apache
   RewriteEngine On
   RewriteCond %{HTTPS} !=on
   RewriteCond %{HTTP:X-Forwarded-Proto} !https
   RewriteRule ^ https://%{HTTP_HOST}%{REQUEST_URI} [L,R=301]
   ```

---

## 7. Test the Deployed Website

After uploading and enabling HTTPS, test these flows on your live URL:
1. **Auth & Invite Codes:** Log in, register a customer account, and test Owner-only admin invite code generation (`admin/admin_codes.php`) + admin registration.
2. **Menu, Search & Cart:** Search products + switch `Hot` / `Cold` / `Frappe` tabs (`menu.php`), add customized items (`product.php`), verify sidebar cart totals (`cart-ajax.php`), and confirm out-of-stock items are blocked.
3. **Checkout, Receipt & Cancellation:** Place a test order (`checkout.php`), check equal-height Order Confirmed buttons, open and print `receipt.php?id=...`, and cancel a `pending` order on `profile.php`.
4. **Admin Dashboard, Filters, Notifications & Owner Confirmation:** Filter users (`admin/users.php`), filter products (`admin/products.php`), test Dashboard `Day`/`Week`/`Month`/`Year` + Product Sales Report (`admin/index.php`), accept/cancel an order (`admin/orders.php`) and confirm customer bell notification updates, and test the Owner-grant confirmation dialog (`admin/users.php`).
5. **Social & Uploads:** Upload a profile picture (`profile.php`) and FYP post (`fyp.php`), and send a message (`messages.php`).

---

## 8. Keep Exports & Credentials Out of Public Directories

- **Never** upload `SipHappens-deployment/database/`, `SipHappens-deployment/docs/`, `.git/`, or raw `.sql` backups into InfinityFree's `/htdocs/`.
- Keep `config/.htaccess` and `logs/.htaccess` uploaded in `/htdocs/config/` and `/htdocs/logs/` alongside the root `/htdocs/.htaccess` so Apache blocks direct HTTP requests to configuration files, error logs, and `.sql`/`.log`/`.md`/`.ini` extensions.

---

## 9. Account Security & Email Verification Migration + Hosted Mail Setup

1. **Apply the Schema Migration Manually in phpMyAdmin:**
   - After importing `siphappens_infinityfree.sql` (if starting from the earlier export), import **`database/migrations/2026_12_08_ban_and_email_verification.sql`** into your InfinityFree database via VistaPanel -> phpMyAdmin.
   - This adds `users` ban/session/verification columns (`email_verified` defaults to `1` for existing accounts), `admin_audit_log` action tracking, and `email_verifications` (no triggers used).
2. **Configure Hosted Email (`config/mail.php`):**
   - Inside `/htdocs/config/`, copy `mail.example.php` to **`mail.php`** privately on the server (do NOT copy local XAMPP Gmail SMTP credentials if InfinityFree blocks outbound SMTP ports `465`/`587`).
   - Recommended for InfinityFree: set `MAIL_DRIVER` to `'brevo'` or `'resend'` and provide your `MAIL_API_KEY` (uses HTTPS port 443 via cURL).
   - Set `MAIL_FROM_EMAIL` to your verified sender domain/address (e.g., `siphappens.online@gmail.com` if verified in Brevo, or your domain sender).
   - Leave `MAIL_APP_BASE_URL` empty (auto-detects `https://your-domain`) or set it explicitly to `https://your-domain`.
3. **DNS Email Check Note:**
   - Registration calls `checkdnsrr()` for domain/MX validation and automatically falls back gracefully if DNS resolution is restricted on the host.
