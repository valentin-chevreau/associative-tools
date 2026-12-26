<?php
declare(strict_types=1);

// reports/volunteer_km.php — Présences par bénévole (événements détaillés) et estimation kilométrique au barème forfaitaire.
// Document interne et nominatif : réservé au droit « Rapports ». Indicatif : ne remplace pas les frais réels justifiés.

require_once dirname(__DIR__) . '/shared/bootstrap.php';
require_admin();
require_once __DIR__ . '/includes/metrics.php';

$pdo = _bootstrap_get_pdo();
if (!($pdo instanceof PDO)) { http_response_code(500); echo 'Connexion base de données indisponible.'; exit; }
rep_pdo_prepare_mode($pdo);

$year = isset($_GET['year']) ? (int)$_GET['year'] : (int)($_POST['year'] ?? date('Y'));
if ($year < 2000 || $year > (int)date('Y') + 1) $year = (int)date('Y');
$vid  = (int)($_GET['id'] ?? 0);
$base = suite_base() . '/reports';
$h = static fn($s): string => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
if (session_status() !== PHP_SESSION_ACTIVE) session_start();
if (empty($_SESSION['rep_csrf'])) $_SESSION['rep_csrf'] = bin2hex(random_bytes(24));
$csrf = (string)$_SESSION['rep_csrf'];

$ready = rep_table_exists($pdo, 'volunteer_km_bareme') && rep_table_exists($pdo, 'volunteer_km_rate');
$rcReady = $ready && rep_table_exists($pdo, 'volunteer_km_receipts');

// Types d'événements connus (libellés) + types réellement utilisés.
$types = [];
try {
    foreach ($pdo->query("SELECT code, label FROM planning_event_types ORDER BY label")->fetchAll(PDO::FETCH_ASSOC) as $t) $types[(string)$t['code']] = (string)$t['label'];
    foreach ($pdo->query("SELECT DISTINCT event_type FROM planning_events WHERE event_type IS NOT NULL AND event_type <> ''")->fetchAll(PDO::FETCH_COLUMN) as $c) {
        if (!isset($types[(string)$c])) $types[(string)$c] = (string)$c;
    }
} catch (Throwable) {}

$flash = '';
if ($rcReady && $_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'receipt') {
    if (!hash_equals($csrf, (string)($_POST['csrf'] ?? ''))) { http_response_code(400); exit('Session expirée : rechargez la page.'); }
    $rv = (int)($_POST['volunteer_id'] ?? 0);
    if ($rv > 0) {
        if (($_POST['set'] ?? '') === '1') $pdo->prepare("INSERT IGNORE INTO volunteer_km_receipts (year, volunteer_id) VALUES (?, ?)")->execute([$year, $rv]);
        else $pdo->prepare("DELETE FROM volunteer_km_receipts WHERE year = ? AND volunteer_id = ?")->execute([$year, $rv]);
        if (function_exists('audit_log')) audit_log('reports', 'update', 'km_receipt', $rv, 'Reçu ' . $year, ['emis' => ($_POST['set'] ?? '') === '1']);
    }
    header('Location: ' . $base . '/volunteer_km.php?year=' . $year . ($vid ? '&id=' . $vid : ''));
    exit;
}
if ($ready && $_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!hash_equals($csrf, (string)($_POST['csrf'] ?? ''))) { http_response_code(400); exit('Session expirée : rechargez la page.'); }
    $num = static fn($v): float => max(0.0, min(9999.0, (float)str_replace(',', '.', trim((string)$v))));
    $up = $pdo->prepare("INSERT INTO volunteer_km_bareme (event_type, km) VALUES (?, ?) ON DUPLICATE KEY UPDATE km = VALUES(km)");
    foreach ($types as $code => $_) {
        if (isset($_POST['km'][$code])) $up->execute([(string)$code, $num($_POST['km'][$code])]);
    }
    $pdo->prepare("INSERT INTO volunteer_km_rate (year, eur_per_km) VALUES (?, ?) ON DUPLICATE KEY UPDATE eur_per_km = VALUES(eur_per_km)")
        ->execute([$year, min(99.0, $num($_POST['rate'] ?? 0))]);
    if (function_exists('audit_log')) audit_log('reports', 'update', 'km_bareme', $year, 'Barème kilométrique bénévoles');
    $_SESSION['rep_flash'] = 'Barème enregistré.';
    header('Location: ' . $base . '/volunteer_km.php?year=' . $year . ($vid ? '&id=' . $vid : ''));
    exit;
}
if (!empty($_SESSION['rep_flash'])) { $flash = (string)$_SESSION['rep_flash']; unset($_SESSION['rep_flash']); }

