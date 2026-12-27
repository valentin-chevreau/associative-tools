<?php
declare(strict_types=1);

// mailing/join.php — Collecte de coordonnées sur un évènement (lien + QR code permanent, sans connexion).
// Les personnes sont ajoutées à la liste « Contacts externes » (type Contact : mailing seulement).

require_once dirname(__DIR__) . '/shared/bootstrap.php';
require_once __DIR__ . '/includes/mailing.php';
require_once dirname(__DIR__) . '/shared/org.php';

$pdo = mailing_pdo();
$h = 'mailing_h';
header('Referrer-Policy: no-referrer');

/** Jeton horodaté : empêche les envois instantanés de robots et les formulaires périmés. */
function join_token(int $ts): string {
    $key = hash('sha256', 'mailing-join|' . (defined('DB_PASS') ? DB_PASS : '') . '|' . (defined('DB_NAME') ? DB_NAME : ''));
    return $ts . '.' . substr(hash_hmac('sha256', (string)$ts, $key), 0, 24);
}
function join_token_age(string $tok): ?int {
    $p = explode('.', $tok, 2);
    if (count($p) !== 2 || !ctype_digit($p[0]) || !hash_equals(join_token((int)$p[0]), $tok)) return null;
    return time() - (int)$p[0];
}

$ready = mailing_tables_ready($pdo);
$state = 'form';
$err = '';
$v = ['name' => '', 'email' => '', 'phone' => ''];
if ($ready && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $v['name']  = mb_substr(trim((string)($_POST['name'] ?? '')), 0, 150);
    $v['email'] = mb_strtolower(trim((string)($_POST['email'] ?? '')));
    $v['phone'] = mb_substr(trim((string)($_POST['phone'] ?? '')), 0, 40);
    $age = join_token_age((string)($_POST['t'] ?? ''));
    if (trim((string)($_POST['website'] ?? '')) !== '' || $age === null || $age < 2) {
        $state = 'done';   // robot : même réponse, aucune écriture
    } elseif ($age > 86400 * 7) {
        $err = 'Le formulaire a expiré : rechargez la page.';
    } elseif ($v['name'] === '') {
        $err = 'Indiquez votre nom.';
    } elseif (!filter_var($v['email'], FILTER_VALIDATE_EMAIL) || strlen($v['email']) > 190) {
        $err = "Cette adresse e-mail ne semble pas valide.";
    } elseif (empty($_POST['consent'])) {
        $err = 'Cochez la case pour accepter de recevoir nos informations.';
    } else {
        // Une personne déjà désinscrite n'est pas réinscrite par ce formulaire (réponse identique, sans rien révéler).
        if (!isset(mailing_suppressed($pdo)[$v['email']])) {
            mailing_add_to_list($pdo, 'contacts', $v['email'], $v['name'], null, $v['phone']);
        }
        $state = 'done';
    }
}
$hasLogo = mailing_logo_url('') !== '';
$tok = join_token(time());
?><!doctype html>
<html lang="fr">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <meta name="robots" content="noindex,nofollow">
  <?= suite_pwa_head() ?>
  <title>Restons en contact — <?= htmlspecialchars(suite_org_short()) ?></title>
  <style>
    * { box-sizing: border-box; }
    body { margin: 0; min-height: 100vh; display: flex; flex-direction: column; align-items: center; justify-content: center; padding: 24px 16px;
           background: #f5f0e8; font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Helvetica, Arial, sans-serif; color: #1a1510; }
    .brand { display: flex; align-items: center; gap: 14px; margin-bottom: 22px; }
    .brand img { height: 52px; width: auto; max-width: 150px; display: block; }
    .brand .mark { width: 52px; height: 52px; border-radius: 13px; background: #d4732a; color: #fff; font-weight: 800; font-size: 18px; line-height: 52px; text-align: center; }
    .brand b { display: block; font-size: 19px; font-weight: 800; }
    .brand span { font-size: 12.5px; color: #a89880; }
    .card { width: 100%; max-width: 460px; background: #fff; border: 1px solid #e8ddd0; border-top: 5px solid #d4732a; border-radius: 18px; padding: 28px 26px;
            box-shadow: 0 10px 30px rgba(26,21,16,.07); }
    h1 { margin: 0 0 8px; font-size: 21px; line-height: 1.25; }
    p { margin: 0 0 18px; font-size: 14.5px; line-height: 1.55; color: #6b5c47; }
    label.l { display: block; font-size: 13px; font-weight: 700; margin: 0 0 6px; }
    .opt { font-weight: 400; color: #a89880; }
    input[type=text], input[type=email], input[type=tel] { width: 100%; font: inherit; font-size: 16px; padding: 12px 13px; border: 1.5px solid #e8ddd0; border-radius: 11px; background: #fff; color: inherit; margin-bottom: 16px; }
    input:focus { outline: 3px solid #f0b060; outline-offset: 1px; border-color: #d4732a; }
    .chk { display: flex; gap: 10px; align-items: flex-start; font-size: 13.5px; line-height: 1.5; color: #3d3428; margin: 4px 0 20px; }
    .chk input { width: 20px; height: 20px; margin-top: 2px; flex: none; accent-color: #d4732a; }
    button { width: 100%; background: #d4732a; color: #fff; border: 0; border-radius: 11px; padding: 15px 24px; font: inherit; font-weight: 700; font-size: 16px; cursor: pointer; }
    button:hover { background: #b85e1e; }
    .err { background: #fbe9e7; color: #a32a1c; border-radius: 10px; padding: 10px 13px; font-size: 14px; margin-bottom: 16px; }
    .hp { position: absolute; left: -9999px; width: 1px; height: 1px; overflow: hidden; }
    .small { font-size: 12px; color: #a89880; margin: 16px 0 0; line-height: 1.5; }
    .foot { margin-top: 18px; font-size: 12px; color: #a89880; }
  </style>
</head>
<body>
<div class="brand">
  <?php if ($hasLogo): ?><img src="logo.php" alt="<?= htmlspecialchars(suite_org_short()) ?>"><?php else: ?><div class="mark"><?= htmlspecialchars(suite_org_initials()) ?></div><?php endif; ?>
  <div><b><?= htmlspecialchars(suite_org_short()) ?></b><span>Association</span></div>
</div>
<main class="card">
<?php if (!$ready): ?>
  <h1>Service indisponible</h1><p>Merci de réessayer plus tard.</p>
<?php elseif ($state === 'done'): ?>
  <h1>Merci !</h1>
  <p>Vos coordonnées sont bien enregistrées. Vous recevrez de temps en temps des nouvelles de l'association. Chaque message contient un lien pour vous désinscrire à tout moment.</p>
<?php else: ?>
  <h1>Restons en contact</h1>
  <p>Laissez-nous vos coordonnées pour recevoir des nouvelles de l'association <?= $h(suite_org_short()) ?> et de ses actions.</p>
  <?php if ($err !== ''): ?><div class="err" role="alert"><?= $h($err) ?></div><?php endif; ?>
  <form method="post" autocomplete="on" novalidate>
    <input type="hidden" name="t" value="<?= $h($tok) ?>">
    <div class="hp" aria-hidden="true"><label>Ne pas remplir <input type="text" name="website" tabindex="-1" autocomplete="off"></label></div>
    <label class="l" for="name">Nom et prénom</label>
    <input type="text" id="name" name="name" value="<?= $h($v['name']) ?>" autocomplete="name" required maxlength="150">
    <label class="l" for="email">Adresse e-mail</label>
    <input type="email" id="email" name="email" value="<?= $h($v['email']) ?>" autocomplete="email" inputmode="email" required maxlength="190">
    <label class="l" for="phone">Téléphone <span class="opt">(facultatif)</span></label>
    <input type="tel" id="phone" name="phone" value="<?= $h($v['phone']) ?>" autocomplete="tel" inputmode="tel" maxlength="40">
    <label class="chk"><input type="checkbox" name="consent" value="1" required> <span>J'accepte de recevoir les informations de l'association <?= $h(suite_org_short()) ?> par e-mail. Je peux me désinscrire à tout moment.</span></label>
    <button type="submit">Envoyer</button>
    <p class="small">Vos données ne servent qu'à l'association et ne sont jamais transmises à des tiers.</p>
  </form>
<?php endif; ?>
</main>
<div class="foot"><?= $h(suite_org_label()) ?></div>
</body>
</html>
