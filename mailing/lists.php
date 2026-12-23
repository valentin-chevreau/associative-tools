<?php
declare(strict_types=1);

// mailing/lists.php — Listes de diffusion : calculées depuis l'existant, avec ajouts / retraits manuels
// et choix « newsletter oui / non » de chaque personne.

require_once dirname(__DIR__) . '/shared/bootstrap.php';
require_admin();
require_once __DIR__ . '/includes/mailing.php';

$pdo = mailing_pdo();
$ready = mailing_tables_ready($pdo);
$audiences = mailing_audiences();
$me = current_volunteer_id();
$h = 'mailing_h';

$key = (string)($_GET['list'] ?? '');
if ($key !== '' && !isset($audiences[$key])) $key = '';

if ($ready && $_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!mailing_csrf_ok()) { http_response_code(400); exit('Session expirée : rechargez la page.'); }
    $action = (string)($_POST['action'] ?? '');
    $pk = (string)($_POST['list'] ?? '');
    $email = mb_strtolower(trim((string)($_POST['email'] ?? '')));
    $back = 'lists.php' . ($pk !== '' ? '?list=' . urlencode($pk) : '');

    if ($action === 'create_list') {
        [$newKey, $err] = mailing_custom_list_create($pdo, (string)($_POST['label'] ?? ''), (string)($_POST['description'] ?? ''), $me);
        if ($err) { mailing_flash($err, 'err'); mailing_redirect('lists.php'); }
        audit_log('mailing', 'create', 'list', null, (string)($_POST['label'] ?? ''), ['list' => $newKey]);
        mailing_flash('Liste créée : ajoutez maintenant des personnes.');
        mailing_redirect('lists.php?list=' . urlencode((string)$newKey));
    } elseif ($action === 'update_list' && isset($audiences[$pk]['custom'])) {
        $err = mailing_custom_list_update($pdo, $pk, (string)($_POST['label'] ?? ''), (string)($_POST['description'] ?? ''));
        if ($err) mailing_flash($err, 'err');
        else { audit_log('mailing', 'update', 'list', null, (string)($_POST['label'] ?? ''), ['list' => $pk]); mailing_flash('Liste mise à jour.'); }
    } elseif ($action === 'delete_list' && isset($audiences[$pk]['custom'])) {
        $lbl = $audiences[$pk]['label'];
        mailing_custom_list_delete($pdo, $pk);
        audit_log('mailing', 'delete', 'list', null, $lbl, ['list' => $pk]);
        mailing_flash("Liste « $lbl » supprimée.");
        mailing_redirect('lists.php');
    } elseif ($action === 'import' && isset($audiences[$pk])) {
        $res = mailing_import_to_list($pdo, $pk, (string)($_POST['bulk'] ?? ''), $me);
        audit_log('mailing', 'create', 'list_member', null, $audiences[$pk]['label'], ['list' => $pk, 'import' => $res['added']]);
        mailing_flash($res['added'] . ' personne' . ($res['added'] > 1 ? 's ajoutées' : ' ajoutée') . ($res['invalid'] ? ' · ' . $res['invalid'] . ' ligne' . ($res['invalid'] > 1 ? 's ignorées' : ' ignorée') . ' (adresse invalide)' : '') . '.', $res['added'] ? 'ok' : 'err');
    } elseif ($action === 'add' && isset($audiences[$pk])) {
        $err = mailing_add_to_list($pdo, $pk, $email, (string)($_POST['name'] ?? ''), $me, (string)($_POST['phone'] ?? ''));
        if ($err) mailing_flash($err, 'err');
        else { audit_log('mailing', 'create', 'list_member', null, $audiences[$pk]['label'], ['list' => $pk]); mailing_flash("Personne ajoutée à « {$audiences[$pk]['label']} »."); }
    } elseif ($action === 'remove' && isset($audiences[$pk])) {
        mailing_remove_from_list($pdo, $pk, $email, $me);
        audit_log('mailing', 'delete', 'list_member', null, $audiences[$pk]['label'], ['list' => $pk]);
        mailing_flash("Personne retirée de « {$audiences[$pk]['label']} ». Elle reste dans les autres listes.");
    } elseif ($action === 'restore' && isset($audiences[$pk])) {
        $pdo->prepare("DELETE FROM mailing_exclusions WHERE list_key = ? AND email = ?")->execute([$pk, $email]);
        mailing_flash("Personne remise dans « {$audiences[$pk]['label']} ».");
    } elseif ($action === 'edit_contact' && filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $phoneIn = trim((string)($_POST['phone'] ?? ''));
        if ($phoneIn !== '' && mailing_phone_clean($phoneIn) === '') mailing_flash('Numéro de téléphone invalide.', 'err');
        else {
            mailing_contact_save($pdo, $email, (string)($_POST['name'] ?? ''), $phoneIn, true);
            audit_log('mailing', 'update', 'contact', null, $email, ['list' => $pk]);
            mailing_flash('Fiche mise à jour (nom et téléphone valent pour toutes les listes).');
        }
    } elseif ($action === 'set_kind' && in_array((string)($_POST['kind'] ?? ''), ['contact', 'benevole'], true)) {
        $sel = array_values(array_filter((array)($_POST['emails'] ?? []), 'is_string'));
        $kind = (string)$_POST['kind'];
        if (!$sel) mailing_flash('Cochez au moins une personne.', 'err');
        elseif (!mailing_has_contact_flag($pdo)) mailing_flash("Migration 008 à exécuter d'abord.", 'err');
        else {
            $r = mailing_set_kind($pdo, $sel, $kind);
            audit_log('mailing', 'update', 'contact', null, $kind === 'contact' ? 'Passage en contact' : 'Passage en bénévole', ['count' => $r['done'], 'kind' => $kind]);
            mailing_flash($r['done'] . ' personne' . ($r['done'] > 1 ? 's' : '') . ($kind === 'contact' ? ' passée' : ' passée') . ($r['done'] > 1 ? 's' : '') . ' en ' . ($kind === 'contact' ? 'contact (mailing seulement)' : 'bénévole (planning)') . '.'
                . ($r['skipped'] ? ' ' . $r['skipped'] . ' ignorée' . ($r['skipped'] > 1 ? 's' : '') . ' (compte avec accès ou fiche introuvable).' : ''), $r['done'] ? 'ok' : 'err');
        }
    } elseif ($action === 'move' && isset($audiences[$pk])) {
        $to = (string)($_POST['to'] ?? '');
        $sel = array_values(array_filter((array)($_POST['emails'] ?? []), 'is_string'));
        $copy = ($_POST['mode'] ?? 'move') === 'copy';
        if (!$sel) mailing_flash('Cochez au moins une personne.', 'err');
        elseif (!isset($audiences[$to]) || $to === $pk) mailing_flash("Choisissez la liste d'arrivée.", 'err');
        else {
            $r = mailing_move_members($pdo, $pk, $to, $sel, $copy, $me);
            audit_log('mailing', 'update', 'list_member', null, $audiences[$pk]['label'] . ' → ' . $audiences[$to]['label'], ['from' => $pk, 'to' => $to, 'copy' => $copy, 'count' => $r['done']]);
            mailing_flash($r['done'] . ' personne' . ($r['done'] > 1 ? 's' : '') . ($copy ? ' copiée' : ' déplacée') . ($r['done'] > 1 ? 's' : '') . ' vers « ' . $audiences[$to]['label'] . ' ».' . ($r['skipped'] ? ' ' . $r['skipped'] . ' ignorée' . ($r['skipped'] > 1 ? 's' : '') . '.' : ''), $r['done'] ? 'ok' : 'err');
        }
    } elseif ($action === 'suppress') {
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) mailing_flash("Adresse e-mail invalide.", 'err');
        else { mailing_suppress($pdo, $email); audit_log('mailing', 'update', 'optout', null, 'Désinscription', ['by' => 'admin']); mailing_flash("Cette adresse ne recevra plus aucune newsletter."); }
    } elseif ($action === 'unsuppress') {
        mailing_unsuppress($pdo, $email);
        audit_log('mailing', 'update', 'optin', null, 'Réinscription', ['by' => 'admin']);
        mailing_flash("Cette adresse peut de nouveau recevoir les newsletters.");
    }
    mailing_redirect($back);
}

