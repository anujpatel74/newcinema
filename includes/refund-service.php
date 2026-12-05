<?php
/**
 * CINEMA BOOKING - Shared Idempotent Razorpay Refund Recovery Service
 *
 * Guarantees:
 *  - Captured payments requiring refund NEVER have their original payment overwritten as 'failed'.
 *  - Uses 'refund_pending' until Razorpay explicitly confirms refund status = 'processed'.
 *  - Checks existing Razorpay refunds (/v1/refunds/{id} & /v1/payments/{id}/refunds) before creating a new refund
 *    so retries and duplicate webhooks never cause double refunds.
 */

require_once __DIR__ . '/../config/razorpay.php';

if (!function_exists('ensure_captured_payment_and_queue_refund')) {
    /**
     * Atomically record or lock a captured Razorpay payment and queue its refund recovery row
     * inside an active DB transaction (caller owns BEGIN/COMMIT).
     *
     * @return array{refund_row_id: int, payment_row_id: int, already_refunded: bool}
     */
    function ensure_captured_payment_and_queue_refund(PDO $pdo, array $booking, array $payInfo, string $reason): array {
        $bookingId = (int)$booking['id'];
        $rzpPayId = trim((string)($payInfo['razorpay_payment_id'] ?? ''));
        $rzpOrderId = trim((string)($payInfo['razorpay_order_id'] ?? ($booking['razorpay_order_id'] ?? '')));
        $amountRupees = (float)($payInfo['amount'] ?? $booking['grand_total']);
        $method = substr(trim((string)($payInfo['payment_method'] ?? 'razorpay')) ?: 'razorpay', 0, 50);
        $signature = trim((string)($payInfo['razorpay_signature'] ?? 'webhook-verified'));
        $cardNetwork = substr(trim((string)($payInfo['card_network'] ?? 'Razorpay')), 0, 40);
        $maskedAccount = substr(trim((string)($payInfo['masked_account'] ?? 'Razorpay')), 0, 60);
        $responseNote = (string)($payInfo['payment_response'] ?? '');

        // Locate existing captured payment row first (never mark captured money as 'failed')
        $pRow = null;
        if ($rzpPayId !== '') {
            $pFind = $pdo->prepare("SELECT * FROM payments WHERE razorpay_payment_id = ? LIMIT 1 FOR UPDATE");
            $pFind->execute([$rzpPayId]);
            $pRow = $pFind->fetch() ?: null;
        }
        if (!$pRow) {
            $pFindB = $pdo->prepare("
                SELECT * FROM payments
                WHERE booking_id = ? AND payment_status IN ('success', 'refund_pending', 'refunded')
                ORDER BY id DESC LIMIT 1 FOR UPDATE
            ");
            $pFindB->execute([$bookingId]);
            $pRow = $pFindB->fetch() ?: null;
        }

        if ($pRow) {
            $paymentRowId = (int)$pRow['id'];
            if ($rzpPayId === '' && !empty($pRow['razorpay_payment_id'])) {
                $rzpPayId = (string)$pRow['razorpay_payment_id'];
            }
            if ($pRow['payment_status'] !== 'refunded') {
                $pdo->prepare("UPDATE payments SET payment_status = 'refund_pending' WHERE id = ?")->execute([$paymentRowId]);
            }
        } else {
            $txnRef = $rzpPayId !== '' ? $rzpPayId : ('CAP-' . bin2hex(random_bytes(5)));
            try {
                $insP = $pdo->prepare("
                    INSERT INTO payments (
                        booking_id, transaction_ref, razorpay_order_id, razorpay_payment_id,
                        razorpay_signature, payment_method, amount, payment_status,
                        card_network, masked_account, payment_response, created_at
                    ) VALUES (
                        ?, ?, ?, ?,
                        ?, ?, ?, 'refund_pending',
                        ?, ?, ?, NOW()
                    )
                ");
                $insP->execute([
                    $bookingId,
                    $txnRef,
                    $rzpOrderId !== '' ? $rzpOrderId : null,
                    $rzpPayId !== '' ? $rzpPayId : null,
                    $signature,
                    $method,
                    $amountRupees,
                    $cardNetwork,
                    $maskedAccount,
                    $responseNote
                ]);
                $paymentRowId = (int)$pdo->lastInsertId();
            } catch (PDOException $dupEx) {
                if ($dupEx->getCode() !== '23000') {
                    throw $dupEx;
                }
                $reFind = $pdo->prepare("SELECT * FROM payments WHERE razorpay_payment_id = ? OR transaction_ref = ? LIMIT 1 FOR UPDATE");
                $reFind->execute([$rzpPayId, $txnRef]);
                $pRow = $reFind->fetch();
                if (!$pRow) {
                    throw $dupEx;
                }
                $paymentRowId = (int)$pRow['id'];
                if ($pRow['payment_status'] !== 'refunded') {
                    $pdo->prepare("UPDATE payments SET payment_status = 'refund_pending' WHERE id = ?")->execute([$paymentRowId]);
                }
            }
        }

        // Check/insert idempotent payment_refunds row (unique per razorpay_payment_id)
        $rRow = null;
        if ($rzpPayId !== '') {
            $rFind = $pdo->prepare("SELECT * FROM payment_refunds WHERE razorpay_payment_id = ? LIMIT 1 FOR UPDATE");
            $rFind->execute([$rzpPayId]);
            $rRow = $rFind->fetch() ?: null;
        } else {
            $rFindP = $pdo->prepare("SELECT * FROM payment_refunds WHERE payment_id = ? LIMIT 1 FOR UPDATE");
            $rFindP->execute([$paymentRowId]);
            $rRow = $rFindP->fetch() ?: null;
        }

        if ($rRow) {
            $refundRowId = (int)$rRow['id'];
            $alreadyRefunded = ($rRow['refund_status'] === 'processed');
        } else {
            $alreadyRefunded = false;
            try {
                $insR = $pdo->prepare("
                    INSERT INTO payment_refunds (
                        booking_id, payment_id, razorpay_payment_id, refund_amount, currency,
                        refund_status, reason, attempt_count, created_at
                    ) VALUES (?, ?, ?, ?, ?, 'refund_pending', ?, 0, NOW())
                ");
                $insR->execute([
                    $bookingId,
                    $paymentRowId,
                    $rzpPayId !== '' ? $rzpPayId : null,
                    $amountRupees,
                    RAZORPAY_CURRENCY,
                    substr($reason, 0, 120)
                ]);
                $refundRowId = (int)$pdo->lastInsertId();
                append_refund_history(
                    $pdo,
                    $refundRowId,
                    $bookingId,
                    $paymentRowId,
                    null,
                    'cancel_flow',
                    null,
                    'refund_pending',
                    $amountRupees,
                    RAZORPAY_CURRENCY,
                    null,
                    'Queued refund recovery entry (' . substr($reason, 0, 120) . ')'
                );
            } catch (PDOException $dupR) {
                if ($dupR->getCode() !== '23000') {
                    throw $dupR;
                }
                $reFindR = $pdo->prepare("SELECT * FROM payment_refunds WHERE razorpay_payment_id = ? LIMIT 1 FOR UPDATE");
                $reFindR->execute([$rzpPayId]);
                $rRow = $reFindR->fetch();
                if (!$rRow) {
                    throw $dupR;
                }
                $refundRowId = (int)$rRow['id'];
                $alreadyRefunded = ($rRow['refund_status'] === 'processed');
            }
        }

        if (!$alreadyRefunded) {
            $pdo->prepare("UPDATE bookings SET payment_status = 'refund_pending' WHERE id = ? AND payment_status != 'refunded'")
                ->execute([$bookingId]);
        }

        return [
            'refund_row_id'    => $refundRowId,
            'payment_row_id'   => $paymentRowId,
            'already_refunded' => $alreadyRefunded,
        ];
    }

    /**
     * Append an immutable transition entry to payment_refund_history.
     */
    function append_refund_history(
        PDO $pdo,
        int $refundRowId,
        int $bookingId,
        int $paymentId,
        ?string $rzpRefundId,
        string $source,
        ?string $fromStatus,
        string $toStatus,
        ?float $amount,
        ?string $currency,
        ?string $processingToken,
        string $note
    ): void {
        try {
            $pdo->prepare("
                INSERT INTO payment_refund_history (
                    payment_refund_id, booking_id, payment_id, razorpay_refund_id,
                    event_source, from_status, to_status, amount, currency,
                    processing_token, note, created_at
                ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())
            ")->execute([
                $refundRowId,
                $bookingId,
                $paymentId,
                $rzpRefundId !== '' ? $rzpRefundId : null,
                $source,
                $fromStatus,
                $toStatus,
                $amount,
                $currency,
                $processingToken !== '' ? $processingToken : null,
                substr($note, 0, 500)
            ]);
        } catch (PDOException $ex) {
            if ($ex->getCode() !== '42S02') {
                throw $ex;
            }
        }
    }

    /**
     * Convert decimal rupees (e.g. "271.00") into exact integer paise without IEEE-754 drift.
     */
    function refund_rupees_to_paise($amountRupees): int {
        $formatted = number_format((float)$amountRupees, 2, '.', '');
        return (int)str_replace('.', '', $formatted);
    }

    /**
     * Validate a Razorpay refund payload against our local payment_refunds expectation.
     * Enforces: non-empty refund_id, matching payment_id, matching existing razorpay_refund_id,
     * explicit non-empty currency match, and exact amount match (blocks partial refunds).
     *
     * @return array{valid: bool, is_partial: bool, refund_id: string, payment_id: string, amount: int, currency: string, status: string, reason: string}
     */
    function validate_razorpay_refund_payload(
        array $gatewayRefund,
        array $localRecord,
        bool $requirePaymentId = true,
        bool $requireCurrency = true
    ): array {
        $gwRefundId = trim((string)($gatewayRefund['refund_id'] ?? ($gatewayRefund['id'] ?? '')));
        $gwPaymentId = trim((string)($gatewayRefund['payment_id'] ?? ''));
        $gwAmountPaise = (int)($gatewayRefund['amount'] ?? 0);
        $gwCurrency = strtoupper(trim((string)($gatewayRefund['currency'] ?? '')));
        $gwStatus = strtolower(trim((string)($gatewayRefund['status'] ?? '')));

        $localRefundId = trim((string)($localRecord['razorpay_refund_id'] ?? ''));
        $localPaymentId = trim((string)($localRecord['razorpay_payment_id'] ?? ''));
        $expectedPaise = refund_rupees_to_paise($localRecord['refund_amount'] ?? 0);
        $expectedCurrency = strtoupper(trim((string)($localRecord['currency'] ?? RAZORPAY_CURRENCY)) ?: RAZORPAY_CURRENCY);

        $base = [
            'valid'      => false,
            'is_partial' => false,
            'refund_id'  => $gwRefundId,
            'payment_id' => $gwPaymentId,
            'amount'     => $gwAmountPaise,
            'currency'   => $gwCurrency,
            'status'     => $gwStatus,
            'reason'     => '',
        ];

        if ($gwRefundId === '') {
            $base['reason'] = 'Gateway response missing Razorpay refund ID.';
            return $base;
        }
        if ($localRefundId !== '' && !hash_equals($localRefundId, $gwRefundId)) {
            $base['reason'] = "Gateway refund ID {$gwRefundId} does not match recorded refund ID {$localRefundId}.";
            return $base;
        }
        if ($requirePaymentId && $gwPaymentId === '') {
            $base['reason'] = "Gateway refund {$gwRefundId} is missing payment_id verification.";
            return $base;
        }
        if ($localPaymentId !== '' && $gwPaymentId !== '' && !hash_equals($localPaymentId, $gwPaymentId)) {
            $base['reason'] = "Gateway refund {$gwRefundId} payment_id {$gwPaymentId} does not match expected {$localPaymentId}.";
            return $base;
        }
        if ($requireCurrency && $gwCurrency === '') {
            $base['reason'] = "Gateway refund {$gwRefundId} is missing currency verification (expected {$expectedCurrency}).";
            return $base;
        }
        if ($gwCurrency !== '' && $gwCurrency !== $expectedCurrency) {
            $base['reason'] = "Gateway refund {$gwRefundId} currency {$gwCurrency} does not match expected {$expectedCurrency}.";
            return $base;
        }
        if ($expectedPaise > 0) {
            if ($gwAmountPaise <= 0) {
                $base['reason'] = "Gateway refund {$gwRefundId} returned invalid amount ({$gwAmountPaise} paise).";
                return $base;
            }
            if ($gwAmountPaise < $expectedPaise) {
                $base['is_partial'] = true;
                $base['reason'] = "Partial refund {$gwRefundId} ({$gwAmountPaise} paise) cannot complete full refund ({$expectedPaise} paise).";
                return $base;
            }
            if ($gwAmountPaise > $expectedPaise) {
                $base['reason'] = "Refund amount mismatch on {$gwRefundId}: received {$gwAmountPaise} paise, expected {$expectedPaise} paise.";
                return $base;
            }
        }

        $base['valid'] = true;
        return $base;
    }

    /**
     * Synchronize confirmed refund status once Razorpay reports status === 'processed'
     * and refund_id, payment_id, amount, and currency are verified.
     * Enforces processing-token fencing for workers and active-worker protection for webhooks.
     */
    function mark_refund_processed_atomic(
        PDO $pdo,
        int $refundRowId,
        string $rzpRefundId,
        ?string $expectedClaimToken = null,
        string $source = 'worker'
    ): bool {
        $staleSeconds = 120;
        $ownTx = !$pdo->inTransaction();
        if ($ownTx) {
            $pdo->beginTransaction();
        }
        try {
            $sel = $pdo->prepare("
                SELECT *, TIMESTAMPDIFF(SECOND, processing_started_at, NOW()) AS lock_age_secs
                FROM payment_refunds
                WHERE id = ?
                LIMIT 1
                FOR UPDATE
            ");
            $sel->execute([$refundRowId]);
            $row = $sel->fetch();
            if (!$row) {
                if ($ownTx) $pdo->rollBack();
                return false;
            }

            if ($expectedClaimToken !== null) {
                // Worker must STILL own this active processing claim token (strict fencing!)
                if (
                    $row['refund_status'] !== 'processing'
                    || empty($row['processing_token'])
                    || !hash_equals((string)$row['processing_token'], $expectedClaimToken)
                ) {
                    error_log("[RAZORPAY REFUND FENCE] Refusing mark_refund_processed for refund_row={$refundRowId}; stale claim token.");
                    if ($ownTx) $pdo->rollBack();
                    return false;
                }
            } else {
                // Webhook/external caller must NEVER overwrite an active worker's processing state or completed state
                if ($row['refund_status'] === 'processed') {
                    if ($ownTx) $pdo->commit();
                    return true;
                }
                if ($row['refund_status'] === 'processing') {
                    $lockAge = $row['lock_age_secs'] !== null ? (int)$row['lock_age_secs'] : 999999;
                    if ($lockAge < $staleSeconds) {
                        error_log("[RAZORPAY REFUND RACE] Blocked {$source} mark_refund_processed while active worker holds lock for refund_row={$refundRowId}");
                        if ($ownTx) $pdo->rollBack();
                        return false;
                    }
                }
            }

            $existingId = trim((string)($row['razorpay_refund_id'] ?? ''));
            if ($rzpRefundId !== '' && $existingId !== '' && !hash_equals($existingId, $rzpRefundId)) {
                throw new RuntimeException("Cannot confirm refund with mismatched ID ({$rzpRefundId} vs {$existingId}).");
            }

            if ($expectedClaimToken !== null) {
                $upd = $pdo->prepare("
                    UPDATE payment_refunds
                    SET razorpay_refund_id = COALESCE(NULLIF(?, ''), razorpay_refund_id),
                        refund_status = 'processed',
                        failure_reason = NULL,
                        processing_token = NULL,
                        processing_started_at = NULL,
                        uncertain_outcome = 0,
                        confirmed_at = COALESCE(confirmed_at, NOW()),
                        last_attempted_at = NOW()
                    WHERE id = ? AND refund_status = 'processing' AND processing_token = ?
                ");
                $upd->execute([$rzpRefundId, $refundRowId, $expectedClaimToken]);
            } else {
                $upd = $pdo->prepare("
                    UPDATE payment_refunds
                    SET razorpay_refund_id = COALESCE(NULLIF(?, ''), razorpay_refund_id),
                        refund_status = 'processed',
                        failure_reason = NULL,
                        processing_token = NULL,
                        processing_started_at = NULL,
                        uncertain_outcome = 0,
                        confirmed_at = COALESCE(confirmed_at, NOW()),
                        last_attempted_at = NOW()
                    WHERE id = ? AND refund_status != 'processed'
                ");
                $upd->execute([$rzpRefundId, $refundRowId]);
            }

            if ($upd->rowCount() < 1) {
                if ($ownTx) $pdo->rollBack();
                return false;
            }

            append_refund_history(
                $pdo,
                $refundRowId,
                (int)$row['booking_id'],
                (int)$row['payment_id'],
                $rzpRefundId ?: $existingId,
                $source,
                (string)$row['refund_status'],
                'processed',
                (float)$row['refund_amount'],
                (string)$row['currency'],
                $expectedClaimToken,
                "Confirmed refund processed ({$rzpRefundId})"
            );

            $pdo->prepare("UPDATE payments SET payment_status = 'refunded' WHERE id = ?")
                ->execute([(int)$row['payment_id']]);

            $pdo->prepare("UPDATE bookings SET payment_status = 'refunded' WHERE id = ?")
                ->execute([(int)$row['booking_id']]);

            if ($ownTx) {
                $pdo->commit();
            }
            return true;
        } catch (Throwable $e) {
            if ($ownTx && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    /**
     * Record a pending (delayed) or failed refund attempt while strictly keeping original
     * captured payment/booking in 'refund_pending' (never overwriting captured payment as 'failed').
     * Strictly fenced by $expectedClaimToken for workers, and never overwrites active workers from webhooks.
     */
    function record_refund_pending_or_failed(
        PDO $pdo,
        int $refundRowId,
        ?string $rzpRefundId,
        string $state,
        string $failureReason,
        bool $incrementAttempt = true,
        ?string $expectedClaimToken = null,
        bool $uncertainOutcome = false,
        string $source = 'worker'
    ): bool {
        $staleSeconds = 120;
        $normalizedState = ($state === 'refund_pending') ? 'refund_pending' : 'failed';
        $ownTx = !$pdo->inTransaction();
        if ($ownTx) {
            $pdo->beginTransaction();
        }
        try {
            $sel = $pdo->prepare("
                SELECT *, TIMESTAMPDIFF(SECOND, processing_started_at, NOW()) AS lock_age_secs
                FROM payment_refunds
                WHERE id = ?
                LIMIT 1
                FOR UPDATE
            ");
            $sel->execute([$refundRowId]);
            $row = $sel->fetch();
            if (!$row || $row['refund_status'] === 'processed') {
                if ($ownTx) $pdo->rollBack();
                return false;
            }

            if ($expectedClaimToken !== null) {
                // Strict fencing: worker can ONLY update if row is STILL 'processing' with THIS exact token!
                if (
                    $row['refund_status'] !== 'processing'
                    || empty($row['processing_token'])
                    || !hash_equals((string)$row['processing_token'], $expectedClaimToken)
                ) {
                    error_log("[RAZORPAY REFUND FENCE] Refusing {$normalizedState} update for refund_row={$refundRowId}; stale claim token.");
                    if ($ownTx) $pdo->rollBack();
                    return false;
                }
            } else {
                // External/webhook path MUST NOT overwrite an active worker's processing lock!
                if ($row['refund_status'] === 'processing') {
                    $lockAge = $row['lock_age_secs'] !== null ? (int)$row['lock_age_secs'] : 999999;
                    if ($lockAge < $staleSeconds) {
                        error_log("[RAZORPAY REFUND RACE] Blocked {$source} transition to {$normalizedState} while active worker holds lock for refund_row={$refundRowId}");
                        if ($ownTx) $pdo->rollBack();
                        return false;
                    }
                }
            }

            $attemptExpr = $incrementAttempt ? 'attempt_count + 1' : 'attempt_count';
            $uncertainVal = $uncertainOutcome ? 1 : 0;

            if ($expectedClaimToken !== null) {
                $upd = $pdo->prepare("
                    UPDATE payment_refunds
                    SET razorpay_refund_id = COALESCE(NULLIF(?, ''), razorpay_refund_id),
                        refund_status = ?,
                        failure_reason = ?,
                        processing_token = NULL,
                        processing_started_at = NULL,
                        uncertain_outcome = ?,
                        attempt_count = {$attemptExpr},
                        last_attempted_at = NOW()
                    WHERE id = ? AND refund_status = 'processing' AND processing_token = ?
                ");
                $executed = $upd->execute([
                    (string)$rzpRefundId,
                    $normalizedState,
                    substr($failureReason, 0, 500),
                    $uncertainVal,
                    $refundRowId,
                    $expectedClaimToken
                ]);
            } else {
                $upd = $pdo->prepare("
                    UPDATE payment_refunds
                    SET razorpay_refund_id = COALESCE(NULLIF(?, ''), razorpay_refund_id),
                        refund_status = ?,
                        failure_reason = ?,
                        processing_token = NULL,
                        processing_started_at = NULL,
                        uncertain_outcome = ?,
                        attempt_count = {$attemptExpr},
                        last_attempted_at = NOW()
                    WHERE id = ? AND refund_status != 'processed'
                ");
                $executed = $upd->execute([
                    (string)$rzpRefundId,
                    $normalizedState,
                    substr($failureReason, 0, 500),
                    $uncertainVal,
                    $refundRowId
                ]);
            }

            if (!$executed) {
                if ($ownTx) $pdo->rollBack();
                return false;
            }

            append_refund_history(
                $pdo,
                $refundRowId,
                (int)$row['booking_id'],
                (int)$row['payment_id'],
                ($rzpRefundId ?: ($row['razorpay_refund_id'] ?? null)),
                $source,
                (string)$row['refund_status'],
                $normalizedState,
                (float)$row['refund_amount'],
                (string)$row['currency'],
                $expectedClaimToken,
                $failureReason
            );

            $pdo->prepare("UPDATE payments SET payment_status = 'refund_pending' WHERE id = ? AND payment_status != 'refunded'")
                ->execute([(int)$row['payment_id']]);

            $pdo->prepare("UPDATE bookings SET payment_status = 'refund_pending' WHERE id = ? AND payment_status != 'refunded'")
                ->execute([(int)$row['booking_id']]);

            if ($ownTx) {
                $pdo->commit();
            }
            return true;
        } catch (Throwable $e) {
            if ($ownTx && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    /**
     * Archive a failed razorpay_refund_id into payment_refund_history BEFORE clearing it for
     * replacement lookup/retry (strictly fenced by processing_token).
     */
    function clear_failed_refund_id_for_claim(PDO $pdo, int $refundRowId, string $claimToken): bool {
        $ownTx = !$pdo->inTransaction();
        if ($ownTx) {
            $pdo->beginTransaction();
        }
        try {
            $sel = $pdo->prepare("SELECT * FROM payment_refunds WHERE id = ? LIMIT 1 FOR UPDATE");
            $sel->execute([$refundRowId]);
            $row = $sel->fetch();
            if (
                !$row
                || $row['refund_status'] !== 'processing'
                || empty($row['processing_token'])
                || !hash_equals((string)$row['processing_token'], $claimToken)
            ) {
                if ($ownTx) $pdo->rollBack();
                return false;
            }

            $oldId = trim((string)($row['razorpay_refund_id'] ?? ''));
            $upd = $pdo->prepare("
                UPDATE payment_refunds
                SET razorpay_refund_id = NULL,
                    uncertain_outcome = 0
                WHERE id = ? AND refund_status = 'processing' AND processing_token = ?
            ");
            $upd->execute([$refundRowId, $claimToken]);

            append_refund_history(
                $pdo,
                $refundRowId,
                (int)$row['booking_id'],
                (int)$row['payment_id'],
                $oldId !== '' ? $oldId : null,
                'worker',
                'processing',
                'processing',
                (float)$row['refund_amount'],
                (string)$row['currency'],
                $claimToken,
                "Archived failed gateway refund ID {$oldId} before replacement verification"
            );

            if ($ownTx) {
                $pdo->commit();
            }
            return true;
        } catch (Throwable $e) {
            if ($ownTx && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    /**
     * Check whether the current worker still owns the processing lock right before an irreversible POST.
     */
    function worker_still_owns_claim(PDO $pdo, int $refundRowId, string $claimToken): bool {
        $stmt = $pdo->prepare("SELECT refund_status, processing_token FROM payment_refunds WHERE id = ? LIMIT 1");
        $stmt->execute([$refundRowId]);
        $r = $stmt->fetch();
        return $r
            && $r['refund_status'] === 'processing'
            && !empty($r['processing_token'])
            && hash_equals((string)$r['processing_token'], $claimToken);
    }

    /**
     * Execute or retry a Razorpay refund with:
     *  1. Atomic DB claim ('processing' + fencing token + 120s stale recovery) WITHOUT holding DB locks during HTTP.
     *  2. Strict lookup failure & timeout protection (never creates another refund on uncertain outcomes).
     *  3. Exact verification of refund_id, payment_id, currency, and exact paise amount before marking processed.
     *  4. Fencing check on every state transition and pre-POST fence re-check so stale workers cannot supersede new ones.
     *
     * @return array{ok: bool, state: string, refund_id: string, message: string}
     */
    function process_or_retry_razorpay_refund(PDO $pdo, int $refundRowId, int $staleSeconds = 120): array {
        $staleSeconds = max(1, $staleSeconds);
        $claimToken = bin2hex(random_bytes(16));

        // Phase 1: Acquire atomic DB claim inside a minimal transaction and commit BEFORE any HTTP call.
        $ownTx = !$pdo->inTransaction();
        if ($ownTx) {
            $pdo->beginTransaction();
        }
        try {
            $stmt = $pdo->prepare("
                SELECT pr.*, b.booking_reference,
                       TIMESTAMPDIFF(SECOND, pr.processing_started_at, NOW()) AS lock_age_secs
                FROM payment_refunds pr
                JOIN bookings b ON pr.booking_id = b.id
                WHERE pr.id = ?
                LIMIT 1
                FOR UPDATE
            ");
            $stmt->execute([$refundRowId]);
            $row = $stmt->fetch();

            if (!$row) {
                if ($ownTx) $pdo->rollBack();
                return ['ok' => false, 'state' => 'missing', 'refund_id' => '', 'message' => 'Refund record not found.'];
            }
            if ($row['refund_status'] === 'processed') {
                if ($ownTx) $pdo->commit();
                return [
                    'ok'        => true,
                    'state'     => 'processed',
                    'refund_id' => (string)($row['razorpay_refund_id'] ?? ''),
                    'message'   => 'Refund already confirmed by Razorpay.'
                ];
            }

            $prevStatus = (string)$row['refund_status'];
            $reclaimed = false;
            if ($prevStatus === 'processing') {
                $lockAge = $row['lock_age_secs'] !== null ? (int)$row['lock_age_secs'] : 999999;
                if ($lockAge < $staleSeconds) {
                    if ($ownTx) $pdo->commit();
                    return [
                        'ok'        => false,
                        'state'     => 'processing',
                        'refund_id' => (string)($row['razorpay_refund_id'] ?? ''),
                        'message'   => 'Refund processing is already underway in another request.'
                    ];
                }
                $reclaimed = true;
                error_log("[RAZORPAY REFUND] Reclaiming abandoned processing claim for refund_row={$refundRowId} (age={$lockAge}s)");
            }

            $pdo->prepare("
                UPDATE payment_refunds
                SET refund_status = 'processing',
                    processing_token = ?,
                    processing_started_at = NOW(),
                    last_attempted_at = NOW(),
                    attempt_count = attempt_count + 1
                WHERE id = ?
            ")->execute([$claimToken, $refundRowId]);

            append_refund_history(
                $pdo,
                $refundRowId,
                (int)$row['booking_id'],
                (int)$row['payment_id'],
                $row['razorpay_refund_id'] ?? null,
                $reclaimed ? 'recovery' : 'worker',
                $prevStatus,
                'processing',
                (float)$row['refund_amount'],
                (string)$row['currency'],
                $claimToken,
                $reclaimed ? 'Reclaimed abandoned processing claim' : 'Acquired worker processing claim'
            );

            if ($ownTx) {
                $pdo->commit();
            }
        } catch (Throwable $claimEx) {
            if ($ownTx && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $claimEx;
        }

        // Phase 2: All external Razorpay HTTP calls run strictly OUTSIDE DB locks.
        $rzpPayId = trim((string)($row['razorpay_payment_id'] ?? ''));
        $existingRefundId = trim((string)($row['razorpay_refund_id'] ?? ''));
        $amountPaise = refund_rupees_to_paise($row['refund_amount'] ?? 0);

        try {
            if ($rzpPayId === '' || !razorpay_is_configured()) {
                $errMsg = $rzpPayId === '' ? 'Missing Razorpay payment ID for refund.' : 'Razorpay credentials are not configured on server.';
                record_refund_pending_or_failed($pdo, $refundRowId, $existingRefundId, 'refund_pending', $errMsg, false, $claimToken, false, 'worker');
                return ['ok' => false, 'state' => 'refund_pending', 'refund_id' => $existingRefundId, 'message' => $errMsg];
            }

            // Step A: Verify already-bound razorpay_refund_id via GET /v1/refunds/{id}
            if ($existingRefundId !== '') {
                $fetchExisting = razorpay_fetch_refund($existingRefundId);
                if (!$fetchExisting['success']) {
                    // Gateway lookup failed / timed out: DO NOT create another refund — stay safely in refund_pending!
                    $err = $fetchExisting['error'] ?: 'Unable to query Razorpay refund status API.';
                    record_refund_pending_or_failed($pdo, $refundRowId, $existingRefundId, 'refund_pending', $err, false, $claimToken, true, 'worker');
                    return ['ok' => false, 'state' => 'refund_pending', 'refund_id' => $existingRefundId, 'message' => $err];
                }

                $check = validate_razorpay_refund_payload($fetchExisting, $row, true, true);
                if (!$check['valid']) {
                    // Amount/payment/ID/currency mismatch (e.g. partial refund) — NEVER mark processed and DO NOT create another refund!
                    record_refund_pending_or_failed($pdo, $refundRowId, $existingRefundId, 'refund_pending', $check['reason'], false, $claimToken, true, 'worker');
                    return ['ok' => false, 'state' => 'refund_pending', 'refund_id' => $existingRefundId, 'message' => $check['reason']];
                }

                if ($check['status'] === 'processed') {
                    if (!mark_refund_processed_atomic($pdo, $refundRowId, $check['refund_id'], $claimToken, 'worker')) {
                        return ['ok' => false, 'state' => 'stale_claim', 'refund_id' => $check['refund_id'], 'message' => 'Stale worker fenced; newer state preserved.'];
                    }
                    return [
                        'ok'        => true,
                        'state'     => 'processed',
                        'refund_id' => $check['refund_id'],
                        'message'   => "Refund {$check['refund_id']} confirmed processed by Razorpay."
                    ];
                }
                if ($check['status'] === 'pending' || $check['status'] === 'created') {
                    record_refund_pending_or_failed($pdo, $refundRowId, $check['refund_id'], 'refund_pending', "Razorpay refund {$check['refund_id']} still pending confirmation.", false, $claimToken, false, 'worker');
                    return [
                        'ok'        => false,
                        'state'     => 'refund_pending',
                        'refund_id' => $check['refund_id'],
                        'message'   => "Refund {$check['refund_id']} is still pending Razorpay confirmation."
                    ];
                }
                if ($check['status'] === 'failed') {
                    // Gateway explicitly confirmed bound refund failed: archive in history & clear safely only if still fenced owner
                    if (!clear_failed_refund_id_for_claim($pdo, $refundRowId, $claimToken)) {
                        return ['ok' => false, 'state' => 'stale_claim', 'refund_id' => '', 'message' => 'Worker claim superseded before clearing failed refund ID.'];
                    }
                    $existingRefundId = '';
                    $row['razorpay_refund_id'] = null;
                } else {
                    record_refund_pending_or_failed($pdo, $refundRowId, $check['refund_id'], 'refund_pending', "Unexpected Razorpay refund status: {$check['status']}", false, $claimToken, true, 'worker');
                    return ['ok' => false, 'state' => 'refund_pending', 'refund_id' => $check['refund_id'], 'message' => "Unexpected Razorpay refund status: {$check['status']}"];
                }
            }

            // Step B: Mandatory GET /v1/payments/{id}/refunds?count=100 reconciliation BEFORE issuing ANY POST /refund.
            $listExisting = razorpay_fetch_payment_refunds($rzpPayId);
            if (!$listExisting['success']) {
                // CRITICAL: If refund lookup API fails or times out, DO NOT create another refund! Stay in refund_pending.
                $err = $listExisting['error'] ?: 'Razorpay payment refund lookup API failed.';
                record_refund_pending_or_failed($pdo, $refundRowId, null, 'refund_pending', 'Gateway lookup failed: ' . $err, false, $claimToken, true, 'worker');
                return [
                    'ok'        => false,
                    'state'     => 'refund_pending',
                    'refund_id' => '',
                    'message'   => 'Held in refund_pending because gateway refund lookup failed: ' . $err
                ];
            }

            $mismatchReasons = [];
            foreach ($listExisting['items'] as $item) {
                if (!is_array($item)) {
                    continue;
                }
                $itemStatus = strtolower(trim((string)($item['status'] ?? '')));
                $check = validate_razorpay_refund_payload($item, $row, true, true);
                if (!$check['valid']) {
                    if ($itemStatus !== 'failed') {
                        $mismatchReasons[] = $check['reason'];
                    }
                    continue;
                }

                if ($check['status'] === 'processed') {
                    if (!mark_refund_processed_atomic($pdo, $refundRowId, $check['refund_id'], $claimToken, 'worker')) {
                        return ['ok' => false, 'state' => 'stale_claim', 'refund_id' => $check['refund_id'], 'message' => 'Stale worker fenced; newer state preserved.'];
                    }
                    return ['ok' => true, 'state' => 'processed', 'refund_id' => $check['refund_id'], 'message' => "Recovered processed Razorpay refund {$check['refund_id']}."];
                }
                if ($check['status'] === 'pending' || $check['status'] === 'created') {
                    record_refund_pending_or_failed($pdo, $refundRowId, $check['refund_id'], 'refund_pending', "Existing Razorpay refund {$check['refund_id']} awaiting gateway confirmation.", false, $claimToken, false, 'worker');
                    return ['ok' => false, 'state' => 'refund_pending', 'refund_id' => $check['refund_id'], 'message' => "Refund {$check['refund_id']} is pending confirmation from Razorpay."];
                }
            }

            if (!empty($mismatchReasons)) {
                $mismatchMsg = implode(' | ', array_slice($mismatchReasons, 0, 3));
                record_refund_pending_or_failed($pdo, $refundRowId, null, 'refund_pending', $mismatchMsg, false, $claimToken, true, 'worker');
                return ['ok' => false, 'state' => 'refund_pending', 'refund_id' => '', 'message' => $mismatchMsg];
            }

            // Re-verify claim fence BEFORE calling external POST /refund!
            if (!worker_still_owns_claim($pdo, $refundRowId, $claimToken)) {
                return ['ok' => false, 'state' => 'stale_claim', 'refund_id' => '', 'message' => 'Stale worker fenced before issuing gateway refund POST.'];
            }

            // Step C: Create new full refund on Razorpay REST API (confirmed no matching refund exists yet)
            $createRes = razorpay_refund_payment($rzpPayId, $amountPaise, [
                'reason'            => (string)$row['reason'],
                'booking_reference' => (string)$row['booking_reference']
            ], $claimToken);

            if (!$createRes['success']) {
                $httpCode = (int)($createRes['http_code'] ?? 0);
                $err = $createRes['error'] ?: 'Razorpay refund API request failed.';
                $isUncertain = !empty($createRes['uncertain'])
                    || !empty($createRes['is_timeout'])
                    || $httpCode === 0
                    || $httpCode === 408
                    || $httpCode === 429
                    || $httpCode >= 500;

                // Never assume a timed-out or 5xx refund request was NOT created -> keep in refund_pending + uncertain_outcome=1!
                $nextState = $isUncertain ? 'refund_pending' : 'failed';
                $msgPrefix = $isUncertain ? 'Gateway response uncertain after timeout/error (will verify before creating another refund): ' : '';
                record_refund_pending_or_failed($pdo, $refundRowId, null, $nextState, $msgPrefix . $err, false, $claimToken, $isUncertain, 'worker');
                return ['ok' => false, 'state' => $nextState, 'refund_id' => '', 'message' => $msgPrefix . $err];
            }

            $createPayload = [
                'refund_id'  => $createRes['refund_id'] ?? '',
                'payment_id' => $createRes['payment_id'] ?? '',
                'amount'     => $createRes['amount'] ?? 0,
                'currency'   => $createRes['currency'] ?? '',
                'status'     => $createRes['status'] ?? '',
            ];
            $createCheck = validate_razorpay_refund_payload($createPayload, $row, true, true);
            $newRefundId = $createCheck['refund_id'];
            $apiStatus = $createCheck['status'];

            if (!$createCheck['valid']) {
                record_refund_pending_or_failed($pdo, $refundRowId, null, 'refund_pending', $createCheck['reason'], false, $claimToken, true, 'worker');
                return ['ok' => false, 'state' => 'refund_pending', 'refund_id' => '', 'message' => $createCheck['reason']];
            }

            if ($apiStatus === 'processed') {
                if (!mark_refund_processed_atomic($pdo, $refundRowId, $newRefundId, $claimToken, 'worker')) {
                    return ['ok' => false, 'state' => 'stale_claim', 'refund_id' => $newRefundId, 'message' => 'Stale worker fenced; newer state preserved.'];
                }
                return ['ok' => true, 'state' => 'processed', 'refund_id' => $newRefundId, 'message' => "Refund {$newRefundId} confirmed by Razorpay."];
            }

            if ($apiStatus === 'pending' || $apiStatus === 'created' || $apiStatus === '') {
                record_refund_pending_or_failed($pdo, $refundRowId, $newRefundId, 'refund_pending', 'Refund initiated with Razorpay; awaiting confirmation.', false, $claimToken, false, 'worker');
                return ['ok' => false, 'state' => 'refund_pending', 'refund_id' => $newRefundId, 'message' => "Refund {$newRefundId} initiated and awaiting Razorpay confirmation."];
            }

            record_refund_pending_or_failed($pdo, $refundRowId, $newRefundId, 'failed', "Razorpay returned refund status: {$apiStatus}", false, $claimToken, false, 'worker');
            return ['ok' => false, 'state' => 'failed', 'refund_id' => $newRefundId, 'message' => "Razorpay returned refund status: {$apiStatus}"];
        } catch (Throwable $phase2Ex) {
            try {
                record_refund_pending_or_failed($pdo, $refundRowId, $existingRefundId ?: null, 'refund_pending', 'Refund recovery interrupted: ' . $phase2Ex->getMessage(), false, $claimToken, true, 'worker');
            } catch (Throwable $ignored) {
            }
            throw $phase2Ex;
        }
    }
}
