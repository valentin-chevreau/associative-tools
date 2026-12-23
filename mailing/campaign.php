<?php
declare(strict_types=1);

// mailing/campaign.php — Détail d'une newsletter lancée : avancement, échecs, annulation ; suppression d'un brouillon.

require_once dirname(__DIR__) . '/shared/bootstrap.php';
require_admin();
require_once __DIR__ . '/includes/mailing.php';

$pdo = mailing_pdo();
if (!mailing_tables_ready($pdo)) mailing_redirect('index.php');
$h = 'mailing_h';

$id = (int)($_GET['id'] ?? $_POST['id'] ?? 0);
$st = $pdo->prepare("SELECT * FROM mailing_campaigns WHERE id = ?");
$st->execute([$id]);
$c = $st->fetch(PDO::FETCH_ASSOC);
if (!$c) { mailing_flash('Newsletter introuvable.', 'err'); mailing_redirect('index.php'); }

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!mailing_csrf_ok()) { http_response_code(400); exit('Session expirée : rechargez la page.'); }
    $action = (string)($_POST['action'] ?? '');
    if ($action === 'cancel' && in_array($c['status'], ['queued', 'sending'], true)) {
        $pdo->prepare("UPDATE mailing_campaigns SET status = 'cancelled', finished_at = NOW() WHERE id = ?")->execute([$id]);
        audit_log('mailing', 'update', 'campaign', $id, (string)$c['subject'], ['status' => 'cancelled']);
        mailing_flash("Envoi annulé. Les messages déjà partis ne peuvent pas être rappelés.");
    } elseif ($action === 'delete' && in_array($c['status'], ['draft', 'cancelled'], true)) {
        try { $pdo->prepare("DELETE FROM mailing_tracking_links WHERE campaign_id = ?")->execute([$id]); } catch (Throwable) {}
        $pdo->prepare("DELETE FROM mailing_campaigns WHERE id = ?")->execute([$id]);
        audit_log('mailing', 'delete', 'campaign', $id, (string)$c['subject']);
        mailing_flash("Newsletter supprimée.");
        mailing_redirect('index.php');
    } elseif ($action === 'duplicate') {
        $pdo->prepare("INSERT INTO mailing_campaigns (subject, preheader, blocks, audiences, created_by)
            SELECT CONCAT(LEFT(subject, 180), ' (copie)'), preheader, blocks, audiences, ? FROM mailing_campaigns WHERE id = ?")
            ->execute([current_volunteer_id(), $id]);
        mailing_flash("Copie créée en brouillon.");
        mailing_redirect('compose.php?id=' . (int)$pdo->lastInsertId());
    }
    mailing_redirect('campaign.php?id=' . $id);
}

if (($_GET['export'] ?? '') === 'csv' && mailing_tracking_ready($pdo)) {
    $cell = static function ($v): string {
        $v = (string)$v;
        return $v !== '' && strpbrk($v[0], "=+-@\t\r") !== false ? "'" . $v : $v;
    };
    audit_log('mailing', 'export', 'campaign', $id, (string)$c['subject']);
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="newsletter_' . $id . '_statistiques.csv"');
    header('Cache-Control: no-store');
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF");
    $sx = mailing_campaign_stats($pdo, $id);
    fputcsv($out, ['Objet', (string)$c['subject']], ';');
    fputcsv($out, ['Envoyés', $sx['sent']], ';');
    fputcsv($out, ['Ouverts (uniques)', $sx['opened'], mailing_pct($sx['opened'], $sx['sent'])], ';');
    fputcsv($out, ['Ont cliqué (uniques)', $sx['clicked'], mailing_pct($sx['clicked'], $sx['sent'])], ';');
    fputcsv($out, [], ';');
    fputcsv($out, ['Lien', 'Clics'], ';');
    foreach (mailing_campaign_links($pdo, $id) as $l) fputcsv($out, [$cell($l['url']), (int)$l['click_count']], ';');
    fputcsv($out, [], ';');
    fputcsv($out, ['E-mail', 'Nom', 'Première ouverture', 'Nombre d\'ouvertures', 'Premier clic', 'Nombre de clics'], ';');
    foreach (mailing_campaign_activity($pdo, $id, 100000) as $a) {
        fputcsv($out, [$cell($a['email']), $cell($a['name'] ?? ''), $a['opened_at'] ?? '', (int)$a['open_count'], $a['clicked_at'] ?? '', (int)$a['click_count']], ';');
    }
    fclose($out);
    exit;
}