$bareme = []; $rate = 0.0;
if ($ready) {
    foreach ($pdo->query("SELECT event_type, km FROM volunteer_km_bareme")->fetchAll(PDO::FETCH_ASSOC) as $r) $bareme[(string)$r['event_type']] = (float)$r['km'];
    $st = $pdo->prepare("SELECT eur_per_km FROM volunteer_km_rate WHERE year = ?");
    $st->execute([$year]);
    $rate = (float)($st->fetchColumn() ?: 0);
}

$issued = [];
if ($rcReady) {
    $q = $pdo->prepare("SELECT volunteer_id, issued_at FROM volunteer_km_receipts WHERE year = ?");
    $q->execute([$year]);
    foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) $issued[(int)$r['volunteer_id']] = (string)$r['issued_at'];
}

// Présences de l'année, regroupées par (bénévole, événement) : un déplacement par événement, même s'il y a plusieurs créneaux.
[$start, $end, $now] = rep_period($year);
$p = rep_sql_parts($pdo);
$st = $pdo->prepare("
    SELECT r.volunteer_id AS vid, u.first_name, u.last_name, e.id AS eid, e.title, e.event_type,
           MIN({$p['startExpr']}) AS starts,
           COALESCE(SUM(TIMESTAMPDIFF(MINUTE, {$p['startExpr']}, {$p['endExpr']})), 0) AS minutes
    {$p['regFrom']}
    JOIN users u ON u.id = r.volunteer_id
    WHERE r.status = 'present' AND e.is_cancelled = 0
      AND {$p['startExpr']} BETWEEN :start AND :end AND {$p['endExpr']} < :now
    GROUP BY r.volunteer_id, u.first_name, u.last_name, e.id, e.title, e.event_type
    ORDER BY starts
");
$st->execute(['start' => $start, 'end' => $end, 'now' => $now]);
$byVol = [];
foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
    $km = $bareme[(string)$r['event_type']] ?? 0.0;
    $v = &$byVol[(int)$r['vid']];
    $v ??= ['id' => (int)$r['vid'], 'name' => trim($r['first_name'] . ' ' . $r['last_name']), 'events' => [], 'minutes' => 0, 'km' => 0.0];
    $v['events'][] = ['date' => (string)$r['starts'], 'title' => (string)$r['title'], 'type' => (string)$r['event_type'], 'minutes' => (int)$r['minutes'], 'km' => $km];
    $v['minutes'] += (int)$r['minutes'];
    $v['km'] += $km;
    unset($v);
}
uasort($byVol, static fn($a, $b) => [$b['km'], $b['minutes']] <=> [$a['km'], $a['minutes']]);

$fmt1 = static fn($n): string => number_format((float)$n, 1, ',', ' ');
$eur  = static fn($n): string => number_format((float)$n, 2, ',', ' ') . ' €';
$cell = static function ($v): string { $v = (string)$v; return $v !== '' && strpbrk($v[0], "=+-@\t\r") !== false ? "'" . $v : $v; };

