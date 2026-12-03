<?php
declare(strict_types=1);

// mailing/campaign.php — Détail d'une newsletter lancée : avancement, échecs, annulation ; suppression d'un brouillon.

require_once dirname(__DIR__) . '/shared/bootstrap.php';
require_admin();
require_once __DIR__ . '/includes/mailing.php';
require_once __DIR__ . '/includes/delivery.php';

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

$cnt = $pdo->prepare("SELECT status, COUNT(*) FROM mailing_recipients WHERE campaign_id = ? GROUP BY status");
$cnt->execute([$id]);
$by = ['pending' => 0, 'sent' => 0, 'failed' => 0];
foreach ($cnt->fetchAll(PDO::FETCH_KEY_PAIR) as $k => $n) $by[$k] = (int)$n;
$total = (int)$c['recipients_total'];
$done = $by['sent'] + $by['failed'];
$nExcluded = count(mailing_campaign_exclusions($pdo, $id));
$deliv = mailing_delivery_ready($pdo);
$dv = ['delivered' => 0, 'deferred' => 0, 'bounced' => 0, 'unknown' => 0];
$domains = [];
$rows = [];
$rFilter = (string)($_GET['r'] ?? '');
if (!in_array($rFilter, ['delivered', 'deferred', 'bounced', 'unknown'], true)) $rFilter = '';
if ($deliv) {
    $q = $pdo->prepare("SELECT delivery_status, status, COUNT(*) FROM mailing_recipients WHERE campaign_id = ? AND status <> 'pending' GROUP BY delivery_status, status");
    $q->execute([$id]);
    foreach ($q->fetchAll(PDO::FETCH_NUM) as [$d, $s, $n]) {
        if ($d !== null && isset($dv[$d])) $dv[$d] += (int)$n;
        elseif ($s === 'sent') $dv['unknown'] += (int)$n;
        else $dv['bounced'] += (int)$n;   // refus constaté à l'envoi (adresse invalide, désinscrit…)
    }
    $q = $pdo->prepare("SELECT LOWER(SUBSTRING_INDEX(email, '@', -1)) dom, COUNT(*) n,
            SUM(delivery_status = 'delivered') ok, SUM(delivery_status = 'deferred') wait,
            SUM(delivery_status = 'bounced' OR status = 'failed') ko, SUM(status = 'sent' AND delivery_status IS NULL) unk
        FROM mailing_recipients WHERE campaign_id = ? AND status <> 'pending' GROUP BY dom ORDER BY n DESC, dom LIMIT 12");
    $q->execute([$id]);
    $domains = $q->fetchAll(PDO::FETCH_ASSOC);
    if ($rFilter !== '') {
        $cond = $rFilter === 'unknown' ? "status = 'sent' AND delivery_status IS NULL" : ($rFilter === 'bounced' ? "(delivery_status = 'bounced' OR status = 'failed')" : "delivery_status = '$rFilter'");
        $q = $pdo->prepare("SELECT email, status, delivery_status, delivery_detail, error, delivery_at FROM mailing_recipients WHERE campaign_id = ? AND $cond ORDER BY email LIMIT 300");
        $q->execute([$id]);
        $rows = $q->fetchAll(PDO::FETCH_ASSOC);
    }
}
$failures = $pdo->prepare("SELECT email, error FROM mailing_recipients WHERE campaign_id = ? AND status = 'failed' ORDER BY id LIMIT 100");
$failures->execute([$id]);
$failures = $failures->fetchAll(PDO::FETCH_ASSOC);
$audiences = mailing_audiences();
$lists = implode(', ', array_map(static fn(string $k): string => $audiences[$k]['label'], mailing_parse_audiences((string)$c['audiences'])));
[$label, $tone] = mailing_status_label((string)$c['status']);
$csrf = mailing_csrf();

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
          <?php if ($deliv): ?>
          <p class="ml-muted">« Envoyé » = remis à notre serveur de messagerie. La remise réelle (acceptée ou refusée par le serveur du destinataire) est détaillée ci-dessous ; elle n'indique pas si le message est arrivé en courrier indésirable.</p>
          <?php else: ?>
          <p class="ml-muted">« Envoyé » signifie remis au serveur de messagerie. Pour suivre la remise réelle, exécutez la migration 006 du Mailing.</p>
          <?php endif; ?>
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
    <?php if ($deliv && $total > 0 && ($by['sent'] || $by['failed'])): $dlabels = mailing_delivery_labels(); ?>
    <div class="tu-card" style="margin-bottom:20px;" id="remise">
      <div class="ml-card-h"><b>Remise réelle</b><p>Réponse du serveur de chaque destinataire, relevée dans le journal de la messagerie.</p></div>
      <div class="ml-card-b">
        <div style="display:flex;gap:8px;flex-wrap:wrap;margin-bottom:6px;">
          <?php foreach ([['delivered', 'Remis', 'green'], ['deferred', 'En attente', 'amber'], ['bounced', 'Refusés', 'red'], ['unknown', 'Pas encore vérifiés', 'sand']] as [$k, $l, $t]): ?>
            <a href="?id=<?= $id ?>&r=<?= $k ?>#remise" class="ml-pill ml-pill-<?= $t ?>" style="text-decoration:none;<?= $rFilter === $k ? 'outline:2px solid currentColor;' : '' ?>"><?= $dv[$k] ?> <?= $l ?></a>
          <?php endforeach; ?>
          <?php if ($rFilter !== ''): ?><a href="?id=<?= $id ?>#remise" class="ml-muted" style="align-self:center;font-size:12px;">Voir le résumé</a><?php endif; ?>
        </div>
        <?php if ($rFilter === '' && $domains): ?>
        <table class="tu-tbl" style="margin-top:8px;"><thead><tr><th>Messagerie</th><th>Envoyés</th><th>Remis</th><th>En attente</th><th>Refusés</th><th>À vérifier</th></tr></thead><tbody>
          <?php foreach ($domains as $d): ?>
            <tr><td><?= $h($d['dom']) ?></td><td><?= (int)$d['n'] ?></td><td><?= (int)$d['ok'] ?></td><td><?= (int)$d['wait'] ?: '' ?></td><td><?= (int)$d['ko'] ?: '' ?></td><td class="ml-muted"><?= (int)$d['unk'] ?: '' ?></td></tr>
          <?php endforeach; ?>
        </tbody></table>
        <?php elseif ($rFilter !== ''): ?>
          <?php if (!$rows): ?><p class="ml-muted">Aucun destinataire dans cette catégorie.</p><?php else: ?>
          <table class="tu-tbl" style="margin-top:8px;"><tbody>
            <?php foreach ($rows as $r): [$lab, $tone] = $dlabels[(string)$r['delivery_status']] ?? ($r['status'] === 'failed' ? ['Refusé', 'red'] : ['Pas encore vérifié', 'sand']); ?>
              <tr><td><?= $h($r['email']) ?></td><td><span class="ml-pill ml-pill-<?= $h($tone) ?>"><?= $h($lab) ?></span></td>
                  <td class="ml-muted"><?= $h((string)($r['delivery_detail'] ?: $r['error'] ?: '')) ?></td></tr>
            <?php endforeach; ?>
          </tbody></table>
          <?php endif; ?>
        <?php endif; ?>
        <?php if ($dv['unknown'] > 0): ?><p class="ml-muted" style="margin-top:10px;">« Pas encore vérifiés » : le suivi se met à jour chaque minute ; si ce nombre ne baisse pas, consultez la page « File d'envoi ».</p><?php endif; ?>
      </div>
    </div>
    <?php endif; ?>
    <?php if ($failures && !$deliv): ?>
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
