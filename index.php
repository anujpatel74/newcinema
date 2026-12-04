<?php
/**
 * CINEMA BOOKING - Homepage
 * Deep Black (#080808) & Champagne Gold (#C69B45 / #E5C77E)
 * Sections:
 *  1. Hero Movie Slider (preserved & upgraded)
 *  2. Now Showing
 *  3. Trending Movies (horizontal carousel)
 *  4. Coming Soon
 *  5. Browse by Genre
 *  6. Why Choose Cinema Booking?
 */

require_once __DIR__ . '/includes/functions.php';
require_once __DIR__ . '/backend/movie-process.php';

$pageTitle = 'Premium Cinema & Instant Ticket Booking';
$isHeroPage = true;

$featuredMovies = get_featured_movies();
$trendingMovies = get_trending_movies(8);
$nowShowing = get_now_showing_movies(8);
$comingSoon = get_coming_soon_movies(4);
$genreSummary = get_genre_summary(8);

if (empty($featuredMovies) && !empty($nowShowing)) {
    $featuredMovies = array_slice($nowShowing, 0, 5);
}

$filterGenres = array_slice(array_keys($genreSummary), 0, 6);
if (empty($filterGenres)) {
    $filterGenres = ['Action', 'Drama', 'Sci-Fi', 'Thriller', 'Adventure'];
}
$filterLangs = array_slice(get_available_languages(), 0, 5);

$genreIcons = [
    'Action'    => 'bi-lightning-charge',
    'Sci-Fi'    => 'bi-stars',
    'Drama'     => 'bi-mask',
    'Thriller'  => 'bi-eye',
    'Adventure' => 'bi-compass',
    'Romance'   => 'bi-heart',
    'Comedy'    => 'bi-emoji-laughing',
    'Crime'     => 'bi-shield-exclamation',
    'Fantasy'   => 'bi-magic',
    'Family'    => 'bi-people'
];

$extraJs = '<script src="' . asset_url('js/hero-slider.js') . '"></script>';

include __DIR__ . '/includes/header.php';
?>

<!-- ========================================================
     1. FULL-WIDTH CINEMATIC GOLD HERO SHOWCASE SLIDER
     ======================================================== -->
