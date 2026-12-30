<?php
// NUR für lokale Tests der Ersteinrichtung (./dev/start.sh neu).
// Sagt der App nur, wo die simulierte MiData und das simulierte Schloss sind. Den Rest richtet man im Browser ein.
$host = getenv('NUKI_DEV_HOST') ?: 'localhost';
define('HITOBITO_BASE_URL', 'http://' . $host . ':8001');
define('NUKI_API_BASE_URL', 'http://' . $host . ':8001');
