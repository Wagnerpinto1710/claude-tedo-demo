<?php
/**
 * Africa Kaiser – order tracking for customers.
 *
 * GET track.php?ref=AK-ORD-2026-0001&email=buyer@company.com   → the order's tracking data (JSON)
 * GET track.php?ref=AK-ORD-2026-0001&t=<token from the email>   → same, from the link in update emails
 * GET track.php?doc=<id>&ref=…&k=<doc token>                     → downloads a document
 */

declare(strict_types=1);
require __DIR__ . '/shipments.php';

$db = ak_db();
$ref = strtoupper(trim((string) ($_GET['ref'] ?? '')));

// ---------- Document download ----------
if (isset($_GET['doc'])) {
    $id = (int) $_GET['doc'];
    if (!hash_equals(ak_doc_token($ref, $id), (string) ($_GET['k'] ?? ''))) {
        http_response_code(403);
        exit('Link not valid.');
    }
    $st = $db->prepare('SELECT * FROM shipment_docs WHERE id = ? AND ref = ?');
    $st->execute([$id, $ref]);
    $d = $st->fetch();
    $path = $d ? ak_shipment_dir($ref) . '/' . basename($d['stored']) : '';
    if (!$d || !is_file($path)) {
        http_response_code(404);
        exit('File not found.');
    }
    header('Content-Type: application/octet-stream');
    header('Content-Length: ' . filesize($path));
    header('Content-Disposition: attachment; filename="' . str_replace('"', '', $d['name']) . '"');
    header('Cache-Control: private, no-store');
    readfile($path);
    exit;
}

// ---------- Lookup ----------
header('Cache-Control: no-store');
$ipHash = hash('sha256', ($_SERVER['REMOTE_ADDR'] ?? '') . '|track');
$db->exec("DELETE FROM track_attempts WHERE at < datetime('now', '-1 day')");
$st = $db->prepare("SELECT COUNT(*) FROM track_attempts WHERE ip_hash = ? AND at > datetime('now', '-1 hour')");
$st->execute([$ipHash]);
if ((int) $st->fetchColumn() >= 20) {
    ak_json(429, ['ok' => false, 'error' => 'Too many attempts. Please try again in an hour.']);
}

$email = mb_strtolower(trim((string) ($_GET['email'] ?? '')));
$token = (string) ($_GET['t'] ?? '');
$s = null;
if ($ref !== '' && ($email !== '' || $token !== '')) {
    $q = $db->prepare('SELECT * FROM shipments WHERE ref = ?');
    $q->execute([$ref]);
    $row = $q->fetch();
    if ($row && (($email !== '' && hash_equals(mb_strtolower($row['email']), $email))
            || ($token !== '' && hash_equals(ak_track_token($row['ref'], $row['email']), $token)))) {
        $s = $row;
    }
}
if (!$s) {
    $db->prepare("INSERT INTO track_attempts (ip_hash, at) VALUES (?, datetime('now'))")->execute([$ipHash]);
    ak_json(404, ['ok' => false, 'error' => 'We could not find an order with that reference and email.']);
}

ak_json(200, ['ok' => true, 'shipment' => ak_shipment_public($db, $s)]);