<?php if (!empty($featuredMovies)): ?>
<section class="hero-showcase" id="heroShowcaseSlider" tabindex="0" aria-roledescription="carousel" aria-label="Featured Movies Showcase">
    <div class="hero-slides-track">
        <?php foreach ($featuredMovies as $idx => $movie): ?>
            <?php
                $backdropSrc = movie_backdrop_url($movie['backdrop_url'], $movie['poster_url']);
                $posterSrc   = movie_poster_url($movie['poster_url']);
                $placeholder = asset_url('images/poster-placeholder.svg');
            ?>
            <div class="hero-slide <?= $idx === 0 ? 'is-active' : '' ?>" data-slide-index="<?= $idx ?>">
                <div class="hero-backdrop-layer">
                    <img src="<?= $backdropSrc ?>"
                         alt="<?= htmlspecialchars($movie['title']) ?> backdrop"
                         class="hero-backdrop-img"
                         onerror="this.onerror=null; this.src='<?= $placeholder ?>';">
                    <div class="hero-gradient-overlay"></div>
                </div>

                <div class="container hero-inner-container">
                    <div class="row align-items-center w-100 g-4">
                        <!-- Left Details Column -->
                        <div class="col-lg-7 col-md-8">
                            <div class="hero-eyebrow">
                                <span class="hero-live-dot"></span>
                                <span><?= $movie['status'] === 'coming_soon' ? 'UPCOMING PREMIERE' : 'NOW SCREENING &bull; FEATURED' ?></span>
                            </div>

                            <h1 class="hero-title"><?= htmlspecialchars($movie['title']) ?></h1>

                            <div class="hero-meta-bar">
                                <?php if (!empty($movie['rating']) && (float)$movie['rating'] > 0): ?>
                                    <span class="hero-rating-pill">
                                        <i class="bi bi-star-fill text-gold"></i>
                                        <?= number_format((float)$movie['rating'], 1) ?>/10 IMDb
                                    </span>
                                <?php endif; ?>
                                <span><i class="bi bi-clock me-1 text-gold"></i><?= format_duration((int)$movie['duration_mins']) ?></span>
                                <span class="badge-dark-clean"><?= htmlspecialchars($movie['certificate'] ?: 'UA') ?></span>
                                <span><?= htmlspecialchars($movie['language']) ?></span>
                                <span class="text-gold-light">&bull; <?= htmlspecialchars($movie['genre']) ?></span>
                            </div>

                            <p class="hero-synopsis">
                                <?= htmlspecialchars($movie['description']) ?>
                            </p>

                            <div class="hero-actions d-flex align-items-center gap-3 flex-wrap">
                                <a href="<?= base_url('movie-details.php?id=' . (int)$movie['id']) ?>" class="btn btn-gold px-4 py-2">
                                    <i class="bi bi-ticket-perforated-fill"></i>
                                    <span>Book Tickets</span>
                                </a>

                                <?php if (!empty($movie['trailer_url'])): ?>
                                    <button type="button"
                                            class="btn btn-outline-gold px-4 py-2"
                                            data-bs-toggle="modal"
                                            data-bs-target="#trailerModal"
                                            data-movie-title="<?= htmlspecialchars($movie['title']) ?>"
                                            data-trailer-url="<?= htmlspecialchars($movie['trailer_url']) ?>">
                                        <i class="bi bi-play-circle text-gold"></i>
                                        <span>Watch Trailer</span>
                                    </button>
                                <?php endif; ?>
                            </div>
                        </div>

                        <!-- Right 3D Poster Presentation -->
                        <div class="col-lg-5 col-md-4 d-none d-md-flex hero-poster-stage">
                            <a href="<?= base_url('movie-details.php?id=' . (int)$movie['id']) ?>" class="hero-poster-3d" title="View <?= htmlspecialchars($movie['title']) ?>">
                                <img src="<?= $posterSrc ?>"
                                     alt="<?= htmlspecialchars($movie['title']) ?> poster"
                                     onerror="this.onerror=null; this.src='<?= $placeholder ?>';">
                                <div class="hero-poster-reflection"></div>
                            </a>
                        </div>
                    </div>
                </div>
            </div>
        <?php endforeach; ?>
    </div>

    <?php if (count($featuredMovies) > 1): ?>
        <button type="button" class="hero-nav-arrow hero-nav-prev" aria-label="Previous slide">
            <i class="bi bi-chevron-left"></i>
        </button>
        <button type="button" class="hero-nav-arrow hero-nav-next" aria-label="Next slide">
            <i class="bi bi-chevron-right"></i>
        </button>

        <div class="hero-controls-bar">
            <div class="container">
                <div class="hero-dots" role="tablist" aria-label="Hero slide indicators">
                    <?php foreach ($featuredMovies as $idx => $m): ?>
                        <button type="button"
                                class="hero-dot <?= $idx === 0 ? 'is-active' : '' ?>"
                                aria-label="Go to slide <?= $idx + 1 ?>: <?= htmlspecialchars($m['title']) ?>"></button>
                    <?php endforeach; ?>
                </div>

                <div class="hero-slide-counter">
                    <span class="active-num">01</span> / <?= sprintf('%02d', count($featuredMovies)) ?>
                </div>
            </div>
        </div>
    <?php endif; ?>
</section>
<?php endif; ?>

