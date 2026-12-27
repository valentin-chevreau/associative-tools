<?php
// admin/organisation.php — Informations de l'association (reçus fiscaux, CMR…) : une seule source, modifiable ici.

declare(strict_types=1);

require_once __DIR__ . '/../shared/bootstrap.php';
require_once __DIR__ . '/../shared/org.php';

if (!defined('APP_BASE')) define('APP_BASE', suite_base() . '/admin');
if (!is_admin_plus()) {
    suite_forbidden("Les informations de l'association sont réservées aux administrateurs principaux (Admin+).", "Accès refusé", "users", "Admin+");
}

$pdo = _bootstrap_get_pdo();
if (!($pdo instanceof PDO)) { http_response_code(500); echo "Connexion base de données indisponible."; exit; }
function h(string $s): string { return htmlspecialchars($s, ENT_QUOTES, 'UTF-8'); }

$ready = suite_org_db($pdo) !== null;
$stored = $ready ? (suite_org_db($pdo) ?? []) : [];
$fromEnv = $ready && !$stored;     // rien enregistré encore : valeurs actuelles reprises du .env
$errors = [];
$success = null;

if ($ready && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $in = static fn(string $k, int $max): string => mb_substr(trim(str_replace("\r\n", "\n", (string)($_POST[$k] ?? ''))), 0, $max);
    $new = [
        'org_name' => $in('org_name', 190), 'org_rna' => $in('org_rna', 40), 'org_siret' => $in('org_siret', 40),
        'org_address' => $in('org_address', 500), 'org_city' => $in('org_city', 120), 'org_receipt_city' => $in('org_receipt_city', 120),
        'org_object' => $in('org_object', 1000), 'org_status' => $in('org_status', 190),
        'org_email' => $in('org_email', 190),
    ];
    if ($new['org_name'] === '') $errors[] = "Le nom de l'association est obligatoire.";
    if ($new['org_email'] !== '' && !filter_var($new['org_email'], FILTER_VALIDATE_EMAIL)) $errors[] = "L'e-mail de contact n'est pas valide.";
    if ($new['org_siret'] !== '' && !preg_match('/^\d{14}$/', preg_replace('/\s+/', '', $new['org_siret']))) $errors[] = "Le SIRET doit comporter 14 chiffres.";
    if (!$errors) {
        $old = suite_org($pdo);
        $by = function_exists('audit_actor') ? (string)(audit_actor()['name'] ?? '') : '';
        suite_org_save($pdo, $new, $by);
        audit_update('admin', 'organisation', 0, $new['org_name'], $old, $new);
        $success = "Informations enregistrées. Elles sont utilisées par les reçus fiscaux et le CMR.";
        $stored = suite_org_db($pdo) ?? [];
        $fromEnv = false;
    }
}
$v = $_SERVER['REQUEST_METHOD'] === 'POST' && $errors ? array_map(static fn($x) => (string)$x, $_POST) : suite_org($pdo);

$field = static function (string $key, string $label, string $hint = '', bool $area = false, int $rows = 3) use ($v): void {
    echo '<div class="tu-form-field"><label class="tu-label" for="' . h($key) . '">' . h($label) . '</label>';
    if ($area) echo '<textarea class="tu-input" id="' . h($key) . '" name="' . h($key) . '" rows="' . $rows . '" style="font-family:inherit;">' . h((string)($v[$key] ?? '')) . '</textarea>';
    else echo '<input class="tu-input" id="' . h($key) . '" name="' . h($key) . '" value="' . h((string)($v[$key] ?? '')) . '">';
    if ($hint !== '') echo '<div style="font-size:11.5px;color:var(--tu-ink-300);margin-top:3px;">' . h($hint) . '</div>';
    echo '</div>';
};
$pageTitle = 'Association — ' . suite_org_short();
?>
<!doctype html>
<html lang="fr">
<head>
    <meta charset="utf-8">
    <title><?= h($pageTitle) ?></title>
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <link rel="stylesheet" href="<?= h(suite_base()) ?>/assets/css/suite_nav.css<?= function_exists('suite_css_v') ? suite_css_v() : '' ?>"><?= function_exists('suite_pwa_head') ? suite_pwa_head() : '' ?>
    <style>
      body.tu-v2 { display: block; }
      body.tu-v2 .tu-main { margin-left: var(--tu-sw); padding: 24px; }
      @media (max-width: 900px) { body.tu-v2 .tu-main { margin-left: 0; padding: 16px; padding-top: 70px; } }
    </style>
