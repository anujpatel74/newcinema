<?php
/**
 * CINEMA BOOKING - Zero-Dependency PDF 1.4 Boarding Pass Generator
 * Produces a valid, printable A4 PDF ticket with zero third-party libraries.
 */

if (!function_exists('pdf_sanitize_text')) {
    function pdf_sanitize_text(string $text): string {
        $text = str_replace(["₹", "•", "–", "—", "\r", "\n", "\t"], ['Rs. ', '-', '-', '-', ' ', ' ', ' '], $text);
        if (function_exists('iconv')) {
            $converted = @iconv('UTF-8', 'Windows-1252//TRANSLIT//IGNORE', $text);
            if (is_string($converted) && $converted !== '') {
                $text = $converted;
            }
        }
        $text = preg_replace('/[^\x20-\x7E]/', '', $text) ?? '';
        return str_replace(['\\', '(', ')'], ['\\\\', '\\(', '\\)'], $text);
    }
}

if (!function_exists('pdf_wrap_line')) {
    /**
     * @return string[]
     */
    function pdf_wrap_line(string $text, int $maxChars = 72): array {
        $clean = trim(preg_replace('/\s+/', ' ', $text) ?? '');
        if ($clean === '') return ['-'];
        return explode("\n", wordwrap($clean, $maxChars, "\n", true));
    }
}