<div class="container my-5">

    <!-- ========================================================
         2. NOW SHOWING DISCOVERY SECTION
         ======================================================== -->
    <section class="mb-5" data-reveal>
        <div class="d-flex flex-column flex-md-row justify-content-between align-items-md-end gap-3 mb-3">
            <div>
                <div class="d-flex align-items-center gap-2">
                    <h2 class="section-heading-editorial">Now Showing</h2>
                    <span class="section-count-badge"><?= count($nowShowing) ?> Titles</span>
                </div>
                <p class="text-secondary small mb-0">Filter by genre or language and book your preferred seats</p>
            </div>
            <a href="<?= base_url('movies.php?status=now_showing') ?>" class="btn btn-outline-gold btn-sm">
                View All <i class="bi bi-arrow-right ms-1"></i>
            </a>
        </div>

        <!-- Inline Quick Genre & Language Filter Strip -->
        <div class="p-3 rounded-3 mb-4 d-flex flex-column flex-lg-row justify-content-between align-items-lg-center gap-3 bg-card-surface border border-secondary border-opacity-25">
            <div class="d-flex flex-wrap align-items-center gap-2">
                <span class="text-secondary fs-xs text-uppercase letter-spacing me-1"><i class="bi bi-funnel text-gold me-1"></i>Genre:</span>
                <button type="button" class="filter-chip-btn home-filter-btn active" data-home-filter="all">All</button>
                <?php foreach ($filterGenres as $g): ?>
                    <button type="button" class="filter-chip-btn home-filter-btn" data-home-filter="<?= htmlspecialchars($g) ?>"><?= htmlspecialchars($g) ?></button>
                <?php endforeach; ?>
            </div>

            <?php if (!empty($filterLangs)): ?>
                <div class="d-flex flex-wrap align-items-center gap-2">
                    <span class="text-secondary fs-xs text-uppercase letter-spacing me-1"><i class="bi bi-translate text-gold me-1"></i>Language:</span>
                    <?php foreach ($filterLangs as $l): ?>
                        <a href="<?= base_url('movies.php?language=' . urlencode($l)) ?>" class="filter-pill"><?= htmlspecialchars($l) ?></a>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </div>

        <?php if (empty($nowShowing)): ?>
            <div class="p-5 text-center rounded-3 bg-card-surface border border-secondary border-opacity-25">
                <i class="bi bi-film fs-1 text-gold mb-2 d-block"></i>
                <h5 class="text-white fw-bold">No Movies Currently Scheduled</h5>
                <p class="text-secondary small mb-3">Explore our upcoming releases or full catalog.</p>
                <a href="<?= base_url('movies.php') ?>" class="btn btn-gold btn-sm px-4">Explore Catalog</a>
            </div>
        <?php else: ?>
            <div class="row row-cols-2 row-cols-md-3 row-cols-lg-4 g-3 g-md-4" id="homeNowShowingGrid">
                <?php foreach ($nowShowing as $movie): ?>
                    <div class="col home-movie-item" data-genre="<?= htmlspecialchars($movie['genre']) ?>">
                        <div class="movie-grid-card">
                            <a href="<?= base_url('movie-details.php?id=' . (int)$movie['id']) ?>" class="movie-poster-container">
                                <img src="<?= movie_poster_url($movie['poster_url']) ?>"
                                     alt="<?= htmlspecialchars($movie['title']) ?>"
                                     class="movie-poster-img"
                                     loading="lazy"
                                     onerror="this.onerror=null; this.src='<?= asset_url('images/poster-placeholder.svg') ?>';">
                                <div class="poster-meta-strip">
                                    <span class="poster-rating">
                                        <i class="bi bi-star-fill"></i> <?= number_format((float)$movie['rating'], 1) ?>
                                    </span>
                                    <span class="poster-cert"><?= htmlspecialchars($movie['certificate'] ?: 'UA') ?></span>
                                </div>
                            </a>

                            <div class="movie-card-content">
                                <h3 class="movie-title">
                                    <a href="<?= base_url('movie-details.php?id=' . (int)$movie['id']) ?>" title="<?= htmlspecialchars($movie['title']) ?>">
                                        <?= htmlspecialchars($movie['title']) ?>
                                    </a>
                                </h3>
                                <div class="movie-genre d-flex align-items-center justify-content-between">
                                    <span><?= htmlspecialchars($movie['genre']) ?></span>
                                    <span><?= htmlspecialchars($movie['language']) ?></span>
                                </div>
                                <div class="d-flex align-items-center justify-content-between text-secondary mb-3 fs-xs">
                                    <span><i class="bi bi-clock text-gold me-1"></i><?= format_duration((int)$movie['duration_mins']) ?></span>
                                    <span class="badge-dark-clean">2D / IMAX</span>
                                </div>
                                <div class="movie-card-action">
                                    <a href="<?= base_url('movie-details.php?id=' . (int)$movie['id']) ?>" class="btn-book-card">
                                        <i class="bi bi-ticket-perforated-fill"></i><span>Book Tickets</span>
                                    </a>
                                    <?php if (!empty($movie['trailer_url'])): ?>
                                        <button type="button"
                                                class="btn-details-card flex-grow-0 px-3"
                                                data-bs-toggle="modal"
                                                data-bs-target="#trailerModal"
                                                data-movie-title="<?= htmlspecialchars($movie['title']) ?>"
                                                data-trailer-url="<?= htmlspecialchars($movie['trailer_url']) ?>"
                                                title="Watch <?= htmlspecialchars($movie['title']) ?> Trailer">
                                            <i class="bi bi-play-circle-fill text-gold"></i><span>Trailer</span>
                                        </button>
                                    <?php endif; ?>
                                </div>
                            </div>
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>

            <div id="homeFilterEmpty" class="p-5 text-center rounded-3 bg-card-surface border border-secondary border-opacity-25 mt-3 d-none">
                <i class="bi bi-search fs-2 text-gold mb-2 d-block"></i>
                <h6 class="text-white fw-bold mb-1">No Matching Movies in Quick Showcase</h6>
                <p class="text-secondary small mb-3">Reset the quick genre filter or browse the complete catalogue.</p>
                <button type="button" class="btn btn-gold btn-sm px-4" onclick="document.querySelector('[data-home-filter=all]').click()">Show All Now Showing</button>
            </div>
        <?php endif; ?>
    </section>

    <!-- ========================================================
         3. TRENDING MOVIES HORIZONTAL CAROUSEL
         ======================================================== -->
    <?php if (!empty($trendingMovies)): ?>
    <section class="mb-5" data-reveal>
        <div class="d-flex justify-content-between align-items-end gap-3 mb-3">
            <div>
                <div class="d-flex align-items-center gap-2">
                    <h2 class="section-heading-editorial">Trending Movies</h2>
                    <span class="section-count-badge">Top Picks</span>
                </div>
                <p class="text-secondary small mb-0">Most booked blockbusters across participating multiplexes</p>
            </div>
            <div class="d-flex align-items-center gap-2">
                <button type="button" class="carousel-btn-circle" id="trendingPrevBtn" aria-label="Scroll trending left">
                    <i class="bi bi-chevron-left"></i>
                </button>
                <button type="button" class="carousel-btn-circle" id="trendingNextBtn" aria-label="Scroll trending right">
                    <i class="bi bi-chevron-right"></i>
                </button>
            </div>
        </div>

        <div class="trending-carousel-shell">
            <div class="trending-carousel-track" id="trendingCarouselTrack">
                <?php foreach ($trendingMovies as $rank => $tMovie): ?>
                    <div class="trending-slide-item">
                        <div class="trending-card">
                            <span class="trending-rank-tag">#<?= sprintf('%02d', $rank + 1) ?></span>

                            <a href="<?= base_url('movie-details.php?id=' . (int)$tMovie['id']) ?>" class="trending-poster-box">
                                <img src="<?= movie_poster_url($tMovie['poster_url']) ?>"
                                     alt="<?= htmlspecialchars($tMovie['title']) ?>"
                                     loading="lazy"
                                     onerror="this.onerror=null; this.src='<?= asset_url('images/poster-placeholder.svg') ?>';">
                                <div class="trending-hover-meta">
                                    <span class="poster-rating">
                                        <i class="bi bi-star-fill"></i> <?= number_format((float)$tMovie['rating'], 1) ?>
                                    </span>
                                    <span class="poster-cert"><?= htmlspecialchars($tMovie['certificate'] ?: 'UA') ?></span>
                                </div>
                            </a>

                            <div class="movie-card-content">
                                <h3 class="movie-title" title="<?= htmlspecialchars($tMovie['title']) ?>">
                                    <a href="<?= base_url('movie-details.php?id=' . (int)$tMovie['id']) ?>"><?= htmlspecialchars($tMovie['title']) ?></a>
                                </h3>
                                <div class="movie-genre d-flex align-items-center justify-content-between mb-1">
                                    <span><?= htmlspecialchars($tMovie['genre']) ?></span>
                                    <span><?= htmlspecialchars($tMovie['language']) ?></span>
                                </div>
                                <div class="text-secondary fs-xs mb-3 d-flex align-items-center justify-content-between">
                                    <span><i class="bi bi-clock text-gold me-1"></i><?= format_duration((int)$tMovie['duration_mins']) ?></span>
                                    <span><?= format_date($tMovie['release_date'], 'd M') ?></span>
                                </div>
                                <div class="movie-card-action">
                                    <a href="<?= base_url('movie-details.php?id=' . (int)$tMovie['id']) ?>" class="btn-book-card">
                                        <i class="bi bi-ticket-perforated-fill"></i><span>Book Tickets</span>
                                    </a>
                                    <?php if (!empty($tMovie['trailer_url'])): ?>
                                        <button type="button"
                                                class="btn-details-card flex-grow-0 px-3"
                                                data-bs-toggle="modal"
                                                data-bs-target="#trailerModal"
                                                data-movie-title="<?= htmlspecialchars($tMovie['title']) ?>"
                                                data-trailer-url="<?= htmlspecialchars($tMovie['trailer_url']) ?>"
                                                title="Watch <?= htmlspecialchars($tMovie['title']) ?> Trailer">
                                            <i class="bi bi-play-circle-fill text-gold"></i><span>Trailer</span>
                                        </button>
                                    <?php endif; ?>
                                </div>
                            </div>
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>
        </div>
    </section>
    <?php endif; ?>

    <!-- ========================================================
         4. COMING SOON SECTION
         ======================================================== -->
    <section class="mb-5" data-reveal>
        <div class="d-flex justify-content-between align-items-end gap-3 mb-3">
            <div>
                <div class="d-flex align-items-center gap-2">
                    <h2 class="section-heading-editorial">Coming Soon</h2>
                    <span class="section-count-badge"><?= count($comingSoon) ?> Upcoming</span>
                </div>
                <p class="text-secondary small mb-0">Upcoming premiere slate arriving soon in theatres</p>
            </div>
            <a href="<?= base_url('movies.php?status=coming_soon') ?>" class="btn btn-outline-gold btn-sm">
                View All <i class="bi bi-arrow-right ms-1"></i>
            </a>
        </div>

        <?php if (!empty($comingSoon)): ?>
            <div class="row row-cols-2 row-cols-md-3 row-cols-lg-4 g-3 g-md-4">
                <?php foreach ($comingSoon as $movie): ?>
                    <div class="col">
                        <div class="movie-grid-card">
                            <a href="<?= base_url('movie-details.php?id=' . (int)$movie['id']) ?>" class="movie-poster-container">
                                <img src="<?= movie_poster_url($movie['poster_url']) ?>"
                                     alt="<?= htmlspecialchars($movie['title']) ?>"
                                     class="movie-poster-img"
                                     loading="lazy"
                                     onerror="this.onerror=null; this.src='<?= asset_url('images/poster-placeholder.svg') ?>';">
                                <div class="poster-meta-strip">
                                    <span class="text-gold-light fw-medium fs-xs">
                                        <i class="bi bi-calendar3 me-1"></i><?= format_date($movie['release_date'], 'd M Y') ?>
                                    </span>
                                    <span class="poster-cert"><?= htmlspecialchars($movie['certificate'] ?: 'UA') ?></span>
                                </div>
                            </a>

                            <div class="movie-card-content">
                                <h3 class="movie-title">
                                    <a href="<?= base_url('movie-details.php?id=' . (int)$movie['id']) ?>" title="<?= htmlspecialchars($movie['title']) ?>">
                                        <?= htmlspecialchars($movie['title']) ?>
                                    </a>
                                </h3>
                                <div class="movie-genre d-flex align-items-center justify-content-between">
                                    <span><?= htmlspecialchars($movie['genre']) ?></span>
                                    <span><?= htmlspecialchars($movie['language']) ?></span>
                                </div>
                                <div class="d-flex align-items-center justify-content-between text-secondary mb-2 fs-xs">
                                    <span><i class="bi bi-clock text-gold me-1"></i><?= format_duration((int)$movie['duration_mins']) ?></span>
                                    <span class="badge-dark-clean"><?= format_date($movie['release_date'], 'M Y') ?></span>
                                </div>
                                <p class="movie-synopsis-snippet"><?= htmlspecialchars($movie['description']) ?></p>

                                <div class="movie-card-action">
                                    <?php if (!empty($movie['trailer_url'])): ?>
                                        <button type="button"
                                                class="btn-details-card"
                                                data-bs-toggle="modal"
                                                data-bs-target="#trailerModal"
                                                data-movie-title="<?= htmlspecialchars($movie['title']) ?>"
                                                data-trailer-url="<?= htmlspecialchars($movie['trailer_url']) ?>">
                                            <i class="bi bi-play-circle text-gold"></i><span>Trailer</span>
                                        </button>
                                    <?php endif; ?>
                                    <a href="<?= base_url('movie-details.php?id=' . (int)$movie['id']) ?>" class="btn-details-card">
                                        Details
                                    </a>
                                </div>
                            </div>
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
    </section>

    <!-- ========================================================
         5. BROWSE BY GENRE SECTION
         ======================================================== -->
    <?php if (!empty($genreSummary)): ?>
    <section class="mb-5" data-reveal>
        <div class="d-flex justify-content-between align-items-end gap-3 mb-3">
            <div>
                <h2 class="section-heading-editorial">Browse by Genre</h2>
                <p class="text-secondary small mb-0">Jump straight to your favourite cinema categories</p>
            </div>
            <a href="<?= base_url('movies.php') ?>" class="btn btn-outline-gold btn-sm">
                Full Catalog <i class="bi bi-arrow-right ms-1"></i>
            </a>
        </div>

        <div class="row row-cols-2 row-cols-md-4 g-3">
            <?php foreach ($genreSummary as $genreName => $titleCount): ?>
                <?php $iconClass = $genreIcons[$genreName] ?? 'bi-film'; ?>
                <div class="col">
                    <a href="<?= base_url('movies.php?genre=' . urlencode($genreName)) ?>" class="genre-browse-card h-100">
                        <div class="d-flex align-items-center gap-3 overflow-hidden">
                            <span class="genre-icon-circle"><i class="bi <?= $iconClass ?>"></i></span>
                            <div class="overflow-hidden">
                                <div class="text-white fw-bold text-truncate"><?= htmlspecialchars($genreName) ?></div>
                                <div class="text-secondary fs-xs num-font"><?= (int)$titleCount ?> Title<?= $titleCount > 1 ? 's' : '' ?></div>
                            </div>
                        </div>
                        <i class="bi bi-chevron-right text-gold fs-sm flex-shrink-0"></i>
                    </a>
                </div>
            <?php endforeach; ?>
        </div>
    </section>
    <?php endif; ?>

    <!-- ========================================================
         6. WHY CHOOSE CINEMA BOOKING?
         ======================================================== -->
    <section class="mb-5" data-reveal>
        <div class="mb-4">
            <h2 class="section-heading-editorial">Why Choose Cinema Booking?</h2>
            <p class="text-secondary small mb-0">Multiplex comfort, live seat locking, and verified digital ticketing</p>
        </div>

        <div class="cinema-tech-strip mb-4">
            <div class="cinema-tech-item">
                <div class="tech-icon-wrap"><i class="bi bi-badge-hd"></i></div>
                <div class="tech-details">
                    <span class="tech-title">IMAX&reg; Dual Laser</span>
                    <span class="tech-desc">4K projection &amp; deep contrast</span>
                </div>
            </div>
            <div class="cinema-tech-divider"></div>
            <div class="cinema-tech-item">
                <div class="tech-icon-wrap"><i class="bi bi-soundwave"></i></div>
                <div class="tech-details">
                    <span class="tech-title">Dolby Atmos&reg;</span>
                    <span class="tech-desc">64-channel spatial audio</span>
                </div>
            </div>
            <div class="cinema-tech-divider"></div>
            <div class="cinema-tech-item">
                <div class="tech-icon-wrap"><i class="bi bi-gem"></i></div>
                <div class="tech-details">
                    <span class="tech-title">VIP Gold Recliners</span>
                    <span class="tech-desc">Luxury seating &amp; lounge entry</span>
                </div>
            </div>
            <div class="cinema-tech-divider"></div>
            <div class="cinema-tech-item">
                <div class="tech-icon-wrap"><i class="bi bi-shield-check"></i></div>
                <div class="tech-details">
                    <span class="tech-title">Razorpay Secured</span>
                    <span class="tech-desc">UPI, Cards &amp; NetBanking verified</span>
                </div>
            </div>
        </div>

        <div class="row g-4">
            <div class="col-md-4">
                <div class="luxury-feature-card">
                    <div class="step-index-badge">01</div>
                    <h5 class="text-white fw-bold mb-2">Select Show &amp; Cinema</h5>
                    <p class="text-secondary small mb-0">
                        Compare formats across IMAX Laser, 4DX, and Dolby Atmos auditoriums by city and date.
                    </p>
                </div>
            </div>
            <div class="col-md-4">
                <div class="luxury-feature-card">
                    <div class="step-index-badge">02</div>
                    <h5 class="text-white fw-bold mb-2">10-Minute Live Seat Lock</h5>
                    <p class="text-secondary small mb-0">
                        Row-level MySQL concurrency locks reserve your chosen seats exclusively while you complete checkout.
                    </p>
                </div>
            </div>
            <div class="col-md-4">
                <div class="luxury-feature-card">
                    <div class="step-index-badge">03</div>
                    <h5 class="text-white fw-bold mb-2">Verified Digital Boarding Pass</h5>
                    <p class="text-secondary small mb-0">
                        Pay securely through server-verified Razorpay checkout and download or print your QR admission pass.
                    </p>
                </div>
            </div>
        </div>
    </section>

</div>

<script>
document.addEventListener('DOMContentLoaded', () => {
    const filterBtns = document.querySelectorAll('.home-filter-btn');
    const items = document.querySelectorAll('.home-movie-item');
    const emptyState = document.getElementById('homeFilterEmpty');

    if (filterBtns.length && items.length) {
        filterBtns.forEach(btn => {
            btn.addEventListener('click', () => {
                filterBtns.forEach(b => b.classList.remove('active'));
                btn.classList.add('active');

                const target = btn.getAttribute('data-home-filter');
                let visibleCount = 0;

                items.forEach(item => {
                    const genre = (item.getAttribute('data-genre') || '').toLowerCase();
                    const matches = (target === 'all' || genre.includes(target.toLowerCase()));
                    item.style.display = matches ? '' : 'none';
                    if (matches) visibleCount++;
                });

                if (emptyState) {
                    emptyState.classList.toggle('d-none', visibleCount > 0);
                }
            });
        });
    }
});
</script>

<?php include __DIR__ . '/includes/footer.php'; ?>
