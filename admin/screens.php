<?php
/**
 * CINEMA BOOKING - Admin Screens & Seats Management
 */

require_once __DIR__ . '/includes/auth-check.php';

$adminTitle = 'Manage Screens & Seats';
$pdo = getDBConnection();

$action = $_POST['action'] ?? '';

// Handle Toggle Active Status (Soft-Deactivate / Reactivate Screen)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $action === 'toggle_active') {
    require_admin_role(['superadmin', 'admin']);
    $token = $_POST['csrf_token'] ?? '';
    if (verify_csrf($token)) {
        $screenId = (int)($_POST['id'] ?? 0);
        $targetState = ((int)($_POST['is_active'] ?? 1) === 1) ? 0 : 1;
        if ($screenId > 0) {
            $pdo->beginTransaction();
            $pdo->prepare("UPDATE screens SET is_active = ? WHERE id = ?")->execute([$targetState, $screenId]);
            if ($targetState === 0) {
                $pdo->prepare("UPDATE shows SET status = 'cancelled' WHERE screen_id = ? AND status = 'active'")->execute([$screenId]);
            }
            $pdo->commit();
            set_flash('success', $targetState === 1 ? 'Screen reactivated.' : 'Screen deactivated (historical bookings preserved).');
        }
    }
    redirect(base_url('admin/screens.php'));
}

// Handle Delete / Safe Deactivate Screen (preserves historical bookings & payments)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $action === 'delete') {
    require_admin_role(['superadmin', 'admin']);
    $token = $_POST['csrf_token'] ?? '';
    if (verify_csrf($token)) {
        $screenId = (int)($_POST['id'] ?? 0);
        if ($screenId > 0) {
            $bkCnt = $pdo->prepare("SELECT COUNT(*) FROM bookings b JOIN shows s ON b.show_id = s.id WHERE s.screen_id = ?");
            $bkCnt->execute([$screenId]);
            if ((int)$bkCnt->fetchColumn() > 0) {
                $pdo->beginTransaction();
                $pdo->prepare("UPDATE screens SET is_active = 0 WHERE id = ?")->execute([$screenId]);
                $pdo->prepare("UPDATE shows SET status = 'cancelled' WHERE screen_id = ? AND status = 'active'")->execute([$screenId]);
                $pdo->commit();
                set_flash('warning', 'Screen deactivated and active shows cancelled to preserve historical booking & payment records.');
            } else {
                $pdo->beginTransaction();
                $pdo->prepare("DELETE FROM shows WHERE screen_id = ?")->execute([$screenId]);
                $pdo->prepare("DELETE FROM screens WHERE id = ?")->execute([$screenId]);
                $pdo->commit();
                set_flash('success', 'Screen and its seat layout deleted.');
            }
        }
    }
    redirect(base_url('admin/screens.php'));
}

// Handle Add Screen & Generate Default 60 Seats
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $action === 'create') {
    require_admin_role(['superadmin', 'admin']);
    $token = $_POST['csrf_token'] ?? '';
    if (!verify_csrf($token)) {
        set_flash('danger', 'Security validation failed.');
        redirect(base_url('admin/screens.php'));
    }

    $theatreId = (int)($_POST['theatre_id'] ?? 0);
    $screenName = trim($_POST['screen_name'] ?? '');
    $screenType = trim($_POST['screen_type'] ?? 'IMAX Laser 3D');

    $thCheck = $pdo->prepare("SELECT id FROM theatres WHERE id = ? LIMIT 1");
    $thCheck->execute([$theatreId]);
    if (!$thCheck->fetch() || empty($screenName)) {
        set_flash('danger', 'Please provide a valid theatre and screen name.');
        redirect(base_url('admin/screens.php'));
    }

    $pdo->beginTransaction();
    try {
        $stmt = $pdo->prepare("INSERT INTO screens (theatre_id, screen_name, screen_type, total_seats) VALUES (?, ?, ?, 60)");
        $stmt->execute([$theatreId, $screenName, $screenType]);
        $newScreenId = (int)$pdo->lastInsertId();

        // Auto-generate standard 60-seat matrix:
        // Row A (1-10) Recliner, Rows B-D (1-10) Premium, Rows E-F (1-10) Regular
        $seatInsert = $pdo->prepare("INSERT INTO seats (screen_id, seat_row, seat_number, seat_code, seat_type, is_active) VALUES (?, ?, ?, ?, ?, 1)");
        $rows = [
            'A' => 'recliner',
            'B' => 'premium',
            'C' => 'premium',
            'D' => 'premium',
            'E' => 'regular',
            'F' => 'regular'
        ];

        foreach ($rows as $r => $type) {
            for ($num = 1; $num <= 10; $num++) {
                $code = $r . $num;
                $seatInsert->execute([$newScreenId, $r, $num, $code, $type]);
            }
        }
        $pdo->commit();
        set_flash('success', "Screen '{$screenName}' created with 60 configured interactive seats!");
    } catch (Exception $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log("Admin screen creation failure: " . $e->getMessage());
        set_flash('danger', 'Unable to create screen and seats. Please try again.');
    }
    redirect(base_url('admin/screens.php'));
}

