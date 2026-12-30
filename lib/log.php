<?php
/*
 * Log: Wer hat wann was ausgelöst, und hat es geklappt?
 *
 * Pro Monat gibt es eine Datei (privat/data/log/2026-12.php). Es wird nur angehängt, nie überschrieben:
 *  1. Zeile beim Auslösen: id, time, action, lock_id, user_id, user_name, scout_name, state_before
 *  2. Zeile beim Resultat:  id, result (ok oder failed), message, result_time,
 *     sent = false, wenn Nuki den Befehl gar nicht angenommen hat
 * Beim Lesen werden Zeilen mit gleicher id zusammengefügt. Gezeigt wird nur das Schloss,
 * das gerade eingestellt ist: So bleiben Test-Schloss und richtiges Schloss getrennt.
 */

/** Hängt eine Zeile an. $time ist die Zeit des Auslösens, damit beide Zeilen im gleichen Monat landen. */
function appendLogEvent($time, array $event) {
    $directory = storageDirectory('log');
    if ($directory === null) {
        return false;
    }

    $file = $directory . '/' . date('Y-m', $time) . '.php';
    $handle = @fopen($file, 'ab');
    if ($handle === false) {
        return false;
    }

    flock($handle, LOCK_EX);
    $stat = fstat($handle);
    $isNew = (int)$stat['size'] === 0;
    $isFirstToday = date('Y-m-d', (int)$stat['mtime']) !== date('Y-m-d');
    $line = json_encode($event, STORAGE_JSON) . "\n";
    $written = fwrite($handle, ($isNew ? STORAGE_GUARD : '') . $line) !== false;
    fflush($handle);
    flock($handle, LOCK_UN);
    fclose($handle);

    if ($isNew) {
        @chmod($file, 0600);
    }
    if ($isNew || $isFirstToday) {
        pruneLog();
    }

    return $written;
}

function logResult(array $entry, $result, $message = '', array $more = []) {
    return appendLogEvent($entry['time'], [
        'id' => $entry['id'],
        'result' => $result,
        'message' => $message,
        'result_time' => time(),
    ] + $more);
}

/** Alle Monate mit Einträgen, der neueste zuerst: ['2026-12', '2026-11', ...] */
function logMonths() {
    $directory = storageDirectory('log');
    if ($directory === null) {
        return [];
    }

    $months = [];
    foreach (@scandir($directory) ?: [] as $file) {
        if (preg_match('/^(\d{4}-\d{2})\.php$/', $file, $match)) {
            $months[] = $match[1];
        }
    }

    rsort($months);
    return $months;
}

/** Einträge eines Monats in der Reihenfolge, in der sie passiert sind. */
function readLogMonth($month) {
    $directory = storageDirectory('log');
    $lines = $directory === null ? false : @file($directory . '/' . $month . '.php', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    $entries = [];

    foreach ($lines ?: [] as $line) {
        $event = json_decode($line, true);
        if (!is_array($event) || !isset($event['id'])) {
            continue; // Die erste Zeile ist der Schutz (STORAGE_GUARD).
        }

        $id = $event['id'];
        if (isset($entries[$id])) {
            $entries[$id] = array_merge($entries[$id], $event);
        } elseif (isset($event['time'], $event['action'])) {
            $entries[$id] = $event;
        }
    }

    $lockId = nukiLockId();
    return array_values(array_filter($entries, function ($entry) use ($lockId) {
        return ($entry['lock_id'] ?? $lockId) === $lockId;
    }));
}

/**
 * Eine Seite des Logs, neueste Einträge zuerst.
 * $userId: nur Einträge dieser Person (null = alle)
 * $before: Marke der vorherigen Seite ("2026-12:abc...") für ältere Einträge
 */
function readLog($userId, $limit, $before = '') {
    $cursor = preg_match('/^(\d{4}-\d{2}):([0-9a-f]+)$/', (string)$before, $match) ? $match : null;
    $skipping = $cursor !== null;
    $page = [];

    foreach (logMonths() as $month) {
        if ($cursor !== null && $month > $cursor[1]) {
            continue;
        }

        foreach (array_reverse(readLogMonth($month)) as $entry) {
            if ($skipping) {
                $skipping = $entry['id'] !== $cursor[2];
                continue;
            }

            if ($userId !== null && (string)$entry['user_id'] !== (string)$userId) {
                continue;
            }

            if (count($page) === $limit) {
                $last = $page[$limit - 1];
                return ['entries' => $page, 'next' => date('Y-m', $last['time']) . ':' . $last['id']];
            }

            $page[] = $entry;
        }
    }

    return ['entries' => $page, 'next' => null];
}

/** Alle Einträge zwischen zwei Zeitpunkten, älteste zuerst. */
function readLogBetween($from, $to) {
    $entries = [];
    $firstMonth = date('Y-m', $from);
    $lastMonth = date('Y-m', $to);

    foreach (array_reverse(logMonths()) as $month) {
        if ($month < $firstMonth || $month > $lastMonth) {
            continue;
        }
        foreach (readLogMonth($month) as $entry) {
            if ($entry['time'] >= $from && $entry['time'] <= $to) {
                $entries[] = $entry;
            }
        }
    }

    return $entries;
}

function logRetentionDays() {
    return max(1, (int)setting('LOG_RETENTION_DAYS', 365));
}

/** Aufbewahrungsdauer in Worten: "12 Monaten" oder "30 Tagen" */
function logRetentionText() {
    $days = logRetentionDays();
    return $days >= 60 ? round($days / 30.4) . ' Monaten' : $days . ' Tagen';
}

/** Löscht Monate, die vollständig älter sind als die Aufbewahrungsdauer. */
function pruneLog() {
    $directory = storageDirectory('log');
    $limit = time() - logRetentionDays() * 86400;

    foreach (logMonths() as $month) {
        $endOfMonth = strtotime($month . '-01 00:00:00 +1 month');
        if ($endOfMonth !== false && $endOfMonth < $limit) {
            @unlink($directory . '/' . $month . '.php');
        }
    }
}
