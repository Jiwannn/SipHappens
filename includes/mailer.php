<?php
/**
 * Dependency-free email helper supporting SMTP (STARTTLS/SSL) and HTTPS APIs (Brevo / Resend).
 * Never logs verification tokens or URLs.
 */

$localMailConfig = __DIR__ . '/../config/mail.php';
if (is_file($localMailConfig)) {
    require_once $localMailConfig;
}

function getMailConfigValue(string $constantName, $default = '') {
    return defined($constantName) ? constant($constantName) : $default;
}

function isMailConfigured(): bool {
    $driver = strtolower((string)getMailConfigValue('MAIL_DRIVER', ''));
    $fromEmail = trim((string)getMailConfigValue('MAIL_FROM_EMAIL', ''));

    if ($driver === '' || $fromEmail === '' || $fromEmail === 'no-reply@example.com') {
        return false;
    }

    if ($driver === 'smtp') {
        return trim((string)getMailConfigValue('SMTP_HOST', '')) !== ''
            && trim((string)getMailConfigValue('SMTP_USERNAME', '')) !== ''
            && trim((string)getMailConfigValue('SMTP_PASSWORD', '')) !== '';
    }

    if ($driver === 'brevo' || $driver === 'resend') {
        return trim((string)getMailConfigValue('MAIL_API_KEY', '')) !== '';
    }

    return $driver === 'php_mail';
}

