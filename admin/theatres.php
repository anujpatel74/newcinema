<?php
/**
 * CINEMA BOOKING - Admin Theatres Management
 */

require_once __DIR__ . '/includes/auth-check.php';

$adminTitle = 'Manage Theatres';
$pdo = getDBConnection();

$action = $_POST['action'] ?? '';

// Handle Toggle Active Status (Soft-Deactivate / Reactivate)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $action === 'toggle_active') {
    require_admin_role(['superadmin', 'admin']);
    $token = $_POST['csrf_token'] ?? '';
    if (verify_csrf($token)) {
        $theatreId = (int)($_POST['id'] ?? 0);
        $targetState = ((int)($_POST['is_active'] ?? 1) === 1) ? 0 : 1;
        if ($theatreId > 0) {
            $pdo->beginTransaction();
            $pdo->prepare("UPDATE theatres SET is_active = ? WHERE id = ?")->execute([$targetState, $theatreId]);
            if ($targetState === 0) {
                $pdo->prepare("UPDATE shows SET status = 'cancelled' WHERE theatre_id = ? AND status = 'active'")->execute([$theatreId]);
            }
            $pdo->commit();
            set_flash('success', $targetState === 1 ? 'Theatre reactivated.' : 'Theatre deactivated (historical bookings preserved).');
        }
    }
    redirect(base_url('admin/theatres.php'));
}

// Handle Delete / Safe Deactivate Theatre (preserves historical bookings & payments)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $action === 'delete') {
    require_admin_role(['superadmin', 'admin']);
    $token = $_POST['csrf_token'] ?? '';
    if (verify_csrf($token)) {
        $theatreId = (int)($_POST['id'] ?? 0);
        if ($theatreId > 0) {
            $bkCnt = $pdo->prepare("SELECT COUNT(*) FROM bookings b JOIN shows s ON b.show_id = s.id WHERE s.theatre_id = ?");
            $bkCnt->execute([$theatreId]);
            if ((int)$bkCnt->fetchColumn() > 0) {
                $pdo->beginTransaction();
                $pdo->prepare("UPDATE theatres SET is_active = 0 WHERE id = ?")->execute([$theatreId]);
                $pdo->prepare("UPDATE screens SET is_active = 0 WHERE theatre_id = ?")->execute([$theatreId]);
                $pdo->prepare("UPDATE shows SET status = 'cancelled' WHERE theatre_id = ? AND status = 'active'")->execute([$theatreId]);
                $pdo->commit();
                set_flash('warning', 'Theatre deactivated to preserve historical booking & payment records.');
            } else {
                $pdo->beginTransaction();
                $pdo->prepare("DELETE FROM shows WHERE theatre_id = ?")->execute([$theatreId]);
                $pdo->prepare("DELETE FROM screens WHERE theatre_id = ?")->execute([$theatreId]);
                $pdo->prepare("DELETE FROM theatres WHERE id = ?")->execute([$theatreId]);
                $pdo->commit();
                set_flash('success', 'Theatre deleted successfully.');
            }
        }
    }
    redirect(base_url('admin/theatres.php'));
}

