/* Éditeur de blocs du module Mailing : état des blocs, aperçu serveur de chaque bloc, panneau de réglages. */
(function () {
  'use strict';
  function boot() {
  var dataEl = document.getElementById('mlData');
  if (!dataEl) return;
  var D = JSON.parse(dataEl.textContent);
  var canvas = document.getElementById('mlCanvas');
  var panel = document.getElementById('mlPanel');
  var field = document.getElementById('mlBlocksInput');
  var uid = 0;

  function ico(n, size) { return window.tuIcon ? window.tuIcon(n, size || 16) : ''; }
  var TYPES = [
    { t: 'title', l: 'Titre', i: 'title' }, { t: 'text', l: 'Texte', i: 'text' }, { t: 'image', l: 'Image', i: 'image' },
    { t: 'button', l: 'Bouton', i: 'button' }, { t: 'columns', l: 'Colonnes', i: 'columns' }, { t: 'quote', l: 'Citation', i: 'quote' },
    { t: 'stats', l: 'Chiffres', i: 'chart' }, { t: 'event', l: 'Évènement', i: 'calendar' }, { t: 'divider', l: 'Séparateur', i: 'minus' }
  ];
  function label(t) { for (var k = 0; k < TYPES.length; k++) if (TYPES[k].t === t) return TYPES[k].l; return t; }

  function make(t) {
    var b = { type: t };
    if (t === 'title' || t === 'text') b.text = '';
    if (t === 'image') { b.file = ''; b.alt = ''; b.caption = ''; b.url = ''; }
    if (t === 'button') { b.label = ''; b.url = ''; }
    if (t === 'columns') { b.left = ''; b.right = ''; }
    if (t === 'quote') { b.text = ''; b.author = ''; }
    if (t === 'stats') b.items = [{ value: '', label: '' }, { value: '', label: '' }, { value: '', label: '' }];
    if (t === 'event') { b.event_id = 0; b.show_time = true; b.show_desc = false; b.label = ''; b.url = ''; }
    return tag(b);
  }
  function tag(b) { b._u = ++uid; return b; }

  var blocks = (D.blocks || []).map(tag);
  var html = {};          // _u -> HTML renvoyé par le serveur
  var sel = blocks.length ? 0 : -1;
  var openAt = -1;        // position du « + » dont le sélecteur est ouvert
  var timer = null;
  var focusSel = false;    // vrai : placer le curseur dans le bloc qui vient d'être choisi

  function el(tagName, attrs, kids) {
    var n = document.createElement(tagName);
    Object.keys(attrs || {}).forEach(function (k) {
      if (k === 'class') n.className = attrs[k];
      else if (k === 'text') n.textContent = attrs[k];
      else if (k === 'html') n.innerHTML = attrs[k];
      else n.setAttribute(k, attrs[k]);
    });
    (kids || []).forEach(function (c) { n.appendChild(c); });
    return n;
  }
  function clean() { return blocks.map(function (b) { var c = {}; Object.keys(b).forEach(function (k) { if (k !== '_u') c[k] = b[k]; }); return c; }); }
  function sync() { field.value = JSON.stringify(clean()); }

  /* ----- Aperçu : chaque bloc est rendu par le serveur ----- */
  function refresh() {
    clearTimeout(timer);
    timer = setTimeout(function () {
      var fd = new FormData();
      fd.append('csrf', D.csrf);
      fd.append('blocks', JSON.stringify(clean()));
      fd.append('vars', D.allowVars ? '1' : '0');
      var sent = blocks.map(function (b) { return b._u; });
      fetch(D.previewUrl, { method: 'POST', body: fd, credentials: 'same-origin' })
        .then(function (r) { return r.json(); })
        .then(function (res) {
          if (!res.html || res.html.length !== sent.length) return;
          sent.forEach(function (u, i) { html[u] = res.html[i]; });
          paintHtml();
        }).catch(function () {});
    }, 300);
  }
  function changed() { sync(); refresh(); }

  function paintHtml() {
    blocks.forEach(function (b) {
      var holder = canvas.querySelector('[data-u="' + b._u + '"] .mle-html');
      if (!holder) return;
      var h = html[b._u];
      if (h) holder.innerHTML = h;
      else holder.innerHTML = '<div class="mle-empty">Bloc « ' + label(b.type).toLowerCase() + ' » vide : touchez-le pour le remplir.</div>';
    });
  }

  /* ----- Canevas ----- */
  function inserter(i) {
    var wrap = el('div', { class: 'mle-ins' + (openAt === i ? ' is-open' : '') });
    var btn = el('button', { type: 'button', 'aria-label': 'Ajouter un bloc ici', html: ico('plus', 14) });
    btn.addEventListener('click', function (e) { e.stopPropagation(); openAt = (openAt === i ? -1 : i); renderCanvas(); });
    wrap.appendChild(btn);
    if (openAt === i) {
      var pop = el('div', { class: 'mle-pop' }, [el('h4', { text: 'Ajouter un bloc ici' })]);
      TYPES.forEach(function (T) {
        var b = el('button', { type: 'button' }, [el('b', { html: ico(T.i, 20) }), document.createTextNode(T.l)]);
        b.addEventListener('click', function (e) {
          e.stopPropagation();
          blocks.splice(i, 0, make(T.t));
          sel = i; openAt = -1; focusSel = true;
          changed(); renderAll();
        });
        pop.appendChild(b);
      });
      wrap.appendChild(pop);
    }
    return wrap;
  }

  // Nom de l'association dans le pied de l'aperçu (texte, jamais interprété comme HTML).
  function orgFoot(node) {
    var b = node.querySelector('b');
    if (b) b.textContent = 'Association ' + ((window.TU_ORG || {}).name || '').replace(/^association\s+/i, '');
    return node;
  }

  function renderCanvas() {
    canvas.innerHTML = '';
    var card = el('div', { class: 'mle-card' });
    canvas.classList.toggle('is-blank', blocks.length === 0);
    card.appendChild(inserter(0));
    blocks.forEach(function (b, i) {
      var isSel = i === sel;
      var w = el('div', { class: 'mle-block' + (isSel ? ' is-sel' : ''), 'data-u': b._u }, [isSel && b.type !== 'divider' ? inlineEditor(b) : el('div', { class: 'mle-html' })]);
      if (isSel) {
        var bar = el('div', { class: 'mle-bar' }, [el('span', { text: label(b.type) })]);
        [['arrow-up', 'Monter', function () { move(i, -1); }, i === 0], ['arrow-down', 'Descendre', function () { move(i, 1); }, i === blocks.length - 1],
         ['copy', 'Dupliquer', function () { dup(i); }, false], ['trash', 'Supprimer', function () { del(i); }, false]].forEach(function (a) {
          var bt = el('button', { type: 'button', title: a[1], 'aria-label': a[1], html: ico(a[0], 15) });
          bt.disabled = a[3];
          bt.addEventListener('click', function (e) { e.stopPropagation(); a[2](); });
          bar.appendChild(bt);
        });
        w.appendChild(bar);
      }
      w.addEventListener('click', function () { if (i === sel) return; sel = i; openAt = -1; focusSel = true; renderAll(); });
      card.appendChild(w);
      card.appendChild(inserter(i + 1));
    });
    var mail = el('div', { class: 'mle-mail' }, [
      el('div', { class: 'mle-brand' }, [
        D.logoUrl ? el('img', { src: D.logoUrl, alt: '', height: 52 }) : el('div', { class: 'mle-mark', text: (window.TU_ORG || {}).initials || '' }),
        el('div', {}, [el('b', { text: (window.TU_ORG || {}).name || '' }), el('span', { text: 'Association' })])
      ]), card,
      orgFoot(el('div', { class: 'mle-foot', html: '<b></b><br>Vous recevez ce message car vous êtes en lien avec l\'association.<br><u>Se désinscrire des e-mails de l\'association</u>' }))
    ]);
    canvas.appendChild(mail);
    if (!blocks.length) card.insertBefore(el('div', { class: 'mle-empty', text: 'Votre message est vide : touchez le « + » pour ajouter un premier bloc.' }), card.firstChild.nextSibling);
    paintHtml();
    if (focusSel) { focusSel = false; var first = canvas.querySelector('.mle-block.is-sel .mle-in'); if (first) { first.focus(); try { first.setSelectionRange(first.value.length, first.value.length); } catch (e) {} } }
  }

  function move(i, d) { var j = i + d; if (j < 0 || j >= blocks.length) return; var t = blocks[i]; blocks[i] = blocks[j]; blocks[j] = t; sel = j; changed(); renderAll(); }
  function dup(i) { var c = tag(JSON.parse(JSON.stringify(blocks[i]))); blocks.splice(i + 1, 0, c); sel = i + 1; changed(); renderAll(); }
  function del(i) { blocks.splice(i, 1); sel = blocks.length ? Math.min(i, blocks.length - 1) : -1; changed(); renderAll(); }

  /* ----- Édition directement dans le message ----- */
  function autosize(t) { t.style.height = 'auto'; t.style.height = Math.max(t.scrollHeight, 24) + 'px'; }
  // Champ « dans le texte » : sans cadre, il prend l'allure du bloc rendu ; multiligne si multi, sinon Entrée est ignorée.
  function inl(b, key, cls, ph, opt) {
    opt = opt || {};
    var t = el('textarea', { class: 'mle-in ' + cls, rows: 1, placeholder: ph || '', maxlength: opt.max || (opt.multi ? 5000 : 190), 'aria-label': ph || key, spellcheck: 'true' });
    t.value = b[key] || '';
    t.addEventListener('input', function () { b[key] = t.value; autosize(t); changed(); });
    if (!opt.multi) t.addEventListener('keydown', function (e) { if (e.key === 'Enter') e.preventDefault(); });
    setTimeout(function () { autosize(t); }, 0);
    return t;
  }
  function small(b, key, icon, ph, max) {
    var i = el('input', { type: 'text', class: 'mle-set-in', maxlength: max || 190, placeholder: ph, 'aria-label': ph });
    i.value = b[key] || '';
    i.addEventListener('input', function () { b[key] = i.value; changed(); });
    i.addEventListener('keydown', function (e) { if (e.key === 'Enter') e.preventDefault(); });
    return el('label', { class: 'mle-set-row' }, [el('span', { html: ico(icon, 14) }), i]);
  }
  function fmtBar(t, b, key) {
    var bar = el('div', { class: 'mle-fmt' });
    [['bold', '**', 'Gras'], ['italic', '*', 'Italique']].forEach(function (x) {
      var bt = el('button', { type: 'button', title: x[2], 'aria-label': x[2], html: ico(x[0], 15) });
      bt.addEventListener('mousedown', function (e) { e.preventDefault(); });   // garde la sélection du texte
      bt.addEventListener('click', function () {
        var s = t.selectionStart, e = t.selectionEnd, v = t.value;
        t.value = v.slice(0, s) + x[1] + v.slice(s, e) + x[1] + v.slice(e);
        t.focus(); t.setSelectionRange(s + x[1].length, e + x[1].length);
        b[key] = t.value; autosize(t); changed();
      });
      bar.appendChild(bt);
    });
    bar.appendChild(el('span', { class: 'mle-fmt-hint', text: 'Ligne vide = nouveau paragraphe' }));
    return bar;
  }
  function chk(b, key, lbl) {
    var c = el('input', { type: 'checkbox' }); c.checked = !!b[key];
    c.addEventListener('change', function () { b[key] = c.checked; changed(); });
    return el('label', { class: 'mle-chk' }, [c, document.createTextNode(lbl)]);
  }

  function inlineEditor(b) {
    var box = el('div', { class: 'mle-edit mle-edit-' + b.type });
    switch (b.type) {
      case 'title':
        box.appendChild(inl(b, 'text', 'mle-in-title', 'Titre de la section'));
        break;
      case 'text':
        var tx = inl(b, 'text', 'mle-in-text', 'Écrivez votre texte ici…', { multi: true, max: 5000 });
        box.appendChild(fmtBar(tx, b, 'text'));
        box.appendChild(tx);
        break;
      case 'columns':
        box.appendChild(el('div', { class: 'mle-cols' }, [
          inl(b, 'left', 'mle-in-small', 'Colonne de gauche', { multi: true, max: 3000 }),
          inl(b, 'right', 'mle-in-small', 'Colonne de droite', { multi: true, max: 3000 })
        ]));
        break;
      case 'quote':
        box.appendChild(el('div', { class: 'mle-quote' }, [
          inl(b, 'text', 'mle-in-quote', 'Votre citation', { multi: true, max: 600 }),
          inl(b, 'author', 'mle-in-author', 'Auteur (facultatif)', { max: 120 })
        ]));
        break;
      case 'button':
        box.appendChild(el('div', { class: 'mle-btn-wrap' }, [inl(b, 'label', 'mle-in-btn', 'Texte du bouton', { max: 60 })]));
        box.appendChild(small(b, 'url', 'link', 'Lien : https://…' + (D.allowVars ? ' ou {planning_url}, {cancel_url}' : ''), 500));
        break;
      case 'stats':
        var grid = el('div', { class: 'mle-stats' });
        b.items.forEach(function (it) {
          var v = el('textarea', { class: 'mle-in mle-in-stat', rows: 1, maxlength: 20, placeholder: '12 t', 'aria-label': 'Chiffre' }); v.value = it.value || '';
          var l = el('textarea', { class: 'mle-in mle-in-statl', rows: 1, maxlength: 60, placeholder: 'envoyées en 2025', 'aria-label': 'Légende' }); l.value = it.label || '';
          [v, l].forEach(function (x) { x.addEventListener('keydown', function (e) { if (e.key === 'Enter') e.preventDefault(); }); });
          v.addEventListener('input', function () { it.value = v.value; autosize(v); changed(); });
          l.addEventListener('input', function () { it.label = l.value; autosize(l); changed(); });
          setTimeout(function () { autosize(v); autosize(l); }, 0);
          grid.appendChild(el('div', { class: 'mle-stat-cell' }, [v, l]));
        });
        box.appendChild(grid);
        box.appendChild(el('small', { class: 'mle-hint', text: 'Laissez un chiffre vide pour ne pas l\'afficher.' }));
        break;
      case 'image': imageEditor(b, box); break;
      case 'event': eventEditor(b, box); break;
    }
    return box;
  }

  function imageEditor(b, box) {
    var thumb = b.file ? el('img', { class: 'mle-thumb', src: D.imageBase + encodeURIComponent(b.file), alt: '' })
                       : el('div', { class: 'mle-drop', html: ico('image', 28) + '<span>Aucune image</span>' });
    box.appendChild(thumb);
    var pick = el('input', { type: 'file', accept: 'image/jpeg,image/png,image/webp', hidden: 'hidden' });
    var btn = el('button', { type: 'button', class: 'tu-btn tu-btn-s tu-btn-sm', html: ico('image', 14) + (b.file ? ' Remplacer l\'image' : ' Choisir une image') });
    var msg = el('small', { class: 'mle-hint', text: 'JPEG, PNG ou WebP, 10 Mo maximum. Les images sont allégées automatiquement.' });
    btn.addEventListener('click', function () { pick.click(); });
    pick.addEventListener('change', function () {
      if (!pick.files[0]) return;
      var fd = new FormData(); fd.append('csrf', D.csrf); fd.append('image', pick.files[0]);
      btn.disabled = true; msg.textContent = 'Envoi en cours…';
      fetch(D.uploadUrl, { method: 'POST', body: fd, credentials: 'same-origin' })
        .then(function (r) { return r.json(); })
        .then(function (res) {
          if (res.error) { msg.textContent = res.error; btn.disabled = false; return; }
          b.file = res.file; changed(); renderAll();
        }).catch(function () { msg.textContent = 'Le téléversement a échoué.'; btn.disabled = false; });
    });
    box.appendChild(el('div', { class: 'mle-img-act' }, [btn, pick]));
    box.appendChild(msg);
    box.appendChild(inl(b, 'caption', 'mle-in-cap', 'Légende (facultatif)'));
    box.appendChild(small(b, 'alt', 'eye', 'Description de l\'image (pour les lecteurs d\'écran)'));
    box.appendChild(small(b, 'url', 'link', 'Lien au clic (facultatif) : https://…', 500));
  }

  function eventEditor(b, box) {
    var s = el('select', { class: 'tu-input mle-sel', 'aria-label': 'Évènement du planning' });
    s.appendChild(el('option', { value: '0', text: 'Choisir un évènement du planning…' }));
    var known = false;
    D.events.forEach(function (ev) {
      var o = el('option', { value: String(ev.id), text: ev.when + ' · ' + ev.title });
      if (ev.id === b.event_id) { o.selected = true; known = true; }
      s.appendChild(o);
    });
    if (b.event_id && !known) { var o2 = el('option', { value: String(b.event_id), text: 'Évènement #' + b.event_id }); o2.selected = true; s.appendChild(o2); }
    s.addEventListener('change', function () { b.event_id = parseInt(s.value, 10) || 0; changed(); });
    box.appendChild(s);
    box.appendChild(el('div', { class: 'mle-checks' }, [chk(b, 'show_time', 'Afficher les horaires'), chk(b, 'show_desc', 'Afficher la description')]));
    box.appendChild(small(b, 'label', 'button', 'Texte du bouton (facultatif) : En savoir plus', 60));
    box.appendChild(small(b, 'url', 'link', 'Lien du bouton : https://…', 500));
    box.appendChild(el('small', { class: 'mle-hint', text: 'Titre, date et description viennent du planning. Le planning étant réservé aux bénévoles déclarés, ne mettez de lien que pour eux.' }));
  }

  function renderAll() { renderCanvas(); }
  if (panel) panel.style.display = 'none';

  document.addEventListener('click', function () { if (openAt !== -1) { openAt = -1; renderCanvas(); } });
  sync(); renderAll();
  if (blocks.length) refresh();
  }
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', boot); else boot();
})();
