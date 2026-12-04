<?php
/**
 * CINEMA BOOKING - Administrator Dashboard
 * Luxury Gold Theme with Live MySQL Revenue & Booking Analytics Charts
 */

require_once __DIR__ . '/includes/auth-check.php';

$adminTitle = 'Dashboard';
$pdo = getDBConnection();

// Core metrics from live MySQL database
$totalRevenue = (float)$pdo->query("SELECT COALESCE(SUM(grand_total), 0) FROM bookings WHERE booking_status = 'confirmed'")->fetchColumn();
$totalBookings = (int)$pdo->query("SELECT COUNT(*) FROM bookings WHERE booking_status = 'confirmed'")->fetchColumn();
$totalMovies = (int)$pdo->query("SELECT COUNT(*) FROM movies")->fetchColumn();
$totalUsers = (int)$pdo->query("SELECT COUNT(*) FROM users")->fetchColumn();

// Revenue & order counts grouped by recent booking dates
$dailyTrendRows = $pdo->query("
    SELECT DATE(created_at) AS tx_date,
           COALESCE(SUM(CASE WHEN booking_status = 'confirmed' THEN grand_total ELSE 0 END), 0) AS revenue,
           COUNT(*) AS orders_count
    FROM bookings
    GROUP BY DATE(created_at)
    ORDER BY tx_date DESC
    LIMIT 7
")->fetchAll();
$dailyTrendRows = array_reverse($dailyTrendRows);

$chartDates = array_map(fn($r) => date('d M', strtotime($r['tx_date'])), $dailyTrendRows);
$chartRevenues = array_map(fn($r) => round((float)$r['revenue'], 2), $dailyTrendRows);

// Booking status breakdown from DB
$statusRows = $pdo->query("
    SELECT booking_status, COUNT(*) AS cnt
    FROM bookings
    GROUP BY booking_status
")->fetchAll(PDO::FETCH_KEY_PAIR);

$statusChartData = [
    (int)($statusRows['confirmed'] ?? 0),
    (int)($statusRows['pending'] ?? 0),
    (int)($statusRows['payment_failed'] ?? 0),
    (int)($statusRows['expired'] ?? 0),
    (int)($statusRows['cancelled'] ?? 0)
];

// Fetch recent bookings
$recentStmt = $pdo->query("
    SELECT b.*, u.full_name AS customer_name, m.title AS movie_title, t.name AS theatre_name,
           (SELECT GROUP_CONCAT(bs.seat_code SEPARATOR ', ') FROM booking_seats bs WHERE bs.booking_id = b.id) AS seat_codes
    FROM bookings b
    JOIN users u ON b.user_id = u.id
    JOIN shows s ON b.show_id = s.id
    JOIN movies m ON s.movie_id = m.id
    JOIN theatres t ON s.theatre_id = t.id
    ORDER BY b.created_at DESC
    LIMIT 6
");
$recentBookings = $recentStmt->fetchAll();

// Top movies by sales
$popularMovies = $pdo->query("
    SELECT m.id, m.title, m.poster_url, m.rating, COUNT(b.id) AS total_orders, COALESCE(SUM(b.grand_total), 0) AS total_sales
    FROM movies m
    LEFT JOIN shows s ON s.movie_id = m.id
    LEFT JOIN bookings b ON b.show_id = s.id AND b.booking_status = 'confirmed'
    GROUP BY m.id
    ORDER BY total_sales DESC
    LIMIT 5
")->fetchAll();

include __DIR__ . '/includes/header.php';
?>

<div class="d-flex flex-wrap justify-content-between align-items-center gap-3 mb-4">
    <div>
        <h2 class="text-white fw-bold mb-1" style="font-family: var(--font-display);">Operational Overview</h2>
        <p class="text-secondary small mb-0">Live statistics across bookings, verified revenue, and multiplex schedules</p>
    </div>
    <div class="d-flex gap-2">
        <a href="<?= base_url('admin/shows.php') ?>" class="btn btn-sm btn-outline-light border-secondary px-3">
            <i class="bi bi-plus-circle text-gold me-1"></i>New Show
        </a>
        <a href="<?= base_url('admin/movies.php') ?>" class="btn btn-sm btn-admin-gold px-3">
            <i class="bi bi-film me-1"></i>Manage Movies
        </a>
    </div>
</div>

<!-- Key Stat Cards -->
<div class="row g-4 mb-4">
    <div class="col-sm-6 col-xl-3">
        <div class="admin-stat-card">
            <div>
                <div class="stat-label">Verified Revenue</div>
                <div class="stat-val text-gold-light mt-1"><?= format_currency($totalRevenue) ?></div>
            </div>
            <div class="stat-icon-wrap" style="background: rgba(201, 164, 92, 0.14); color: #E7D5A5; border: 1px solid rgba(201, 164, 92, 0.32);">
                <i class="bi bi-currency-rupee"></i>
            </div>
        </div>
    </div>

    <div class="col-sm-6 col-xl-3">
        <div class="admin-stat-card">
            <div>
                <div class="stat-label">Confirmed Bookings</div>
                <div class="stat-val text-white mt-1"><?= number_format($totalBookings) ?></div>
            </div>
            <div class="stat-icon-wrap" style="background: rgba(46, 160, 67, 0.14); color: #4ADE80; border: 1px solid rgba(46, 160, 67, 0.3);">
                <i class="bi bi-ticket-perforated-fill"></i>
            </div>
        </div>
    </div>

    <div class="col-sm-6 col-xl-3">
        <div class="admin-stat-card">
            <div>
                <div class="stat-label">Movies Catalogue</div>
                <div class="stat-val text-white mt-1"><?= number_format($totalMovies) ?></div>
            </div>
            <div class="stat-icon-wrap" style="background: rgba(56, 189, 248, 0.12); color: #7DD3FC; border: 1px solid rgba(56, 189, 248, 0.28);">
                <i class="bi bi-camera-reels-fill"></i>
            </div>
        </div>
    </div>

    <div class="col-sm-6 col-xl-3">
        <div class="admin-stat-card">
            <div>
                <div class="stat-label">Registered Customers</div>
                <div class="stat-val text-white mt-1"><?= number_format($totalUsers) ?></div>
            </div>
            <div class="stat-icon-wrap" style="background: rgba(217, 164, 65, 0.12); color: #FACC15; border: 1px solid rgba(217, 164, 65, 0.28);">
                <i class="bi bi-people-fill"></i>
            </div>
        </div>
    </div>
</div>

<!-- Revenue & Booking Analytics Charts -->
<div class="row g-4 mb-4">
    <div class="col-lg-8">
        <div class="admin-card h-100">
            <div class="admin-card-header">
                <h5 class="text-white fw-bold m-0"><i class="bi bi-graph-up-arrow text-gold me-2"></i>Revenue Trend (Recent Activity)</h5>
                <span class="badge badge-gold-pill">INR ₹</span>
            </div>
            <div class="p-3" style="height: 270px;">
                <canvas id="revenueChart"></canvas>
            </div>
        </div>
    </div>

    <div class="col-lg-4">
        <div class="admin-card h-100">
            <div class="admin-card-header">
                <h5 class="text-white fw-bold m-0"><i class="bi bi-pie-chart text-gold me-2"></i>Booking Status Split</h5>
            </div>
            <div class="p-3 d-flex align-items-center justify-content-center" style="height: 270px;">
                <canvas id="statusBreakdownChart"></canvas>
            </div>
        </div>
    </div>
</div>

<!-- Recent Orders & Top Grossing Movies -->
<div class="row g-4">
    <div class="col-lg-8">
        <div class="admin-card">
            <div class="admin-card-header">
                <h5 class="text-white fw-bold m-0"><i class="bi bi-clock-history me-2 text-gold"></i>Latest Customer Orders</h5>
                <a href="<?= base_url('admin/bookings.php') ?>" class="text-gold-light small fw-bold text-decoration-none">View All &rarr;</a>
            </div>
            <div class="table-responsive">
                <table class="table admin-table">
                    <thead>
                        <tr>
                            <th>Reference</th>
                            <th>Customer</th>
                            <th>Movie</th>
                            <th>Seats</th>
                            <th>Amount</th>
                            <th>Status</th>
                            <th>Pass</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (empty($recentBookings)): ?>
                            <tr>
                                <td colspan="7" class="text-center py-4 text-secondary">No customer orders recorded yet.</td>
                            </tr>
                        <?php else: ?>
                            <?php foreach ($recentBookings as $rb): ?>
                                <tr>
                                    <td>
                                        <span class="badge bg-dark border border-secondary text-gold-light font-monospace">
                                            <?= htmlspecialchars($rb['booking_reference']) ?>
                                        </span>
                                    </td>
                                    <td><div class="fw-bold text-white"><?= htmlspecialchars($rb['customer_name']) ?></div></td>
                                    <td><span class="text-truncate d-inline-block" style="max-width: 140px;"><?= htmlspecialchars($rb['movie_title']) ?></span></td>
                                    <td><span class="text-light small font-monospace"><?= htmlspecialchars($rb['seat_codes'] ?? '-') ?></span></td>
                                    <td><strong class="text-gold-light font-monospace"><?= format_currency($rb['grand_total']) ?></strong></td>
                                    <td>
                                        <?php if ($rb['booking_status'] === 'confirmed'): ?>
                                            <span class="badge bg-success bg-opacity-25 text-success">Confirmed</span>
                                        <?php elseif ($rb['booking_status'] === 'pending'): ?>
                                            <span class="badge badge-gold-pill">Pending</span>
                                        <?php else: ?>
                                            <span class="badge bg-danger bg-opacity-25 text-danger"><?= ucfirst(str_replace('_', ' ', $rb['booking_status'])) ?></span>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <a href="<?= base_url('ticket.php?ref=' . urlencode($rb['booking_reference'])) ?>" target="_blank" class="btn btn-sm btn-outline-light border-secondary rounded-pill" title="View Ticket">
                                            <i class="bi bi-eye"></i>
                                        </a>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>

    <div class="col-lg-4">
        <div class="admin-card">
            <div class="admin-card-header">
                <h5 class="text-white fw-bold m-0"><i class="bi bi-trophy text-gold me-2"></i>Top Movies by Revenue</h5>
            </div>
            <div class="p-3">
                <?php foreach ($popularMovies as $pop): ?>
                    <div class="d-flex align-items-center gap-3 p-2 rounded-3 mb-2 border border-secondary border-opacity-10" style="background: rgba(255,255,255,0.02);">
                        <img src="<?= movie_poster_url($pop['poster_url']) ?>" alt="<?= htmlspecialchars($pop['title']) ?>" style="width: 44px; height: 66px; aspect-ratio: 2/3; object-fit: cover; border-radius: 6px; border: 1px solid rgba(201,164,92,0.3);" onerror="this.onerror=null; this.src='<?= asset_url('images/poster-placeholder.svg') ?>';">
                        <div class="flex-grow-1 overflow-hidden">
                            <h6 class="text-white fw-bold mb-1 text-truncate"><?= htmlspecialchars($pop['title']) ?></h6>
                            <div class="text-secondary fs-xs">
                                <span><i class="bi bi-ticket me-1 text-gold"></i><?= (int)$pop['total_orders'] ?> orders</span> &bull;
                                <span class="text-gold-light fw-bold font-monospace"><?= format_currency($pop['total_sales']) ?></span>
                            </div>
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>
        </div>
    </div>
</div>

<script>
document.addEventListener('DOMContentLoaded', function () {
    if (typeof window.Chart === 'undefined') return;

    const chartLabels = <?= json_encode($chartDates) ?>;
    const chartValues = <?= json_encode($chartRevenues) ?>;
    const statusValues = <?= json_encode($statusChartData) ?>;

    const revCanvas = document.getElementById('revenueChart');
    if (revCanvas) {
        new Chart(revCanvas, {
            type: 'bar',
            data: {
                labels: chartLabels.length ? chartLabels : ['No Data'],
                datasets: [{
                    label: 'Confirmed Revenue (INR)',
                    data: chartValues.length ? chartValues : [0],
                    backgroundColor: 'rgba(201, 164, 92, 0.72)',
                    borderColor: '#E7D5A5',
                    borderWidth: 1,
                    borderRadius: 6
                }]
            },
            options: {
                responsive: true,
                maintainAspectRatio: false,
                plugins: {
                    legend: { labels: { color: '#A6A9B0', font: { family: 'Inter' } } }
                },
                scales: {
                    x: { ticks: { color: '#A6A9B0' }, grid: { color: 'rgba(41, 47, 58, 0.45)' } },
                    y: { ticks: { color: '#A6A9B0' }, grid: { color: 'rgba(41, 47, 58, 0.45)' } }
                }
            }
        });
    }

    const statusCanvas = document.getElementById('statusBreakdownChart');
    if (statusCanvas) {
        new Chart(statusCanvas, {
            type: 'doughnut',
            data: {
                labels: ['Confirmed', 'Pending', 'Failed', 'Expired', 'Cancelled'],
                datasets: [{
                    data: statusValues,
                    backgroundColor: ['#2EA043', '#C9A45C', '#D14D54', '#6E7380', '#8E354A'],
                    borderColor: '#171D28',
                    borderWidth: 2
                }]
            },
            options: {
                responsive: true,
                maintainAspectRatio: false,
                plugins: {
                    legend: {
                        position: 'bottom',
                        labels: { color: '#A6A9B0', boxWidth: 12, padding: 12 }
                    }
                }
            }
        });
    }
});
</script>

<?php include __DIR__ . '/includes/footer.php'; ?>