$cnt = $pdo->prepare("SELECT status, COUNT(*) FROM mailing_recipients WHERE campaign_id = ? GROUP BY status");
$cnt->execute([$id]);
$by = ['pending' => 0, 'sent' => 0, 'failed' => 0];
foreach ($cnt->fetchAll(PDO::FETCH_KEY_PAIR) as $k => $n) $by[$k] = (int)$n;
$total = (int)$c['recipients_total'];
$done = $by['sent'] + $by['failed'];
$nExcluded = count(mailing_campaign_exclusions($pdo, $id));
$failures = $pdo->prepare("SELECT email, error FROM mailing_recipients WHERE campaign_id = ? AND status = 'failed' ORDER BY id LIMIT 100");
$failures->execute([$id]);
$failures = $failures->fetchAll(PDO::FETCH_ASSOC);
$audiences = mailing_audiences();
$lists = implode(', ', array_map(static fn(string $k): string => $audiences[$k]['label'], mailing_parse_audiences((string)$c['audiences'])));
[$label, $tone] = mailing_status_label((string)$c['status']);
$csrf = mailing_csrf();
$track = mailing_tracking_ready($pdo);
$st = $track ? mailing_campaign_stats($pdo, $id) : null;
$tLinks = $track ? mailing_campaign_links($pdo, $id) : [];
$activity = $track ? mailing_campaign_activity($pdo, $id) : [];

mailing_page_start((string)$c['subject'], 'mailing-history', 'Détail');
?>
<div class="tu-ph"><div>
  <div class="tu-ph-title"><?= $h($c['subject']) ?></div>
  <div class="tu-ph-sub"><span class="ml-pill ml-pill-<?= $h($tone) ?>"><?= $h($label) ?></span>
    <?php if ($c['status'] === 'queued'): ?> · <?= $c['scheduled_at'] ? 'Départ le ' . $h(date('d/m/Y à H:i', strtotime((string)$c['scheduled_at']))) : 'Départ à la prochaine minute' ?><?php endif; ?>
    · Listes : <?= $h($lists) ?></div>
</div></div>