// Handle Add / Edit Theatre
if ($_SERVER['REQUEST_METHOD'] === 'POST' && in_array($action, ['create', 'update'])) {
    require_admin_role(['superadmin', 'admin']);
    $token = $_POST['csrf_token'] ?? '';
    if (!verify_csrf($token)) {
        set_flash('danger', 'Security validation failed.');
        redirect(base_url('admin/theatres.php'));
    }

    $id = (int)($_POST['id'] ?? 0);
    $cityId = (int)($_POST['city_id'] ?? 1);
    $name = trim($_POST['name'] ?? '');
    $address = trim($_POST['address'] ?? '');
    $phone = trim($_POST['contact_phone'] ?? '');
    $facilities = trim($_POST['facilities'] ?? 'IMAX Laser, Dolby Atmos, Luxury Recliners');

    if (empty($name) || empty($address)) {
        set_flash('danger', 'Theatre name and address are required.');
        redirect(base_url('admin/theatres.php'));
    }

    if ($action === 'create') {
        $stmt = $pdo->prepare("INSERT INTO theatres (city_id, name, address, contact_phone, facilities, is_active) VALUES (?, ?, ?, ?, ?, 1)");
        $stmt->execute([$cityId, $name, $address, $phone, $facilities]);
        set_flash('success', "Theatre '{$name}' created.");
    } elseif ($action === 'update' && $id > 0) {
        $stmt = $pdo->prepare("UPDATE theatres SET city_id = ?, name = ?, address = ?, contact_phone = ?, facilities = ? WHERE id = ?");
        $stmt->execute([$cityId, $name, $address, $phone, $facilities, $id]);
        set_flash('success', "Theatre '{$name}' updated.");
    }

    redirect(base_url('admin/theatres.php'));
}

