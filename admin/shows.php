<?php
/**
 * CINEMA BOOKING - Admin Showtimes Management
 */

require_once __DIR__ . '/includes/auth-check.php';

$adminTitle = 'Manage Showtimes';
$pdo = getDBConnection();

$action = $_POST['action'] ?? '';

// Handle Delete / Safe Cancel Show (preserves historical bookings & payments)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $action === 'delete') {
    require_admin_role(['superadmin', 'admin']);
    $token = $_POST['csrf_token'] ?? '';
    if (verify_csrf($token)) {
        $showId = (int)($_POST['id'] ?? 0);
        if ($showId > 0) {
            $bkCnt = $pdo->prepare("SELECT COUNT(*) FROM bookings WHERE show_id = ?");
            $bkCnt->execute([$showId]);
            if ((int)$bkCnt->fetchColumn() > 0) {
                $pdo->prepare("UPDATE shows SET status = 'cancelled' WHERE id = ?")->execute([$showId]);
                set_flash('warning', 'Show marked as cancelled instead of deleting to preserve booking & payment history.');
            } else {
                $stmt = $pdo->prepare("DELETE FROM shows WHERE id = ?");
                $stmt->execute([$showId]);
                set_flash('success', 'Showtime deleted successfully.');
            }
        }
    }
    redirect(base_url('admin/shows.php'));
}

// Handle Add Show (allowed for superadmin, admin, manager)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $action === 'create') {
    require_admin_role(['superadmin', 'admin', 'manager']);
    $token = $_POST['csrf_token'] ?? '';
    if (!verify_csrf($token)) {
        set_flash('danger', 'Security validation failed.');
        redirect(base_url('admin/shows.php'));
    }

    $movieId = (int)($_POST['movie_id'] ?? 0);
    $theatreId = (int)($_POST['theatre_id'] ?? 0);
    $screenId = (int)($_POST['screen_id'] ?? 0);
    $showDate = trim($_POST['show_date'] ?? date('Y-m-d'));
    $showTime = trim($_POST['show_time'] ?? '18:00:00');
    if (strlen($showTime) === 5) {
        $showTime .= ':00';
    }
    $regPrice = (float)($_POST['regular_price'] ?? 200.00);
    $premPrice = (float)($_POST['premium_price'] ?? 300.00);
    $recPrice = (float)($_POST['recliner_price'] ?? 450.00);

    if ($movieId <= 0 || $theatreId <= 0 || $screenId <= 0 || $regPrice <= 0 || $premPrice <= 0 || $recPrice <= 0) {
        set_flash('danger', 'Please select valid movie, theatre, screen, and positive prices.');
        redirect(base_url('admin/shows.php'));
    }

    // Verify selected screen belongs to selected theatre and both are active
    $scCheck = $pdo->prepare("SELECT sc.id FROM screens sc JOIN theatres t ON sc.theatre_id = t.id WHERE sc.id = ? AND sc.theatre_id = ? AND sc.is_active = 1 AND t.is_active = 1 LIMIT 1");
    $scCheck->execute([$screenId, $theatreId]);
    if (!$scCheck->fetch()) {
        set_flash('danger', 'Selected screen does not belong to the chosen active theatre.');
        redirect(base_url('admin/shows.php'));
    }

    // Prevent double-booking exact same screen slot
    $dupSlot = $pdo->prepare("SELECT id FROM shows WHERE screen_id = ? AND show_date = ? AND show_time = ? AND status = 'active' LIMIT 1");
    $dupSlot->execute([$screenId, $showDate, $showTime]);
    if ($dupSlot->fetch()) {
        set_flash('danger', 'A show is already scheduled for that screen, date, and time.');
        redirect(base_url('admin/shows.php'));
    }

    $stmt = $pdo->prepare("
        INSERT INTO shows (movie_id, theatre_id, screen_id, show_date, show_time, regular_price, premium_price, recliner_price, status)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, 'active')
    ");
    $stmt->execute([$movieId, $theatreId, $screenId, $showDate, $showTime, $regPrice, $premPrice, $recPrice]);
    set_flash('success', 'Show scheduled successfully!');
    redirect(base_url('admin/shows.php'));
}

