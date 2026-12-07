<?php
/**
 * CINEMA BOOKING - Movie Query and Processing Backend
 */

require_once __DIR__ . '/../includes/functions.php';

/**
 * Ensures active future showtimes exist if all seeded shows have aged into the past.
 * Runs as a fast no-op whenever at least one active upcoming show already exists.
 */
function ensure_upcoming_shows_available(?PDO $pdo = null): void {
    static $checked = false;
    if ($checked) {
        return;
    }
    $checked = true;

    $pdo = $pdo ?: getDBConnection();
    try {
        $activeCount = (int)$pdo->query("
            SELECT COUNT(*) FROM shows s
            JOIN movies m ON s.movie_id = m.id
            JOIN theatres t ON s.theatre_id = t.id
            JOIN screens sc ON s.screen_id = sc.id
            WHERE s.status = 'active'
              AND t.is_active = 1
              AND sc.is_active = 1
              AND m.status = 'now_showing'
              AND CONCAT(s.show_date, ' ', s.show_time) >= NOW()
        ")->fetchColumn();

        if ($activeCount > 0) {
            return;
        }

        // Prevent duplicate generation under concurrent traffic
        $lock = $pdo->query("SELECT GET_LOCK('cinema_roll_shows_lock', 2)")->fetchColumn();
        if ((int)$lock !== 1) {
            return;
        }

        try {
            $movies = $pdo->query("SELECT id FROM movies WHERE status = 'now_showing' ORDER BY is_featured DESC, rating DESC, id ASC LIMIT 6")->fetchAll(PDO::FETCH_COLUMN);
            $screens = $pdo->query("
                SELECT sc.id AS screen_id, sc.theatre_id
                FROM screens sc
                JOIN theatres t ON sc.theatre_id = t.id
                WHERE sc.is_active = 1 AND t.is_active = 1
                ORDER BY t.city_id ASC, sc.id ASC
            ")->fetchAll();

            if (empty($movies) || empty($screens)) {
                return;
            }

            $slots = ['11:30:00', '15:45:00', '19:30:00', '22:15:00'];
            $checkStmt = $pdo->prepare("SELECT id FROM shows WHERE screen_id = ? AND show_date = ? AND show_time = ? LIMIT 1");
            $insStmt = $pdo->prepare("
                INSERT INTO shows (movie_id, theatre_id, screen_id, show_date, show_time, regular_price, premium_price, recliner_price, status)
                VALUES (?, ?, ?, ?, ?, 240.00, 340.00, 500.00, 'active')
            ");

            for ($day = 0; $day <= 3; $day++) {
                $targetDate = date('Y-m-d', strtotime("+{$day} days"));
                foreach ($screens as $sIdx => $sc) {
                    foreach ($slots as $slotIdx => $timeStr) {
                        if ($day === 0 && strtotime("{$targetDate} {$timeStr}") <= time()) {
                            continue;
                        }
                        $movieId = (int)$movies[($sIdx + $slotIdx + $day) % count($movies)];
                        $checkStmt->execute([(int)$sc['screen_id'], $targetDate, $timeStr]);
                        if (!$checkStmt->fetchColumn()) {
                            $insStmt->execute([$movieId, (int)$sc['theatre_id'], (int)$sc['screen_id'], $targetDate, $timeStr]);
                        }
                    }
                }
            }
        } finally {
            $pdo->query("SELECT RELEASE_LOCK('cinema_roll_shows_lock')");
        }
    } catch (Throwable $e) {
        error_log('Auto showtime roll check failed: ' . $e->getMessage());
    }
}

function get_featured_movies(): array {
    $pdo = getDBConnection();
    $stmt = $pdo->query("SELECT * FROM movies WHERE is_featured = 1 AND status = 'now_showing' ORDER BY rating DESC LIMIT 5");
    return $stmt->fetchAll();
}

function get_now_showing_movies(int $limit = 8): array {
    $pdo = getDBConnection();
    $stmt = $pdo->prepare("SELECT * FROM movies WHERE status = 'now_showing' ORDER BY release_date DESC LIMIT ?");
    $stmt->bindValue(1, $limit, PDO::PARAM_INT);
    $stmt->execute();
    return $stmt->fetchAll();
}

function get_coming_soon_movies(int $limit = 6): array {
    $pdo = getDBConnection();
    $stmt = $pdo->prepare("SELECT * FROM movies WHERE status = 'coming_soon' ORDER BY release_date ASC LIMIT ?");
    $stmt->bindValue(1, $limit, PDO::PARAM_INT);
    $stmt->execute();
    return $stmt->fetchAll();
}

function get_trending_movies(int $limit = 5): array {
    $pdo = getDBConnection();
    $stmt = $pdo->prepare("
        SELECT m.*, COUNT(b.id) AS booking_count 
        FROM movies m
        LEFT JOIN shows s ON s.movie_id = m.id
        LEFT JOIN bookings b ON b.show_id = s.id AND b.booking_status = 'confirmed'
        WHERE m.status = 'now_showing'
        GROUP BY m.id
        ORDER BY booking_count DESC, m.rating DESC
        LIMIT ?
    ");
    $stmt->bindValue(1, $limit, PDO::PARAM_INT);
    $stmt->execute();
    return $stmt->fetchAll();
}

function get_all_movies(?string $status = null, ?string $genre = null, ?string $language = null, ?string $search = null): array {
    $pdo = getDBConnection();
    $sql = "SELECT * FROM movies WHERE status != 'archived'";
    $params = [];

    if (!empty($status) && in_array($status, ['now_showing', 'coming_soon'], true)) {
        $sql .= " AND status = ?";
        $params[] = $status;
    }

    if (!empty($genre)) {
        $sql .= " AND genre LIKE ?";
        $params[] = '%' . $genre . '%';
    }

    if (!empty($language)) {
        $sql .= " AND language = ?";
        $params[] = $language;
    }

    if (!empty($search)) {
        $sql .= " AND (title LIKE ? OR description LIKE ? OR genre LIKE ?)";
        $params[] = '%' . $search . '%';
        $params[] = '%' . $search . '%';
        $params[] = '%' . $search . '%';
    }

    $sql .= " ORDER BY status ASC, release_date DESC";
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    return $stmt->fetchAll();
}

function get_movie_by_id_or_slug($identifier): ?array {
    $pdo = getDBConnection();
    if (is_numeric($identifier)) {
        $stmt = $pdo->prepare("SELECT * FROM movies WHERE id = ? LIMIT 1");
    } else {
        $stmt = $pdo->prepare("SELECT * FROM movies WHERE slug = ? LIMIT 1");
    }
    $stmt->execute([$identifier]);
    $movie = $stmt->fetch();
    return $movie ?: null;
}

/**
 * Fetch available show dates for a movie
 */
function get_movie_show_dates(int $movieId): array {
    $pdo = getDBConnection();
    ensure_upcoming_shows_available($pdo);
    $stmt = $pdo->prepare("
        SELECT DISTINCT s.show_date 
        FROM shows s
        JOIN theatres t ON s.theatre_id = t.id
        JOIN screens sc ON s.screen_id = sc.id
        JOIN movies m ON s.movie_id = m.id
        WHERE s.movie_id = ?
          AND s.show_date >= CURDATE()
          AND s.status = 'active'
          AND t.is_active = 1
          AND sc.is_active = 1
          AND m.status IN ('now_showing', 'coming_soon')
          AND CONCAT(s.show_date, ' ', s.show_time) >= NOW()
        ORDER BY s.show_date ASC
        LIMIT 7
    ");
    $stmt->execute([$movieId]);
    return $stmt->fetchAll(PDO::FETCH_COLUMN);
}

/**
 * Fetch shows for a movie on a specific date, grouped by theatre and screen
 */
function get_movie_theatre_shows(int $movieId, string $showDate, ?int $cityId = null): array {
    $pdo = getDBConnection();
    ensure_upcoming_shows_available($pdo);
    
    $sql = "
        SELECT s.*, 
               t.id AS theatre_id, t.name AS theatre_name, t.address AS theatre_address, t.facilities,
               sc.screen_name, sc.screen_type
        FROM shows s
        JOIN theatres t ON s.theatre_id = t.id
        JOIN screens sc ON s.screen_id = sc.id
        JOIN movies m ON s.movie_id = m.id
        WHERE s.movie_id = ?
          AND s.show_date = ?
          AND s.status = 'active'
          AND t.is_active = 1
          AND sc.is_active = 1
          AND m.status IN ('now_showing', 'coming_soon')
          AND CONCAT(s.show_date, ' ', s.show_time) >= NOW()
    ";
    $params = [$movieId, $showDate];

    if ($cityId) {
        $sql .= " AND t.city_id = ?";
        $params[] = $cityId;
    }

    $sql .= " ORDER BY t.name ASC, s.show_time ASC";

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $shows = $stmt->fetchAll();

    // Group by theatre
    $grouped = [];
    foreach ($shows as $sh) {
        $tid = $sh['theatre_id'];
        if (!isset($grouped[$tid])) {
            $grouped[$tid] = [
                'theatre_id'      => $sh['theatre_id'],
                'theatre_name'    => $sh['theatre_name'],
                'theatre_address' => $sh['theatre_address'],
                'facilities'      => $sh['facilities'],
                'shows'           => []
            ];
        }
        $grouped[$tid]['shows'][] = $sh;
    }

    return array_values($grouped);
}

/**
 * Aggregate real genre counts directly from the movies table
 */
function get_genre_summary(int $limit = 8): array {
    $pdo = getDBConnection();
    $rows = $pdo->query("SELECT genre FROM movies WHERE status != 'archived'")->fetchAll(PDO::FETCH_COLUMN);
    $counts = [];

    foreach ($rows as $genreList) {
        foreach (explode(',', (string)$genreList) as $part) {
            $g = trim($part);
            if ($g !== '') {
                $counts[$g] = ($counts[$g] ?? 0) + 1;
            }
        }
    }

    arsort($counts);
    return array_slice($counts, 0, $limit, true);
}

/**
 * Fetch distinct active languages present in movies table
 */
function get_available_languages(): array {
    $pdo = getDBConnection();
    return $pdo->query("SELECT DISTINCT language FROM movies WHERE status != 'archived' AND language IS NOT NULL AND language != '' ORDER BY language ASC")->fetchAll(PDO::FETCH_COLUMN);
}

