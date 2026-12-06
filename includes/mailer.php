<?php
declare(strict_types=1);

require_once __DIR__ . '/functions.php';

function email_notifications_enabled(): bool
{
    return setting('email_notifications', '1') === '1';
}

function mail_from_address(): string
{
    $address = MAIL_FROM_ADDRESS !== '' ? MAIL_FROM_ADDRESS : (string) setting('contact_email', '');

    return filter_var($address, FILTER_VALIDATE_EMAIL) ? $address : '';
}

function mail_from_name(): string
{
    $name = MAIL_FROM_NAME !== '' ? MAIL_FROM_NAME : (string) setting('gym_name', APP_NAME);

    return trim($name) !== '' ? trim($name) : APP_NAME;
}

function mailersend_is_configured(): bool
{
    return defined('MAILERSEND_API_KEY') && MAILERSEND_API_KEY !== '' && mail_from_address() !== '';
}

function mail_is_configured(): bool
{
    return mailersend_is_configured() || (MAIL_HOST !== '' && MAIL_PORT > 0 && mail_from_address() !== '');
}

function mail_encode_header(string $value): string
{
    return '=?UTF-8?B?' . base64_encode(str_replace(["\r", "\n", "\0"], '', $value)) . '?=';
}

function mail_base64_body(string $value): string
{
    return rtrim(chunk_split(base64_encode($value), 76, "\r\n"), "\r\n");
}

function smtp_write($socket, string $line): void
{
    if (fwrite($socket, $line) === false) {
        throw new RuntimeException('Could not write to the SMTP server.');
    }
}

function smtp_expect($socket, array $codes): string
{
    $response = '';

    while (($line = fgets($socket, 1024)) !== false) {
        $response .= $line;

        if (strlen($line) < 4 || $line[3] !== '-') {
            $code = (int) substr($line, 0, 3);
            if (!in_array($code, $codes, true)) {
                throw new RuntimeException('SMTP server rejected a command: ' . trim($line));
            }

            return $response;
        }
    }

    throw new RuntimeException('The SMTP server closed the connection unexpectedly.');
}

function smtp_hello($socket): string
{
    smtp_write($socket, "EHLO localhost\r\n");

    try {
        return smtp_expect($socket, [250]);
    } catch (Throwable $exception) {
        smtp_write($socket, "HELO localhost\r\n");

        return smtp_expect($socket, [250]);
    }
}

function smtp_authenticate($socket): void
{
    $username = MAIL_USERNAME;
    $password = MAIL_PASSWORD;

    try {
        smtp_write($socket, "AUTH LOGIN\r\n");
        $challenge = smtp_expect($socket, [334, 235]);

        if (str_starts_with($challenge, '235')) {
            return;
        }

        smtp_write($socket, base64_encode($username) . "\r\n");
        smtp_expect($socket, [334]);
        smtp_write($socket, base64_encode($password) . "\r\n");
        smtp_expect($socket, [235]);
    } catch (Throwable $exception) {
        smtp_write($socket, 'AUTH PLAIN ' . base64_encode("\0" . $username . "\0" . $password) . "\r\n");
        smtp_expect($socket, [235]);
    }
}

function smtp_send(string $fromAddress, string $toAddress, string $message): void
{
    $encryption = in_array(MAIL_ENCRYPTION, ['tls', 'ssl', 'none'], true) ? MAIL_ENCRYPTION : 'tls';
    $remote = ($encryption === 'ssl' ? 'ssl://' : 'tcp://') . MAIL_HOST . ':' . MAIL_PORT;
    $context = stream_context_create([
        'ssl' => [
            'verify_peer' => true,
            'verify_peer_name' => true,
            'peer_name' => MAIL_HOST,
            'SNI_enabled' => true,
            'crypto_method' => STREAM_CRYPTO_METHOD_TLS_CLIENT,
        ],
    ]);

    $socket = @stream_socket_client($remote, $errorNumber, $errorMessage, MAIL_TIMEOUT, STREAM_CLIENT_CONNECT, $context);
    if ($socket === false) {
        throw new RuntimeException('Could not connect to the SMTP server: ' . $errorMessage);
    }

    try {
        stream_set_timeout($socket, MAIL_TIMEOUT);
        smtp_expect($socket, [220]);

        $hello = smtp_hello($socket);

        if ($encryption === 'tls') {
            if (!str_contains(strtoupper($hello), 'STARTTLS')) {
                throw new RuntimeException('The SMTP server does not support STARTTLS.');
            }

            smtp_write($socket, "STARTTLS\r\n");
            smtp_expect($socket, [220]);

            if (!stream_socket_enable_crypto($socket, true, STREAM_CRYPTO_METHOD_TLS_CLIENT)) {
                throw new RuntimeException('Could not establish a secure SMTP connection.');
            }

            $hello = smtp_hello($socket);
        }

        if (MAIL_USERNAME !== '') {
            if (!str_contains(strtoupper($hello), 'AUTH')) {
                throw new RuntimeException('The SMTP server does not advertise authentication.');
            }
            smtp_authenticate($socket);
        }

        smtp_write($socket, 'MAIL FROM:<' . $fromAddress . ">\r\n");
        smtp_expect($socket, [250]);

        smtp_write($socket, 'RCPT TO:<' . $toAddress . ">\r\n");
        smtp_expect($socket, [250, 251]);

        smtp_write($socket, "DATA\r\n");
        smtp_expect($socket, [354]);

        $stuffed = str_replace("\n.", "\n..", $message);
        smtp_write($socket, $stuffed . "\r\n.\r\n");
        smtp_expect($socket, [250]);

        smtp_write($socket, "QUIT\r\n");
    } finally {
        fclose($socket);
    }
}