function buildAppBaseUrl(): string {
    $configured = rtrim(trim((string)getMailConfigValue('MAIL_APP_BASE_URL', '')), '/');
    if ($configured !== '') {
        return $configured;
    }

    $isHttps = (
        (isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off' && $_SERVER['HTTPS'] !== '') ||
        (isset($_SERVER['HTTP_X_FORWARDED_PROTO']) && strtolower($_SERVER['HTTP_X_FORWARDED_PROTO']) === 'https')
    );
    $scheme = $isHttps ? 'https' : 'http';
    $host = $_SERVER['HTTP_HOST'] ?? 'localhost';

    // Compute project root URL path relative to DocumentRoot
    $scriptName = str_replace('\\', '/', $_SERVER['SCRIPT_NAME'] ?? '');
    $dir = rtrim(dirname($scriptName), '/');
    if (preg_match('#/(auth|admin|includes|config)$#', $dir)) {
        $dir = rtrim(dirname($dir), '/');
    }
    if ($dir === '.' || $dir === '\\') {
        $dir = '';
    }

    return $scheme . '://' . $host . $dir;
}

function sendVerificationEmail(string $toEmail, string $recipientName, string $verifyUrl, string $purpose = 'registration'): array {
    if (!isMailConfigured()) {
        return [
            'success' => false,
            'error' => 'Email delivery is not configured yet. Please configure config/mail.php.'
        ];
    }

    $driver = strtolower((string)getMailConfigValue('MAIL_DRIVER', 'smtp'));
    $fromEmail = trim((string)getMailConfigValue('MAIL_FROM_EMAIL', ''));
    $fromName = trim((string)getMailConfigValue('MAIL_FROM_NAME', 'SipHappens Coffee'));

    $safeName = htmlspecialchars($recipientName, ENT_QUOTES, 'UTF-8');
    $safeUrl = htmlspecialchars($verifyUrl, ENT_QUOTES, 'UTF-8');

    $isEmailChange = ($purpose === 'email_change');
    $subject = $isEmailChange
        ? 'Confirm Your New Email Address - SipHappens Coffee'
        : 'Verify Your Email Address - SipHappens Coffee';

    $headline = $isEmailChange
        ? 'Confirm Your New Email Address'
        : 'Verify Your SipHappens Account';

    $intro = $isEmailChange
        ? 'You requested to update the email address on your SipHappens Coffee account. Click the button below to confirm this new email address.'
        : 'Thank you for registering with SipHappens Coffee! Please verify your email address to activate your account.';

    $htmlBody = '<!DOCTYPE html><html><body style="margin:0;padding:24px;background:#121212;color:#F5F5F5;font-family:Arial,sans-serif;">'
        . '<div style="max-width:520px;margin:0 auto;background:#1E1E1E;border:1px solid #333;border-radius:10px;padding:28px;">'
        . '<h2 style="margin:0 0 12px;color:#E67E22;">' . $headline . '</h2>'
        . '<p style="margin:0 0 14px;line-height:1.6;">Hi ' . $safeName . ',</p>'
        . '<p style="margin:0 0 22px;line-height:1.6;color:#D0D0D0;">' . $intro . '</p>'
        . '<p style="text-align:center;margin:24px 0;">'
        . '<a href="' . $safeUrl . '" style="display:inline-block;padding:12px 26px;background:#E67E22;color:#FFFFFF;text-decoration:none;font-weight:bold;border-radius:6px;">Verify Email Address</a>'
        . '</p>'
        . '<p style="margin:18px 0 8px;font-size:13px;color:#A0A0A0;">If the button does not work, copy and paste this link into your browser:</p>'
        . '<p style="margin:0 0 18px;font-size:12px;word-break:break-all;color:#E67E22;">' . $safeUrl . '</p>'
        . '<p style="margin:0;font-size:12px;color:#A0A0A0;">This verification link expires in 24 hours and can only be used once. If you did not request this, you can safely ignore this email.</p>'
        . '</div></body></html>';

    $textBody = "Hi {$recipientName},\n\n{$intro}\n\nVerify link (expires in 24 hours):\n{$verifyUrl}\n\nIf you did not request this, please ignore this email.\n";

    if ($driver === 'smtp') {
        return sendViaSmtp($fromEmail, $fromName, $toEmail, $recipientName, $subject, $htmlBody, $textBody);
    }

    if ($driver === 'brevo') {
        return sendViaBrevoApi($fromEmail, $fromName, $toEmail, $recipientName, $subject, $htmlBody, $textBody);
    }

    if ($driver === 'resend') {
        return sendViaResendApi($fromEmail, $fromName, $toEmail, $subject, $htmlBody, $textBody);
    }

    if ($driver === 'php_mail') {
        $boundary = bin2hex(random_bytes(12));
        $headers = [
            'MIME-Version: 1.0',
            'From: ' . encodeMailHeaderName($fromName) . " <{$fromEmail}>",
            'Content-Type: multipart/alternative; boundary="' . $boundary . '"'
        ];
        $body = "--{$boundary}\r\n"
            . "Content-Type: text/plain; charset=UTF-8\r\n\r\n{$textBody}\r\n"
            . "--{$boundary}\r\n"
            . "Content-Type: text/html; charset=UTF-8\r\n\r\n{$htmlBody}\r\n"
            . "--{$boundary}--";

        $sent = @mail($toEmail, $subject, $body, implode("\r\n", $headers));
        return $sent
            ? ['success' => true, 'error' => '']
            : ['success' => false, 'error' => 'PHP mail() failed to send the verification email.'];
    }

    return ['success' => false, 'error' => 'Unsupported mail driver configured.'];
}

function encodeMailHeaderName(string $name): string {
    $clean = str_replace(["\r", "\n"], '', $name);
    return '=?UTF-8?B?' . base64_encode($clean) . '?=';
}

function smtpReadResponse($socket): array {
    $response = '';
    while (($line = fgets($socket, 515)) !== false) {
        $response .= $line;
        if (isset($line[3]) && $line[3] === ' ') {
            break;
        }
    }
    $code = (int)substr($response, 0, 3);
    return [$code, trim($response)];
}

function smtpSendCommand($socket, string $command, array $expectedCodes): array {
    fwrite($socket, $command . "\r\n");
    [$code, $resp] = smtpReadResponse($socket);
    if (!in_array($code, $expectedCodes, true)) {
        return [false, "SMTP unexpected response ({$code}): {$resp}"];
    }
    return [true, $resp];
}

function sendViaSmtp(
    string $fromEmail,
    string $fromName,
    string $toEmail,
    string $toName,
    string $subject,
    string $htmlBody,
    string $textBody
): array {
    $host = trim((string)getMailConfigValue('SMTP_HOST', ''));
    $port = (int)getMailConfigValue('SMTP_PORT', 587);
    $encryption = strtolower((string)getMailConfigValue('SMTP_ENCRYPTION', 'tls'));
    $username = trim((string)getMailConfigValue('SMTP_USERNAME', ''));
    $password = (string)getMailConfigValue('SMTP_PASSWORD', '');

    $remote = ($encryption === 'ssl' ? 'ssl://' : 'tcp://') . $host . ':' . $port;
    $context = stream_context_create([
        'ssl' => [
            'verify_peer' => true,
            'verify_peer_name' => true
        ]
    ]);

    $socket = @stream_socket_client($remote, $errno, $errstr, 15, STREAM_CLIENT_CONNECT, $context);
    if (!$socket) {
        logError('SMTP connection failed', "{$errno} {$errstr}");
        return ['success' => false, 'error' => 'Unable to connect to the mail server.'];
    }

    stream_set_timeout($socket, 15);

    try {
        [$code, $resp] = smtpReadResponse($socket);
        if ($code !== 220) {
            throw new RuntimeException("Greeting failed ({$code})");
        }

        $ehloHost = preg_replace('/[^a-zA-Z0-9.-]/', '', $_SERVER['HTTP_HOST'] ?? 'localhost') ?: 'localhost';
        [$ok, $err] = smtpSendCommand($socket, "EHLO {$ehloHost}", [250]);
        if (!$ok) {
            throw new RuntimeException($err);
        }

        if ($encryption === 'tls') {
            [$ok, $err] = smtpSendCommand($socket, 'STARTTLS', [220]);
            if (!$ok) {
                throw new RuntimeException($err);
            }
            $crypto = @stream_socket_enable_crypto($socket, true, STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT);
            if ($crypto !== true) {
                throw new RuntimeException('STARTTLS negotiation failed.');
            }
            [$ok, $err] = smtpSendCommand($socket, "EHLO {$ehloHost}", [250]);
            if (!$ok) {
                throw new RuntimeException($err);
            }
        }

        [$ok, $err] = smtpSendCommand($socket, 'AUTH LOGIN', [334]);
        if (!$ok) {
            throw new RuntimeException($err);
        }
        [$ok, $err] = smtpSendCommand($socket, base64_encode($username), [334]);
        if (!$ok) {
            throw new RuntimeException($err);
        }
        [$ok, $err] = smtpSendCommand($socket, base64_encode($password), [235]);
        if (!$ok) {
            throw new RuntimeException('SMTP authentication failed.');
        }

        $cleanFrom = str_replace(["\r", "\n"], '', $fromEmail);
        $cleanTo = str_replace(["\r", "\n"], '', $toEmail);

        [$ok, $err] = smtpSendCommand($socket, "MAIL FROM:<{$cleanFrom}>", [250]);
        if (!$ok) {
            throw new RuntimeException($err);
        }
        [$ok, $err] = smtpSendCommand($socket, "RCPT TO:<{$cleanTo}>", [250, 251]);
        if (!$ok) {
            throw new RuntimeException($err);
        }
        [$ok, $err] = smtpSendCommand($socket, 'DATA', [354]);
        if (!$ok) {
            throw new RuntimeException($err);
        }

        $boundary = bin2hex(random_bytes(12));
        $headers = [
            'Date: ' . date('r'),
            'From: ' . encodeMailHeaderName($fromName) . " <{$cleanFrom}>",
            'To: ' . encodeMailHeaderName($toName !== '' ? $toName : $cleanTo) . " <{$cleanTo}>",
            'Subject: ' . encodeMailHeaderName($subject),
            'MIME-Version: 1.0',
            'Content-Type: multipart/alternative; boundary="' . $boundary . '"'
        ];

        $message = implode("\r\n", $headers) . "\r\n\r\n"
            . "--{$boundary}\r\n"
            . "Content-Type: text/plain; charset=UTF-8\r\n"
            . "Content-Transfer-Encoding: base64\r\n\r\n"
            . chunk_split(base64_encode($textBody)) . "\r\n"
            . "--{$boundary}\r\n"
            . "Content-Type: text/html; charset=UTF-8\r\n"
            . "Content-Transfer-Encoding: base64\r\n\r\n"
            . chunk_split(base64_encode($htmlBody)) . "\r\n"
            . "--{$boundary}--\r\n";

        // Dot-stuff lines beginning with a period per RFC 5321
        $message = preg_replace('/^\./m', '..', $message);
        fwrite($socket, $message . "\r\n.\r\n");

        [$dataCode, $dataResp] = smtpReadResponse($socket);
        if ($dataCode !== 250) {
            throw new RuntimeException("DATA rejected ({$dataCode}): {$dataResp}");
        }

        @smtpSendCommand($socket, 'QUIT', [221, 250]);
        fclose($socket);
        return ['success' => true, 'error' => ''];
    } catch (Throwable $e) {
        @fclose($socket);
        logError('SMTP send failed', $e->getMessage());
        return ['success' => false, 'error' => 'Could not send verification email. Please try again later.'];
    }
}

function sendViaBrevoApi(
    string $fromEmail,
    string $fromName,
    string $toEmail,
    string $toName,
    string $subject,
    string $htmlBody,
    string $textBody
): array {
    $apiKey = trim((string)getMailConfigValue('MAIL_API_KEY', ''));
    $payload = json_encode([
        'sender' => ['name' => $fromName, 'email' => $fromEmail],
        'to' => [['email' => $toEmail, 'name' => $toName !== '' ? $toName : $toEmail]],
        'subject' => $subject,
        'htmlContent' => $htmlBody,
        'textContent' => $textBody
    ], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);

    if ($payload === false) {
        logError('Email API failed', 'Failed to JSON-encode Brevo payload.');
        return ['success' => false, 'error' => 'Unable to send verification email right now.'];
    }

    return postMailJsonApi('https://api.brevo.com/v3/smtp/email', [
        'accept: application/json',
        'content-type: application/json',
        'api-key: ' . $apiKey
    ], $payload);
}

function sendViaResendApi(
    string $fromEmail,
    string $fromName,
    string $toEmail,
    string $subject,
    string $htmlBody,
    string $textBody
): array {
    $apiKey = trim((string)getMailConfigValue('MAIL_API_KEY', ''));
    $payload = json_encode([
        'from' => "{$fromName} <{$fromEmail}>",
        'to' => [$toEmail],
        'subject' => $subject,
        'html' => $htmlBody,
        'text' => $textBody
    ], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);

    if ($payload === false) {
        logError('Email API failed', 'Failed to JSON-encode Resend payload.');
        return ['success' => false, 'error' => 'Unable to send verification email right now.'];
    }

    return postMailJsonApi('https://api.resend.com/emails', [
        'Content-Type: application/json',
        'Authorization: Bearer ' . $apiKey
    ], $payload);
}

function postMailJsonApi(string $url, array $headers, string $payload): array {
    if (!function_exists('curl_init')) {
        return ['success' => false, 'error' => 'cURL extension is not enabled for API email delivery.'];
    }

    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_POSTFIELDS => $payload,
        CURLOPT_TIMEOUT => 15,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_IPRESOLVE => CURL_IPRESOLVE_V4,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2
    ]);
    $response = curl_exec($ch);
    $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $curlErr = curl_error($ch);
    curl_close($ch);

    if ($response === false || $httpCode < 200 || $httpCode >= 300) {
        $apiDetail = '';
        if (is_string($response) && $response !== '') {
            $decoded = json_decode($response, true);
            if (is_array($decoded)) {
                $errCode = isset($decoded['code']) ? (string)$decoded['code'] : '';
                $errMsg = isset($decoded['message']) ? (string)$decoded['message'] : '';
                $apiDetail = trim($errCode . ($errMsg !== '' ? ': ' . $errMsg : ''));
            }
        }
        $context = "HTTP {$httpCode}";
        if ($curlErr !== '') {
            $context .= " | cURL: {$curlErr}";
        }
        if ($apiDetail !== '') {
            $context .= ' | API: ' . substr($apiDetail, 0, 300);
        }
        logError('Email API failed', $context);
        return ['success' => false, 'error' => 'Unable to send verification email right now.'];
    }

    return ['success' => true, 'error' => ''];
}
