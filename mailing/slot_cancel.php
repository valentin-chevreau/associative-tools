<?php
declare(strict_types=1);

// mailing/slot_cancel.php — « Je ne peux pas venir » : désinscription d'un créneau depuis l'e-mail de rappel, sans connexion.
//
// Le lien est signé (aucune inscription ne peut être devinée). GET : page de confirmation avec un seul bouton
// (un antivirus ou un aperçu de messagerie qui ouvre le lien ne désinscrit personne). POST : désinscription effective.

require_once dirname(__DIR__) . '/shared/bootstrap.php';
require_once dirname(__DIR__) . '/shared/audit.php';
require_once __DIR__ . '/includes/mailing.php';
require_once dirname(__DIR__) . '/shared/org.php';

$pdo = mailing_pdo();
$h = 'mailing_h';
header('Referrer-Policy: no-referrer');
header('X-Robots-Tag: noindex, nofollow');

$regId = (int)($_GET['r'] ?? 0);
$volId = (int)($_GET['v'] ?? 0);
$sig   = (string)($_GET['s'] ?? '');
$valid = $regId > 0 && $volId > 0 && hash_equals(mailing_slot_cancel_sig($regId, $volId), $sig);

$info = null;   // détail de l'inscription (null = déjà supprimée ou inconnue)
$state = 'unknown';
if ($valid) {
    try {
        $st = $pdo->prepare("SELECT r.id, r.event_id, r.slot_id, e.title,
                COALESCE(s.start_datetime, e.start_datetime) AS st, COALESCE(s.end_datetime, e.end_datetime) AS en
            FROM planning_event_registrations r
            JOIN planning_events e ON e.id = r.event_id
            LEFT JOIN planning_event_slots s ON s.id = r.slot_id
            WHERE r.id = ? AND r.volunteer_id = ?");
        $st->execute([$regId, $volId]);
        $info = $st->fetch(PDO::FETCH_ASSOC) ?: null;
        $state = $info ? 'confirm' : 'gone';
    } catch (Throwable) {
        $state = 'unknown';
    }
}

if ($state === 'confirm' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $del = $pdo->prepare("DELETE FROM planning_event_registrations WHERE id = ? AND volunteer_id = ?");
    $del->execute([$regId, $volId]);
    if ($del->rowCount() > 0) {
        try {
            $v = $pdo->prepare("SELECT first_name, last_name FROM users WHERE id = ?");
            $v->execute([$volId]);
            $u = $v->fetch(PDO::FETCH_ASSOC);
            $name = $u ? trim($u['first_name'] . ' ' . $u['last_name']) : ('#' . $volId);
            audit_log('planning', 'unregister', 'registration', (int)$info['event_id'], $name . ' — ' . $info['title'],
                ['evenement' => $info['title'], 'benevole' => $name, 'par' => "lien « Je ne peux pas venir » de l'e-mail de rappel"]);
        } catch (Throwable) { /* le journal ne doit jamais empêcher la désinscription */ }
    }
    $state = 'done';
}

$when = '';
if ($info) {
    [$dow, $dm] = mailing_fr_date(strtotime((string)$info['st']) ?: 0);
    $when = $dow . ' ' . $dm . ', ' . mailing_fr_hours(strtotime((string)$info['st']) ?: 0, $info['en'] ? (strtotime((string)$info['en']) ?: null) : null);
}
$hasLogo = mailing_logo_url('') !== '';
$planningUrl = suite_base() . '/planning/events.php';
$icons = [
    'confirm' => ['#fdf0e3', '#b85e1e', '<rect x="3" y="5" width="18" height="16" rx="2"/><path d="M3 10h18M8 3v4M16 3v4"/>'],
    'done'    => ['#e4f0ea', '#2a7d4a', '<circle cx="12" cy="12" r="9"/><path d="M8 12.5l2.8 2.8L16 9.8"/>'],
    'gone'    => ['#e4f0ea', '#2a7d4a', '<circle cx="12" cy="12" r="9"/><path d="M8 12.5l2.8 2.8L16 9.8"/>'],
    'unknown' => ['#f5ead8', '#6b5c47', '<circle cx="12" cy="12" r="9"/><path d="M12 11v5M12 7.9v.1"/>'],
];
[$icBg, $icFg, $icPath] = $icons[$state];
?><!doctype html>
<html lang="fr">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <meta name="robots" content="noindex,nofollow">
  <?= suite_pwa_head() ?>
  <title>Désinscription du créneau — <?= htmlspecialchars(suite_org_short()) ?></title>
  <style>
    * { box-sizing: border-box; }
    body { margin: 0; min-height: 100vh; display: flex; flex-direction: column; align-items: center; justify-content: center; padding: 24px 16px;
           background: #f5f0e8; font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Helvetica, Arial, sans-serif; color: #1a1510; }
    .brand { display: flex; align-items: center; gap: 14px; margin-bottom: 22px; }
    .brand img { height: 52px; width: auto; max-width: 150px; display: block; }
    .brand .mark { width: 52px; height: 52px; border-radius: 13px; display: block; }
    .brand .mark { background: #d4732a; color: #fff; font-weight: 800; font-size: 18px; line-height: 52px; text-align: center; }
    .brand b { display: block; font-size: 19px; font-weight: 800; }
    .brand span { font-size: 12.5px; color: #a89880; }
    .card { width: 100%; max-width: 460px; background: #fff; border: 1px solid #e8ddd0; border-top: 5px solid #d4732a; border-radius: 18px; padding: 30px 28px 28px;
            box-shadow: 0 10px 30px rgba(26,21,16,.07); }
    .ico { width: 52px; height: 52px; border-radius: 50%; display: flex; align-items: center; justify-content: center; margin-bottom: 16px; background: <?= $icBg ?>; color: <?= $icFg ?>; }
    h1 { margin: 0 0 10px; font-size: 21px; line-height: 1.25; }
    p { margin: 0 0 20px; font-size: 14.5px; line-height: 1.6; color: #6b5c47; }
    p:last-child { margin-bottom: 0; }
    button, .btn { display: inline-block; background: #d4732a; color: #fff; border: 0; border-radius: 11px; padding: 13px 24px; font-family: inherit; font-weight: 700; font-size: 14.5px; line-height: 1; cursor: pointer; text-decoration: none; }
    button:hover, .btn:hover { background: #b85e1e; }
    button:focus-visible, .btn:focus-visible { outline: 3px solid #f0b060; outline-offset: 2px; }
    .btn-s { background: #fff; color: #3d3428; border: 1.5px solid #e8ddd0; }
    .btn-s:hover { background: #f5f0e8; }
    .foot { margin-top: 22px; font-size: 12px; color: #a89880; text-align: center; }
    .foot a { color: #6b5c47; }
  </style>
</head>
<body>
<div class="brand">
  <?php if ($hasLogo): ?><img src="logo.php" alt="<?= htmlspecialchars(suite_org_short()) ?>"><?php else: ?><div class="mark"><?= htmlspecialchars(suite_org_initials()) ?></div><?php endif; ?>
  <div><b><?= htmlspecialchars(suite_org_short()) ?></b><span>Association</span></div>
</div>
<main class="card">
  <div class="ico" aria-hidden="true"><svg viewBox="0 0 24 24" width="26" height="26" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><?= $icPath ?></svg></div>
<?php if ($state === 'confirm'): ?>
  <h1>Vous ne pouvez pas venir ?</h1>
  <p><b><?= $h((string)$info['title']) ?></b><br><?= $h($when) ?></p>
  <p>Un clic et votre place est libérée pour un autre bénévole. Merci de nous prévenir !</p>
  <form method="post" action="?r=<?= $regId ?>&amp;v=<?= $volId ?>&amp;s=<?= $h($sig) ?>"><button type="submit">Me désinscrire de ce créneau</button></form>
<?php elseif ($state === 'done'): ?>
  <h1>C'est noté, merci !</h1>
  <p>Vous êtes désinscrit(e) de ce créneau. Vous pouvez vous réinscrire à tout moment depuis le planning.</p>
  <a class="btn btn-s" href="<?= $h($planningUrl) ?>">Ouvrir le planning</a>
<?php elseif ($state === 'gone'): ?>
  <h1>Déjà désinscrit(e)</h1>
  <p>Vous n'êtes plus inscrit(e) à ce créneau, il n'y a plus rien à faire.</p>
  <a class="btn btn-s" href="<?= $h($planningUrl) ?>">Ouvrir le planning</a>
<?php else: ?>
  <h1>Lien non reconnu</h1>
  <p>Ce lien n'est pas valide (c'est normal dans un message de test). Pour vous désinscrire, ouvrez le planning.</p>
  <a class="btn btn-s" href="<?= $h($planningUrl) ?>">Ouvrir le planning</a>
<?php endif; ?>
</main>
<div class="foot"><?= $h(suite_org_label()) ?></div>
</body>
</html>
