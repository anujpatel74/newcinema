<?php
/**
 * CINEMA BOOKING - Booking Selection Flow (Movie -> City -> Date -> Theatre -> Showtime)
 */

require_once __DIR__ . '/includes/functions.php';
require_once __DIR__ . '/backend/movie-process.php';

$pageTitle = 'Select Show & Booking Details';

$selectedMovieId = isset($_GET['movie_id']) ? (int)$_GET['movie_id'] : 0;
$selectedCityId = isset($_GET['city_id']) ? (int)$_GET['city_id'] : get_selected_city()['id'];

if (!empty($_GET['show_id'])) {
    redirect(base_url('seats.php?show_id=' . (int)$_GET['show_id']));
}

$allMovies = get_now_showing_movies(24);
$allCities = get_all_cities();

$selectedMovie = $selectedMovieId > 0 ? get_movie_by_id_or_slug($selectedMovieId) : null;
$availableDates = [];
$selectedDate = $_GET['date'] ?? date('Y-m-d');
$theatresWithShows = [];

if ($selectedMovie) {
    $availableDates = get_movie_show_dates($selectedMovieId);
    if (empty($availableDates)) {
        $availableDates = [date('Y-m-d'), date('Y-m-d', strtotime('+1 day')), date('Y-m-d', strtotime('+2 days'))];
    }
    if (!in_array($selectedDate, $availableDates)) {
        $selectedDate = $availableDates[0];
    }
    $theatresWithShows = get_movie_theatre_shows($selectedMovieId, $selectedDate, $selectedCityId);
}

include __DIR__ . '/includes/header.php';
?>

