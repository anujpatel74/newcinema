<?php
/**
 * CINEMA BOOKING - Movie Listing & Multi-Faceted Filters
 * Supports combined Status, Genre, Language, and Search filtering.
 */

require_once __DIR__ . '/includes/functions.php';
require_once __DIR__ . '/backend/movie-process.php';

$pageTitle = 'Explore Movies - In Theatres & Upcoming Releases';

$status = $_GET['status'] ?? null;
$genre = $_GET['genre'] ?? null;
$language = $_GET['language'] ?? null;
$search = $_GET['q'] ?? null;

$movies = get_all_movies($status, $genre, $language, $search);
$genreOptions = array_slice(array_keys(get_genre_summary(10)), 0, 7);
$languageOptions = get_available_languages();

$extraJs = '<script src="' . asset_url('js/booking.js') . '"></script>';

include __DIR__ . '/includes/header.php';
?>

<div class="container mb-5">
    <div class="page-header-wrap">
        <div class="d-flex flex-column flex-md-row justify-content-between align-items-md-center gap-3">
            <div>
                <span class="badge-gold-soft mb-2"><i class="bi bi-collection-play"></i> Cinema Catalogue</span>
                <h1 class="page-title">
                    <?= $status === 'coming_soon' ? 'Coming Soon to Cinemas' : ($status === 'now_showing' ? 'Now Showing in Theatres' : 'Explore Movies') ?>
                </h1>
                <p class="page-subtitle">
                    <?= !empty($search) ? 'Search results for "' . htmlspecialchars($search) . '" (' . count($movies) . ' titles found)' : 'Browse current blockbusters, IMAX premieres, and upcoming releases.' ?>
                </p>
            </div>

            <form class="d-flex" action="<?= base_url('movies.php') ?>" method="GET" style="min-width: 280px; max-width: 360px;">
                <div class="input-group bg-surface border border-secondary border-opacity-25 rounded-2 overflow-hidden w-100">
                    <span class="input-group-text bg-transparent border-0 text-gold ps-3"><i class="bi bi-search"></i></span>
                    <input type="text" name="q" class="form-control bg-transparent border-0 text-white shadow-none ps-2" placeholder="Search movies by title..." value="<?= htmlspecialchars($search ?? '') ?>" style="font-size: 0.875rem;">
                    <?php if ($status): ?><input type="hidden" name="status" value="<?= htmlspecialchars($status) ?>"><?php endif; ?>
                    <?php if (!empty($search)): ?>
                        <a href="<?= base_url('movies.php' . ($status ? '?status=' . urlencode($status) : '')) ?>" class="btn btn-sm btn-link text-secondary text-decoration-none d-flex align-items-center pe-3" title="Clear Search">
                            <i class="bi bi-x-circle"></i>
                        </a>
                    <?php endif; ?>
                </div>
            </form>
        </div>
    </div>

    <!-- Combined Multi-Faceted Filter Bar: Status + Genre + Language -->
    <div class="p-3 rounded-3 mb-4 bg-card-surface border border-secondary border-opacity-25">
        <div class="d-flex flex-wrap align-items-center justify-content-between gap-3 mb-3">
            <div class="filter-segmented-rail">
                <button type="button" class="filter-seg-btn movie-status-btn <?= empty($status) ? 'active' : '' ?>" data-filter-status="all">All Titles</button>
                <button type="button" class="filter-seg-btn movie-status-btn <?= $status === 'now_showing' ? 'active' : '' ?>" data-filter-status="now_showing">
                    <i class="bi bi-play-circle-fill me-1 text-gold"></i>Now Showing
                </button>
                <button type="button" class="filter-seg-btn movie-status-btn <?= $status === 'coming_soon' ? 'active' : '' ?>" data-filter-status="coming_soon">
                    <i class="bi bi-calendar-event me-1"></i>Coming Soon
                </button>
            </div>

            <div class="d-flex align-items-center gap-2 flex-wrap">
                <span class="text-secondary fs-xs text-uppercase letter-spacing fw-semibold me-1"><i class="bi bi-translate text-gold me-1"></i>Language:</span>
                <button type="button" class="filter-chip-btn movie-lang-btn <?= empty($language) ? 'active' : '' ?>" data-filter-lang="all">All</button>
                <?php foreach ($languageOptions as $langOpt): ?>
                    <button type="button" class="filter-chip-btn movie-lang-btn <?= strcasecmp((string)$language, $langOpt) === 0 ? 'active' : '' ?>" data-filter-lang="<?= htmlspecialchars($langOpt) ?>"><?= htmlspecialchars($langOpt) ?></button>
                <?php endforeach; ?>
            </div>
        </div>

        <div class="d-flex align-items-center gap-2 flex-wrap pt-2 border-top border-secondary border-opacity-25">
            <span class="text-secondary fs-xs text-uppercase letter-spacing fw-semibold me-1"><i class="bi bi-funnel text-gold me-1"></i>Genre:</span>
            <button type="button" class="filter-chip-btn movie-genre-btn <?= empty($genre) ? 'active' : '' ?>" data-filter-genre="all">All Genres</button>
            <?php foreach ($genreOptions as $gOpt): ?>
                <button type="button" class="filter-chip-btn movie-genre-btn <?= strcasecmp((string)$genre, $gOpt) === 0 ? 'active' : '' ?>" data-filter-genre="<?= htmlspecialchars($gOpt) ?>"><?= htmlspecialchars($gOpt) ?></button>
            <?php endforeach; ?>
        </div>
    </div>

    <?php if (empty($movies)): ?>
        <div class="p-5 text-center my-5 rounded-3 bg-card-surface border border-secondary border-opacity-25">
            <div class="fs-1 text-gold mb-3"><i class="bi bi-film"></i></div>
            <h4 class="text-white fw-semibold">No Movies Found</h4>
            <p class="text-secondary small mb-4">We could not find any titles matching your current filter or search criteria.</p>
            <a href="<?= base_url('movies.php') ?>" class="btn btn-gold px-4">
                <i class="bi bi-arrow-counterclockwise me-1"></i> Reset Filters
            </a>
        </div>
    <?php else: ?>
        <div class="row row-cols-2 row-cols-md-3 row-cols-lg-4 g-3 g-md-4" id="moviesCatalogGrid">
            <?php foreach ($movies as $movie): ?>
                <div class="col filterable-movie-col"
                     data-genre="<?= htmlspecialchars($movie['genre']) ?>"
                     data-status="<?= htmlspecialchars($movie['status']) ?>"
                     data-language="<?= htmlspecialchars($movie['language']) ?>">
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
                                <span class="badge-dark-clean"><?= $movie['status'] === 'coming_soon' ? format_date($movie['release_date'], 'M Y') : '2D / IMAX' ?></span>
                            </div>
                            <div class="movie-card-action">
                                <?php if ($movie['status'] === 'now_showing'): ?>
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
                                <?php else: ?>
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
                                <?php endif; ?>
                            </div>
                        </div>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>

        <div id="catalogFilterEmpty" class="p-5 text-center my-4 rounded-3 bg-card-surface border border-secondary border-opacity-25 d-none">
            <div class="fs-1 text-gold mb-3"><i class="bi bi-film"></i></div>
            <h4 class="text-white fw-semibold">No Matching Movies</h4>
            <p class="text-secondary small mb-3">No titles match that Status + Genre + Language combination.</p>
            <button type="button" id="btnResetCatalogFilters" class="btn btn-gold px-4">Reset All Filters</button>
        </div>
    <?php endif; ?>
</div>

<?php include __DIR__ . '/includes/footer.php'; ?>