if (($_GET['print'] ?? '') === '1' && $vid && isset($byVol[$vid])) {
    $v = $byVol[$vid];
    $org = function_exists('suite_org_label') ? suite_org_label() : 'Association';
    require_once dirname(__DIR__) . '/shared/stamp.php';
    $stamp = suite_stamp_html($pdo, date('d/m/Y'));
    ?><!doctype html><html lang="fr"><head><meta charset="utf-8"><title>Frais de déplacement <?= $year ?> — <?= $h($v['name']) ?></title>
<style>body{font:14px/1.5 -apple-system,Segoe UI,Helvetica,Arial,sans-serif;color:#1a1510;max-width:760px;margin:30px auto;padding:0 20px}
h1{font-size:20px;margin:0 0 4px}table{width:100%;border-collapse:collapse;margin:16px 0}th,td{border:1px solid #cfc5b6;padding:6px 8px;text-align:left}
th.n,td.n{text-align:right;white-space:nowrap}.sig{display:flex;gap:40px;margin-top:40px}.sig div{flex:1;border-top:1px solid #1a1510;padding-top:6px;font-size:12px}
.noprint{margin-bottom:16px}@media print{.noprint{display:none}}</style></head><body>
<div class="noprint"><button onclick="window.print()">Imprimer / enregistrer en PDF</button></div>
<h1><?= $h($org) ?></h1>
<div>Relevé des déplacements bénévoles — année <?= $year ?></div>
<p><b>Bénévole :</b> <?= $h($v['name']) ?></p>
<table><thead><tr><th>Date</th><th>Événement</th><th class="n">Km</th><th class="n">Montant</th></tr></thead><tbody>
<?php foreach ($v['events'] as $e): ?><tr><td><?= $h(date('d/m/Y', strtotime($e['date']))) ?></td><td><?= $h($e['title']) ?></td><td class="n"><?= $fmt1($e['km']) ?></td><td class="n"><?= $eur($e['km'] * $rate) ?></td></tr><?php endforeach; ?>
<tr><th colspan="2">Total</th><th class="n"><?= $fmt1($v['km']) ?></th><th class="n"><?= $eur($v['km'] * $rate) ?></th></tr></tbody></table>
<p>Tarif appliqué : <?= number_format($rate, 3, ',', ' ') ?> € par kilomètre.</p>
<p>Je soussigné(e) <b><?= $h($v['name']) ?></b> certifie avoir engagé ces frais de déplacement à titre personnel pour les activités de l'association et <b>renonce expressément à leur remboursement</b>, que je laisse à l'association à titre de don.</p>
<div class="sig"><div>Date et signature du bénévole</div><div style="position:relative;">Pour l'association (nom, fonction, signature)<?php if ($stamp !== ''): ?><span style="position:absolute;right:0;top:-100px;"><?= $stamp ?></span><?php endif; ?></div></div>
</body></html><?php
    exit;
}

if (($_GET['export'] ?? '') === 'csv') {
    if (function_exists('audit_log')) audit_log('reports', 'export', 'km_presences', $vid ?: null, 'Présences et barème km ' . $year);
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="presences_benevoles_' . $year . ($vid ? '_' . $vid : '') . '.csv"');
    header('Cache-Control: no-store');
    $o = fopen('php://output', 'w'); fwrite($o, "\xEF\xBB\xBF");
    fputcsv($o, ['Bénévole', 'Date', 'Événement', 'Type', 'Heures', 'Km forfaitaires', 'Montant (€)'], ';');
    foreach ($byVol as $v) {
        if ($vid && $v['id'] !== $vid) continue;
        foreach ($v['events'] as $e) {
            fputcsv($o, [$cell($v['name']), date('d/m/Y H:i', strtotime($e['date'])), $cell($e['title']), $cell($types[$e['type']] ?? $e['type']),
                str_replace('.', ',', (string)round($e['minutes'] / 60, 2)), str_replace('.', ',', (string)$e['km']), str_replace('.', ',', (string)round($e['km'] * $rate, 2))], ';');
        }
    }
    fclose($o); exit;
}

$title = "Présences et km $year";
$suiteActiveItem = 'reports-vol';
ob_start();
?>
<style>
.vk-pad{padding:18px 20px}.vk-tbl td.num,.vk-tbl th.num{text-align:right;white-space:nowrap}
.vk-grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(230px,1fr));gap:12px;margin:12px 0}
.vk-grid label{display:block;font-size:12px;font-weight:700;color:var(--tu-ink-400,#6b5c47);margin-bottom:4px}
.vk-note{font-size:12px;color:var(--tu-ink-300,#a89880);margin:10px 2px}
</style>
<div class="tu-topbar">
  <div class="tu-bc">
    <a href="<?= $h(suite_base()) ?>/index.php" style="color:inherit;text-decoration:none;">Accueil</a><span class="tu-bc-sep">›</span>
    <a href="<?= $h($base) ?>/index.php" style="color:inherit;text-decoration:none;">Rapports</a><span class="tu-bc-sep">›</span>
    <a href="<?= $h($base) ?>/volunteers.php?year=<?= $year ?>" style="color:inherit;text-decoration:none;">Bilan bénévoles</a><span class="tu-bc-sep">›</span>
    <span class="tu-bc-cur">Présences et km</span>
  </div>
  <div class="tu-topbar-acts">
    <a class="tu-btn tu-btn-s tu-btn-sm" href="?year=<?= $year - 1 ?>">← <?= $year - 1 ?></a>
    <a class="tu-btn tu-btn-s tu-btn-sm" href="?year=<?= $year + 1 ?>"><?= $year + 1 ?> →</a>
    <a class="tu-btn tu-btn-s tu-btn-sm" href="?year=<?= $year ?>&amp;export=csv<?= $vid ? '&amp;id=' . $vid : '' ?>">Exporter en CSV</a>
  </div>
</div>
<div class="tu-pg">
  <div class="tu-ph"><div>
    <div class="tu-ph-title">Présences et estimation kilométrique <?= $year ?></div>
    <div class="tu-ph-sub">Événements passés où le bénévole est marqué présent ; un déplacement forfaitaire compté par événement</div>
  </div></div>
  <?php if ($flash !== ''): ?><div style="background:var(--tu-green-soft);border-radius:12px;padding:12px 16px;margin-bottom:16px;color:var(--tu-green-main);font-size:13px;"><?= $h($flash) ?></div><?php endif; ?>

<?php if (!$ready): ?>
  <div class="tu-card vk-pad">Le barème n'est pas encore installé : lancez la migration <b>018</b> depuis « Migrations SQL ».</div>
<?php else: ?>
  <div class="tu-card vk-pad" style="margin-bottom:20px;">
    <b>Barème forfaitaire</b>
    <p class="vk-note" style="margin-top:4px;">Kilomètres comptés pour une présence à un événement de ce type, identiques pour tous les bénévoles. Mettez 0 pour ne rien compter.</p>
    <form method="post">
      <input type="hidden" name="csrf" value="<?= $h($csrf) ?>"><input type="hidden" name="year" value="<?= $year ?>">
      <div class="vk-grid">
        <?php foreach ($types as $code => $label): ?>
          <div><label for="km_<?= $h($code) ?>"><?= $h($label) ?> (km)</label>
          <input class="tu-input" id="km_<?= $h($code) ?>" name="km[<?= $h($code) ?>]" inputmode="decimal" value="<?= $h(rtrim(rtrim(number_format($bareme[$code] ?? 0, 1, '.', ''), '0'), '.') ?: '0') ?>"></div>
        <?php endforeach; ?>
        <div><label for="rate">Tarif au km en <?= $year ?> (€)</label>
        <input class="tu-input" id="rate" name="rate" inputmode="decimal" value="<?= $h(rtrim(rtrim(number_format($rate, 3, '.', ''), '0'), '.') ?: '0') ?>"></div>
      </div>
      <button class="tu-btn tu-btn-p tu-btn-sm">Enregistrer le barème</button>
    </form>
  </div>
<?php endif; ?>

<?php if ($vid && isset($byVol[$vid])): $v = $byVol[$vid]; ?>
  <div class="tu-card" style="overflow-x:auto;">
    <div class="vk-pad"><b><?= $h($v['name']) ?></b> — <?= count($v['events']) ?> événement<?= count($v['events']) > 1 ? 's' : '' ?>, <?= $fmt1($v['minutes'] / 60) ?> h, <?= $fmt1($v['km']) ?> km forfaitaires<?= $rate > 0 ? ', ' . $eur($v['km'] * $rate) : '' ?>
      · <a href="?year=<?= $year ?>&amp;id=<?= $v['id'] ?>&amp;print=1" target="_blank" rel="noopener" style="color:var(--tu-amber-600);font-weight:700;">Fiche à imprimer</a>
      · <a href="?year=<?= $year ?>" style="color:var(--tu-amber-600);font-weight:700;">← Tous les bénévoles</a></div>
    <table class="tu-tbl vk-tbl"><thead><tr><th>Date</th><th>Événement</th><th>Type</th><th class="num">Heures</th><th class="num">Km</th><th class="num">Montant</th></tr></thead><tbody>
    <?php foreach ($v['events'] as $e): ?>
      <tr><td><?= $h(date('d/m/Y', strtotime($e['date']))) ?></td><td><?= $h($e['title']) ?></td><td><?= $h($types[$e['type']] ?? $e['type']) ?></td>
      <td class="num"><?= $fmt1($e['minutes'] / 60) ?> h</td><td class="num"><?= $fmt1($e['km']) ?></td><td class="num"><?= $eur($e['km'] * $rate) ?></td></tr>
    <?php endforeach; ?></tbody></table>
  </div>
<?php else: ?>
  <div class="tu-card" style="overflow-x:auto;">
    <?php if (!$byVol): ?><div class="vk-pad" style="color:var(--tu-ink-400);font-size:13px;">Aucune présence enregistrée sur cette période.</div><?php else: ?>
    <table class="tu-tbl vk-tbl"><thead><tr><th>Bénévole</th><th class="num">Événements</th><th class="num">Heures</th><th class="num">Km forfaitaires</th><th class="num">Montant</th><?php if ($rcReady): ?><th>Reçu <?= $year ?></th><?php endif; ?><th></th></tr></thead><tbody>
    <?php foreach ($byVol as $v): ?>
      <tr><td><strong><?= $h($v['name']) ?></strong></td><td class="num"><?= count($v['events']) ?></td><td class="num"><?= $fmt1($v['minutes'] / 60) ?> h</td>
      <td class="num"><?= $fmt1($v['km']) ?></td><td class="num"><?= $eur($v['km'] * $rate) ?></td>
      <?php if ($rcReady): $is = isset($issued[$v['id']]); ?><td style="white-space:nowrap;">
        <form method="post" style="display:inline-flex;gap:8px;align-items:center;margin:0;"><input type="hidden" name="csrf" value="<?= $h($csrf) ?>"><input type="hidden" name="action" value="receipt"><input type="hidden" name="year" value="<?= $year ?>"><input type="hidden" name="volunteer_id" value="<?= $v['id'] ?>"><input type="hidden" name="set" value="<?= $is ? '0' : '1' ?>">
        <?php if ($is): ?><span class="tu-bdg tu-bdg-green">Émis le <?= $h(date('d/m/Y', strtotime($issued[$v['id']]))) ?></span><button class="tu-btn tu-btn-s tu-btn-sm" title="Annuler">×</button>
        <?php else: ?><button class="tu-btn tu-btn-s tu-btn-sm">Marquer émis</button><?php endif; ?></form></td><?php endif; ?>
      <td style="text-align:right;"><a href="?year=<?= $year ?>&amp;id=<?= $v['id'] ?>" class="tu-btn tu-btn-s tu-btn-sm">Détail</a></td></tr>
    <?php endforeach; ?></tbody></table><?php endif; ?>
  </div>
<?php endif; ?>
  <p class="vk-note">Document interne, données nominatives. Estimation forfaitaire et indicative : un reçu d'abandon de frais doit reposer sur des frais réellement engagés et justifiés par le bénévole ; ces chiffres servent de base de travail.</p>
</div>
<?php
$content = ob_get_clean();
include __DIR__ . '/includes/layout.php';