// Fetch shows (only count confirmed or unexpired pending seats toward live occupancy)
$shows = $pdo->query("
    SELECT s.*, m.title AS movie_title, m.poster_url, t.name AS theatre_name, sc.screen_name, sc.screen_type, sc.total_seats,
           (SELECT COUNT(*)
            FROM booking_seats bs
            JOIN bookings b ON bs.booking_id = b.id
            WHERE bs.show_id = s.id
              AND (b.booking_status = 'confirmed' OR (b.booking_status = 'pending' AND b.expires_at > NOW()))
           ) AS booked_count
    FROM shows s
    JOIN movies m ON s.movie_id = m.id
    JOIN theatres t ON s.theatre_id = t.id
    JOIN screens sc ON s.screen_id = sc.id
    ORDER BY s.show_date DESC, s.show_time ASC
")->fetchAll();

$movies = $pdo->query("SELECT id, title FROM movies WHERE status IN ('now_showing', 'coming_soon') ORDER BY title ASC")->fetchAll();
$theatres = $pdo->query("SELECT id, name FROM theatres WHERE is_active = 1 ORDER BY name ASC")->fetchAll();
$screens = $pdo->query("SELECT id, theatre_id, screen_name FROM screens WHERE is_active = 1 ORDER BY screen_name ASC")->fetchAll();

include __DIR__ . '/includes/header.php';
?>

<div class="d-flex flex-wrap justify-content-between align-items-center gap-3 mb-4">
    <div>
        <h2 class="text-white fw-bold mb-1">Showtimes &amp; Schedules</h2>
        <p class="text-secondary small mb-0">Schedule screenings, set tier ticket prices, and monitor occupancy</p>
    </div>
    <div class="d-flex flex-wrap gap-2 align-items-center">
        <input type="text" class="form-control form-control-sm cinematic-input" style="width: 210px;" placeholder="Filter shows or theatre..." data-table-search="#adminShowsTable">
        <button class="btn btn-admin-gold btn-sm px-3" data-bs-toggle="modal" data-bs-target="#showModal">
            <i class="bi bi-plus-circle me-1"></i>Schedule New Show
        </button>
    </div>
</div>

<div class="admin-card">
    <div class="table-responsive">
        <table class="table admin-table admin-data-table" id="adminShowsTable" data-page-size="10">
            <thead>
                <tr>
                    <th>Movie</th>
                    <th>Theatre & Screen</th>
                    <th>Show Date & Time</th>
                    <th>Pricing Tiers</th>
                    <th>Occupancy</th>
                    <th class="text-end">Actions</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($shows as $sh): ?>
                    <tr>
                        <td>
                            <div class="d-flex align-items-center gap-2">
                                <img src="<?= movie_poster_url($sh['poster_url']) ?>" alt="<?= htmlspecialchars($sh['movie_title']) ?>" style="width: 36px; height: 54px; aspect-ratio: 2 / 3; object-fit: cover; border-radius: 4px;" onerror="this.onerror=null; this.src='<?= asset_url('images/poster-placeholder.svg') ?>';">
                                <div>
                                    <strong class="text-white d-block"><?= htmlspecialchars($sh['movie_title']) ?></strong>
                                    <span class="badge badge-gold-pill fs-xs"><?= htmlspecialchars($sh['screen_type']) ?></span>
                                </div>
                            </div>
                        </td>
                        <td>
                            <strong class="text-white"><?= htmlspecialchars($sh['theatre_name']) ?></strong>
                            <small class="text-secondary d-block"><?= htmlspecialchars($sh['screen_name']) ?></small>
                        </td>
                        <td>
                            <span class="text-light fw-bold"><?= format_date($sh['show_date'], 'D, d M Y') ?></span>
                            <div class="text-gold-light fw-bold fs-6 font-monospace"><?= format_time($sh['show_time']) ?></div>
                        </td>
                        <td>
                            <span class="text-secondary small">Reg: <strong class="text-white">₹<?= number_format($sh['regular_price']) ?></strong></span> &bull; 
                            <span class="text-secondary small">Prem: <strong class="text-white">₹<?= number_format($sh['premium_price']) ?></strong></span> &bull; 
                            <span class="text-secondary small">Rec: <strong class="text-white">₹<?= number_format($sh['recliner_price']) ?></strong></span>
                        </td>
                        <td>
                            <span class="badge badge-gold-pill">
                                <?= (int)$sh['booked_count'] ?> / <?= (int)($sh['total_seats'] ?: 60) ?> Booked
                            </span>
                            <?php if ($sh['status'] !== 'active'): ?>
                                <span class="badge bg-danger bg-opacity-25 text-danger ms-1 text-uppercase"><?= htmlspecialchars($sh['status']) ?></span>
                            <?php endif; ?>
                        </td>
                        <td class="text-end">
                            <a href="<?= base_url('seats.php?show_id=' . $sh['id']) ?>" target="_blank" class="btn btn-sm btn-outline-info rounded-circle me-1" title="View Seat Layout">
                                <i class="bi bi-grid-3x3"></i>
                            </a>

                            <?php if (has_admin_role(['superadmin', 'admin']) && $sh['status'] === 'active'): ?>
                            <form action="" method="POST" class="d-inline" onsubmit="return confirm('Delete or cancel this scheduled show? Existing bookings will be preserved.');">
                                <?= csrf_input() ?>
                                <input type="hidden" name="action" value="delete">
                                <input type="hidden" name="id" value="<?= $sh['id'] ?>">
                                <button type="submit" class="btn btn-sm btn-outline-danger rounded-circle" title="Delete / Cancel Show">
                                    <i class="bi bi-trash"></i>
                                </button>
                            </form>
                            <?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</div>

<!-- Add Show Modal -->
<div class="modal fade" id="showModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-lg">
        <div class="modal-content bg-dark border border-secondary border-opacity-50">
            <div class="modal-header border-secondary border-opacity-25">
                <h5 class="modal-title text-white">Schedule New Screening</h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <form action="" method="POST">
                <?= csrf_input() ?>
                <input type="hidden" name="action" value="create">

                <div class="modal-body">
                    <div class="row g-3">
                        <div class="col-md-6">
                            <label class="form-label text-white small fw-bold">Select Movie</label>
                            <select name="movie_id" class="form-select cinematic-input" required>
                                <?php foreach ($movies as $mv): ?>
                                    <option value="<?= $mv['id'] ?>"><?= htmlspecialchars($mv['title']) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>

                        <div class="col-md-6">
                            <label class="form-label text-white small fw-bold">Select Theatre</label>
                            <select name="theatre_id" id="theatreSelect" class="form-select cinematic-input" required onchange="filterScreens()">
                                <?php foreach ($theatres as $th): ?>
                                    <option value="<?= $th['id'] ?>"><?= htmlspecialchars($th['name']) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>

                        <div class="col-md-6">
                            <label class="form-label text-white small fw-bold">Select Screen / Auditorium</label>
                            <select name="screen_id" id="screenSelect" class="form-select cinematic-input" required>
                                <?php foreach ($screens as $sc): ?>
                                    <option value="<?= $sc['id'] ?>" data-theatre="<?= $sc['theatre_id'] ?>">
                                        <?= htmlspecialchars($sc['screen_name']) ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>

                        <div class="col-md-3">
                            <label class="form-label text-white small fw-bold">Show Date</label>
                            <input type="date" name="show_date" class="form-control cinematic-input" value="<?= date('Y-m-d') ?>" required>
                        </div>

                        <div class="col-md-3">
                            <label class="form-label text-white small fw-bold">Show Time</label>
                            <input type="time" name="show_time" class="form-control cinematic-input" value="18:00" required>
                        </div>

                        <div class="col-md-4">
                            <label class="form-label text-white small fw-bold">Regular Seat Price (₹)</label>
                            <input type="number" step="10" name="regular_price" class="form-control cinematic-input" value="200" required>
                        </div>

                        <div class="col-md-4">
                            <label class="form-label text-white small fw-bold">Premium Seat Price (₹)</label>
                            <input type="number" step="10" name="premium_price" class="form-control cinematic-input" value="300" required>
                        </div>

                        <div class="col-md-4">
                            <label class="form-label text-white small fw-bold">Recliner Seat Price (₹)</label>
                            <input type="number" step="10" name="recliner_price" class="form-control cinematic-input" value="480" required>
                        </div>
                    </div>
                </div>

                <div class="modal-footer border-secondary border-opacity-25">
                    <button type="button" class="btn btn-outline-light rounded-pill px-3" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn btn-admin-gold rounded-pill px-4">Publish Show</button>
                </div>
            </form>
        </div>
    </div>
</div>

<?php include __DIR__ . '/includes/footer.php'; ?>

