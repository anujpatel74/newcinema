<?php
/**
 * CINEMA BOOKING - Admin Movie Management (CRUD)
 */

require_once __DIR__ . '/includes/auth-check.php';

$adminTitle = 'Manage Movies';
$pdo = getDBConnection();

$action = $_POST['action'] ?? $_GET['action'] ?? '';

// Handle Delete / Safe Archive Movie (preserves historical bookings & payments)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $action === 'delete') {
    require_admin_role(['superadmin', 'admin']);
    $token = $_POST['csrf_token'] ?? '';
    if (verify_csrf($token)) {
        $movieId = (int)($_POST['id'] ?? 0);
        if ($movieId > 0) {
            $bkCntStmt = $pdo->prepare("
                SELECT COUNT(*)
                FROM bookings b
                JOIN shows s ON b.show_id = s.id
                WHERE s.movie_id = ?
            ");
            $bkCntStmt->execute([$movieId]);
            if ((int)$bkCntStmt->fetchColumn() > 0) {
                $pdo->beginTransaction();
                $pdo->prepare("UPDATE movies SET status = 'archived', is_featured = 0 WHERE id = ?")->execute([$movieId]);
                $pdo->prepare("UPDATE shows SET status = 'cancelled' WHERE movie_id = ? AND status = 'active'")->execute([$movieId]);
                $pdo->commit();
                set_flash('warning', 'Movie archived and future shows cancelled to preserve historical booking & payment records.');
            } else {
                $pdo->beginTransaction();
                $pdo->prepare("DELETE FROM shows WHERE movie_id = ?")->execute([$movieId]);
                $pdo->prepare("DELETE FROM movies WHERE id = ?")->execute([$movieId]);
                $pdo->commit();
                set_flash('success', 'Movie removed from catalogue.');
            }
        }
    }
    redirect(base_url('admin/movies.php'));
}

