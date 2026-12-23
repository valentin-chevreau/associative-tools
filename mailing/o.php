<?php
declare(strict_types=1);

// mailing/o.php — pixel d'ouverture (image 1×1 transparente) placé en bas de chaque newsletter.
// Public (les messageries le chargent sans connexion) et volontairement léger : il ne lit que le jeton du destinataire.
// Réponse toujours identique, que le jeton soit connu ou non.

$gif = base64_decode('R0lGODlhAQABAIAAAAAAAP///yH5BAEAAAAALAAAAAABAAEAAAIBRAA7');
$t = (string)($_GET['t'] ?? '');
if (preg_match('/^[a-f0-9]{32}$/', $t)) {
    try {
        require_once dirname(__DIR__) . '/shared/db.php';
        suite_pdo()->prepare("UPDATE mailing_recipients
            SET open_count = open_count + 1, opened_at = COALESCE(opened_at, NOW()), last_open_at = NOW()
            WHERE token = ?")->execute([$t]);
    } catch (Throwable $e) { /* suivi pas encore installé (migration 017) : on ne casse rien */ }
}
header('Content-Type: image/gif');
header('Content-Length: ' . strlen($gif));
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');
header('X-Content-Type-Options: nosniff');
echo $gif;