</head>
<body class="tu-v2">
<?php require_once dirname(__DIR__) . '/shared/suite_nav.php'; suite_nav_render('organisation', ''); ?>
<div class="tu-main">
<div class="tu-topbar"><div class="tu-bc">
  <a href="<?= h(suite_base()) ?>/index.php" style="color:inherit;text-decoration:none;">Accueil</a><span class="tu-bc-sep">›</span>
  <span class="tu-bc-cur">Association</span>
</div></div>

<div class="tu-pg">
  <div class="tu-ph"><div>
    <div class="tu-ph-title">Informations de l'association</div>
    <div class="tu-ph-sub">Une seule source, utilisée par les reçus fiscaux et le CMR (lettre de voiture).</div>
  </div></div>

<?php if (!$ready): ?>
  <div class="tu-card" style="padding:24px;max-width:640px;">
    <h2 style="margin-top:0;">Réglages non initialisés</h2>
    <p>La table <code>suite_settings</code> n'existe pas encore. Applique la migration <code>011_suite_settings.sql</code> depuis <a href="<?= h(suite_base()) ?>/admin/migrations.php">Migrations SQL</a>.</p>
  </div>
<?php else: ?>
  <?php if ($success): ?><div style="background:var(--tu-green-soft);border:1.5px solid rgba(42,125,74,.25);border-radius:12px;padding:10px 16px;margin-bottom:14px;color:var(--tu-green-main);font-size:13px;"><?= h($success) ?></div><?php endif; ?>
  <?php foreach ($errors as $e): ?><div style="background:var(--tu-red-soft);border-radius:12px;padding:10px 16px;margin-bottom:14px;color:var(--tu-red-main);font-size:13px;"><?= h($e) ?></div><?php endforeach; ?>
  <?php if ($fromEnv): ?><div style="background:var(--tu-amber-soft,#fdf0e3);border-radius:12px;padding:10px 16px;margin-bottom:14px;font-size:13px;">Les valeurs ci-dessous viennent encore du fichier <code>.env</code> (ancien fonctionnement). Vérifie-les puis enregistre : elles seront désormais conservées dans l'application.</div><?php endif; ?>

  <form method="post" class="tu-card" style="padding:20px;max-width:720px;">
    <div class="tu-form-grid" style="gap:14px;">
      <?php $field('org_name', "Nom de l'association *", "Tel qu'il doit apparaître sur les reçus et le CMR"); ?>
      <?php $field('org_address', 'Adresse', "Une ligne par information (n° et rue, code postal et ville)", true, 3); ?>
      <?php $field('org_city', 'Ville', 'Facultatif si déjà présente dans l\'adresse'); ?>
      <?php $field('org_email', 'E-mail de contact', 'Affiché sur les attestations et reçus d\'adhésion'); ?>
      <?php $field('org_rna', 'Numéro RNA'); ?>
      <?php $field('org_siret', 'SIRET', '14 chiffres'); ?>
      <?php $field('org_receipt_city', 'Ville de signature des reçus', 'Par défaut : la ville ci-dessus'); ?>
      <?php $field('org_status', 'Qualité (reçus fiscaux)', "Ex. : Organisme d'intérêt général"); ?>
      <?php $field('org_object', 'Objet de l\'association (reçus fiscaux)', '', true, 3); ?>
    </div>
    <div style="margin-top:18px;"><button class="tu-btn tu-btn-p" type="submit">Enregistrer</button></div>
  </form>
<?php endif; ?>
</div>
</div>
</body>
</html>
