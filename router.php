<?php
/**
 * CINEMA BOOKING - PHP Built-in Server Router
 * Mirrors Apache .htaccess protections for local development (`php -S 0.0.0.0:8000 router.php`).
 */

$uriPath = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
$decodedPath = rawurldecode($uriPath);

// 1. Block dotfiles (.env, .git, .htaccess, .agents, etc.), internal directories, and sensitive extensions
$blockedPatterns = [
    '#(^|/)\.#',
    '#^/(database|config|bin|includes|docs|tmp|temp|logs|sessions)(/|$)#i',
    '#\.(sql|bak|log|dump|sh|bat|ini|yml|yaml)$#i',
    '#^/(Dockerfile|docker-entrypoint\.sh|railway\.json|admin_cookie\.txt|README\.md|composer\.(json|lock))$#i',
];

foreach ($blockedPatterns as $pattern) {
    if (preg_match($pattern, $decodedPath)) {
        http_response_code(403);
        header('Content-Type: text/plain; charset=utf-8');
        echo '403 Forbidden';
        return true;
    }
}

// 2. Serve existing static files directly (CSS, JS, images, SVG, fonts)
$fullPath = __DIR__ . str_replace('/', DIRECTORY_SEPARATOR, $decodedPath);
if ($decodedPath !== '/' && is_file($fullPath)) {
    $ext = strtolower(pathinfo($fullPath, PATHINFO_EXTENSION));
    if ($ext !== 'php') {
        return false; // Let PHP built-in server serve static file with proper MIME type
    }
}

// 3. Fallback directory index to index.php
if ($decodedPath === '/') {
    require __DIR__ . DIRECTORY_SEPARATOR . 'index.php';
    return true;
}

if (is_dir($fullPath) && is_file($fullPath . DIRECTORY_SEPARATOR . 'index.php')) {
    require $fullPath . DIRECTORY_SEPARATOR . 'index.php';
    return true;
}

// Execute requested PHP script or return 404
if (is_file($fullPath) && strtolower(pathinfo($fullPath, PATHINFO_EXTENSION)) === 'php') {
    return false;
}

http_response_code(404);
header('Content-Type: text/plain; charset=utf-8');
echo '404 Not Found';
return true;
