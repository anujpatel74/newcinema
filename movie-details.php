<?php
/**
 * CINEMA BOOKING - Movie Details & Showtime Selection
 * Luxury Cinematic Gold Experience
 */

require_once __DIR__ . '/includes/functions.php';
require_once __DIR__ . '/backend/movie-process.php';
require_once __DIR__ . '/backend/movie-details.php';

$movieId = isset($_GET['id']) ? (int)$_GET['id'] : 0;
$tmdbId = isset($_GET['tmdb_id']) ? (int)$_GET['tmdb_id'] : 0;
$movie = null;
$isLocalMovie = true;

if ($movieId > 0) {
    $movie = get_movie_by_id_or_slug($movieId);
    $isLocalMovie = true;
    // Optional enrichment with TMDB Cast/Director if tmdb_id & API configured
    if ($movie && !empty($movie['tmdb_id']) && function_exists('tmdb_is_configured') && tmdb_is_configured()) {
        $enriched = get_movie_details_by_tmdb_id((int)$movie['tmdb_id']);
        if ($enriched) {
            $movie['cast'] = $enriched['cast'] ?? [];
            $movie['director'] = $enriched['director'] ?? null;
        }
    }
} elseif ($tmdbId > 0) {
    $movie = get_movie_details_by_tmdb_id($tmdbId);
    $isLocalMovie = !empty($movie['is_local']);
}

if (!$movie) {
    set_flash('danger', 'The requested movie was not found.');
    redirect(base_url('movies.php'));
}

$pageTitle = $movie['title'] . ' - Showtimes & Tickets';
$activeCity = get_selected_city();

$availableDates = [];
$theatreShows = [];
$selectedDate = date('Y-m-d');

if ($isLocalMovie) {
    $localId = (int)$movie['id'];
    $availableDates = get_movie_show_dates($localId);
    if (empty($availableDates)) {
        $availableDates = [date('Y-m-d'), date('Y-m-d', strtotime('+1 day')), date('Y-m-d', strtotime('+2 days'))];
    }

    $selectedDate = $_GET['date'] ?? $availableDates[0];
    if (!in_array($selectedDate, $availableDates)) {
        $selectedDate = $availableDates[0];
    }

    $theatreShows = get_movie_theatre_shows($localId, $selectedDate, $activeCity['id']);
}

$extraJs = '<script src="' . asset_url('js/booking.js') . '"></script>';

include __DIR__ . '/includes/header.php';
?>

