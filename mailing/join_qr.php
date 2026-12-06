<?php
declare(strict_types=1);

// mailing/join_qr.php — Lien et QR code permanents de collecte de coordonnées (à imprimer ou afficher sur un stand).

require_once dirname(__DIR__) . '/shared/bootstrap.php';
require_admin();
require_once __DIR__ . '/includes/mailing.php';

$h = 'mailing_h';
$base = suite_base();
$url = suite_mail_abs_url('/mailing/join.php');

mailing_page_start('QR de collecte', 'mailing-lists', 'QR de collecte');
?>
<div class="tu-ph"><div>
  <div class="tu-ph-title">QR de collecte de coordonnées</div>
  <div class="tu-ph-sub">Une personne scanne, remplit nom, e-mail et téléphone, et rejoint la liste « Contacts externes »</div>
</div></div>

<div class="tu-card" style="padding:24px;max-width:560px;">
  <div id="qrBox" style="width:280px;max-width:100%;margin:0 auto 18px;background:#fff;padding:14px;border:1px solid var(--tu-border,#e8ddd0);border-radius:14px;"></div>
  <div class="ml-field"><label class="ml-lbl" for="joinUrl">Lien de la page</label>
    <input class="tu-input" id="joinUrl" readonly value="<?= $h($url) ?>" onfocus="this.select()"></div>
  <div style="display:flex;gap:10px;flex-wrap:wrap;margin-top:14px;">
    <button type="button" class="tu-btn tu-btn-p" id="qrPng">Télécharger le QR (PNG)</button>
    <button type="button" class="tu-btn tu-btn-s" id="qrCopy">Copier le lien</button>
    <a class="tu-btn tu-btn-s" href="<?= $h($url) ?>" target="_blank" rel="noopener">Voir la page</a>
    <a class="tu-btn tu-btn-s" href="lists.php?list=contacts">Voir la liste</a>
  </div>
  <p class="ml-muted" style="margin:16px 0 0;font-size:13px;line-height:1.5;">Le lien est permanent : vous pouvez imprimer le QR une fois pour toutes. Les personnes sont ajoutées comme « Contact » (mailing seulement). Une personne déjà désinscrite n'est pas réinscrite par ce formulaire.</p>
</div>

<script src="<?= $h($base) ?>/assets/js/qrcode.js"></script>
<script>
(function () {
  var url = <?= json_encode($url, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
  var q = qrcode(0, 'M'); q.addData(url); q.make();
  var box = document.getElementById('qrBox');
  box.innerHTML = q.createSvgTag({ cellSize: 8, margin: 0, scalable: true });
  var svg = box.querySelector('svg'); if (svg) { svg.style.width = '100%'; svg.style.height = 'auto'; svg.style.display = 'block'; }
  document.getElementById('qrPng').addEventListener('click', function () {
    var n = q.getModuleCount(), cell = 16, pad = 4 * cell, size = n * cell + pad * 2;
    var c = document.createElement('canvas'); c.width = c.height = size;
    var g = c.getContext('2d'); g.fillStyle = '#fff'; g.fillRect(0, 0, size, size); g.fillStyle = '#000';
    for (var r = 0; r < n; r++) for (var k = 0; k < n; k++) if (q.isDark(r, k)) g.fillRect(pad + k * cell, pad + r * cell, cell, cell);
    var a = document.createElement('a'); a.download = 'qr-collecte-contacts.png'; a.href = c.toDataURL('image/png'); a.click();
  });
  document.getElementById('qrCopy').addEventListener('click', function () {
    var i = document.getElementById('joinUrl'); i.select();
    try { navigator.clipboard.writeText(url); } catch (e) { document.execCommand('copy'); }
    this.textContent = 'Lien copié';
  });
})();
</script>
<?php mailing_page_end();
