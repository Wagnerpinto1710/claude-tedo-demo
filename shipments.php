<?php
/** Order tracking: shared helpers for admin.php (create/update) and track.php (customer view). */

declare(strict_types=1);
require_once __DIR__ . '/mailer.php';

const AK_STAGES = [
    1 => ['key' => 'confirmed',  'en' => 'Order confirmed',         'pt' => 'Encomenda confirmada'],
    2 => ['key' => 'production', 'en' => 'Production and sourcing', 'pt' => 'Produção e compra'],
    3 => ['key' => 'inspection', 'en' => 'Inspection',              'pt' => 'Inspeção'],
    4 => ['key' => 'shipped',    'en' => 'Shipped',                 'pt' => 'Embarcado'],
    5 => ['key' => 'arrived',    'en' => 'Arrived in Luanda',       'pt' => 'Chegada a Luanda'],
    6 => ['key' => 'customs',    'en' => 'Customs clearance',       'pt' => 'Desalfandegamento'],
    7 => ['key' => 'delivered',  'en' => 'Delivered to site',       'pt' => 'Entregue na obra'],
];

/** Default update text the customer sees when the stage changes. */
const AK_STAGE_MESSAGES = [
    1 => ['en' => 'Your order is confirmed and we have started sourcing.', 'pt' => 'A sua encomenda está confirmada e iniciámos a compra.'],
    2 => ['en' => 'Your goods are in production or being purchased from the manufacturer.', 'pt' => 'A mercadoria está em produção ou a ser comprada ao fabricante.'],
    3 => ['en' => 'Your goods have been inspected before shipment.', 'pt' => 'A mercadoria foi inspecionada antes do envio.'],
    4 => ['en' => 'Your order has been shipped and is on its way to Luanda.', 'pt' => 'A sua encomenda foi embarcada e está a caminho de Luanda.'],
    5 => ['en' => 'Your order has arrived in Luanda.', 'pt' => 'A sua encomenda chegou a Luanda.'],
    6 => ['en' => 'Your order is going through customs clearance.', 'pt' => 'A sua encomenda está em desalfandegamento.'],
    7 => ['en' => 'Your order has been delivered. Thank you for working with Africa Kaiser.', 'pt' => 'A sua encomenda foi entregue. Obrigado por trabalhar com a Africa Kaiser.'],
];

function ak_new_shipment_ref(PDO $db): string
{
    $year = date('Y');
    $n = (int) $db->query("SELECT COUNT(*) FROM shipments WHERE ref LIKE 'AK-ORD-$year-%'")->fetchColumn() + 1;
    do {
        $ref = sprintf('AK-ORD-%s-%04d', $year, $n++);
        $st = $db->prepare('SELECT 1 FROM shipments WHERE ref = ?');
        $st->execute([$ref]);
    } while ($st->fetchColumn());
    return $ref;
}

/** Token that lets a customer open the tracker from the email link without typing their email. */
function ak_track_token(string $ref, string $email): string
{
    return substr(hash_hmac('sha256', strtoupper($ref) . '|' . mb_strtolower(trim($email)), ak_secret()), 0, 32);
}

function ak_doc_token(string $ref, int $docId): string
{
    return substr(hash_hmac('sha256', 'doc|' . strtoupper($ref) . '|' . $docId, ak_secret()), 0, 32);
}

function ak_site_url(): string
{
    $configured = ak_env('SITE_URL');
    if ($configured) return rtrim($configured, '/');
    $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
    return ($https ? 'https' : 'http') . '://' . ($_SERVER['HTTP_HOST'] ?? 'localhost');
}

function ak_track_link(array $s): string
{
    return ak_site_url() . '/rastreio?ref=' . rawurlencode($s['ref']) . '&t=' . ak_track_token($s['ref'], $s['email']);
}

function ak_shipment_dir(string $ref): string
{
    return ak_private_dir('shipments/' . preg_replace('/[^A-Za-z0-9-]/', '', $ref));
}

/** The shipment as the customer sees it (no internal notes or e-mail address). */
function ak_shipment_public(PDO $db, array $s): array
{
    $dates = json_decode($s['stage_dates'] ?: '{}', true) ?: [];
    $stages = [];
    foreach (AK_STAGES as $n => $st) {
        $stages[] = [
            'n' => $n, 'key' => $st['key'], 'label' => $st['en'], 'labelPt' => $st['pt'],
            'date' => $dates[(string) $n] ?? null,
            'state' => $n < (int) $s['stage'] ? 'done' : ($n === (int) $s['stage'] ? 'current' : 'next'),
        ];
    }
    $ev = $db->prepare('SELECT stage, message, created_at FROM shipment_events WHERE ref = ? ORDER BY created_at DESC, id DESC LIMIT 50');
    $ev->execute([$s['ref']]);
    $docs = $db->prepare('SELECT id, name, size, created_at FROM shipment_docs WHERE ref = ? ORDER BY id');
    $docs->execute([$s['ref']]);
    return [
        'ref' => $s['ref'],
        'company' => $s['company'],
        'clientRef' => $s['client_ref'],
        'incoterm' => $s['incoterm'],
        'transport' => $s['transport'],
        'origin' => $s['origin'],
        'destination' => $s['destination'],
        'vessel' => $s['vessel'],
        'container' => $s['container'],
        'bl' => $s['bl'],
        'carrierUrl' => $s['carrier_url'],
        'eta' => $s['eta'],
        'stage' => (int) $s['stage'],
        'statusNote' => $s['status_note'],
        'updatedAt' => $s['updated_at'],
        'stages' => $stages,
        'items' => json_decode($s['items'] ?: '[]', true) ?: [],
        'events' => array_map(static fn($e) => ['stage' => $e['stage'] === null ? null : (int) $e['stage'], 'message' => $e['message'], 'at' => $e['created_at']], $ev->fetchAll()),
        'docs' => array_map(static fn($d) => [
            'id' => (int) $d['id'], 'name' => $d['name'], 'size' => (int) $d['size'],
            'url' => 'track.php?doc=' . (int) $d['id'] . '&ref=' . rawurlencode($s['ref']) . '&k=' . ak_doc_token($s['ref'], (int) $d['id']),
        ], $docs->fetchAll()),
    ];
}

