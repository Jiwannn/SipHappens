<?php
/**
 * SipHappens Coffee - Email Configuration Template
 *
 * Instructions:
 * 1. Copy this file to `config/mail.php` (ignored by git).
 * 2. Choose your transport driver:
 *    - 'smtp'   : Authenticated SMTP over TLS/SSL (recommended for XAMPP with Gmail App Password or Mailtrap)
 *    - 'brevo'  : Brevo HTTPS v3 API via cURL on port 443 (recommended for InfinityFree if SMTP ports are blocked)
 *    - 'resend' : Resend HTTPS API via cURL on port 443 (recommended for InfinityFree)
 *    - 'php_mail': PHP mail() (often disabled on free shared hosting)
 * 3. Fill in your private credentials in `config/mail.php`. Never commit real credentials.
 */

define('MAIL_DRIVER', 'smtp');

define('MAIL_FROM_EMAIL', 'no-reply@example.com');
define('MAIL_FROM_NAME', 'SipHappens Coffee');

// Optional explicit base URL (leave empty to auto-detect from HTTP_HOST / script directory)
define('MAIL_APP_BASE_URL', '');

// SMTP Settings (when MAIL_DRIVER === 'smtp')
define('SMTP_HOST', 'smtp.gmail.com');       // e.g. smtp.gmail.com or sandbox.smtp.mailtrap.io
define('SMTP_PORT', 587);                    // 587 for STARTTLS, 465 for SSL/TLS
define('SMTP_ENCRYPTION', 'tls');            // 'tls' (STARTTLS), 'ssl', or 'none'
define('SMTP_USERNAME', '');                 // Your SMTP username / email
define('SMTP_PASSWORD', '');                 // Your SMTP password / Gmail App Password

// HTTPS API Settings (when MAIL_DRIVER === 'brevo' or 'resend')
define('MAIL_API_KEY', '');                  // Your Brevo or Resend API key
