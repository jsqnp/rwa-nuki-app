<?php
/*
 * Beschreibung der App fürs Handy: Name, Symbol und Farben auf dem Home-Bildschirm.
 */
define('APP_WITHOUT_SESSION', true);
require_once __DIR__ . '/../lib/app.php';

$name = setting('APP_NAME', DEFAULT_APP_NAME);

header('Content-Type: application/manifest+json; charset=utf-8');
header('Cache-Control: public, max-age=3600');
header('X-Content-Type-Options: nosniff');

echo json_encode([
    'id' => appUrl(''),
    'name' => $name,
    'short_name' => $name,
    'description' => 'Schloss öffnen und schliessen, mit MiData-Login',
    'lang' => 'de-CH',
    'start_url' => appUrl('index.php'),
    'scope' => appUrl(''),
    'display' => 'standalone',
    'orientation' => 'portrait',
    'background_color' => '#f7f2eb',
    'theme_color' => '#3d2f22',
    'icons' => [
        ['src' => 'assets/icons/icon-192.png', 'sizes' => '192x192', 'type' => 'image/png', 'purpose' => 'any'],
        ['src' => 'assets/icons/icon-512.png', 'sizes' => '512x512', 'type' => 'image/png', 'purpose' => 'any'],
        ['src' => 'assets/icons/icon-maskable-512.png', 'sizes' => '512x512', 'type' => 'image/png', 'purpose' => 'maskable'],
    ],
], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