// Handle Add / Edit Movie (allowed for superadmin, admin, manager)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && in_array($action, ['create', 'update'])) {
    require_admin_role(['superadmin', 'admin', 'manager']);
    $token = $_POST['csrf_token'] ?? '';
    if (!verify_csrf($token)) {
        set_flash('danger', 'Security token invalid.');
        redirect(base_url('admin/movies.php'));
    }

    $id = (int)($_POST['id'] ?? 0);
    $title = trim($_POST['title'] ?? '');
    $description = trim($_POST['description'] ?? '');
    $duration = max(30, min(400, (int)($_POST['duration_mins'] ?? 120)));
    $releaseDate = $_POST['release_date'] ?? date('Y-m-d');
    $genre = trim($_POST['genre'] ?? '');
    $language = trim($_POST['language'] ?? 'English');
    $rating = max(0.0, min(10.0, (float)($_POST['rating'] ?? 8.0)));
    $certificate = trim($_POST['certificate'] ?? 'UA');
    $posterUrl = trim($_POST['poster_url'] ?? '');
    $backdropUrl = trim($_POST['backdrop_url'] ?? '');
    $trailerUrl = trim($_POST['trailer_url'] ?? '');
    $status = in_array($_POST['status'] ?? '', ['now_showing', 'coming_soon', 'archived'], true) ? $_POST['status'] : 'now_showing';
    $isFeatured = ($status === 'archived') ? 0 : (isset($_POST['is_featured']) ? 1 : 0);

    // Generate slug
    $slug = strtolower(trim(preg_replace('/[^A-Za-z0-9-]+/', '-', $title), '-'));

    if (empty($title) || empty($description)) {
        set_flash('danger', 'Title and Description are required.');
        redirect(base_url('admin/movies.php'));
    }

    if (!is_valid_media_url($posterUrl, false)) {
        set_flash('danger', 'Invalid poster path or URL. Use a valid assets/ image path or http(s):// image URL.');
        redirect(base_url('admin/movies.php'));
    }

    if (!is_valid_media_url($backdropUrl, false)) {
        set_flash('danger', 'Invalid backdrop path or URL. Use a valid assets/ image path or http(s):// image URL.');
        redirect(base_url('admin/movies.php'));
    }

    if (!is_valid_trailer_url($trailerUrl)) {
        set_flash('danger', 'Invalid trailer URL. Only valid YouTube URLs (youtube.com / youtu.be) are permitted.');
        redirect(base_url('admin/movies.php'));
    }

    if ($action === 'create') {
        // Ensure slug is unique
        $checkStmt = $pdo->prepare("SELECT id FROM movies WHERE slug = ?");
        $checkStmt->execute([$slug]);
        if ($checkStmt->fetch()) {
            $slug .= '-' . rand(10, 99);
        }

        $stmt = $pdo->prepare("
            INSERT INTO movies (
                title, slug, description, duration_mins, release_date,
                genre, language, rating, certificate, poster_url,
                backdrop_url, trailer_url, status, is_featured
            ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
        ");
        $stmt->execute([
            $title, $slug, $description, $duration, $releaseDate,
            $genre, $language, $rating, $certificate, $posterUrl,
            $backdropUrl, $trailerUrl, $status, $isFeatured
        ]);
        set_flash('success', "Movie '{$title}' created successfully.");
    } elseif ($action === 'update' && $id > 0) {
        $stmt = $pdo->prepare("
            UPDATE movies SET
                title = ?, description = ?, duration_mins = ?, release_date = ?,
                genre = ?, language = ?, rating = ?, certificate = ?, poster_url = ?,
                backdrop_url = ?, trailer_url = ?, status = ?, is_featured = ?
            WHERE id = ?
        ");
        $stmt->execute([
            $title, $description, $duration, $releaseDate,
            $genre, $language, $rating, $certificate, $posterUrl,
            $backdropUrl, $trailerUrl, $status, $isFeatured, $id
        ]);
        set_flash('success', "Movie '{$title}' updated successfully.");
    }

    redirect(base_url('admin/movies.php'));
}

// Fetch all movies
$movies = $pdo->query("SELECT * FROM movies ORDER BY release_date DESC")->fetchAll();

include __DIR__ . '/includes/header.php';
?>

<div class="d-flex flex-wrap justify-content-between align-items-center gap-3 mb-4">
    <div>
        <h2 class="text-white fw-bold mb-1">Movie Catalogue</h2>
        <p class="text-secondary small mb-0">Manage now showing titles, coming soon releases, posters, and trailers</p>
    </div>
    <div class="d-flex flex-wrap gap-2 align-items-center">
        <input type="text" class="form-control form-control-sm cinematic-input" style="width: 210px;" placeholder="Filter movies..." data-table-search="#adminMoviesTable">
        <select class="form-select form-select-sm cinematic-input" style="width: 150px;" data-table-filter="#adminMoviesTable">
            <option value="">All Status</option>
            <option value="now_showing">Now Showing</option>
            <option value="coming_soon">Coming Soon</option>
            <option value="archived">Archived</option>
        </select>
        <button class="btn btn-admin-gold btn-sm px-3" data-bs-toggle="modal" data-bs-target="#movieModal" onclick="openCreateModal()">
            <i class="bi bi-plus-circle me-1"></i>Add Movie
        </button>
    </div>
</div>

<div class="admin-card">
    <div class="table-responsive">
        <table class="table admin-table admin-data-table" id="adminMoviesTable" data-page-size="8">
            <thead>
                <tr>
                    <th>Poster</th>
                    <th>Title & Genre</th>
                    <th>Runtime & Cert</th>
                    <th>Rating</th>
                    <th>Status</th>
                    <th>Featured</th>
                    <th class="text-end">Actions</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($movies as $m): ?>
                    <tr data-filter-val="<?= htmlspecialchars($m['status']) ?>">
                        <td style="width: 70px;">
                            <img src="<?= movie_poster_url($m['poster_url']) ?>" alt="<?= htmlspecialchars($m['title']) ?>" style="width: 48px; height: 72px; aspect-ratio: 2 / 3; object-fit: cover; border-radius: 6px;" onerror="this.onerror=null; this.src='<?= asset_url('images/poster-placeholder.svg') ?>';">
                        </td>
                        <td>
                            <h6 class="text-white fw-bold mb-1"><?= htmlspecialchars($m['title']) ?></h6>
                            <span class="text-secondary small"><?= htmlspecialchars($m['genre']) ?> &bull; <?= htmlspecialchars($m['language']) ?></span>
                        </td>
                        <td>
                            <span class="badge bg-secondary me-1"><?= htmlspecialchars($m['certificate']) ?></span>
                            <span class="text-light small"><?= format_duration((int)$m['duration_mins']) ?></span>
                        </td>
                        <td>
                            <span class="text-warning fw-bold"><i class="bi bi-star-fill me-1"></i><?= htmlspecialchars($m['rating']) ?></span>
                        </td>
                        <td>
                            <?php if ($m['status'] === 'now_showing'): ?>
                                <span class="badge bg-success bg-opacity-25 text-success">Now Showing</span>
                            <?php elseif ($m['status'] === 'archived'): ?>
                                <span class="badge bg-secondary bg-opacity-25 text-secondary">Archived</span>
                            <?php else: ?>
                                <span class="badge bg-warning bg-opacity-25 text-warning">Coming Soon</span>
                            <?php endif; ?>
                        </td>
                        <td>
                            <?= $m['is_featured'] ? '<i class="bi bi-check-circle-fill text-success fs-5"></i>' : '<span class="text-muted">-</span>' ?>
                        </td>
                        <td class="text-end">
                            <button type="button" class="btn btn-sm btn-outline-info rounded-circle me-1" data-movie="<?= htmlspecialchars(json_encode($m, JSON_UNESCAPED_UNICODE), ENT_QUOTES, 'UTF-8') ?>" onclick="openEditModalFromBtn(this)" title="Edit">
                                <i class="bi bi-pencil"></i>
                            </button>

                            <?php if (has_admin_role(['superadmin', 'admin']) && $m['status'] !== 'archived'): ?>
                            <form action="" method="POST" class="d-inline" onsubmit="return confirm('Delete or archive this movie? Historical bookings and payments are preserved.');">
                                <?= csrf_input() ?>
                                <input type="hidden" name="action" value="delete">
                                <input type="hidden" name="id" value="<?= $m['id'] ?>">
                                <button type="submit" class="btn btn-sm btn-outline-danger rounded-circle" title="Delete / Archive">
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

<!-- Add / Edit Movie Modal -->
<div class="modal fade" id="movieModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-lg">
        <div class="modal-content bg-dark border border-secondary border-opacity-50">
            <div class="modal-header border-secondary border-opacity-25">
                <h5 class="modal-title text-white" id="modalTitle">Add Movie</h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <form action="" method="POST">
                <?= csrf_input() ?>
                <input type="hidden" name="action" id="formAction" value="create">
                <input type="hidden" name="id" id="movieId" value="">

                <div class="modal-body">
                    <div class="row g-3">
                        <div class="col-md-8">
                            <label class="form-label text-white small fw-bold">Movie Title</label>
                            <input type="text" name="title" id="mTitle" class="form-control cinematic-input" required>
                        </div>
                        <div class="col-md-4">
                            <label class="form-label text-white small fw-bold">Rating (e.g. 8.5)</label>
                            <input type="number" step="0.1" name="rating" id="mRating" class="form-control cinematic-input" value="8.5">
                        </div>

                        <div class="col-12">
                            <label class="form-label text-white small fw-bold">Description / Synopsis</label>
                            <textarea name="description" id="mDesc" class="form-control cinematic-input" rows="3" required></textarea>
                        </div>

                        <div class="col-md-4">
                            <label class="form-label text-white small fw-bold">Duration (Minutes)</label>
                            <input type="number" name="duration_mins" id="mDuration" class="form-control cinematic-input" value="145" required>
                        </div>
                        <div class="col-md-4">
                            <label class="form-label text-white small fw-bold">Release Date</label>
                            <input type="date" name="release_date" id="mRelease" class="form-control cinematic-input" value="<?= date('Y-m-d') ?>" required>
                        </div>
                        <div class="col-md-4">
                            <label class="form-label text-white small fw-bold">Certificate</label>
                            <select name="certificate" id="mCert" class="form-select cinematic-input">
                                <option value="U">U (Universal)</option>
                                <option value="UA" selected>UA (Parental Guidance)</option>
                                <option value="A">A (Adults Only)</option>
                            </select>
                        </div>

                        <div class="col-md-6">
                            <label class="form-label text-white small fw-bold">Genre</label>
                            <input type="text" name="genre" id="mGenre" class="form-control cinematic-input" placeholder="Action, Sci-Fi, Adventure" required>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label text-white small fw-bold">Language</label>
                            <input type="text" name="language" id="mLang" class="form-control cinematic-input" value="English" required>
                        </div>

                        <div class="col-md-6">
                            <label class="form-label text-white small fw-bold">Poster Image Path / URL</label>
                            <input type="text" name="poster_url" id="mPoster" class="form-control cinematic-input" placeholder="assets/images/movie.jpg or https://..." required>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label text-white small fw-bold">Backdrop Image Path / URL</label>
                            <input type="text" name="backdrop_url" id="mBackdrop" class="form-control cinematic-input" placeholder="assets/images/oppenheimer_bg.jpg or https://..." required>
                        </div>

                        <div class="col-md-6">
                            <label class="form-label text-white small fw-bold">YouTube Trailer URL</label>
                            <input type="url" name="trailer_url" id="mTrailer" class="form-control cinematic-input" placeholder="https://www.youtube.com/watch?v=...">
                        </div>
                        <div class="col-md-3">
                            <label class="form-label text-white small fw-bold">Status</label>
                            <select name="status" id="mStatus" class="form-select cinematic-input">
                                <option value="now_showing">Now Showing</option>
                                <option value="coming_soon">Coming Soon</option>
                                <option value="archived">Archived (Hidden)</option>
                            </select>
                        </div>
                        <div class="col-md-3 d-flex align-items-center pt-4">
                            <div class="form-check">
                                <input class="form-check-input" type="checkbox" name="is_featured" id="mFeatured" value="1">
                                <label class="form-check-label text-white small" for="mFeatured">
                                    Hero Banner (Featured)
                                </label>
                            </div>
                        </div>
                    </div>
                </div>
                <div class="modal-footer border-secondary border-opacity-25">
                    <button type="button" class="btn btn-outline-light rounded-pill px-3" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn btn-admin-gold rounded-pill px-4" id="submitBtn">Save Movie</button>
                </div>
            </form>
        </div>
    </div>
</div>

<?php include __DIR__ . '/includes/footer.php'; ?>

