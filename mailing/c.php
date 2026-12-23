<?php
declare(strict_types=1);

// mailing/c.php — compte un clic puis redirige vers le lien d'origine d'une newsletter.
//   c.php?t=<jeton du destinataire>&l=<id du lien>
// L'adresse de destination vient de la base (mailing_tracking_links), jamais de l'URL : pas de redirection libre.

$t = (string)($_GET['t'] ?? '');
$l = (int)($_GET['l'] ?? 0);
$url = null;
if (preg_match('/^[a-f0-9]{32}$/', $t) && $l > 0) {
    try {
        require_once dirname(__DIR__) . '/shared/db.php';
        $pdo = suite_pdo();
        $st = $pdo->prepare("SELECT r.id AS rid, l.id AS lid, l.url FROM mailing_recipients r
            JOIN mailing_tracking_links l ON l.campaign_id = r.campaign_id AND l.id = ? WHERE r.token = ?");
        $st->execute([$l, $t]);
        if ($row = $st->fetch(PDO::FETCH_ASSOC)) {
            $url = (string)$row['url'];
            $pdo->prepare("UPDATE mailing_recipients SET click_count = click_count + 1, clicked_at = COALESCE(clicked_at, NOW()),
                opened_at = COALESCE(opened_at, NOW()), last_open_at = COALESCE(last_open_at, NOW()) WHERE id = ?")->execute([(int)$row['rid']]);
            $pdo->prepare("UPDATE mailing_tracking_links SET click_count = click_count + 1 WHERE id = ?")->execute([(int)$row['lid']]);
        }
    } catch (Throwable $e) { $url = null; }
}
if ($url === null || !preg_match('~^https?://~i', $url)) {
    http_response_code(404);
    header('Content-Type: text/plain; charset=utf-8');
    echo 'Lien introuvable ou expiré.';
    exit;
}
header('Cache-Control: no-store');
header('Referrer-Policy: no-referrer');
header('Location: ' . $url, true, 302);
exit;