/** E-mails the customer about an update. Returns true when sent. */
function ak_notify_shipment(PDO $db, array $s, string $message): bool
{
    if (!ak_mail_configured() || !filter_var($s['email'], FILTER_VALIDATE_EMAIL)) return false;
    $pt = ($s['lang'] ?? 'pt') !== 'en';
    $esc = static fn($v) => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
    $stage = AK_STAGES[(int) $s['stage']] ?? AK_STAGES[1];
    $stageLabel = $pt ? $stage['pt'] : $stage['en'];
    $first = explode(' ', trim((string) $s['name']))[0] ?: ($pt ? 'cliente' : 'customer');
    $link = ak_track_link($s);

    $bars = '';
    foreach (AK_STAGES as $n => $_) {
        $color = $n < (int) $s['stage'] ? '#b5976a' : ($n === (int) $s['stage'] ? '#3a2e1f' : '#e6e1d8');
        $bars .= '<td style="padding:0 2px"><div style="height:8px;border-radius:4px;background:' . $color . '"></div></td>';
    }
    $rows = [];
    $rows[] = [$pt ? 'Referência' : 'Reference', $s['ref']];
    if ($s['client_ref']) $rows[] = [$pt ? 'A sua ref.' : 'Your ref.', $s['client_ref']];
    if ($s['vessel']) $rows[] = [$pt ? 'Navio' : 'Vessel', $s['vessel']];
    if ($s['eta']) $rows[] = [$pt ? 'Chegada prevista' : 'Expected arrival', date('d/m/Y', strtotime($s['eta'])) . ($s['destination'] ? ', ' . $s['destination'] : '')];
    $table = '';
    foreach ($rows as [$k, $v]) {
        $table .= '<tr><td style="padding:4px 16px 4px 0;color:#6b6256;font-size:13px">' . $esc($k) . '</td><td style="font-size:14px"><strong>' . $esc($v) . '</strong></td></tr>';
    }

    $html = '<div style="background:#efebe4;padding:24px;font-family:Arial,sans-serif;color:#2b2114">'
        . '<div style="max-width:560px;margin:0 auto;background:#ffffff;border-radius:12px;overflow:hidden">'
        . '<div style="background:#b5976a;padding:20px 26px;font-weight:bold;letter-spacing:2px;color:#2b2114">AFRICA KAISER</div>'
        . '<div style="padding:26px">'
        . '<p style="margin:0 0 14px;font-size:15px">' . ($pt ? 'Caro(a) ' : 'Dear ') . $esc($first) . ',</p>'
        . '<h1 style="margin:0 0 18px;font-size:22px;line-height:1.3;color:#3a2e1f">' . $esc($message) . '</h1>'
        . '<table style="width:100%;border-collapse:collapse;margin-bottom:6px"><tr>' . $bars . '</tr></table>'
        . '<p style="margin:0 0 18px;font-size:12px;color:#3a2e1f"><strong>' . $esc($stageLabel) . '</strong> · ' . ($pt ? 'etapa ' : 'stage ') . (int) $s['stage'] . ($pt ? ' de 7' : ' of 7') . '</p>'
        . '<table style="background:#f7f5f1;border-radius:10px;padding:12px 16px;margin-bottom:20px;width:100%">' . $table . '</table>'
        . '<a href="' . $esc($link) . '" style="display:inline-block;background:#3a2e1f;color:#ffffff;text-decoration:none;font-weight:bold;padding:14px 24px;border-radius:8px">' . ($pt ? 'Acompanhar a encomenda' : 'Track your order') . '</a>'
        . '<p style="margin:22px 0 0;font-size:14px;line-height:1.6">' . ($pt ? 'Com os melhores cumprimentos,' : 'Kind regards,') . '<br><strong>' . ($pt ? 'Equipa Africa Kaiser' : 'The Africa Kaiser team') . '</strong></p>'
        . '</div>'
        . '<div style="background:#f4ede1;padding:16px 26px;font-size:12px;color:#5a4a2e">WhatsApp +44 7393 915652 · info@africakaiser.co.uk</div>'
        . '</div></div>';

    try {
        $mail = ak_mailer();
        $mail->addAddress($s['email'], (string) $s['name']);
        $mail->addReplyTo(ak_admin_email(), 'Africa Kaiser');
        $mail->Subject = ($pt ? 'Atualização da encomenda ' : 'Order update ') . $s['ref'] . ': ' . $stageLabel;
        $mail->isHTML(true);
        $mail->Body = $html;
        $mail->AltBody = "$message\n\n" . ($pt ? 'Etapa' : 'Stage') . ": $stageLabel\n" . ($pt ? 'Acompanhar' : 'Track') . ": $link\n";
        $mail->send();
        return true;
    } catch (Throwable $e) {
        error_log('shipments: notify ' . $s['ref'] . ' failed: ' . $e->getMessage());
        return false;
    }
}