<div class="container mb-5">
    <div class="page-header-wrap text-center">
        <span class="badge-gold-soft px-3 py-1 fs-xs text-uppercase letter-spacing mb-2">Step 1 of 4</span>
        <h1 class="page-title">Select Movie &amp; Showtime</h1>
        <p class="page-subtitle">Choose your film, city, preferred date, and cinema auditorium</p>
    </div>

    <div class="row g-4 justify-content-center">
        <div class="col-lg-10">
            <div class="p-4 p-md-5 rounded-3 bg-card-surface border border-secondary border-opacity-25">
                <form action="<?= base_url('booking.php') ?>" method="GET" class="row g-3">
                    <div class="col-md-6">
                        <label class="form-label text-white small fw-bold">1. Select Movie</label>
                        <select name="movie_id" class="form-select cinematic-input" onchange="this.form.submit()">
                            <option value="">-- Choose a Movie --</option>
                            <?php foreach ($allMovies as $m): ?>
                                <option value="<?= (int)$m['id'] ?>" <?= ($m['id'] == $selectedMovieId) ? 'selected' : '' ?>>
                                    <?= htmlspecialchars($m['title']) ?> (<?= htmlspecialchars($m['language']) ?> &bull; <?= htmlspecialchars($m['certificate']) ?>)
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <div class="col-md-6">
                        <label class="form-label text-white small fw-bold">2. Select City</label>
                        <select name="city_id" class="form-select cinematic-input" onchange="this.form.submit()">
                            <?php foreach ($allCities as $c): ?>
                                <option value="<?= (int)$c['id'] ?>" <?= ($c['id'] == $selectedCityId) ? 'selected' : '' ?>>
                                    <?= htmlspecialchars($c['name']) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                </form>

                <?php if ($selectedMovie): ?>
                    <hr class="border-secondary border-opacity-25 my-4">

                    <!-- Selected Movie Summary Bar -->
                    <div class="p-3 rounded-3 mb-4 bg-surface border border-secondary border-opacity-25 d-flex align-items-center gap-3 flex-wrap">
                        <img src="<?= movie_poster_url($selectedMovie['poster_url']) ?>" alt="<?= htmlspecialchars($selectedMovie['title']) ?>" style="width: 54px; height: 78px; aspect-ratio: 2/3; object-fit: cover; border-radius: 6px; border: 1px solid var(--accent-border);" onerror="this.onerror=null; this.src='<?= asset_url('images/poster-placeholder.svg') ?>';">
                        <div class="flex-grow-1">
                            <div class="d-flex align-items-center gap-2 mb-1">
                                <span class="badge-gold-soft"><?= htmlspecialchars($selectedMovie['certificate'] ?: 'UA') ?></span>
                                <span class="badge-dark-clean"><?= htmlspecialchars($selectedMovie['language']) ?></span>
                            </div>
                            <h5 class="text-white fw-bold mb-1"><?= htmlspecialchars($selectedMovie['title']) ?></h5>
                            <div class="text-secondary fs-xs">
                                <i class="bi bi-star-fill text-gold me-1"></i><?= number_format((float)$selectedMovie['rating'], 1) ?> &bull;
                                <?= format_duration((int)$selectedMovie['duration_mins']) ?> &bull;
                                <?= htmlspecialchars($selectedMovie['genre']) ?>
                            </div>
                        </div>
                        <a href="<?= base_url('movie-details.php?id=' . (int)$selectedMovie['id']) ?>" class="btn btn-sm btn-outline-gold">
                            Movie Details
                        </a>
                    </div>

                    <!-- Date Selector -->
                    <h6 class="text-gold-light text-uppercase fs-xs fw-bold letter-spacing mb-2">3. Choose Date</h6>
                    <div class="date-selector-wrap mb-4">
                        <?php foreach ($availableDates as $date): ?>
                            <?php
                                $dt = new DateTime($date);
                                $isToday = ($date === date('Y-m-d'));
                                $isTomorrow = ($date === date('Y-m-d', strtotime('+1 day')));
                                $dayLabel = $isToday ? 'TODAY' : ($isTomorrow ? 'TOM' : strtoupper($dt->format('D')));
                            ?>
                            <a href="?movie_id=<?= (int)$selectedMovieId ?>&city_id=<?= (int)$selectedCityId ?>&date=<?= $date ?>" class="date-pill <?= ($date === $selectedDate) ? 'active' : '' ?>">
                                <span class="day-name"><?= $dayLabel ?></span>
                                <span class="day-number"><?= $dt->format('d') ?></span>
                                <span class="month-name"><?= strtoupper($dt->format('M')) ?></span>
                            </a>
                        <?php endforeach; ?>
                    </div>

                    <h6 class="text-gold-light text-uppercase fs-xs fw-bold letter-spacing mb-3">4. Available Theatres &amp; Timings (<?= format_date($selectedDate, 'D, d M') ?>)</h6>

                    <?php if (empty($theatresWithShows)): ?>
                        <div class="p-4 text-center rounded-2 bg-surface border border-secondary border-opacity-25">
                            <i class="bi bi-clock-history text-gold fs-3 mb-2 d-block"></i>
                            <h6 class="text-white">No Shows Scheduled on <?= format_date($selectedDate, 'd M Y') ?></h6>
                            <p class="text-secondary small mb-3">Try selecting another date or explore cinemas in another city.</p>
                            <a href="<?= base_url('movie-details.php?id=' . (int)$selectedMovieId) ?>" class="btn btn-sm btn-gold px-3">
                                View Movie Schedule
                            </a>
                        </div>
                    <?php else: ?>
                        <div class="d-flex flex-column gap-3">
                            <?php foreach ($theatresWithShows as $tItem): ?>
                                <div class="p-3 rounded-2 bg-surface border border-secondary border-opacity-25">
                                    <div class="d-flex flex-column flex-md-row justify-content-between align-items-md-center gap-2 mb-2">
                                        <div>
                                            <h6 class="text-white fw-semibold m-0"><i class="bi bi-building text-gold me-2"></i><?= htmlspecialchars($tItem['theatre_name']) ?></h6>
                                            <small class="text-secondary"><?= htmlspecialchars($tItem['theatre_address']) ?></small>
                                        </div>
                                    </div>
                                    <div class="d-flex flex-wrap gap-2 mt-2">
                                        <?php foreach ($tItem['shows'] as $sh): ?>
                                            <a href="<?= base_url('seats.php?show_id=' . (int)$sh['id']) ?>" class="showtime-badge">
                                                <span><?= format_time($sh['show_time']) ?></span>
                                                <span class="show-screen-type"><?= htmlspecialchars($sh['screen_type']) ?></span>
                                            </a>
                                        <?php endforeach; ?>
                                    </div>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    <?php endif; ?>
                <?php endif; ?>
            </div>
        </div>
    </div>
</div>

<?php include __DIR__ . '/includes/footer.php'; ?>
