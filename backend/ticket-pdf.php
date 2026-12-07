<?php
/**
 * CINEMA BOOKING - Server-Side PDF Ticket Download Endpoint
 */

require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/pdf-generator.php';
require_once __DIR__ . '/ticket-process.php';

$isAdmin = is_admin_logged_in();
$isUser  = is_logged_in();
if (!$isUser && !$isAdmin) {
    http_response_code(401);
    set_flash('warning', 'Please sign in to download your PDF ticket.');
    redirect(base_url('login.php'));
}

$fallbackListUrl = ($isAdmin && !$isUser) ? base_url('admin/bookings.php') : base_url('my-bookings.php');
$ref = trim($_GET['ref'] ?? '');
if ($ref === '') {
    http_response_code(400);
    set_flash('danger', 'Booking reference is required.');
    redirect($fallbackListUrl);
}

$booking = get_booking_details_by_ref($ref);
if (!$booking) {
    http_response_code(404);
    set_flash('danger', 'Ticket not found.');
    redirect($fallbackListUrl);
}

$isOwner = $isUser && ((int)$booking['user_id'] === (int)($_SESSION['user_id'] ?? 0));
if (!$isOwner && !$isAdmin) {
    http_response_code(403);
    set_flash('danger', 'Unauthorized ticket access.');
    redirect($fallbackListUrl);
}

$paymentRefDisplay = (string)($booking['razorpay_payment_id'] ?: ($booking['transaction_ref'] ?: 'N/A'));
$isDemoMode = is_demo_payment($booking);
$pdfBinary = build_ticket_pdf_binary($booking, $isDemoMode, $paymentRefDisplay);

$safeFilename = 'CINEMA-TICKET-' . preg_replace('/[^A-Za-z0-9_-]/', '', (string)$booking['booking_reference']) . '.pdf';
header('Content-Type: application/pdf');
header('Content-Disposition: attachment; filename="' . $safeFilename . '"');
header('Content-Length: ' . strlen($pdfBinary));
header('Cache-Control: private, no-store, max-age=0');
echo $pdfBinary;
exit;