mailing_page_start('Listes de diffusion', 'mailing-lists', 'Listes de diffusion',
    '<a href="join_qr.php" class="tu-btn tu-btn-s tu-btn-sm">QR de collecte</a>');
?>
<div class="tu-ph"><div>
  <div class="tu-ph-title">Listes de diffusion</div>
  <div class="tu-ph-sub">Calculées à partir des données de la suite ; vous pouvez y ajouter ou en retirer des personnes</div>
</div></div>

<?php if (!$ready): mailing_migration_notice(); else:
$csrf = mailing_csrf();
$suppressed = $pdo->query("SELECT email, source, created_at FROM mailing_suppressions ORDER BY created_at DESC")->fetchAll(PDO::FETCH_ASSOC);

if ($key === ''): ?>
  <details class="tu-card" style="margin-bottom:16px;padding:0;">
    <summary style="cursor:pointer;padding:14px 18px;font-weight:700;list-style:none;display:flex;align-items:center;gap:8px;">
      <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M5 12h14"/><path d="M12 5v14"/></svg>
      Nouvelle liste personnalisée
    </summary>
    <form method="post" class="ml-card-b" style="display:flex;gap:10px;flex-wrap:wrap;align-items:end;border-top:1px solid var(--tu-ink-100);">
      <input type="hidden" name="csrf" value="<?= $h($csrf) ?>"><input type="hidden" name="action" value="create_list">
      <div style="flex:1;min-width:220px;"><label class="ml-lbl">Nom de la liste</label><input type="text" name="label" class="tu-input" required maxlength="80" placeholder="Ex : Partenaires, Mairies, Presse…"></div>
      <div style="flex:2;min-width:240px;"><label class="ml-lbl">Description (facultatif)</label><input type="text" name="description" class="tu-input" maxlength="190"></div>
      <button type="submit" class="tu-btn tu-btn-p" data-ico="plus">Créer la liste</button>
    </form>
  </details>
  <div class="ml-grid" style="margin-bottom:22px;">
  <?php foreach ($audiences as $k => $a):
      $r = mailing_resolve($pdo, [$k]); $members = count(mailing_members($pdo, $k)); ?>
    <a href="lists.php?list=<?= $h($k) ?>" class="tu-card" style="display:block;padding:18px;text-decoration:none;color:inherit;">
      <span class="ml-pill"><?= $h($a['source']) ?></span>
      <div style="font-family:var(--tu-font-d);font-weight:800;font-size:28px;margin:10px 0 2px;"><?= (int)($r['per'][$k] ?? 0) ?></div>
      <div style="font-weight:700;"><?= $h($a['label']) ?></div>
      <div class="ml-muted" style="margin-top:4px;"><?= $h($a['desc']) ?></div>
      <?php if ($members > ($r['per'][$k] ?? 0)): ?>
        <div class="ml-muted" style="margin-top:6px;"><?= $members - (int)$r['per'][$k] ?> désinscrit<?= $members - (int)$r['per'][$k] > 1 ? 's' : '' ?> exclu<?= $members - (int)$r['per'][$k] > 1 ? 's' : '' ?></div>
      <?php endif; ?>
    </a>
  <?php endforeach; ?>
  </div>