// Fetch theatres
$theatres = $pdo->query("
    SELECT t.*, c.name AS city_name, 
           (SELECT COUNT(*) FROM screens sc WHERE sc.theatre_id = t.id) AS screen_count
    FROM theatres t
    JOIN cities c ON t.city_id = c.id
    ORDER BY c.name ASC, t.name ASC
")->fetchAll();

$allCities = get_all_cities();

include __DIR__ . '/includes/header.php';
?>

<div class="d-flex flex-wrap justify-content-between align-items-center gap-3 mb-4">
    <div>
        <h2 class="text-white fw-bold mb-1">Cinema Theatres</h2>
        <p class="text-secondary small mb-0">Configure multiplex locations, addresses, sound systems and facilities</p>
    </div>
    <div class="d-flex flex-wrap gap-2 align-items-center">
        <input type="text" class="form-control form-control-sm cinematic-input" style="width: 220px;" placeholder="Search theatres or city..." data-table-search="#adminTheatresTable">
        <?php if (has_admin_role(['superadmin', 'admin'])): ?>
        <button class="btn btn-admin-gold btn-sm px-3" data-bs-toggle="modal" data-bs-target="#theatreModal" onclick="openCreateModal()">
            <i class="bi bi-plus-circle me-1"></i>Add Theatre
        </button>
        <?php endif; ?>
    </div>
</div>

<div class="admin-card">
    <div class="table-responsive">
        <table class="table admin-table admin-data-table" id="adminTheatresTable" data-page-size="10">
            <thead>
                <tr>
                    <th>Theatre Name</th>
                    <th>City & State</th>
                    <th>Address</th>
                    <th>Screens</th>
                    <th>Contact</th>
                    <th class="text-end">Actions</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($theatres as $t): ?>
                    <tr>
                        <td>
                            <h6 class="text-white fw-bold mb-1">
                                <i class="bi bi-building text-gold me-2"></i><?= htmlspecialchars($t['name']) ?>
                                <?php if ((int)$t['is_active'] === 0): ?>
                                    <span class="badge bg-secondary bg-opacity-25 text-secondary ms-1 fs-xs">Inactive</span>
                                <?php endif; ?>
                            </h6>
                            <small class="text-secondary"><?= htmlspecialchars($t['facilities']) ?></small>
                        </td>
                        <td>
                            <span class="badge badge-gold-pill"><?= htmlspecialchars($t['city_name']) ?></span>
                        </td>
                        <td>
                            <span class="text-light small d-inline-block text-truncate" style="max-width: 250px;"><?= htmlspecialchars($t['address']) ?></span>
                        </td>
                        <td>
                            <span class="badge bg-secondary"><?= (int)$t['screen_count'] ?> Screens</span>
                        </td>
                        <td>
                            <span class="text-secondary small"><?= htmlspecialchars($t['contact_phone'] ?? '-') ?></span>
                        </td>
                        <td class="text-end">
                            <?php if (has_admin_role(['superadmin', 'admin'])): ?>
                            <button type="button" class="btn btn-sm btn-outline-info rounded-circle me-1" data-theatre="<?= htmlspecialchars(json_encode($t, JSON_UNESCAPED_UNICODE), ENT_QUOTES, 'UTF-8') ?>" onclick="openEditModalFromBtn(this)" title="Edit">
                                <i class="bi bi-pencil"></i>
                            </button>

                            <form action="" method="POST" class="d-inline">
                                <?= csrf_input() ?>
                                <input type="hidden" name="action" value="toggle_active">
                                <input type="hidden" name="id" value="<?= $t['id'] ?>">
                                <input type="hidden" name="is_active" value="<?= (int)$t['is_active'] ?>">
                                <button type="submit" class="btn btn-sm btn-outline-<?= (int)$t['is_active'] === 1 ? 'warning' : 'success' ?> rounded-circle me-1" title="<?= (int)$t['is_active'] === 1 ? 'Deactivate' : 'Activate' ?>">
                                    <i class="bi bi-<?= (int)$t['is_active'] === 1 ? 'pause-circle' : 'play-circle' ?>"></i>
                                </button>
                            </form>

                            <form action="" method="POST" class="d-inline" onsubmit="return confirm('Delete or deactivate this theatre? Historical bookings & payments will be preserved.');">
                                <?= csrf_input() ?>
                                <input type="hidden" name="action" value="delete">
                                <input type="hidden" name="id" value="<?= $t['id'] ?>">
                                <button type="submit" class="btn btn-sm btn-outline-danger rounded-circle" title="Delete / Deactivate">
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

<!-- Add / Edit Theatre Modal -->
<div class="modal fade" id="theatreModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content bg-dark border border-secondary border-opacity-50">
            <div class="modal-header border-secondary border-opacity-25">
                <h5 class="modal-title text-white" id="theatreModalTitle">Add Theatre</h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <form action="" method="POST">
                <?= csrf_input() ?>
                <input type="hidden" name="action" id="theatreFormAction" value="create">
                <input type="hidden" name="id" id="theatreId" value="">

                <div class="modal-body">
                    <div class="mb-3">
                        <label class="form-label text-white small fw-bold">Select City</label>
                        <select name="city_id" id="tCity" class="form-select cinematic-input" required>
                            <?php foreach ($allCities as $c): ?>
                                <option value="<?= $c['id'] ?>"><?= htmlspecialchars($c['name']) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <div class="mb-3">
                        <label class="form-label text-white small fw-bold">Theatre Name</label>
                        <input type="text" name="name" id="tName" class="form-control cinematic-input" placeholder="e.g. CineLux IMAX, Phoenix Mall" required>
                    </div>

                    <div class="mb-3">
                        <label class="form-label text-white small fw-bold">Full Address</label>
                        <textarea name="address" id="tAddress" class="form-control cinematic-input" rows="2" placeholder="Full street address and landmark" required></textarea>
                    </div>

                    <div class="mb-3">
                        <label class="form-label text-white small fw-bold">Contact Phone</label>
                        <input type="text" name="contact_phone" id="tPhone" class="form-control cinematic-input" placeholder="+91 22 4001 5000">
                    </div>

                    <div class="mb-3">
                        <label class="form-label text-white small fw-bold">Facilities / Amenities</label>
                        <input type="text" name="facilities" id="tFacilities" class="form-control cinematic-input" value="IMAX Laser, Dolby Atmos 7.1, Luxury Recliners, Food Court, Valet Parking">
                    </div>
                </div>

                <div class="modal-footer border-secondary border-opacity-25">
                    <button type="button" class="btn btn-outline-light rounded-pill px-3" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn btn-admin-gold rounded-pill px-4">Save Theatre</button>
                </div>
            </form>
        </div>
    </div>
</div>

<?php include __DIR__ . '/includes/footer.php'; ?>

