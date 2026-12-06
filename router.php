<?php
// PHP Built-in Server Router
// Kullanım: php -S localhost:8000 router.php

$uri = $_SERVER['REQUEST_URI'];
$path = rawurldecode(parse_url($uri, PHP_URL_PATH) ?: '/');
if (strpos($path, "\0") !== false || preg_match('#(?:^|/)\.\.(?:/|$)#', $path)) { http_response_code(403); return true; }

// Hassas dosya ve klasorlere erisimi engelle
if (preg_match('#^/(data|includes|db)/|^/\.(git|claude|user\.ini|htaccess)#', $path)) {
    http_response_code(403);
    echo 'Forbidden';
    return true;
}

if (preg_match('#^/admin(?:/|$)#', $path)) { require __DIR__ . '/index.php'; return true; }
if (preg_match('#^/pages(?:/|$)|(?:^|/)\.|\.(?:json|ini|log|sh|bat|py|bak|sql|zip|tmp)$#i', $path)) { http_response_code(403); return true; }

// Statik dosyalar
$file = __DIR__ . $path;
if ($path !== '/' && file_exists($file) && !is_dir($file)) {
    // MIME type
    $ext = pathinfo($file, PATHINFO_EXTENSION);
    $mimes = [
        'css' => 'text/css',
        'js' => 'application/javascript',
        'jpg' => 'image/jpeg',
        'jpeg' => 'image/jpeg',
        'png' => 'image/png',
        'gif' => 'image/gif',
        'svg' => 'image/svg+xml',
        'webp' => 'image/webp',
        'pdf' => 'application/pdf',
        'woff2' => 'font/woff2',
        'woff' => 'font/woff',
        'ttf' => 'font/ttf',
        'ico' => 'image/x-icon',
    ];
    if (isset($mimes[$ext])) {
        header('Content-Type: ' . $mimes[$ext]);
    }
    return false; // PHP built-in server statik dosyayı kendisi sunar
}

// Dinamik sayfalar
require __DIR__ . '/index.php';