<?php else:
  $a = $audiences[$key]; $members = mailing_members($pdo, $key); $excluded = mailing_excluded_members($pdo, $key);
  $eng = mailing_tracking_ready($pdo) ? mailing_engagement($pdo, array_map(static fn(array $m): string => (string)$m['email'], $members)) : null; ?>
  <p style="margin:0 0 14px;"><a href="lists.php" style="color:var(--tu-amber-600);font-weight:700;">← Toutes les listes</a></p>
  <div class="tu-card" style="margin-bottom:22px;">
    <div class="ml-card-h"><b><?= $h($a['label']) ?></b><p><?= $h($a['desc']) ?> Retirer quelqu'un ici ne le retire que de cette liste.</p></div>
    <form method="post" class="ml-card-b" style="display:flex;gap:10px;flex-wrap:wrap;align-items:end;border-bottom:1px solid var(--tu-ink-100);">
      <input type="hidden" name="csrf" value="<?= $h($csrf) ?>"><input type="hidden" name="action" value="add"><input type="hidden" name="list" value="<?= $h($key) ?>">
      <div><label class="ml-lbl">Adresse e-mail</label><input type="email" name="email" class="tu-input" required style="min-width:240px;"></div>
      <div><label class="ml-lbl">Nom (facultatif)</label><input type="text" name="name" class="tu-input" maxlength="190" style="min-width:200px;"></div>
      <div><label class="ml-lbl">Téléphone (facultatif)</label><input type="tel" name="phone" class="tu-input" maxlength="30" style="min-width:160px;" placeholder="06 12 34 56 78"></div>
      <button type="submit" class="tu-btn tu-btn-p" data-ico="plus">Ajouter à la liste</button>
    </form>
    <details class="ml-card-b" style="border-bottom:1px solid var(--tu-ink-100);">
      <summary style="cursor:pointer;font-weight:700;font-size:13px;">Ajouter plusieurs personnes d'un coup</summary>
      <form method="post" style="margin-top:10px;">
        <input type="hidden" name="csrf" value="<?= $h($csrf) ?>"><input type="hidden" name="action" value="import"><input type="hidden" name="list" value="<?= $h($key) ?>">
        <textarea name="bulk" class="tu-input" rows="6" required placeholder="Une personne par ligne :&#10;Marie Dupont &lt;marie@exemple.fr&gt; 06 12 34 56 78&#10;paul@exemple.fr ; Paul Martin ; 07 98 76 54 32&#10;contact@exemple.fr"></textarea>
        <div class="ml-muted" style="margin:6px 0 10px;">Collez depuis un tableur ou un carnet d'adresses. Les adresses invalides sont ignorées, les doublons mis à jour.</div>
        <button type="submit" class="tu-btn tu-btn-p tu-btn-sm" data-ico="download">Importer</button>
      </form>
    </details>
    <?php if (!empty($a['custom'])): ?>
    <details class="ml-card-b" style="border-bottom:1px solid var(--tu-ink-100);">
      <summary style="cursor:pointer;font-weight:700;font-size:13px;">Renommer ou supprimer cette liste</summary>
      <form method="post" style="display:flex;gap:10px;flex-wrap:wrap;align-items:end;margin-top:10px;">
        <input type="hidden" name="csrf" value="<?= $h($csrf) ?>"><input type="hidden" name="list" value="<?= $h($key) ?>">
        <div style="flex:1;min-width:200px;"><label class="ml-lbl">Nom</label><input type="text" name="label" class="tu-input" required maxlength="80" value="<?= $h($a['label']) ?>"></div>
        <div style="flex:2;min-width:220px;"><label class="ml-lbl">Description</label><input type="text" name="description" class="tu-input" maxlength="190" value="<?= $h($a['desc'] === 'Liste personnalisée.' ? '' : $a['desc']) ?>"></div>
        <button name="action" value="update_list" class="tu-btn tu-btn-s" data-ico="check">Enregistrer</button>
        <button name="action" value="delete_list" class="tu-btn tu-btn-d" data-ico="trash" data-confirm="Supprimer cette liste et toutes les personnes qu'elle contient ? Les newsletters déjà envoyées ne sont pas modifiées.">Supprimer la liste</button>
      </form>
    </details>
    <?php endif; ?>
    <div style="overflow-x:auto;">
    <?php $others = array_diff_key($audiences, [$key => 1]); ?>
    <form method="post" id="moveForm" class="ml-card-b" style="display:flex;gap:10px;flex-wrap:wrap;align-items:center;border-bottom:1px solid var(--tu-ink-100);">
      <input type="hidden" name="csrf" value="<?= $h($csrf) ?>"><input type="hidden" name="action" value="move"><input type="hidden" name="list" value="<?= $h($key) ?>">
      <span class="ml-muted"><b id="moveCount">0</b> sélectionnée(s)</span>
      <select name="to" class="tu-input" style="max-width:260px;" required>
        <option value="">Vers la liste…</option>
        <?php foreach ($others as $ok => $oa): ?><option value="<?= $h($ok) ?>"><?= $h($oa['label']) ?></option><?php endforeach; ?>
      </select>
      <button name="mode" value="move" class="tu-btn tu-btn-p tu-btn-sm" data-ico="arrow-down">Déplacer</button>
      <button name="mode" value="copy" class="tu-btn tu-btn-s tu-btn-sm" data-ico="copy">Copier</button>
      <span style="flex:1"></span>
      <button type="submit" formnovalidate name="action" value="set_kind" onclick="this.form.kind.value='contact'; return confirmKind(this.form, 'contact');" class="tu-btn tu-btn-s tu-btn-sm" title="Ces personnes ne seront plus des bénévoles du planning : plus de message de bienvenue, hors de la liste Bénévoles. Rien n'est supprimé.">Passer en contact</button>
      <button type="submit" formnovalidate name="action" value="set_kind" onclick="this.form.kind.value='benevole'; return confirmKind(this.form, 'benevole');" class="tu-btn tu-btn-s tu-btn-sm">Passer en bénévole</button>
      <input type="hidden" name="kind" value="">
    </form>
    <table class="tu-tbl"><thead><tr><th style="width:34px;"><input type="checkbox" id="moveAll" aria-label="Tout sélectionner"></th><th>Nom</th><th>E-mail</th><th>Téléphone</th><th>Type</th><th>Origine</th><th>Newsletter</th><?php if ($eng !== null): ?><th>Activité</th><?php endif; ?><th></th></tr></thead><tbody>
    <?php foreach ($members as $m): ?>
      <tr>
        <td><input type="checkbox" class="mv" name="emails[]" value="<?= $h($m['email']) ?>" form="moveForm" aria-label="Sélectionner <?= $h($m['email']) ?>"></td>
        <td><?= $h($m['name']) ?></td><td><?= $h($m['email']) ?></td>
        <td style="white-space:nowrap;"><?= (string)($m['phone'] ?? '') !== '' ? '<a href="tel:' . $h(preg_replace('/[^\d+]/', '', (string)$m['phone'])) . '" style="color:inherit;">' . $h((string)$m['phone']) . '</a>' : '<span class="ml-muted">—</span>' ?></td>
        <td><?php $tl = ['compte' => ['Compte', 'ml-pill-green'], 'benevole' => ['Bénévole', ''], 'contact' => ['Contact', '']][$m['type']] ?? null; echo $tl ? '<span class="ml-pill ' . $tl[1] . '">' . $h($tl[0]) . '</span>' : '<span class="ml-muted">—</span>'; ?></td>
        <td><span class="ml-pill"><?= $m['origin'] === 'manuel' ? 'Ajouté ici' : $h($a['source']) ?></span></td>
        <td><?= $m['suppressed'] ? '<span class="ml-pill ml-pill-red">Désinscrit</span>' : '<span class="ml-pill ml-pill-green">Autorisée</span>' ?></td>
        <?php if ($eng !== null): $en = $eng[(string)$m['email']] ?? null; ?>
        <td class="ml-muted" style="white-space:nowrap;"><?= $en ? (int)$en['opened'] . '/' . (int)$en['recv'] . ' ouverts' . ($en['last'] ? ' · dernière le ' . $h(date('d/m', strtotime((string)$en['last']))) : '') : '—' ?></td>
        <?php endif; ?>
        <td style="text-align:right;white-space:nowrap;">
          <form method="post" style="display:inline;">
            <input type="hidden" name="csrf" value="<?= $h($csrf) ?>"><input type="hidden" name="email" value="<?= $h($m['email']) ?>"><input type="hidden" name="list" value="<?= $h($key) ?>">
            <?php if ($m['suppressed']): ?>
              <button name="action" value="unsuppress" class="tu-btn tu-btn-s tu-btn-sm">Réinscrire</button>
            <?php else: ?>
              <button name="action" value="suppress" class="tu-btn tu-btn-s tu-btn-sm" data-confirm="Cette personne ne recevra plus aucune newsletter, dans aucune liste. Continuer ?">Désinscrire</button>
            <?php endif; ?>
            <button name="action" value="remove" class="tu-btn tu-btn-s tu-btn-sm">Retirer de la liste</button>
          </form>
          <button type="button" class="tu-btn tu-btn-s tu-btn-sm" data-ico="pencil" onclick="editContact(this)" data-email="<?= $h($m['email']) ?>" data-name="<?= $h($m['name']) ?>" data-phone="<?= $h($m['phone']) ?>" aria-label="Modifier la fiche"></button>
        </td>
      </tr>
    <?php endforeach; if (!$members): ?><tr><td colspan="<?= $eng !== null ? 9 : 8 ?>" class="ml-muted" style="padding:18px;">Aucune personne dans cette liste.</td></tr><?php endif; ?>
    </tbody></table></div>
  </div>

  <?php if ($excluded): ?>
  <div class="tu-card" style="margin-bottom:22px;">
    <div class="ml-card-h"><b>Retirés de cette liste</b><p>Ces personnes ne reçoivent rien via cette liste.</p></div>
    <div class="ml-card-b">
    <?php foreach ($excluded as $m): ?>
      <form method="post" style="display:flex;justify-content:space-between;gap:10px;padding:6px 0;font-size:13px;">
        <span><?= $h($m['name'] !== '' ? $m['name'] . ' — ' : '') . $h($m['email']) ?></span>
        <input type="hidden" name="csrf" value="<?= $h($csrf) ?>"><input type="hidden" name="email" value="<?= $h($m['email']) ?>"><input type="hidden" name="list" value="<?= $h($key) ?>">
        <button name="action" value="restore" class="tu-btn tu-btn-s tu-btn-sm">Remettre</button>
      </form>
    <?php endforeach; ?>
    </div>
  </div>
  <?php endif; ?>