<div style="display:grid;grid-template-columns:minmax(0,1fr) minmax(0,420px);gap:20px;align-items:start;">
  <div>
    <div class="tu-card" style="margin-bottom:20px;">
      <div class="ml-card-h"><b>Avancement</b></div>
      <div class="ml-card-b">
        <?php if ($total > 0): ?>
          <div class="ml-bar"><i style="width:<?= (int)round($done / $total * 100) ?>%"></i></div>
          <p style="margin:8px 0 0;font-size:13px;"><b><?= $by['sent'] ?></b> envoyés sur <?= $total ?><?= $by['failed'] ? ' · <b>' . $by['failed'] . '</b> en échec' : '' ?><?= $by['pending'] ? ' · ' . $by['pending'] . ' en attente' : '' ?></p>
          <?php if ($nExcluded): ?><p class="ml-muted"><?= $nExcluded ?> personne<?= $nExcluded > 1 ? 's' : '' ?> décochée<?= $nExcluded > 1 ? 's' : '' ?> pour cet envoi.</p><?php endif; ?>
          <p class="ml-muted">« Envoyé » signifie remis au serveur de messagerie. Les rebonds (boîte pleine, adresse inconnue) ne sont pas suivis.</p>
        <?php else: ?>
          <p class="ml-muted" style="margin:0;">La liste des destinataires est figée au moment du départ.</p>
        <?php endif; ?>
        <form method="post" style="display:flex;gap:10px;flex-wrap:wrap;margin-top:14px;">
          <input type="hidden" name="csrf" value="<?= $h($csrf) ?>"><input type="hidden" name="id" value="<?= $id ?>">
          <?php if (in_array($c['status'], ['queued', 'sending'], true)): ?>
            <button name="action" value="cancel" class="tu-btn tu-btn-s" data-confirm="Annuler cet envoi ? Les messages restants ne partiront pas.">Annuler l'envoi</button>
          <?php endif; ?>
          <button name="action" value="duplicate" class="tu-btn tu-btn-s">Dupliquer en brouillon</button>
          <?php if ($c['status'] === 'cancelled'): ?>
            <button name="action" value="delete" class="tu-btn tu-btn-s" data-confirm="Supprimer définitivement cette newsletter ?">Supprimer</button>
          <?php endif; ?>
        </form>
      </div>
    </div>
    <?php if ($track && in_array($c['status'], ['sending', 'sent'], true) && $st['sent'] > 0): ?>
    <div class="tu-card" style="margin-bottom:20px;">
      <div class="ml-card-h"><b>Ouvertures et clics</b> <a href="campaign.php?id=<?= $id ?>&amp;export=csv" class="tu-btn tu-btn-s tu-btn-sm" style="float:right;">Exporter en CSV</a></div>
      <div class="ml-card-b">
        <div style="display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:12px;">
          <div><div style="font-size:26px;font-weight:800;"><?= $h(mailing_pct($st['opened'], $st['sent'])) ?></div><div class="ml-muted"><?= $st['opened'] ?> ouvert<?= $st['opened'] > 1 ? 's' : '' ?> sur <?= $st['sent'] ?></div></div>
          <div><div style="font-size:26px;font-weight:800;"><?= $h(mailing_pct($st['clicked'], $st['sent'])) ?></div><div class="ml-muted"><?= $st['clicked'] ?> ayant cliqué</div></div>
          <div><div style="font-size:26px;font-weight:800;"><?= $h(mailing_pct($st['clicked'], max(1, $st['opened']))) ?></div><div class="ml-muted">clics / ouvertures</div></div>
        </div>
        <p class="ml-muted" style="margin:12px 0 0;">Les ouvertures sont indicatives : certaines messageries (Apple Mail, Gmail) chargent les images automatiquement, ce qui peut gonfler le chiffre, et d'autres les bloquent. Les clics sont plus fiables.</p>
      </div>
    </div>
    <?php if ($tLinks): ?>
    <div class="tu-card" style="margin-bottom:20px;overflow-x:auto;">
      <div class="ml-card-h"><b>Liens cliqués</b></div>
      <table class="tu-tbl"><tbody>
      <?php foreach ($tLinks as $l): ?><tr><td style="word-break:break-all;"><?= $h($l['url']) ?></td><td style="text-align:right;white-space:nowrap;"><b><?= (int)$l['click_count'] ?></b> clic<?= (int)$l['click_count'] > 1 ? 's' : '' ?></td></tr><?php endforeach; ?>
      </tbody></table>
    </div>
    <?php endif; ?>
    <?php if ($activity): ?>
    <div class="tu-card" style="margin-bottom:20px;overflow-x:auto;">
      <div class="ml-card-h"><b>Par destinataire</b><p>Les plus actifs en premier<?= $st['sent'] > count($activity) ? ' (' . count($activity) . ' premiers)' : '' ?>.</p></div>
      <table class="tu-tbl"><thead><tr><th>Destinataire</th><th>Ouvert</th><th>Clics</th></tr></thead><tbody>
      <?php foreach ($activity as $a): ?><tr>
        <td><?= $h($a['name'] !== '' && $a['name'] !== null ? $a['name'] . ' · ' : '') ?><span class="ml-muted"><?= $h($a['email']) ?></span></td>
        <td><?php if ($a['opened_at']): ?><span class="ml-pill ml-pill-green"><?= (int)$a['open_count'] ?>×</span> <span class="ml-muted"><?= $h(date('d/m H:i', strtotime((string)$a['opened_at']))) ?></span><?php else: ?><span class="ml-muted">—</span><?php endif; ?></td>
        <td><?= $a['clicked_at'] ? '<span class="ml-pill ml-pill-green">' . (int)$a['click_count'] . '×</span>' : '<span class="ml-muted">—</span>' ?></td>
      </tr><?php endforeach; ?>
      </tbody></table>
    </div>
    <?php endif; ?>
    <?php endif; ?>
    <?php if ($failures): ?>
    <div class="tu-card">
      <div class="ml-card-h"><b>Échecs</b><p>Adresses pour lesquelles le serveur de messagerie a refusé le message<?= $by['failed'] > 100 ? ' (100 premières)' : '' ?>. Corrigez-les dans la fiche concernée.</p></div>
      <table class="tu-tbl"><tbody>
      <?php foreach ($failures as $f): ?><tr><td><?= $h($f['email']) ?></td><td class="ml-muted"><?= $h($f['error']) ?></td></tr><?php endforeach; ?>
      </tbody></table>
    </div>
    <?php endif; ?>
  </div>
  <div class="tu-card" style="position:sticky;top:16px;">
    <div class="ml-card-h"><b>Message envoyé</b></div>
    <iframe src="preview.php?id=<?= $id ?>" title="Aperçu" style="width:100%;height:620px;border:0;background:#f5f0e8;border-radius:0 0 14px 14px;"></iframe>
  </div>
</div>
<?php mailing_page_end();