// Fetch all screens with theatre name
$screens = $pdo->query("
    SELECT sc.*, t.name AS theatre_name, c.name AS city_name,
           (SELECT COUNT(*) FROM seats st WHERE st.screen_id = sc.id) AS actual_seats
    FROM screens sc
    JOIN theatres t ON sc.theatre_id = t.id
    JOIN cities c ON t.city_id = c.id
    ORDER BY t.name ASC, sc.screen_name ASC
")->fetchAll();

$theatres = $pdo->query("SELECT id, name FROM theatres WHERE is_active = 1 ORDER BY name ASC")->fetchAll();

include __DIR__ . '/includes/header.php';
?>

<div class="d-flex flex-wrap justify-content-between align-items-center gap-3 mb-4">
    <div>
        <h2 class="text-white fw-bold mb-1">Screens &amp; Seat Layouts</h2>
        <p class="text-secondary small mb-0">Manage cinema auditoriums and tier-based seating configurations</p>
    </div>
    <div class="d-flex flex-wrap gap-2 align-items-center">
        <input type="text" class="form-control form-control-sm cinematic-input" style="width: 210px;" placeholder="Filter screens..." data-table-search="#adminScreensTable">
        <?php if (has_admin_role(['superadmin', 'admin'])): ?>
        <button class="btn btn-admin-gold btn-sm px-3" data-bs-toggle="modal" data-bs-target="#screenModal">
            <i class="bi bi-plus-circle me-1"></i>Add New Screen
        </button>
        <?php endif; ?>
    </div>
</div>

<div class="admin-card">
    <div class="table-responsive">
        <table class="table admin-table admin-data-table" id="adminScreensTable" data-page-size="10">
            <thead>
                <tr>
                    <th>Theatre</th>
                    <th>Screen Name</th>
                    <th>Projection / Sound Type</th>
                    <th>Configured Seats</th>
                    <th class="text-end">Actions</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($screens as $sc): ?>
                    <tr>
                        <td>
                            <strong class="text-white"><?= htmlspecialchars($sc['theatre_name']) ?></strong>
                            <small class="text-secondary d-block"><?= htmlspecialchars($sc['city_name']) ?></small>
                        </td>
                        <td>
                            <span class="badge badge-gold-pill fs-6">
                                <?= htmlspecialchars($sc['screen_name']) ?>
                            </span>
                            <?php if (isset($sc['is_active']) && (int)$sc['is_active'] === 0): ?>
                                <span class="badge bg-secondary bg-opacity-25 text-secondary ms-1 fs-xs">Inactive</span>
                            <?php endif; ?>
                        </td>
                        <td>
                            <span class="text-light"><?= htmlspecialchars($sc['screen_type']) ?></span>
                        </td>
                        <td>
                            <span class="badge bg-success bg-opacity-20 text-success border border-success border-opacity-30">
                                <i class="bi bi-grid-3x3 me-1"></i><?= (int)$sc['actual_seats'] ?> Seats (Recliner, Premium, Regular)
                            </span>
                        </td>
                        <td class="text-end">
                            <?php if (has_admin_role(['superadmin', 'admin'])): ?>
                            <form action="" method="POST" class="d-inline">
                                <?= csrf_input() ?>
                                <input type="hidden" name="action" value="toggle_active">
                                <input type="hidden" name="id" value="<?= $sc['id'] ?>">
                                <input type="hidden" name="is_active" value="<?= (int)($sc['is_active'] ?? 1) ?>">
                                <button type="submit" class="btn btn-sm btn-outline-<?= (int)($sc['is_active'] ?? 1) === 1 ? 'warning' : 'success' ?> rounded-circle me-1" title="<?= (int)($sc['is_active'] ?? 1) === 1 ? 'Deactivate Screen' : 'Activate Screen' ?>">
                                    <i class="bi bi-<?= (int)($sc['is_active'] ?? 1) === 1 ? 'pause-circle' : 'play-circle' ?>"></i>
                                </button>
                            </form>
                            <form action="" method="POST" class="d-inline" onsubmit="return confirm('Delete or deactivate this screen? Historical bookings & payments will be preserved.');">
                                <?= csrf_input() ?>
                                <input type="hidden" name="action" value="delete">
                                <input type="hidden" name="id" value="<?= $sc['id'] ?>">
                                <button type="submit" class="btn btn-sm btn-outline-danger rounded-circle" title="Delete / Deactivate Screen">
                                    <i class="bi bi-trash"></i>
                                </button>
                            </form>
                            <?php else: ?>
                                <span class="badge bg-dark border border-secondary text-secondary fs-xs">Read Only</span>
                            <?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</div>

<!-- Add Screen Modal -->
<div class="modal fade" id="screenModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content bg-dark border border-secondary border-opacity-50">
            <div class="modal-header border-secondary border-opacity-25">
                <h5 class="modal-title text-white">Add Auditorium Screen</h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <form action="" method="POST">
                <?= csrf_input() ?>
                <input type="hidden" name="action" value="create">

                <div class="modal-body">
                    <div class="mb-3">
                        <label class="form-label text-white small fw-bold">Select Theatre</label>
                        <select name="theatre_id" class="form-select cinematic-input" required>
                            <?php foreach ($theatres as $th): ?>
                                <option value="<?= $th['id'] ?>"><?= htmlspecialchars($th['name']) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <div class="mb-3">
                        <label class="form-label text-white small fw-bold">Screen / Auditorium Name</label>
                        <input type="text" name="screen_name" class="form-control cinematic-input" placeholder="e.g. Screen 1 - IMAX Laser" required>
                    </div>

                    <div class="mb-3">
                        <label class="form-label text-white small fw-bold">Projection / Screen Type</label>
                        <select name="screen_type" class="form-select cinematic-input">
                            <option value="IMAX Laser 3D">IMAX Laser 3D</option>
                            <option value="Dolby Atmos 2D">Dolby Atmos 2D</option>
                            <option value="4DX Motion 3D">4DX Motion 3D</option>
                            <option value="Gold Class Recliner">Gold Class Recliner</option>
                            <option value="Standard 2D">Standard 2D</option>
                        </select>
                    </div>

                    <div class="alert alert-dark border-secondary text-secondary small mb-0">
                        <i class="bi bi-info-circle text-info me-1"></i> 
                        Creating this screen will automatically generate a standardized 60-seat matrix with Recliner (Row A), Premium (Rows B-D), and Regular (Rows E-F).
                    </div>
                </div>

                <div class="modal-footer border-secondary border-opacity-25">
                    <button type="button" class="btn btn-outline-light rounded-pill px-3" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn btn-admin-gold rounded-pill px-4">Generate Screen &amp; Seats</button>
                </div>
            </form>
        </div>
    </div>
</div>

<?php include __DIR__ . '/includes/footer.php'; ?>

