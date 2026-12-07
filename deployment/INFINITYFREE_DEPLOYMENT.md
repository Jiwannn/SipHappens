# InfinityFree Deployment Guide — SipHappens Coffee

This guide outlines the exact steps and hosting adjustments prepared for deploying SipHappens Coffee to InfinityFree without altering your local XAMPP development setup (`siphappens_db_test`).

---

## 1. Database Configuration

- Local development continues to use `localhost`, `root`, `''`, and `siphappens_db_test` in [config/database.php](../config/database.php).
- On InfinityFree, copy [config/database.hosted.example.php](../config/database.hosted.example.php) to `config/database.hosted.php` and fill in your VistaPanel MySQL credentials:
  - `DB_HOST`: Your InfinityFree MySQL hostname (e.g., `sqlXXX.infinityfree.com`)
  - `DB_USER`: Your InfinityFree username (e.g., `if0_XXXXXXXX`)
  - `DB_PASS`: Your InfinityFree MySQL password
  - `DB_NAME`: Your InfinityFree database name (e.g., `if0_XXXXXXXX_siphappens_db`)
- `config/database.php` automatically loads `config/database.hosted.php` when `HTTP_HOST` is not `localhost` / `127.0.0.1`, and `.gitignore` keeps `config/database.hosted.php` out of version control.

---

## 2. Database Import & Triggers Limitation

- InfinityFree free hosting disables MySQL `TRIGGER` / `SUPER` privileges, so importing the local development export directly can fail on `CREATE TRIGGER` statements.
- Use the separate trigger-free export [deployment/siphappens_infinityfree.sql](siphappens_infinityfree.sql) when importing into your InfinityFree database via phpMyAdmin.
- **How trigger behaviors are handled without MySQL triggers:**
  1. **Product ratings (`trg_update_product_rating_insert`, `trg_update_product_rating_update`):** Handled directly in PHP inside [product.php](../product.php) whenever a review is submitted or updated.
  2. **User registration audit (`trg_user_registration_log`):** Only logs new signups to `activity_log`; optional and non-blocking for storefront/admin operations.
  3. **Product price history (`trg_product_price_history`):** Only logs price updates to `price_history`; optional and non-blocking.
  4. **Order deletion archive (`trg_archive_deleted_order`):** Only fires on `DELETE FROM orders`; the application uses status `'cancelled'` rather than deleting orders.

---

## 3. PHP Version, Sessions & Extensions

- In InfinityFree VistaPanel -> **Select PHP Version**, choose **PHP 8.2** (matching the codebase).
- `config/database.php` checks both `$_SERVER['HTTPS']` and `$_SERVER['HTTP_X_FORWARDED_PROTO']` for proxy-terminated SSL.
- Image uploads (`fyp.php`, `profile.php`, `admin/products.php`) use `detectImageMimeType()` (`finfo` with a `getimagesize()` fallback) and stay under InfinityFree's 10 MB file size limit (2 MB for avatars, 5 MB for posts/products).

---

## 4. Paths, Case Sensitivity & File Protections

- All hardcoded `/SipHappens/` fetch URLs have been replaced with relative paths so the app runs cleanly at InfinityFree's root `/htdocs/`.
- InfinityFree runs on **Linux (case-sensitive)**. Keep exact file casing for all `assets/` uploads and links.
- `.htaccess` rules in the root directory, `config/.htaccess`, and `logs/.htaccess` disable directory indexing and block direct HTTP access to `.sql`, `.log`, `.md`, `.ini`, `config/`, and `logs/`.
- Do **not** upload `deployment/` or `.git/` to InfinityFree's public `htdocs/` directory.