function mailersend_send(string $fromAddress, string $toAddress, string $toName, string $subject, string $htmlBody, string $textBody): void
{
    $payload = json_encode([
        'from' => ['email' => $fromAddress, 'name' => mail_from_name()],
        'to' => [['email' => $toAddress, 'name' => trim($toName) !== '' ? trim($toName) : $toAddress]],
        'subject' => $subject,
        'html' => $htmlBody,
        'text' => $textBody,
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

    if ($payload === false) {
        throw new RuntimeException('Could not encode the email payload.');
    }

    $context = stream_context_create([
        'http' => [
            'method' => 'POST',
            'header' => "Authorization: Bearer " . MAILERSEND_API_KEY . "\r\nContent-Type: application/json\r\nAccept: application/json\r\n",
            'content' => $payload,
            'ignore_errors' => true,
            'timeout' => MAIL_TIMEOUT,
        ],
        'ssl' => [
            'verify_peer' => true,
            'verify_peer_name' => true,
        ],
    ]);

    $response = @file_get_contents('https://api.mailersend.com/v1/email', false, $context);
    $statusLine = $http_response_header[0] ?? '';
    $statusCode = (int) (preg_match('#\s(\d{3})\s#', $statusLine, $matches) ? $matches[1] : 0);

    if ($response === false) {
        $error = error_get_last()['message'] ?? 'Unknown error';
        throw new RuntimeException('Could not contact the MailerSend API: ' . $error);
    }

    if ($statusCode < 200 || $statusCode >= 300) {
        $decoded = json_decode($response, true);
        $detail = is_array($decoded) ? (string) ($decoded['message'] ?? $response) : $response;
        if (is_array($decoded) && isset($decoded['errors']) && is_array($decoded['errors'])) {
            $parts = [];
            foreach ($decoded['errors'] as $field => $messages) {
                $parts[] = $field . ': ' . implode(', ', (array) $messages);
            }
            if ($parts !== []) {
                $detail .= ' (' . implode('; ', $parts) . ')';
            }
        }
        throw new RuntimeException('MailerSend API rejected the email: ' . trim((string) $detail));
    }
}

function send_test_email(string $toEmail, string $toName = ''): array
{
    $gymName = (string) setting('gym_name', APP_NAME);
    $sentAt = date('M j, Y g:i A');
    $intro = 'This is a test email from ' . $gymName . '. If you received it, decision notifications are ready to send.';
    $rows = [
        'Sent at' => $sentAt,
        'SMTP server' => MAIL_HOST . ':' . MAIL_PORT,
        'Sender' => mail_from_address(),
    ];

    $textLines = [
        $gymName,
        '',
        'Email delivery test',
        '',
        $intro,
        '',
    ];
    foreach ($rows as $label => $value) {
        $textLines[] = $label . ': ' . $value;
    }
    $textLines[] = '';
    $textLines[] = 'This is an automated message from ' . $gymName . '. Please do not reply directly to this email.';

    return deliver_email(
        $toEmail,
        trim($toName) !== '' ? trim($toName) : $toEmail,
        'GymSync test email',
        decision_email_html($gymName, 'Email delivery test', $intro, $rows, mail_public_url(absolute_url('admin/settings.php')), '#0f766e'),
        implode("\n", $textLines)
    );
}

function send_email(string $toEmail, string $toName, string $subject, string $htmlBody, string $textBody): array
{
    if (!email_notifications_enabled()) {
        return ['ok' => true, 'skipped' => true, 'error' => null];
    }

    return deliver_email($toEmail, $toName, $subject, $htmlBody, $textBody);
}

function deliver_email(string $toEmail, string $toName, string $subject, string $htmlBody, string $textBody): array
{
    $toEmail = trim($toEmail);
    $fromAddress = mail_from_address();

    if (!filter_var($toEmail, FILTER_VALIDATE_EMAIL)) {
        return ['ok' => false, 'skipped' => false, 'error' => 'The recipient email address is invalid.'];
    }

    if (!mail_is_configured()) {
        return ['ok' => false, 'skipped' => false, 'error' => 'Email is not configured. Set MAILERSEND_API_KEY (recommended on Railway) or SMTP settings in .env.'];
    }

    try {
        if (mailersend_is_configured()) {
            mailersend_send($fromAddress, $toEmail, $toName, $subject, $htmlBody, $textBody);
        } else {
            $boundary = 'gymsync_' . bin2hex(random_bytes(12));
            $headers = [
                'From: ' . mail_encode_header(mail_from_name()) . ' <' . $fromAddress . '>',
                'Reply-To: ' . mail_encode_header(mail_from_name()) . ' <' . $fromAddress . '>',
                'To: ' . mail_encode_header($toName) . ' <' . $toEmail . '>',
                'Subject: ' . mail_encode_header($subject),
                'Date: ' . date(DATE_RFC2822),
                'MIME-Version: 1.0',
                'Content-Type: multipart/alternative; boundary="' . $boundary . '"',
                'Auto-Submitted: auto-generated',
            ];

            $message = implode("\r\n", $headers) . "\r\n\r\n";
            $message .= '--' . $boundary . "\r\n";
            $message .= "Content-Type: text/plain; charset=UTF-8\r\n";
            $message .= "Content-Transfer-Encoding: base64\r\n\r\n";
            $message .= mail_base64_body($textBody) . "\r\n";
            $message .= '--' . $boundary . "\r\n";
            $message .= "Content-Type: text/html; charset=UTF-8\r\n";
            $message .= "Content-Transfer-Encoding: base64\r\n\r\n";
            $message .= mail_base64_body($htmlBody) . "\r\n";
            $message .= '--' . $boundary . "--\r\n";

            smtp_send($fromAddress, $toEmail, $message);
        }

        return ['ok' => true, 'skipped' => false, 'error' => null];
    } catch (Throwable $exception) {
        error_log('GymSync decision email failed: ' . $exception->getMessage());

        return ['ok' => false, 'skipped' => false, 'error' => $exception->getMessage()];
    }
}

function mail_public_url(string $url): string
{
    $host = strtolower((string) parse_url($url, PHP_URL_HOST));

    if ($host === '' || in_array($host, ['localhost', '127.0.0.1', '::1'], true) || str_ends_with($host, '.local')) {
        return '';
    }

    return $url;
}

function decision_email_html(string $gymName, string $heading, string $intro, array $rows, string $viewUrl, string $accent): string
{
    $rowHtml = '';
    foreach ($rows as $label => $value) {
        $rowHtml .= '<tr>'
            . '<td style="padding:8px 12px;border-top:1px solid #e2e8f0;color:#64748b;font-size:13px;">' . e($label) . '</td>'
            . '<td style="padding:8px 12px;border-top:1px solid #e2e8f0;color:#0f172a;font-size:13px;">' . e($value) . '</td>'
            . '</tr>';
    }

    $actionHtml = $viewUrl !== ''
        ? '<p style="margin:22px 0 0;"><a href="' . e($viewUrl) . '" style="display:inline-block;padding:10px 18px;background:' . e($accent) . ';color:#ffffff;text-decoration:none;border-radius:6px;font-size:14px;">View request details</a></p>'
        : '';

    return '<!doctype html><html lang="en"><body style="margin:0;background:#f1f5f9;font-family:Arial,Helvetica,sans-serif;color:#0f172a;">'
        . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#f1f5f9;padding:24px 0;">'
        . '<tr><td align="center"><table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="max-width:600px;background:#ffffff;border-radius:10px;overflow:hidden;">'
        . '<tr><td style="padding:18px 24px;background:' . e($accent) . ';color:#ffffff;font-size:18px;font-weight:bold;">' . e($gymName) . '</td></tr>'
        . '<tr><td style="padding:24px;"><h1 style="margin:0 0 12px;font-size:22px;">' . e($heading) . '</h1>'
        . '<p style="margin:0 0 18px;font-size:14px;line-height:1.6;color:#334155;">' . e($intro) . '</p>'
        . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="border:1px solid #e2e8f0;border-radius:6px;">' . $rowHtml . '</table>'
        . $actionHtml
        . '</td></tr>'
        . '<tr><td style="padding:14px 24px;background:#f8fafc;color:#64748b;font-size:12px;">This is an automated message from ' . e($gymName) . '. Please do not reply directly to this email.</td></tr>'
        . '</table></td></tr></table></body></html>';
}

function send_request_decision_email(array $reservation, string $kind, string $decision, string $note = '', ?array $reschedule = null): array
{
    $userId = (int) ($reservation['user_id'] ?? 0);
    if ($userId <= 0) {
        return ['ok' => false, 'skipped' => false, 'error' => 'The requester could not be determined.'];
    }

    $statement = db()->prepare('SELECT first_name, last_name, email FROM users WHERE id = :id LIMIT 1');
    $statement->execute(['id' => $userId]);
    $recipient = $statement->fetch();

    if (!$recipient || !filter_var($recipient['email'], FILTER_VALIDATE_EMAIL)) {
        return ['ok' => false, 'skipped' => false, 'error' => 'The requester does not have a valid email address.'];
    }

    $approved = $decision === 'approved';
    $cancelled = $decision === 'cancelled';
    $isReschedule = $kind === 'reschedule';
    $reference = (string) $reservation['reference_no'];
    $gymName = (string) setting('gym_name', APP_NAME);
    $firstName = trim((string) $recipient['first_name']);
    $viewUrl = mail_public_url(absolute_url('reservation_detail.php?id=' . (int) $reservation['id']));

    if ($isReschedule) {
        $subject = $approved
            ? 'Schedule change approved for ' . $reference
            : 'Schedule change not approved for ' . $reference;
        $heading = $approved ? 'Schedule change approved' : 'Schedule change update';
        $intro = $approved
            ? 'Hi ' . $firstName . ', your requested schedule change for reservation ' . $reference . ' has been approved.'
            : 'Hi ' . $firstName . ', your requested schedule change for reservation ' . $reference . ' was not approved.';
    } elseif ($cancelled) {
        $subject = 'Reservation cancelled: ' . $reference;
        $heading = 'Reservation cancelled';
        $intro = 'Hi ' . $firstName . ', your gymnasium reservation request ' . $reference . ' has been cancelled by an administrator.';
    } else {
        $subject = $approved
            ? 'Reservation approved: ' . $reference
            : 'Reservation not approved: ' . $reference;
        $heading = $approved ? 'Reservation approved' : 'Reservation update';
        $intro = $approved
            ? 'Hi ' . $firstName . ', your gymnasium reservation request ' . $reference . ' has been approved.'
            : 'Hi ' . $firstName . ', your gymnasium reservation request ' . $reference . ' was not approved.';
    }

    $rows = [
        'Reference' => $reference,
        'Activity' => (string) $reservation['activity_name'],
    ];

    if ($isReschedule && $reschedule !== null) {
        $rows['Original schedule'] = format_date($reservation['reservation_date']) . ' at ' . format_time_range($reservation['start_time'], $reservation['end_time']);
        $rows['Requested schedule'] = format_date($reschedule['new_date']) . ' at ' . format_time_range($reschedule['new_start_time'], $reschedule['new_end_time']);
    } else {
        $rows['Date'] = format_date($reservation['reservation_date']);
        $rows['Time'] = format_time_range($reservation['start_time'], $reservation['end_time']);
    }

    $rows['Status'] = $cancelled ? 'Cancelled' : ($approved ? 'Approved' : 'Rejected');
    if (trim($note) !== '') {
        $rows[$approved ? 'Administrator note' : 'Reason'] = trim($note);
    }

    $accent = $cancelled ? '#b45309' : ($approved ? '#15803d' : '#b91c1c');

    $textLines = [$gymName, '', $heading, '', $intro, ''];
    foreach ($rows as $label => $value) {
        $textLines[] = $label . ': ' . $value;
    }
    if ($viewUrl !== '') {
        $textLines[] = '';
        $textLines[] = 'View request details: ' . $viewUrl;
    }
    $textLines[] = '';
    $textLines[] = 'This is an automated message from ' . $gymName . '. Please do not reply directly to this email.';

    return send_email(
        (string) $recipient['email'],
        trim((string) $recipient['first_name'] . ' ' . (string) $recipient['last_name']),
        $subject,
        decision_email_html($gymName, $heading, $intro, $rows, $viewUrl, $accent),
        implode("\n", $textLines)
    );
}

function decision_email_message(string $message, array $emailResult): string
{
    if (!empty($emailResult['skipped']) || !empty($emailResult['ok'])) {
        return $message;
    }

    return $message . ' Email notification was not sent: ' . (string) ($emailResult['error'] ?? 'Unknown error');
}