if (!function_exists('build_ticket_pdf_binary')) {
    function build_ticket_pdf_binary(array $booking, bool $isDemoMode, string $paymentRefDisplay): string {
        $seatCodes = !empty($booking['seats'])
            ? implode(', ', array_map(fn($s) => $s['seat_code'] . ' (' . ucfirst((string)$s['seat_type']) . ')', $booking['seats']))
            : 'Released / N/A';

        $bookingStatus = strtoupper(str_replace('_', ' ', (string)($booking['booking_status'] ?? 'confirmed')));
        $paymentStatus = strtoupper(str_replace('_', ' ', (string)($booking['payment_status'] ?? 'paid')));
        $paymentModeLabel = $isDemoMode ? 'DEMO (Academic Simulation)' : 'Razorpay Verified';
        $channelLabel = (string)($booking['card_network'] ?: ucfirst((string)($booking['payment_method'] ?? 'Demo')));

        // Build PDF content stream (A4 Portrait: 595 x 842 pt)
        $stream = [];

        // Outer Card Frame
        $stream[] = '0.97 0.96 0.99 rg 36 160 523 640 re f';
        $stream[] = '0.66 0.33 0.97 RG 1.8 w 36 160 523 640 re S';

        // Header Dark Purple Banner
        $stream[] = '0.06 0.04 0.12 rg 36 720 523 80 re f';
        $stream[] = '0.66 0.33 0.97 RG 1.4 w 36 720 m 559 720 l S';

        // Brand & Title in Header
        $stream[] = 'BT /F2 18 Tf 0.85 0.71 0.99 rg 54 764 Td (CINEMA BOOKING) Tj ET';
        $stream[] = 'BT /F1 9 Tf 0.76 0.73 0.85 rg 54 744 Td (OFFICIAL DIGITAL BOARDING PASS) Tj ET';
        $stream[] = 'BT /F2 12 Tf 0.13 0.83 0.93 rg 400 764 Td (REF: ' . pdf_sanitize_text((string)$booking['booking_reference']) . ') Tj ET';
        $stream[] = 'BT /F1 9 Tf 0.76 0.73 0.85 rg 400 744 Td (STATUS: ' . pdf_sanitize_text($bookingStatus) . ') Tj ET';

        // Movie Title & Meta
        $y = 692;
        $movieLines = pdf_wrap_line((string)$booking['movie_title'], 44);
        foreach ($movieLines as $mLine) {
            $stream[] = "BT /F2 17 Tf 0.08 0.09 0.12 rg 54 {$y} Td (" . pdf_sanitize_text($mLine) . ") Tj ET";
            $y -= 20;
        }
        $metaLine = sprintf(
            '%s | %s | %s | %s',
            (string)($booking['language'] ?? 'English'),
            (string)($booking['certificate'] ?: 'UA'),
            format_duration((int)($booking['duration_mins'] ?? 120)),
            (string)($booking['screen_type'] ?? '2D')
        );
        $stream[] = "BT /F1 10 Tf 0.35 0.38 0.44 rg 54 {$y} Td (" . pdf_sanitize_text($metaLine) . ") Tj ET";
        $y -= 18;

        // Divider
        $stream[] = "0.84 0.85 0.88 RG 0.8 w 54 {$y} m 541 {$y} l S";
        $y -= 24;

        // Helper closure to draw label + value pairs
        $drawRow = static function (string $label, string $value) use (&$stream, &$y): void {
            $stream[] = "BT /F2 9 Tf 0.42 0.45 0.50 rg 54 {$y} Td (" . pdf_sanitize_text($label) . ") Tj ET";
            $wrapped = pdf_wrap_line($value, 54);
            foreach ($wrapped as $idx => $line) {
                $lineY = $y - ($idx * 13);
                $stream[] = "BT /F1 10 Tf 0.08 0.09 0.12 rg 195 {$lineY} Td (" . pdf_sanitize_text($line) . ") Tj ET";
            }
            $y -= max(20, count($wrapped) * 14 + 6);
        };

        $drawRow('THEATRE', (string)$booking['theatre_name']);
        if (!empty($booking['theatre_address'])) {
            $drawRow('ADDRESS', (string)$booking['theatre_address']);
        }
        $drawRow('AUDITORIUM', (string)$booking['screen_name'] . ' (' . (string)$booking['screen_type'] . ')');
        $drawRow('SHOW DATE & TIME', format_date((string)$booking['show_date'], 'D, d M Y') . ' at ' . format_time((string)$booking['show_time']));
        $drawRow('BOOKING DATE', format_date((string)($booking['created_at'] ?? date('Y-m-d H:i:s')), 'd M Y, h:i A'));
        $drawRow('RESERVED SEATS', $seatCodes . ' (' . (int)$booking['total_seats'] . ' seat(s))');

        // Divider
        $y -= 2;
        $stream[] = "0.84 0.85 0.88 RG 0.8 w 54 {$y} m 541 {$y} l S";
        $y -= 22;

        // Customer Details
        $drawRow('CUSTOMER NAME', (string)($booking['user_name'] ?? 'Guest'));
        $drawRow('EMAIL', (string)($booking['user_email'] ?? '-'));
        $drawRow('MOBILE', !empty($booking['user_phone']) ? (string)$booking['user_phone'] : 'Not provided');

        // Divider
        $y -= 2;
        $stream[] = "0.84 0.85 0.88 RG 0.8 w 54 {$y} m 541 {$y} l S";
        $y -= 22;

        // Payment & Totals
        $drawRow('PAYMENT MODE', $paymentModeLabel . ' - ' . $channelLabel);
        $drawRow('PAYMENT STATUS', $paymentStatus . ' | Ref: ' . $paymentRefDisplay);
        $drawRow('TICKET SUBTOTAL', 'Rs. ' . number_format((float)$booking['subtotal'], 2));
        $drawRow('CONVENIENCE FEE', 'Rs. ' . number_format((float)$booking['convenience_fee'], 2));
        $drawRow('GST (18%)', 'Rs. ' . number_format((float)$booking['tax_amount'], 2));

        // Total Highlight Box
        $boxY = max(188, $y - 16);
        $stream[] = "0.94 0.91 0.82 rg 54 {$boxY} 487 34 re f";
        $stream[] = "0.78 0.61 0.27 RG 1.0 w 54 {$boxY} 487 34 re S";
        $textY = $boxY + 12;
        $stream[] = "BT /F2 12 Tf 0.08 0.09 0.12 rg 66 {$textY} Td (TOTAL PAID) Tj ET";
        $stream[] = "BT /F2 13 Tf 0.08 0.09 0.12 rg 425 {$textY} Td (Rs. " . pdf_sanitize_text(number_format((float)$booking['grand_total'], 2)) . ") Tj ET";

        // Footer verification line
        $stream[] = 'BT /F1 8 Tf 0.42 0.45 0.50 rg 54 170 Td (Present this pass at the auditorium turnstile. Booking Reference: ' . pdf_sanitize_text((string)$booking['booking_reference']) . ') Tj ET';

        $contentData = implode("\n", $stream) . "\n";

        // Assemble minimal valid PDF 1.4 objects with accurate xref byte offsets
        $objects = [
            1 => "<< /Type /Catalog /Pages 2 0 R >>",
            2 => "<< /Type /Pages /Kids [3 0 R] /Count 1 >>",
            3 => "<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] /Resources << /Font << /F1 4 0 R /F2 5 0 R >> >> /Contents 6 0 R >>",
            4 => "<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>",
            5 => "<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold >>",
            6 => "<< /Length " . strlen($contentData) . " >>\nstream\n" . $contentData . "endstream",
        ];

        $pdf = "%PDF-1.4\n";
        $offsets = [0];
        foreach ($objects as $num => $body) {
            $offsets[$num] = strlen($pdf);
            $pdf .= "{$num} 0 obj\n{$body}\nendobj\n";
        }

        $xrefPos = strlen($pdf);
        $count = count($objects) + 1;
        $pdf .= "xref\n0 {$count}\n0000000000 65535 f \n";
        for ($i = 1; $i <= count($objects); $i++) {
            $pdf .= sprintf("%010d 00000 n \n", $offsets[$i]);
        }
        $pdf .= "trailer\n<< /Size {$count} /Root 1 0 R >>\nstartxref\n{$xrefPos}\n%%EOF\n";

        return $pdf;
    }
}
