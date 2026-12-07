<?php
/**
 * CINEMA BOOKING - Theatre Listing
 * Luxury Multiplex & Screenings Discovery
 */

require_once __DIR__ . '/includes/functions.php';
require_once __DIR__ . '/backend/movie-process.php';

$pageTitle = 'Cinemas & Theatres - Select Multiplex';
$activeCity = get_selected_city();
$pdo = getDBConnection();
ensure_upcoming_shows_available($pdo);

$stmt = $pdo->prepare("
    SELECT t.*, c.name AS city_name, c.state AS city_state,
           (SELECT COUNT(*) FROM screens sc WHERE sc.theatre_id = t.id AND sc.is_active = 1) AS total_screens
    FROM theatres t
    JOIN cities c ON t.city_id = c.id
    WHERE t.city_id = ? AND t.is_active = 1
    ORDER BY t.name ASC
");
$stmt->execute([$activeCity['id']]);
$theatres = $stmt->fetchAll();

include __DIR__ . '/includes/header.php';
?>

<div class="container mb-5">
    <div class="page-header-wrap">
        <div class="d-flex flex-column flex-md-row justify-content-between align-items-md-center gap-3">
            <div>
                <span class="badge-gold-soft mb-2"><i class="bi bi-building"></i> Multiplex Venues</span>
                <h1 class="page-title">Cinemas in <?= htmlspecialchars($activeCity['name']) ?></h1>
                <p class="page-subtitle">Explore premier auditoriums featuring IMAX Laser, 4DX Motion, and Dolby Atmos acoustics.</p>
            </div>

            <!-- City Switcher -->
            <div class="dropdown">
                <button class="btn btn-outline-gold dropdown-toggle btn-sm" type="button" data-bs-toggle="dropdown">
                    <i class="bi bi-geo-alt-fill text-gold me-1"></i><?= htmlspecialchars($activeCity['name']) ?> (Change City)
                </button>
                <ul class="dropdown-menu dropdown-menu-city dropdown-menu-end shadow">
                    <?php
                    $tCityParams = $_GET;
                    foreach (get_all_cities() as $c):
                        $tCityParams['city'] = (int)$c['id'];
                        $tCityHref = '?' . htmlspecialchars(http_build_query($tCityParams), ENT_QUOTES, 'UTF-8');
                    ?>
                        <li><a class="dropdown-item" href="<?= $tCityHref ?>"><?= htmlspecialchars($c['name']) ?></a></li>
                    <?php endforeach; ?>
                </ul>
            </div>
        </div>
    </div>

    <?php if (empty($theatres)): ?>
        <div class="p-5 text-center my-4 rounded-3 bg-card-surface border border-secondary border-opacity-25">
            <div class="fs-1 text-gold mb-3"><i class="bi bi-building-x"></i></div>
            <h4 class="text-white fw-semibold">No Theatres Listed in <?= htmlspecialchars($activeCity['name']) ?></h4>
            <p class="text-secondary small mb-3">Please select another city from the location selector above.</p>
        </div>
    <?php else: ?>
        <?php
        // Batch load all upcoming shows for listed theatres in a single query (eliminates N+1 loop)
        $showsByTheatre = [];
        $theatreIds = array_values(array_unique(array_map(fn($t) => (int)$t['id'], $theatres)));
        if (!empty($theatreIds)) {
            $tPh = implode(',', array_fill(0, count($theatreIds), '?'));
            $batchStmt = $pdo->prepare("
                SELECT s.id, s.theatre_id, s.show_date, s.show_time, s.regular_price, sc.screen_name, sc.screen_type,
                       m.id AS movie_id, m.title AS movie_title, m.poster_url, m.certificate
                FROM shows s
                JOIN screens sc ON s.screen_id = sc.id
                JOIN movies m ON s.movie_id = m.id
                WHERE s.theatre_id IN ($tPh)
                  AND sc.is_active = 1
                  AND m.status IN ('now_showing', 'coming_soon')
                  AND s.show_date >= CURDATE()
                  AND s.status = 'active'
                  AND CONCAT(s.show_date, ' ', s.show_time) >= NOW()
                ORDER BY s.show_date ASC, s.show_time ASC
            ");
            $batchStmt->execute($theatreIds);
            foreach ($batchStmt->fetchAll() as $shRow) {
                $tid = (int)$shRow['theatre_id'];
                if (!isset($showsByTheatre[$tid])) {
                    $showsByTheatre[$tid] = [];
                }
                if (count($showsByTheatre[$tid]) < 8) {
                    $showsByTheatre[$tid][] = $shRow;
                }
            }
        }
        ?>
        <div class="row g-4">
            <?php foreach ($theatres as $theatre): ?>
                <?php $runningShows = $showsByTheatre[(int)$theatre['id']] ?? []; ?>
                <div class="col-12">
                    <div class="theatre-show-card">
                        <div class="d-flex flex-column flex-md-row justify-content-between align-items-md-start gap-3 pb-3 mb-3 border-bottom border-secondary border-opacity-25">
                            <div>
                                <h3 class="theatre-name mb-1">
                                    <i class="bi bi-building text-gold me-2"></i><?= htmlspecialchars($theatre['name']) ?>
                                </h3>
                                <p class="theatre-address mb-2">
                                    <i class="bi bi-geo-alt me-1 text-gold"></i><?= htmlspecialchars($theatre['address']) ?>
                                </p>
                                <div class="d-flex align-items-center gap-3 text-secondary fs-xs">
                                    <?php if (!empty($theatre['contact_phone'])): ?>
                                        <span><i class="bi bi-telephone me-1 text-gold"></i><?= htmlspecialchars($theatre['contact_phone']) ?></span>
                                    <?php endif; ?>
                                    <span><i class="bi bi-tv me-1 text-gold"></i><?= (int)$theatre['total_screens'] ?> Screens</span>
                                </div>
                            </div>

                            <div class="d-flex flex-wrap gap-1">
                                <?php
                                $facs = explode(',', $theatre['facilities']);
                                foreach ($facs as $fac):
                                ?>
                                    <span class="badge-dark-clean fs-xs">
                                        <?= htmlspecialchars(trim($fac)) ?>
                                    </span>
                                <?php endforeach; ?>
                            </div>
                        </div>

                        <div>
                            <h6 class="text-gold-light text-uppercase fs-xs fw-bold letter-spacing mb-3">Upcoming Screenings</h6>
                            <?php if (empty($runningShows)): ?>
                                <p class="text-secondary small fst-italic mb-0">No upcoming screenings scheduled at this multiplex yet.</p>
                            <?php else: ?>
                                <div class="row row-cols-1 row-cols-sm-2 row-cols-md-3 row-cols-lg-4 g-3">
                                    <?php foreach ($runningShows as $rShow): ?>
                                        <div class="col">
                                            <a href="<?= base_url('seats.php?show_id=' . (int)$rShow['id']) ?>" class="theatre-screening-card">
                                                <div class="d-flex align-items-center gap-2 mb-2">
                                                    <img src="<?= movie_poster_url($rShow['poster_url']) ?>" alt="<?= htmlspecialchars($rShow['movie_title']) ?>" style="width: 38px; height: 54px; aspect-ratio: 2/3; object-fit: cover; border-radius: 4px;" onerror="this.onerror=null; this.src='<?= asset_url('images/poster-placeholder.svg') ?>';">
                                                    <div class="text-truncate">
                                                        <div class="text-white fw-semibold text-truncate" style="font-size: 0.875rem;"><?= htmlspecialchars($rShow['movie_title']) ?></div>
                                                        <span class="badge-dark-clean fs-xs"><?= htmlspecialchars($rShow['certificate'] ?: 'UA') ?> &bull; <?= format_date($rShow['show_date'], 'd M') ?></span>
                                                    </div>
                                                </div>
                                                <div class="d-flex justify-content-between align-items-center pt-2 border-top border-secondary border-opacity-25">
                                                    <span class="text-gold-light fw-bold fs-6 num-font"><?= format_time($rShow['show_time']) ?></span>
                                                    <span class="badge-gold-soft fs-xs"><?= htmlspecialchars($rShow['screen_type']) ?></span>
                                                </div>
                                            </a>
                                        </div>
                                    <?php endforeach; ?>
                                </div>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>
</div>

<?php include __DIR__ . '/includes/footer.php'; ?>