<div class="container mb-5">
    <!-- Movie Details Hero Banner -->
    <div class="movie-details-hero">
        <div class="movie-backdrop-bg" style="background-image: url('<?= movie_backdrop_url($movie['backdrop_url'], $movie['poster_url']) ?>');"></div>
        <div class="movie-details-content">
            <div class="row g-4 align-items-center">
                <div class="col-md-4 col-lg-3 text-center text-md-start">
                    <div class="movie-details-poster mx-auto">
                        <img src="<?= movie_poster_url($movie['poster_url']) ?>" alt="<?= htmlspecialchars($movie['title']) ?>" onerror="this.onerror=null; this.src='<?= asset_url('images/poster-placeholder.svg') ?>';">
                    </div>
                </div>

                <div class="col-md-8 col-lg-9">
                    <div class="d-flex flex-wrap align-items-center gap-2 mb-2">
                        <span class="badge-gold-soft"><?= htmlspecialchars($movie['certificate'] ?: 'UA') ?></span>
                        <span class="badge-dark-clean"><?= htmlspecialchars($movie['language']) ?></span>
                        <span class="badge-dark-clean"><?= $movie['status'] === 'now_showing' ? 'Now Showing' : ($movie['status'] === 'coming_soon' ? 'Coming Soon' : 'TMDB Spotlight') ?></span>
                    </div>

                    <h1 class="text-white fw-bold mb-2" style="font-size: clamp(1.75rem, 3vw, 2.5rem); letter-spacing: -0.02em;"><?= htmlspecialchars($movie['title']) ?></h1>

                    <div class="d-flex align-items-center gap-3 text-secondary small mb-3 flex-wrap">
                        <?php if (!empty($movie['rating']) && (float)$movie['rating'] > 0): ?>
                            <span class="hero-rating-pill">
                                <i class="bi bi-star-fill text-gold"></i>
                                <?= number_format((float)$movie['rating'], 1) ?>/10 IMDb
                            </span>
                        <?php endif; ?>
                        <span><i class="bi bi-clock text-gold me-1"></i><?= format_duration((int)$movie['duration_mins']) ?></span>
                        <span>&bull;</span>
                        <span><i class="bi bi-film text-gold me-1"></i><?= htmlspecialchars($movie['genre']) ?></span>
                        <?php if (!empty($movie['release_date'])): ?>
                            <span>&bull;</span>
                            <span>Released: <?= format_date($movie['release_date']) ?></span>
                        <?php endif; ?>
                        <?php if (!empty($movie['director'])): ?>
                            <span>&bull;</span>
                            <span>Directed by <strong class="text-white"><?= htmlspecialchars($movie['director']) ?></strong></span>
                        <?php endif; ?>
                    </div>

                    <h6 class="text-gold-light text-uppercase fs-xs fw-bold letter-spacing mt-3 mb-1">Synopsis</h6>
                    <p class="mb-4 pe-lg-5" style="max-width: 820px; font-size: 0.94rem; line-height: 1.65; color: #D2D5DC;">
                        <?= htmlspecialchars($movie['description']) ?>
                    </p>

                    <div class="d-flex gap-3 flex-wrap">
                        <?php if ($isLocalMovie): ?>
                            <a href="#showtimesSection" class="btn btn-gold px-4 py-2">
                                <i class="bi bi-ticket-perforated-fill"></i>
                                <span>Book Tickets</span>
                            </a>
                        <?php else: ?>
                            <a href="<?= base_url('movies.php?status=now_showing') ?>" class="btn btn-gold px-4 py-2">
                                <i class="bi bi-film"></i>
                                <span>Browse Now Showing</span>
                            </a>
                        <?php endif; ?>
                        <?php if (!empty($movie['trailer_url'])): ?>
                            <button type="button" class="btn btn-outline-gold px-4 py-2" data-bs-toggle="modal" data-bs-target="#trailerModal" data-movie-title="<?= htmlspecialchars($movie['title']) ?>" data-trailer-url="<?= htmlspecialchars($movie['trailer_url']) ?>">
                                <i class="bi bi-play-circle text-gold"></i>
                                <span>Watch Trailer</span>
                            </button>
                        <?php endif; ?>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <!-- Official Trailer Showcase Section -->
    <?php
    $inlineYtId = '';
    if (!empty($movie['trailer_url']) && preg_match('/(?:youtu\.be\/|youtube(?:-nocookie)?\.com\/(?:watch\?(?:.*&)?v=|embed\/|shorts\/))([A-Za-z0-9_-]{11})/', (string)$movie['trailer_url'], $ytM)) {
        $inlineYtId = $ytM[1];
    }
    ?>
    <?php if ($inlineYtId !== ''): ?>
        <div class="mb-5">
            <div class="d-flex justify-content-between align-items-center mb-3">
                <h3 class="section-heading-editorial m-0">Official Trailer</h3>
                <button type="button" class="btn btn-sm btn-outline-gold" data-bs-toggle="modal" data-bs-target="#trailerModal" data-movie-title="<?= htmlspecialchars($movie['title']) ?>" data-trailer-url="<?= htmlspecialchars($movie['trailer_url']) ?>">
                    <i class="bi bi-arrows-fullscreen text-gold me-1"></i>Theater View
                </button>
            </div>
            <div class="ratio ratio-21x9 rounded-3 overflow-hidden border border-gold bg-surface" style="max-height: 360px; box-shadow: 0 18px 42px rgba(0,0,0,0.65);">
                <iframe src="https://www.youtube.com/embed/<?= htmlspecialchars($inlineYtId) ?>?rel=0" title="<?= htmlspecialchars($movie['title']) ?> Official Trailer" allow="accelerometer; autoplay; clipboard-write; encrypted-media; gyroscope; picture-in-picture" allowfullscreen></iframe>
            </div>
        </div>
    <?php endif; ?>

    <!-- Cast & Crew Section (Rendered only when API/DB cast data exists) -->
    <?php if (!empty($movie['cast'])): ?>
        <div class="mb-5">
            <div class="mb-3">
                <h3 class="section-heading-editorial">Featured Cast</h3>
            </div>
            <div class="row row-cols-2 row-cols-md-3 row-cols-lg-5 g-3">
                <?php foreach ($movie['cast'] as $castMember): ?>
                    <div class="col">
                        <div class="cast-pill-card h-100">
                            <?php if (!empty($castMember['profile'])): ?>
                                <img src="<?= htmlspecialchars($castMember['profile']) ?>" alt="<?= htmlspecialchars($castMember['name']) ?>" class="cast-avatar">
                            <?php else: ?>
                                <div class="cast-avatar d-flex align-items-center justify-content-center bg-surface text-gold">
                                    <i class="bi bi-person-fill"></i>
                                </div>
                            <?php endif; ?>
                            <div class="overflow-hidden">
                                <div class="text-white fw-semibold small text-truncate"><?= htmlspecialchars($castMember['name']) ?></div>
                                <?php if (!empty($castMember['character'])): ?>
                                    <div class="text-secondary fs-xs text-truncate"><?= htmlspecialchars($castMember['character']) ?></div>
                                <?php endif; ?>
                            </div>
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>
        </div>
    <?php endif; ?>

    <?php if ($isLocalMovie): ?>
        <!-- Showtimes Section -->
        <div id="showtimesSection" class="pt-2">
            <div class="d-flex flex-column flex-md-row justify-content-between align-items-md-center gap-3 mb-4">
                <div>
                    <h3 class="section-heading-editorial m-0">Select Showtimes</h3>
                    <p class="text-secondary small mb-0">Multiplex screenings in <strong class="text-gold-light"><?= htmlspecialchars($activeCity['name']) ?></strong></p>
                </div>

                <!-- City Switcher -->
                <div class="dropdown">
                    <button class="btn btn-outline-gold btn-sm dropdown-toggle" type="button" data-bs-toggle="dropdown">
                        <i class="bi bi-geo-alt text-gold me-1"></i>Change City (<?= htmlspecialchars($activeCity['name']) ?>)
                    </button>
                    <ul class="dropdown-menu dropdown-menu-city dropdown-menu-end shadow">
                        <?php
                        $mdCityParams = $_GET;
                        $mdCityParams['id'] = (int)$movie['id'];
                        foreach (get_all_cities() as $c):
                            $mdCityParams['city'] = (int)$c['id'];
                            $mdCityHref = '?' . htmlspecialchars(http_build_query($mdCityParams), ENT_QUOTES, 'UTF-8');
                        ?>
                            <li><a class="dropdown-item" href="<?= $mdCityHref ?>"><?= htmlspecialchars($c['name']) ?></a></li>
                        <?php endforeach; ?>
                    </ul>
                </div>
            </div>

            <!-- Date Pills -->
            <div class="date-selector-wrap">
                <?php foreach ($availableDates as $date): ?>
                    <?php
                        $dt = new DateTime($date);
                        $isToday = ($date === date('Y-m-d'));
                        $isTomorrow = ($date === date('Y-m-d', strtotime('+1 day')));
                        $dayLabel = $isToday ? 'TODAY' : ($isTomorrow ? 'TOM' : strtoupper($dt->format('D')));
                        $isActive = ($date === $selectedDate);
                    ?>
                    <?php
                    $mdDateParams = $_GET;
                    $mdDateParams['id'] = (int)$movie['id'];
                    $mdDateParams['date'] = $date;
                    $mdDateHref = '?' . htmlspecialchars(http_build_query($mdDateParams), ENT_QUOTES, 'UTF-8');
                    ?>
                    <a href="<?= $mdDateHref ?>" class="date-pill <?= $isActive ? 'active' : '' ?>">
                        <span class="day-name"><?= $dayLabel ?></span>
                        <span class="day-number"><?= $dt->format('d') ?></span>
                        <span class="month-name"><?= strtoupper($dt->format('M')) ?></span>
                    </a>
                <?php endforeach; ?>
            </div>

            <!-- Theatres & Shows -->
            <?php if (empty($theatreShows)): ?>
                <div class="p-5 text-center my-4 rounded-3 bg-card-surface border border-secondary border-opacity-25">
                    <div class="fs-1 text-gold mb-3"><i class="bi bi-calendar-x"></i></div>
                    <h5 class="text-white fw-semibold">No Shows Available in <?= htmlspecialchars($activeCity['name']) ?> for <?= format_date($selectedDate, 'd M Y') ?></h5>
                    <p class="text-secondary small mb-3">Please choose another date above or switch to a nearby city.</p>
                    <div class="d-flex justify-content-center gap-2 mt-3 flex-wrap">
                        <?php if (count($availableDates) > 1): ?>
                            <a href="?id=<?= (int)$movie['id'] ?>&date=<?= $availableDates[1] ?>" class="btn btn-sm btn-gold px-3">
                                Check <?= date('d M', strtotime($availableDates[1])) ?> Shows
                            </a>
                        <?php endif; ?>
                        <a href="<?= base_url('theatres.php') ?>" class="btn btn-sm btn-outline-gold px-3">Explore All Theatres</a>
                    </div>
                </div>
            <?php else: ?>
                <div class="theatre-shows-list">
                    <?php foreach ($theatreShows as $theatre): ?>
                        <div class="theatre-show-card">
                            <div class="row align-items-center g-3">
                                <div class="col-lg-4">
                                    <h5 class="theatre-name mb-1">
                                        <i class="bi bi-building text-gold me-2"></i><?= htmlspecialchars($theatre['theatre_name']) ?>
                                    </h5>
                                    <p class="theatre-address mb-2"><?= htmlspecialchars($theatre['theatre_address']) ?></p>
                                    <div class="d-flex gap-1 flex-wrap">
                                        <?php
                                        $facs = explode(',', $theatre['facilities']);
                                        foreach ($facs as $f):
                                        ?>
                                            <span class="badge-dark-clean fs-xs">
                                                <?= htmlspecialchars(trim($f)) ?>
                                            </span>
                                        <?php endforeach; ?>
                                    </div>
                                </div>

                                <div class="col-lg-8">
                                    <div class="d-flex flex-wrap gap-2">
                                        <?php foreach ($theatre['shows'] as $show): ?>
                                            <a href="<?= base_url('seats.php?show_id=' . (int)$show['id']) ?>"
                                               class="showtime-badge"
                                               data-bs-toggle="tooltip"
                                               data-bs-placement="top"
                                               data-bs-title="<?= htmlspecialchars($show['screen_name']) ?> &bull; Regular: ₹<?= number_format($show['regular_price']) ?> | Premium: ₹<?= number_format($show['premium_price']) ?> | Recliner: ₹<?= number_format($show['recliner_price']) ?>">
                                                <span><?= format_time($show['show_time']) ?></span>
                                                <span class="show-screen-type"><?= htmlspecialchars($show['screen_type']) ?></span>
                                            </a>
                                        <?php endforeach; ?>
                                    </div>
                                </div>
                            </div>
                        </div>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </div>
    <?php else: ?>
        <!-- TMDB Global Discovery Notice (Zero fake Notify UI) -->
        <div class="my-5 p-4 p-md-5 rounded-3 text-center bg-card-surface border border-secondary border-opacity-25">
            <div class="d-inline-flex align-items-center justify-content-center rounded-circle mb-3" style="width: 60px; height: 60px; background: var(--accent-subtle); border: 1px solid var(--accent-border); color: var(--accent-light);">
                <i class="bi bi-globe2 fs-3"></i>
            </div>
            <h4 class="text-white fw-bold mb-2">Global Movie Discovery (TMDB)</h4>
            <p class="text-secondary small mx-auto mb-4" style="max-width: 620px;">
                This film is fetched from The Movie Database (TMDB). Auditorium screenings have not yet been scheduled in local participating multiplexes.
            </p>
            <div class="d-flex justify-content-center gap-3 flex-wrap">
                <a href="<?= base_url('movies.php?status=now_showing') ?>" class="btn btn-gold px-4 py-2">
                    <i class="bi bi-ticket-perforated-fill"></i>View Now Showing
                </a>
                <a href="<?= base_url('theatres.php') ?>" class="btn btn-outline-gold px-4 py-2">
                    <i class="bi bi-building"></i>Explore Multiplexes
                </a>
            </div>
        </div>
    <?php endif; ?>
</div>

<?php include __DIR__ . '/includes/footer.php'; ?>
