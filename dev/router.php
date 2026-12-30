<?php
/*
 * Nur für lokale Tests: liefert ausschliesslich die Dateien aus, die auch auf dem Webserver liegen.
 * Sonst könnten andere Geräte im WLAN Dateien wie deploy.conf oder backups/ abrufen.
 */
if (PHP_SAPI !== 'cli-server') {
    http_response_code(404);
    exit;
}

$path = rawurldecode((string)parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH));
$pages = '/(index|api|auth|debug-roles|manifest)\.php|/offline\.html|/sw\.js|/auth/midata(/(index\.php)?)?';
$assets = '/assets/[A-Za-z0-9/_-]+\.(css|js|svg|png|woff2|txt)';

if (preg_match('#^(/|' . $pages . '|' . $assets . ')$#D', $path)) {
    return false; // normal ausliefern
}

http_response_code(404);
echo 'Nicht gefunden';
