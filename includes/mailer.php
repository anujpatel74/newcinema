<?php
/**
 * CINEMA BOOKING - Conditional SMTP Email Confirmation Helper
 *
 * Sends HTML/text ticket confirmation emails ONLY when SMTP configuration environment
 * variables (SMTP_HOST + SMTP_FROM_EMAIL/SMTP_USER) are explicitly configured.
 * Never fakes successful delivery or relies on unconfigured local sendmail stubs.
 */

if (!function_exists('smtp_get_setting')) {
    function smtp_get_setting(string $key, string $default = ''): string {
        $v = getenv($key);
        if ($v !== false && $v !== '') return (string)$v;
        if (!empty($_ENV[$key])) return (string)$_ENV[$key];
        if (!empty($_SERVER[$key])) return (string)$_SERVER[$key];
        return $default;
    }

    function smtp_get_first(array $keys, string $default = ''): string {
        foreach ($keys as $k) {
            $v = smtp_get_setting($k, '');
            if ($v !== '') {
                return $v;
            }
        }
        return $default;
    }

    function smtp_is_configured(): bool {
        $host = trim(smtp_get_setting('SMTP_HOST'));
        $user = trim(smtp_get_first(['SMTP_USERNAME', 'SMTP_USER']));
        $from = trim(smtp_get_setting('SMTP_FROM_EMAIL'));
        return $host !== '' && ($from !== '' || $user !== '');
    }

    function smtp_read_response($fp): array {
        $resp = '';
        $code = 0;
        while (!feof($fp)) {
            $line = fgets($fp, 1024);
            if ($line === false) break;
            $resp .= $line;
            if (strlen($line) >= 4 && $line[3] === ' ') {
                $code = (int)substr($line, 0, 3);
                break;
            }
        }
        return ['code' => $code, 'raw' => trim($resp)];
    }

    function smtp_command($fp, string $cmd, array $expectedCodes): array {
        if ($cmd !== '') {
            fwrite($fp, $cmd . "\r\n");
        }
        $res = smtp_read_response($fp);
        $ok = in_array($res['code'], $expectedCodes, true);
        return ['ok' => $ok, 'code' => $res['code'], 'raw' => $res['raw']];
    }

    /**
     * Best-effort confirmation email sender.
     *
     * @return array{configured: bool, sent: bool, reason: string}
     */
    function send_booking_confirmation_email(array $booking): array {
        if (!smtp_is_configured()) {
            return [
                'configured' => false,
                'sent'       => false,
                'reason'     => 'SMTP not configured on server (skipped without error)'
            ];
        }

        $toEmail = trim((string)($booking['user_email'] ?? ''));
        $toName  = trim((string)($booking['user_name'] ?? 'Cinema Guest'));
        if ($toEmail === '' || !filter_var($toEmail, FILTER_VALIDATE_EMAIL)) {
            return [
                'configured' => true,
                'sent'       => false,
                'reason'     => 'Invalid recipient email address'
            ];
        }

        $host = trim(smtp_get_setting('SMTP_HOST'));
        $port = (int)(smtp_get_setting('SMTP_PORT', '587') ?: 587);
        $user = trim(smtp_get_first(['SMTP_USERNAME', 'SMTP_USER']));
        $pass = smtp_get_first(['SMTP_PASSWORD', 'SMTP_PASS']);
        $enc  = strtolower(trim(smtp_get_setting('SMTP_ENCRYPTION', 'tls')));
        $fromEmail = trim(smtp_get_setting('SMTP_FROM_EMAIL', $user));
        $fromName  = trim(smtp_get_setting('SMTP_FROM_NAME', 'CINEMA BOOKING'));

        $transportHost = ($enc === 'ssl' || $port === 465) ? "ssl://{$host}:{$port}" : "tcp://{$host}:{$port}";
        $errno = 0;
        $errstr = '';
        $fp = @stream_socket_client($transportHost, $errno, $errstr, 8);
        if (!$fp) {
            error_log("[SMTP ERROR] Failed connecting to {$transportHost}: {$errstr} ({$errno})");
            return ['configured' => true, 'sent' => false, 'reason' => "SMTP connection failed: {$errstr}"];
        }

        stream_set_timeout($fp, 8);
        try {
            $greet = smtp_read_response($fp);
            if ($greet['code'] !== 220) {
                throw new RuntimeException('Unexpected SMTP greeting: ' . $greet['raw']);
            }

            $ehloHost = preg_replace('/[^a-zA-Z0-9.\-]/', '', $_SERVER['HTTP_HOST'] ?? 'localhost') ?: 'localhost';
            $ehlo = smtp_command($fp, "EHLO {$ehloHost}", [250]);
            if (!$ehlo['ok']) {
                throw new RuntimeException('EHLO rejected: ' . $ehlo['raw']);
            }

            if ($enc === 'tls' && $port !== 465) {
                $stls = smtp_command($fp, 'STARTTLS', [220]);
                if (!$stls['ok'] || !@stream_socket_enable_crypto($fp, true, STREAM_CRYPTO_METHOD_TLS_CLIENT)) {
                    throw new RuntimeException('STARTTLS negotiation failed');
                }
                smtp_command($fp, "EHLO {$ehloHost}", [250]);
            }

            if ($user !== '' && $pass !== '') {
                $auth = smtp_command($fp, 'AUTH LOGIN', [334]);
                if (!$auth['ok']) throw new RuntimeException('AUTH LOGIN rejected');
                $uResp = smtp_command($fp, base64_encode($user), [334]);
                if (!$uResp['ok']) throw new RuntimeException('SMTP username rejected');
                $pResp = smtp_command($fp, base64_encode($pass), [235]);
                if (!$pResp['ok']) throw new RuntimeException('SMTP authentication failed');
            }

            $cleanFrom = str_replace(["\r", "\n"], '', $fromEmail);
            $cleanTo   = str_replace(["\r", "\n"], '', $toEmail);
            if (!smtp_command($fp, "MAIL FROM:<{$cleanFrom}>", [250])['ok']) {
                throw new RuntimeException('MAIL FROM rejected');
            }
            if (!smtp_command($fp, "RCPT TO:<{$cleanTo}>", [250, 251])['ok']) {
                throw new RuntimeException('RCPT TO rejected');
            }
            if (!smtp_command($fp, 'DATA', [354])['ok']) {
                throw new RuntimeException('DATA command rejected');
            }

            $ref       = (string)($booking['booking_reference'] ?? '');
            $movie     = (string)($booking['movie_title'] ?? 'Movie');
            $theatre   = (string)($booking['theatre_name'] ?? 'Cinema');
            $showDate  = (string)($booking['show_date'] ?? '');
            $showTime  = (string)($booking['show_time'] ?? '');
            $seatCodes = implode(', ', array_column((array)($booking['seats'] ?? []), 'seat_code'));
            $total     = number_format((float)($booking['grand_total'] ?? 0), 2);
            $subject   = "Booking Confirmed: {$movie} ({$ref})";

            $body = "Hello {$toName},\r\n\r\n"
                . "Your ticket reservation with CINEMA BOOKING is confirmed.\r\n\r\n"
                . "Booking Reference: {$ref}\r\n"
                . "Movie: {$movie}\r\n"
                . "Theatre: {$theatre}\r\n"
                . "Showtime: {$showDate} {$showTime}\r\n"
                . "Seats: {$seatCodes}\r\n"
                . "Amount Paid: INR {$total}\r\n\r\n"
                . "Please present your Digital Ticket pass at the cinema entrance.\r\n";

            $encodeMime = static function (string $val): string {
                return function_exists('mb_encode_mimeheader')
                    ? mb_encode_mimeheader($val, 'UTF-8')
                    : '=?UTF-8?B?' . base64_encode($val) . '?=';
            };
            $headers = [
                'Date: ' . date('r'),
                'From: ' . $encodeMime(str_replace(["\r", "\n"], '', $fromName)) . " <{$cleanFrom}>",
                'To: ' . $encodeMime(str_replace(["\r", "\n"], '', $toName)) . " <{$cleanTo}>",
                'Subject: ' . $encodeMime($subject),
                'MIME-Version: 1.0',
                'Content-Type: text/plain; charset=UTF-8',
                'Content-Transfer-Encoding: 8bit',
            ];

            // Dot-stuff lines starting with "." per RFC 5321
            $escapedBody = preg_replace('/^\./m', '..', $body);
            $message = implode("\r\n", $headers) . "\r\n\r\n" . $escapedBody . "\r\n.";
            $dataDone = smtp_command($fp, $message, [250]);
            smtp_command($fp, 'QUIT', [221, 250]);
            fclose($fp);

            if (!$dataDone['ok']) {
                return ['configured' => true, 'sent' => false, 'reason' => 'SMTP DATA rejected: ' . $dataDone['raw']];
            }

            return ['configured' => true, 'sent' => true, 'reason' => 'Confirmation email delivered via SMTP'];
        } catch (Throwable $e) {
            @fclose($fp);
            error_log('[SMTP ERROR] ' . $e->getMessage());
            return ['configured' => true, 'sent' => false, 'reason' => $e->getMessage()];
        }
    }
}