<?php endif; ?>

  <div class="tu-card" style="margin-bottom:22px;">
    <div class="ml-card-h"><b>Désinscrits (<?= count($suppressed) ?>)</b><p>Personnes qui ne veulent plus recevoir de newsletter, quelle que soit la liste. Elles se désinscrivent par le lien en bas des e-mails ; vous pouvez aussi enregistrer une demande reçue autrement, ou réinscrire quelqu'un qui le demande.</p></div>
    <form method="post" class="ml-card-b" style="display:flex;gap:10px;flex-wrap:wrap;align-items:end;border-bottom:1px solid var(--tu-ink-100);">
      <input type="hidden" name="csrf" value="<?= $h($csrf) ?>"><input type="hidden" name="action" value="suppress"><input type="hidden" name="list" value="<?= $h($key) ?>">
      <div><label class="ml-lbl">Désinscrire une adresse</label><input type="email" name="email" class="tu-input" required style="min-width:260px;"></div>
      <button type="submit" class="tu-btn tu-btn-s">Enregistrer le refus</button>
    </form>
    <?php if ($suppressed): ?>
    <table class="tu-tbl"><thead><tr><th>E-mail</th><th>Comment</th><th>Date</th><th></th></tr></thead><tbody>
    <?php foreach ($suppressed as $s): ?>
      <tr><td><?= $h($s['email']) ?></td><td><?= $s['source'] === 'link' ? 'Lien de désinscription' : 'Saisi par un admin' ?></td><td><?= $h(date('d/m/Y', strtotime((string)$s['created_at']))) ?></td>
      <td style="text-align:right;"><form method="post" style="display:inline;"><input type="hidden" name="csrf" value="<?= $h($csrf) ?>"><input type="hidden" name="email" value="<?= $h($s['email']) ?>"><input type="hidden" name="list" value="<?= $h($key) ?>"><button name="action" value="unsuppress" class="tu-btn tu-btn-s tu-btn-sm">Réinscrire</button></form></td></tr>
    <?php endforeach; ?></tbody></table>
    <?php endif; ?>
  </div>
<?php endif; ?>
<dialog id="editDlg" style="border:0;border-radius:16px;padding:0;max-width:420px;width:calc(100% - 32px);box-shadow:0 20px 60px rgba(0,0,0,.25);">
  <form method="post" style="padding:20px;display:flex;flex-direction:column;gap:12px;">
    <input type="hidden" name="csrf" value="<?= $h($csrf ?? '') ?>"><input type="hidden" name="action" value="edit_contact"><input type="hidden" name="list" value="<?= $h($key) ?>"><input type="hidden" name="email" id="edEmail">
    <b id="edTitle"></b>
    <div><label class="ml-lbl">Nom</label><input type="text" name="name" id="edName" class="tu-input" maxlength="190"></div>
    <div><label class="ml-lbl">Téléphone</label><input type="tel" name="phone" id="edPhone" class="tu-input" maxlength="30"></div>
    <div class="ml-muted">Le nom et le téléphone valent pour toutes les listes où se trouve cette adresse.</div>
    <div style="display:flex;gap:8px;justify-content:flex-end;"><button type="button" class="tu-btn tu-btn-s" onclick="document.getElementById('editDlg').close()">Annuler</button><button type="submit" class="tu-btn tu-btn-p">Enregistrer</button></div>
  </form>
</dialog>
<script>
function confirmKind(form, kind) {
  var n = form.querySelectorAll('input.mv:checked, input.mv[form="moveForm"]:checked').length || document.querySelectorAll('input.mv:checked').length;
  if (!n) { alert('Cochez au moins une personne.'); return false; }
  return confirm(kind === 'contact'
    ? n + ' personne(s) passeront en « contact » : elles restent dans leurs listes mais ne seront plus bénévoles du planning (ni message de bienvenue). Rien n\'est supprimé. Continuer ?'
    : n + ' personne(s) redeviendront bénévoles du planning. Continuer ?');
}
function editContact(b) {
  document.getElementById('edEmail').value = b.dataset.email;
  document.getElementById('edTitle').textContent = b.dataset.email;
  document.getElementById('edName').value = b.dataset.name;
  document.getElementById('edPhone').value = b.dataset.phone;
  document.getElementById('editDlg').showModal();
}
(function () {
  var all = document.getElementById('moveAll'), cnt = document.getElementById('moveCount');
  if (!all) return;
  var boxes = function () { return Array.prototype.slice.call(document.querySelectorAll('input.mv')); };
  var upd = function () { cnt.textContent = boxes().filter(function (b) { return b.checked; }).length; };
  all.addEventListener('change', function () { boxes().forEach(function (b) { b.checked = all.checked; }); upd(); });
  document.addEventListener('change', function (e) { if (e.target.classList && e.target.classList.contains('mv')) upd(); });
  document.getElementById('moveForm').addEventListener('submit', function (e) {
    if (!boxes().some(function (b) { return b.checked; })) { e.preventDefault(); alert('Cochez au moins une personne.'); }
  });
})();
</script>
<?php mailing_page_end();
