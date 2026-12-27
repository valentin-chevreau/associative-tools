<?php
// admin/users.php — Gestion des utilisateurs (bénévoles, rôles, fonctions, statuts)

declare(strict_types=1);

require_once __DIR__ . '/../shared/bootstrap.php';

if (!defined('APP_BASE')) {
    define('APP_BASE', suite_base() . '/admin');
}

if (!is_admin_plus()) {
    suite_forbidden("La gestion des utilisateurs est réservée aux administrateurs principaux (Admin+).", "Accès refusé", "users", "Admin+");
}

$pdo = _bootstrap_get_pdo();
if (!($pdo instanceof PDO)) {
    http_response_code(500);
    echo "Connexion base de données indisponible.";
    exit;
}

require_once __DIR__ . '/../shared/member_functions.php';
require_once __DIR__ . '/../shared/volunteer_group_rules.php';

function h(string $s): string { return htmlspecialchars($s, ENT_QUOTES, 'UTF-8'); }

// Seul un super_admin peut attribuer/retirer le rôle super_admin à quelqu'un d'autre.
$allowedRoles = is_super_admin() ? ['admin', 'admin_plus', 'super_admin'] : ['admin', 'admin_plus'];

function genAccessCode(): string {
    return str_pad((string)random_int(0, 99999999), 8, '0', STR_PAD_LEFT);
}

$errors = [];
$success = null;
$revealedCode = null;
$revealedFor  = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';

    // ── Création d'un nouveau bénévole ──────────────────────────────────────
    if ($action === 'create_volunteer') {
        $firstName = trim($_POST['first_name'] ?? '');
        $lastName  = trim($_POST['last_name'] ?? '');
        $email     = trim($_POST['email'] ?? '');
        $phone     = trim($_POST['phone'] ?? '');
        $memberFunctionRaw = trim($_POST['member_function'] ?? '');
        $memberFunctionCustom = trim($_POST['member_function_custom'] ?? '');
        $presenceStatus = $_POST['presence_status'] ?? 'permanent';

        $memberFunction = $memberFunctionRaw === '__custom' ? $memberFunctionCustom : $memberFunctionRaw;
        if (!in_array($presenceStatus, ['permanent', 'temporaire'], true)) $presenceStatus = 'permanent';

        if ($firstName === '') {
            $errors[] = "Le prénom est obligatoire.";
        } else {
            $ins = $pdo->prepare("
                INSERT INTO users (first_name, last_name, email, phone, member_function, presence_status, is_active)
                VALUES (?, ?, ?, ?, ?, ?, 1)
            ");
            $ins->execute([
                $firstName,
                $lastName, // colonne NOT NULL en base : jamais null, une chaîne vide au pire
                $email !== '' ? $email : null,
                $phone !== '' ? $phone : null,
                $memberFunction !== '' ? $memberFunction : null,
                $presenceStatus,
            ]);
            $newId = (int)$pdo->lastInsertId();
            $fullName = trim("$firstName $lastName");
            volunteer_groups_sync_auto_memberships($pdo, $newId, $memberFunction !== '' ? $memberFunction : null);
            audit_log('admin', 'create', 'user', $newId, $fullName, ['member_function' => $memberFunction !== '' ? $memberFunction : null, 'presence_status' => $presenceStatus]);
            $success = "Bénévole « $fullName » créé.";
        }
    }

    // ── Actions sur un bénévole existant ────────────────────────────────────
    $volunteerId = (int)($_POST['volunteer_id'] ?? 0);
    if ($volunteerId > 0 && $action !== 'create_volunteer') {
        $chk = $pdo->prepare("SELECT id, first_name, last_name, email, phone, member_function, presence_status, role, is_active FROM users WHERE id = ? AND deleted_at IS NULL");
        $chk->execute([$volunteerId]);
        $vol = $chk->fetch(PDO::FETCH_ASSOC);

        if ($vol) {
            $fullName = trim($vol['first_name'] . ' ' . $vol['last_name']);

            if ($action === 'update_profile') {
                $firstName = trim($_POST['first_name'] ?? '');
                $lastName  = trim($_POST['last_name'] ?? '');
                $email     = trim($_POST['email'] ?? '');
                $phone     = trim($_POST['phone'] ?? '');
                $memberFunctionRaw = trim($_POST['member_function'] ?? '');
                $memberFunctionCustom = trim($_POST['member_function_custom'] ?? '');
                $memberFunction = $memberFunctionRaw === '__custom' ? $memberFunctionCustom : $memberFunctionRaw;
                $presenceStatus = $_POST['presence_status'] ?? 'permanent';
                if (!in_array($presenceStatus, ['permanent', 'temporaire'], true)) $presenceStatus = 'permanent';

                if ($firstName === '') {
                    $errors[] = "Le prénom est obligatoire.";
                } else {
                    $pdo->prepare("UPDATE users SET first_name = ?, last_name = ?, email = ?, phone = ?, member_function = ?, presence_status = ? WHERE id = ?")
                        ->execute([
                            $firstName,
                            $lastName, // colonne NOT NULL en base : jamais null, une chaîne vide au pire
                            $email !== '' ? $email : null,
                            $phone !== '' ? $phone : null,
                            $memberFunction !== '' ? $memberFunction : null,
                            $presenceStatus,
                            $volunteerId,
                        ]);
                    volunteer_groups_sync_auto_memberships($pdo, $volunteerId, $memberFunction !== '' ? $memberFunction : null);
                    $fullName = trim("$firstName $lastName");
                    audit_update('admin', 'user', $volunteerId, $fullName, $vol,
                        ['first_name' => $firstName, 'last_name' => $lastName, 'email' => $email, 'phone' => $phone,
                         'member_function' => $memberFunction, 'presence_status' => $presenceStatus],
                        null, [], ['email', 'phone']);
                    $success = "Profil mis à jour pour $fullName.";
                }
            }

            if ($action === 'toggle_active') {
                $newStatus = (int)($_POST['new_status'] ?? 1);
                $pdo->prepare("UPDATE users SET is_active = ? WHERE id = ?")->execute([$newStatus, $volunteerId]);
                audit_log('admin', 'toggle', 'user', $volunteerId, $fullName, ['changes' => ['is_active' => ['from' => (int)$vol['is_active'], 'to' => $newStatus]]]);
                $success = $newStatus ? "$fullName réactivé." : "$fullName désactivé.";
            }

            // Suppression : réservée au super admin. La ligne reste en base (deleted_at)
            // pour que les inscriptions au planning, présences de documents, journal
            // d'audit, etc. gardent leur lien et leur nom — seul le compte disparaît
            // des listes, perd son accès, et quitte les groupes.
            if ($action === 'delete_user') {
                if (!is_super_admin()) {
                    $errors[] = "Seul un super admin peut supprimer un utilisateur.";
                } elseif ($volunteerId === current_volunteer_id()) {
                    $errors[] = "Vous ne pouvez pas supprimer votre propre compte.";
                } else {
                    $pdo->beginTransaction();
                    try {
                        $pdo->prepare("UPDATE users SET deleted_at = NOW(), is_active = 0, role = NULL, access_code = NULL WHERE id = ?")
                            ->execute([$volunteerId]);
                        $pdo->prepare("DELETE FROM volunteer_group_members WHERE volunteer_id = ?")->execute([$volunteerId]);
                        try {
                            $pdo->prepare("DELETE FROM suite_user_permissions WHERE user_id = ?")->execute([$volunteerId]);
                        } catch (Throwable $e) { /* table de droits pas encore migrée */ }
                        $pdo->commit();
                        audit_log('admin', 'delete', 'user', $volunteerId, $fullName, ['soft_delete' => true, 'role_precedent' => $vol['role'] ?? null]);
                        $success = "$fullName supprimé. Son historique (inscriptions, présences…) est conservé.";
                    } catch (Throwable $e) {
                        $pdo->rollBack();
                        error_log('delete_user failed: ' . $e->getMessage());
                        $errors[] = "Suppression impossible : " . $e->getMessage();
                    }
                }
            }

            if ($action === 'grant_access') {
                $role = $_POST['role'] ?? '';
                if (!in_array($role, $allowedRoles, true)) {
                    $errors[] = "Rôle invalide.";
                } else {
                    $newCode = genAccessCode();
                    $tries = 0;
                    while ($tries < 5) {
                        $dup = $pdo->prepare("SELECT id FROM users WHERE access_code = ?");
                        $dup->execute([$newCode]);
                        if (!$dup->fetch()) break;
                        $newCode = genAccessCode();
                        $tries++;
                    }
                    $pdo->prepare("UPDATE users SET access_code = ?, role = ?, code_created_at = NOW() WHERE id = ?")
                        ->execute([$newCode, $role, $volunteerId]);
                    audit_log('admin', 'access_grant', 'user', $volunteerId, $fullName, ['role' => $role, 'role_precedent' => $vol['role'] ?? null]);
                    $revealedCode = $newCode;
                    $revealedFor  = $fullName;
                    $success = "Accès attribué à $fullName.";
                }
            }

            if ($action === 'revoke_access') {
                $pdo->prepare("UPDATE users SET access_code = NULL, role = NULL WHERE id = ?")->execute([$volunteerId]);
                audit_log('admin', 'access_revoke', 'user', $volunteerId, $fullName, ['role_precedent' => $vol['role'] ?? null]);
                $success = "Accès révoqué pour $fullName.";
            }

            if ($action === 'change_role') {
                $role = $_POST['role'] ?? '';
                if (!in_array($role, $allowedRoles, true)) {
                    $errors[] = "Rôle invalide.";
                } else {
                    $pdo->prepare("UPDATE users SET role = ? WHERE id = ?")->execute([$role, $volunteerId]);
                    audit_log('admin', 'role_change', 'user', $volunteerId, $fullName, ['changes' => ['role' => ['from' => $vol['role'] ?? null, 'to' => $role]]]);
                    $success = "Rôle mis à jour pour $fullName.";
                }
            }

            if ($action === 'regenerate_code') {
                $newCode = genAccessCode();
                $tries = 0;
                while ($tries < 5) {
                    $dup = $pdo->prepare("SELECT id FROM users WHERE access_code = ?");
                    $dup->execute([$newCode]);
                    if (!$dup->fetch()) break;
                    $newCode = genAccessCode();
                    $tries++;
                }
                $pdo->prepare("UPDATE users SET access_code = ?, code_created_at = NOW() WHERE id = ?")
                    ->execute([$newCode, $volunteerId]);
                audit_log('admin', 'code_regenerate', 'user', $volunteerId, $fullName);
                $revealedCode = $newCode;
                $revealedFor  = $fullName;
                $success = "Code régénéré pour $fullName.";
            }
        } else {
            $errors[] = "Bénévole introuvable.";
        }
    }
}

// ── Filtres liste ────────────────────────────────────────────────────────────
$search    = trim($_GET['q'] ?? '');
$fStatus   = trim($_GET['status'] ?? ''); // '' | 'permanent' | 'temporaire'
$fActive   = trim($_GET['active'] ?? ''); // '' | '1' | '0'
$fType     = trim($_GET['type'] ?? '');   // '' = personnes (hors contacts) | 'contact' | 'all'

$sql = "SELECT id, first_name, last_name, email, phone, access_code, role, member_function, presence_status,
               code_created_at, last_login_at, is_active
        FROM users WHERE deleted_at IS NULL";
$params = [];
if ($search !== '') {
    $sql .= " AND (first_name LIKE ? OR last_name LIKE ? OR email LIKE ?)";
    $like = '%' . $search . '%';
    $params[] = $like; $params[] = $like; $params[] = $like;
}
if ($fStatus !== '') { $sql .= " AND presence_status = ?"; $params[] = $fStatus; }
if ($fActive !== '') { $sql .= " AND is_active = ?"; $params[] = (int)$fActive; }
if ($fType === 'contact') $sql .= " AND is_contact = 1";
elseif ($fType !== 'all')  $sql .= " AND is_contact = 0";
$sql .= " ORDER BY is_active DESC, (role IS NOT NULL) DESC, last_name, first_name";
$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$volunteers = $stmt->fetchAll(PDO::FETCH_ASSOC);

$totalWithAccess = count(array_filter($volunteers, fn($v) => $v['role'] !== null));
$totalActive     = count(array_filter($volunteers, fn($v) => (int)$v['is_active'] === 1));
$totalTemp       = count(array_filter($volunteers, fn($v) => $v['presence_status'] === 'temporaire'));

// ── Ouverture directe de la fiche d'un bénévole (?edit=ID) ──────────────────
// Utilisé par le lien "Modifier" du module planning (liste des bénévoles),
// pour renvoyer vers ce point d'entrée unique plutôt que vers son propre
// formulaire d'édition.
$editTargetId = isset($_GET['edit']) ? (int)$_GET['edit'] : 0;
$editTarget = null;
if ($editTargetId > 0) {
    foreach ($volunteers as $v) {
        if ((int)$v['id'] === $editTargetId) { $editTarget = $v; break; }
    }
    if ($editTarget === null) {
        // Pas dans la page courante (filtres actifs) : on va le chercher directement.
        $q = $pdo->prepare("SELECT id, first_name, last_name, email, phone, access_code, role, member_function, presence_status, code_created_at, last_login_at, is_active FROM users WHERE id = ? AND deleted_at IS NULL");
        $q->execute([$editTargetId]);
        $editTarget = $q->fetch(PDO::FETCH_ASSOC) ?: null;
    }
}

$pageTitle = 'Utilisateurs — ' . suite_org_short();
?>
<!doctype html>
<html lang="fr">
<head>
    <meta charset="utf-8">
    <title><?= h($pageTitle) ?></title>
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <link rel="stylesheet" href="<?= h(suite_base()) ?>/assets/css/suite_nav.css<?= function_exists('suite_css_v') ? suite_css_v() : '' ?>"><?= function_exists('suite_pwa_head') ? suite_pwa_head() : '' ?>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet"
          integrity="sha384-QWTKZyjpPEjISv5WaRU9OFeRpok6YctnYmDr5pNlyT2bRjXh0JMhjY6hW+ALEwIH" crossorigin="anonymous">
    <style>
      body.tu-v2 { display: block; }
      body.tu-v2 .tu-main { margin-left: var(--tu-sw); padding: 24px; }
      @media (max-width: 900px) {
        body.tu-v2 .tu-main { margin-left: 0; padding: 16px; padding-top: 70px; }
      }
    </style>
</head>
<body class="tu-v2">

<?php
require_once dirname(__DIR__) . '/shared/suite_nav.php';
suite_nav_render('users', '');
?>
<div class="tu-main">

<div class="tu-topbar">
  <div class="tu-bc">
    <a href="<?= h(suite_base()) ?>/index.php" style="color:inherit;text-decoration:none;">Accueil</a>
    <span class="tu-bc-sep">›</span>
    <span class="tu-bc-cur">Utilisateurs</span>
  </div>
  <div class="tu-topbar-acts">
    <a href="groups.php" class="tu-btn tu-btn-s tu-btn-sm">Groupes</a>
    <?php if (is_super_admin()): ?>
      <a href="permissions.php" class="tu-btn tu-btn-s tu-btn-sm">Droits</a>
      <a href="branding.php" class="tu-btn tu-btn-s tu-btn-sm">Logo</a>
    <?php endif; ?>
    <button class="tu-btn tu-btn-p tu-btn-sm" onclick="openCreateModal()">+ Nouveau bénévole</button>
  </div>
</div>

<div class="tu-pg">

  <?php if ($success): ?>
    <div style="background:var(--tu-green-soft);border:1.5px solid rgba(42,125,74,.25);border-radius:12px;padding:12px 16px;margin-bottom:16px;color:var(--tu-green-main);font-size:13px;"><?= h($success) ?></div>
  <?php endif; ?>
  <?php if (!empty($errors)): ?>
    <div style="background:var(--tu-red-soft);border-radius:12px;padding:12px 16px;margin-bottom:16px;color:var(--tu-red-main);font-size:13px;"><ul style="margin:0;padding-left:16px;"><?php foreach ($errors as $e): ?><li><?= h($e) ?></li><?php endforeach; ?></ul></div>
  <?php endif; ?>

  <?php if ($revealedCode): ?>
    <div style="background:#fff7ed;border:1.5px solid var(--tu-amber-300);border-radius:14px;padding:18px 20px;margin-bottom:20px;">
      <div style="font-weight:800;font-size:14px;color:var(--tu-amber-700);margin-bottom:6px;">🔑 Code d'accès pour <?= h($revealedFor) ?></div>
      <div style="font-family:monospace;font-size:28px;font-weight:800;letter-spacing:6px;color:var(--tu-ink-900);margin-bottom:8px;"><?= h($revealedCode) ?></div>
      <div style="font-size:12.5px;color:var(--tu-ink-400);">Communiquez ce code à la personne maintenant — il ne sera plus affiché en clair par la suite.</div>
    </div>
  <?php endif; ?>

  <div class="tu-ph">
    <div>
      <div class="tu-ph-title">Utilisateurs</div>
      <div class="tu-ph-sub">Basé sur l'annuaire des bénévoles</div>
    </div>
  </div>

  <div class="tu-kpi-grid" style="grid-template-columns:repeat(3,1fr);margin-bottom:20px;">
    <div class="tu-kpi"><div class="tu-kpi-val"><?= $totalActive ?></div><div class="tu-kpi-lbl">Comptes actifs</div></div>
    <div class="tu-kpi amber"><div class="tu-kpi-val"><?= $totalWithAccess ?></div><div class="tu-kpi-lbl">Accès admin</div></div>
    <div class="tu-kpi"><div class="tu-kpi-val"><?= $totalTemp ?></div><div class="tu-kpi-lbl">Membres occasionnels</div></div>
  </div>

  <!-- Filtres -->
  <div class="tu-card" style="padding:16px;margin-bottom:16px;">
    <form method="get" class="tu-form-bar">
      <div class="tu-form-field" style="flex:1;min-width:220px;">
        <span class="tu-lbl">Rechercher</span>
        <input type="text" name="q" class="tu-input" placeholder="Nom, prénom, email…" value="<?= h($search) ?>">
      </div>
      <div class="tu-form-field" style="min-width:140px;">
        <span class="tu-lbl">Compte</span>
        <select name="active" class="tu-input">
          <option value="">Tous</option>
          <option value="1" <?= $fActive==='1'?'selected':'' ?>>Actifs</option>
          <option value="0" <?= $fActive==='0'?'selected':'' ?>>Désactivés</option>
        </select>
      </div>
      <div class="tu-form-field" style="min-width:160px;">
        <span class="tu-lbl">Type</span>
        <select name="type" class="tu-input">
          <option value="">Personnes</option>
          <option value="contact" <?= $fType==='contact'?'selected':'' ?>>Contacts (mailing seul)</option>
          <option value="all" <?= $fType==='all'?'selected':'' ?>>Tous</option>
        </select>
      </div>
      <button type="submit" class="tu-btn tu-btn-p">Filtrer</button>
    </form>
  </div>

  <!-- Onglets -->
  <div class="tu-tabs" style="display:flex;gap:4px;margin-bottom:16px;border-bottom:1.5px solid var(--tu-ink-100);">
    <button type="button" class="tu-tab-btn active" data-tab="permanent" onclick="switchUserTab('permanent')">Permanents</button>
    <button type="button" class="tu-tab-btn" data-tab="temporaire" onclick="switchUserTab('temporaire')">Occasionnels</button>
  </div>
  <style>
    .tu-tab-btn {
      background:none;border:none;padding:10px 16px;font-size:13.5px;font-weight:700;
      color:var(--tu-ink-300);cursor:pointer;border-bottom:2.5px solid transparent;margin-bottom:-1.5px;
      transition:color .15s,border-color .15s;
    }
    .tu-tab-btn:hover { color:var(--tu-ink-700); }
    .tu-tab-btn.active { color:var(--tu-amber-600);border-bottom-color:var(--tu-amber-500); }
    .tu-tab-panel { display:none; }
    .tu-tab-panel.active { display:block; }
  </style>

  <?php
    $permanentVolunteers  = array_values(array_filter($volunteers, fn($v) => $v['presence_status'] !== 'temporaire'));
    $temporaryVolunteers  = array_values(array_filter($volunteers, fn($v) => $v['presence_status'] === 'temporaire'));

    function renderVolunteerTable(array $list, array $allowedRoles): void {
      if (empty($list)) {
        echo '<div style="text-align:center;color:var(--tu-ink-300);padding:24px;font-size:13px;">Aucun bénévole dans cette catégorie.</div>';
        return;
      }
      ?>
      <table class="tu-tbl tu-tbl-resp">
        <thead>
          <tr>
            <th>Bénévole</th>
            <th>Fonction</th>
            <th>Rôle admin</th>
            <th>Dernière connexion</th>
            <th style="text-align:right;">Actions</th>
          </tr>
        </thead>
        <tbody>
          <?php foreach ($list as $v):
            $fullName = trim($v['first_name'] . ' ' . $v['last_name']);
            $hasAccess = $v['role'] !== null;
            $isActive  = (int)$v['is_active'] === 1;
            $roleLabel = match($v['role']) {
                'super_admin' => 'Super admin',
                'admin_plus'  => 'Admin+',
                'admin'       => 'Admin',
                default       => null,
            };
            $roleBadgeClass = match($v['role']) {
                'super_admin' => 'tu-bdg-red',
                'admin_plus'  => 'tu-bdg-amber',
                default       => 'tu-bdg-blue',
            };
          ?>
            <tr style="<?= !$isActive ? 'opacity:.5;' : '' ?>">
              <td class="tu-td-main">
                <div style="font-weight:700;font-size:13.5px;"><?= h($fullName) ?></div>
                <?php if ($v['email']): ?><div style="font-size:11.5px;color:var(--tu-ink-300);"><?= h($v['email']) ?></div><?php endif; ?>
                <?php if ($v['phone']): ?><div class="tu-phone" style="font-size:11.5px;color:var(--tu-ink-300);"><?= h(format_phone($v['phone'])) ?></div><?php endif; ?>
              </td>
              <td data-label="Fonction" style="font-size:12.5px;">
                <?= h(member_function_label($v['member_function'])) ?>
                <button type="button" onclick='openEditProfileModal(<?= (int)$v['id'] ?>, <?= json_encode($v['member_function'], JSON_HEX_APOS | JSON_HEX_QUOT) ?>, <?= json_encode($v['presence_status'], JSON_HEX_APOS | JSON_HEX_QUOT) ?>, <?= json_encode($fullName, JSON_HEX_APOS | JSON_HEX_QUOT) ?>, <?= json_encode($v['first_name'], JSON_HEX_APOS | JSON_HEX_QUOT) ?>, <?= json_encode($v['last_name'], JSON_HEX_APOS | JSON_HEX_QUOT) ?>, <?= json_encode($v['email'], JSON_HEX_APOS | JSON_HEX_QUOT) ?>, <?= json_encode($v['phone'], JSON_HEX_APOS | JSON_HEX_QUOT) ?>)'
                        style="background:none;border:none;color:var(--tu-ink-300);cursor:pointer;font-size:11px;text-decoration:underline;padding:0;margin-left:4px;">éditer</button>
              </td>
              <td data-label="Rôle admin">
                <?php if ($hasAccess): ?>
                  <span class="tu-bdg <?= $roleBadgeClass ?>"><?= h($roleLabel) ?></span>
                <?php else: ?>
                  <span style="font-size:12px;color:var(--tu-ink-200);">Aucun</span>
                <?php endif; ?>
              </td>
              <td data-label="Dernière connexion" style="font-size:12px;color:var(--tu-ink-300);">
                <?= $v['last_login_at'] ? h(date('d/m/Y H:i', strtotime($v['last_login_at']))) : '—' ?>
              </td>
              <td class="tu-td-acts" style="text-align:right;">
                <div class="tu-tbl-acts">
                  <?php if (!$hasAccess && $isActive): ?>
                    <button type="button" class="tu-btn tu-btn-p tu-btn-xs" onclick='openGrantModal(<?= (int)$v['id'] ?>, <?= json_encode($fullName, JSON_HEX_APOS | JSON_HEX_QUOT) ?>)'>Donner accès</button>
                  <?php endif; ?>
                  <div class="tu-kebab">
                    <button type="button" class="tu-kebab-btn" aria-haspopup="menu" aria-expanded="false" aria-label="Actions pour <?= h($fullName) ?>">
                      <svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="5" r="1.9"/><circle cx="12" cy="12" r="1.9"/><circle cx="12" cy="19" r="1.9"/></svg>
                    </button>
                    <div class="tu-kebab-menu" role="menu">
                      <?php if ($hasAccess): ?>
                        <div class="tu-kebab-lbl">Rôle admin</div>
                        <?php foreach (['admin' => 'Admin', 'admin_plus' => 'Admin+', 'super_admin' => 'Super admin'] as $roleKey => $roleName):
                            if (!in_array($roleKey, $allowedRoles, true)) continue;
                            $isCurrentRole = $v['role'] === $roleKey; ?>
                          <form method="post">
                            <input type="hidden" name="action" value="change_role">
                            <input type="hidden" name="volunteer_id" value="<?= (int)$v['id'] ?>">
                            <input type="hidden" name="role" value="<?= h($roleKey) ?>">
                            <button type="<?= $isCurrentRole ? 'button' : 'submit' ?>" role="menuitem" class="tu-kebab-item"<?= $isCurrentRole ? ' aria-current="true"' : '' ?>><?= h($roleName) ?></button>
                          </form>
                        <?php endforeach; ?>
                        <div class="tu-kebab-sep"></div>
                        <form method="post" data-confirm="Régénérer le code de <?= h($fullName) ?> ?">
                          <input type="hidden" name="action" value="regenerate_code">
                          <input type="hidden" name="volunteer_id" value="<?= (int)$v['id'] ?>">
                          <button type="submit" role="menuitem" class="tu-kebab-item">Nouveau code</button>
                        </form>
                        <form method="post" data-confirm="Révoquer l'accès admin de <?= h($fullName) ?> ?">
                          <input type="hidden" name="action" value="revoke_access">
                          <input type="hidden" name="volunteer_id" value="<?= (int)$v['id'] ?>">
                          <button type="submit" role="menuitem" class="tu-kebab-item danger">Révoquer l'accès</button>
                        </form>
                        <div class="tu-kebab-sep"></div>
                      <?php endif; ?>
                      <?php if (is_super_admin() && (int)$v['id'] !== (int)current_volunteer_id()): ?>
                        <a href="permissions.php?user=<?= (int)$v['id'] ?>" role="menuitem" class="tu-kebab-item">Droits particuliers</a>
                      <?php endif; ?>
                      <form method="post" data-confirm="<?= $isActive ? 'Désactiver' : 'Réactiver' ?> le compte de <?= h($fullName) ?> ?">
                        <input type="hidden" name="action" value="toggle_active">
                        <input type="hidden" name="volunteer_id" value="<?= (int)$v['id'] ?>">
                        <input type="hidden" name="new_status" value="<?= $isActive ? 0 : 1 ?>">
                        <button type="submit" role="menuitem" class="tu-kebab-item<?= $isActive ? ' danger' : '' ?>"><?= $isActive ? 'Désactiver le compte' : 'Réactiver le compte' ?></button>
                      </form>
                      <?php if (is_super_admin() && (int)$v['id'] !== (int)current_volunteer_id()): ?>
                        <form method="post" data-confirm="Supprimer <?= h($fullName) ?> ?&#10;&#10;Le compte disparaît des listes et perd tout accès, mais son historique (inscriptions au planning, présences, journal) est conservé.">
                          <input type="hidden" name="action" value="delete_user">
                          <input type="hidden" name="volunteer_id" value="<?= (int)$v['id'] ?>">
                          <button type="submit" role="menuitem" class="tu-kebab-item danger">Supprimer</button>
                        </form>
                      <?php endif; ?>
                    </div>
                  </div>
                </div>
              </td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
      <?php
    }
  ?>

  <div class="tu-tab-panel active" id="tabPanel-permanent">
    <div class="tu-card" style="overflow:hidden;">
      <?php renderVolunteerTable($permanentVolunteers, $allowedRoles); ?>
    </div>
  </div>

  <div class="tu-tab-panel" id="tabPanel-temporaire">
    <div class="tu-card" style="overflow:hidden;">
      <?php renderVolunteerTable($temporaryVolunteers, $allowedRoles); ?>
    </div>
  </div>

</div>

<script>
function switchUserTab(tab) {
  document.querySelectorAll('.tu-tab-btn').forEach(b => b.classList.toggle('active', b.dataset.tab === tab));
  document.querySelectorAll('.tu-tab-panel').forEach(p => p.classList.remove('active'));
  document.getElementById('tabPanel-' + tab).classList.add('active');
}
</script>


<!-- Modal : création d'un bénévole -->
<div id="createModalOverlay" style="display:none;position:fixed;inset:0;background:rgba(26,21,16,.55);z-index:2000;align-items:center;justify-content:center;padding:20px;" onclick="if(event.target===this) closeCreateModal()">
  <div class="tu-card" style="max-width:460px;width:100%;padding:0;overflow:hidden;max-height:88vh;display:flex;flex-direction:column;">
    <div style="padding:18px 20px;border-bottom:1px solid var(--tu-ink-100);">
      <div style="font-weight:800;font-size:15px;">Nouveau bénévole</div>
    </div>
    <form method="post" style="overflow-y:auto;flex:1;">
      <input type="hidden" name="action" value="create_volunteer">
      <div style="padding:20px;">
        <div class="tu-form-grid" style="gap:12px;">
          <div class="tu-form-field">
            <span class="tu-lbl">Prénom *</span>
            <input type="text" name="first_name" class="tu-input" required>
          </div>
          <div class="tu-form-field">
            <span class="tu-lbl">Nom</span>
            <input type="text" name="last_name" class="tu-input">
          </div>
        </div>
        <div class="tu-form-field" style="margin-top:12px;">
          <span class="tu-lbl">Email</span>
          <input type="email" name="email" class="tu-input">
        </div>
        <div class="tu-form-field" style="margin-top:12px;">
          <span class="tu-lbl">Téléphone</span>
          <input type="tel" name="phone" class="tu-input">
        </div>
        <div class="tu-form-field" style="margin-top:12px;">
          <span class="tu-lbl">Fonction</span>
          <div class="tu-select-wrap">
            <select name="member_function" class="tu-input tu-select-native tu-select-enhance" id="createFunctionSelect" onchange="document.getElementById('createFunctionCustom').style.display=this.value==='__custom'?'block':'none'">
              <option value="">— Aucune —</option>
              <?php foreach (MEMBER_FUNCTIONS as $key => $label): ?>
                <option value="<?= h($key) ?>"><?= h($label) ?></option>
              <?php endforeach; ?>
              <option value="__custom">Autre…</option>
            </select>
          </div>
          <input type="text" name="member_function_custom" id="createFunctionCustom" class="tu-input" style="display:none;margin-top:8px;" placeholder="Préciser la fonction…">
        </div>
        <div class="tu-form-field" style="margin-top:12px;">
          <span class="tu-lbl">Statut de présence</span>
          <div class="tu-select-wrap">
            <select name="presence_status" class="tu-input tu-select-native tu-select-enhance" id="createPresenceSelect">
              <option value="permanent">Permanent</option>
              <option value="temporaire">Occasionnel (collecte ponctuelle, chargement…)</option>
            </select>
          </div>
        </div>
      </div>
      <div style="padding:14px 20px;border-top:1px solid var(--tu-ink-100);display:flex;justify-content:flex-end;gap:8px;">
        <button type="button" class="tu-btn tu-btn-s" onclick="closeCreateModal()">Annuler</button>
        <button type="submit" class="tu-btn tu-btn-p">Créer</button>
      </div>
    </form>
  </div>
</div>

<!-- Modal : édition profil (fonction + statut) -->
<div id="editProfileModalOverlay" style="display:none;position:fixed;inset:0;background:rgba(26,21,16,.55);z-index:2000;align-items:center;justify-content:center;padding:20px;" onclick="if(event.target===this) closeEditProfileModal()">
  <div class="tu-card" style="max-width:400px;width:100%;padding:0;overflow:hidden;">
    <div style="padding:18px 20px;border-bottom:1px solid var(--tu-ink-100);">
      <div style="font-weight:800;font-size:15px;">Modifier le profil</div>
      <div id="editProfileName" style="font-size:12.5px;color:var(--tu-ink-300);margin-top:2px;"></div>
    </div>
    <form method="post">
      <input type="hidden" name="action" value="update_profile">
      <input type="hidden" name="volunteer_id" id="editProfileVolunteerId">
      <div style="padding:20px;">
        <div class="tu-form-grid" style="gap:12px;">
          <div class="tu-form-field">
            <span class="tu-lbl">Prénom *</span>
            <input type="text" name="first_name" id="editFirstName" class="tu-input" required>
          </div>
          <div class="tu-form-field">
            <span class="tu-lbl">Nom</span>
            <input type="text" name="last_name" id="editLastName" class="tu-input">
          </div>
        </div>
        <div class="tu-form-field" style="margin-top:12px;">
          <span class="tu-lbl">Email</span>
          <input type="email" name="email" id="editEmail" class="tu-input">
        </div>
        <div class="tu-form-field" style="margin-top:12px;">
          <span class="tu-lbl">Téléphone</span>
          <input type="tel" name="phone" id="editPhone" class="tu-input">
        </div>
        <div class="tu-form-field" style="margin-top:12px;">
          <span class="tu-lbl">Fonction</span>
          <div class="tu-select-wrap">
            <select name="member_function" class="tu-input tu-select-native tu-select-enhance" id="editFunctionSelect" onchange="document.getElementById('editFunctionCustom').style.display=this.value==='__custom'?'block':'none'">
              <option value="">— Aucune —</option>
              <?php foreach (MEMBER_FUNCTIONS as $key => $label): ?>
                <option value="<?= h($key) ?>"><?= h($label) ?></option>
              <?php endforeach; ?>
              <option value="__custom">Autre…</option>
            </select>
          </div>
          <input type="text" name="member_function_custom" id="editFunctionCustom" class="tu-input" style="display:none;margin-top:8px;" placeholder="Préciser la fonction…">
        </div>
        <div class="tu-form-field" style="margin-top:12px;">
          <span class="tu-lbl">Statut de présence</span>
          <div class="tu-select-wrap">
            <select name="presence_status" class="tu-input tu-select-native tu-select-enhance" id="editPresenceSelect">
              <option value="permanent">Permanent</option>
              <option value="temporaire">Occasionnel (collecte ponctuelle, chargement…)</option>
            </select>
          </div>
        </div>
      </div>
      <div style="padding:14px 20px;border-top:1px solid var(--tu-ink-100);display:flex;justify-content:flex-end;gap:8px;">
        <button type="button" class="tu-btn tu-btn-s" onclick="closeEditProfileModal()">Annuler</button>
        <button type="submit" class="tu-btn tu-btn-p">Enregistrer</button>
      </div>
    </form>
  </div>
</div>

<!-- Modal : attribution d'un accès -->
<div id="grantModalOverlay" style="display:none;position:fixed;inset:0;background:rgba(26,21,16,.55);z-index:2000;align-items:center;justify-content:center;padding:20px;" onclick="if(event.target===this) closeGrantModal()">
  <div class="tu-card" style="max-width:400px;width:100%;padding:0;overflow:hidden;">
    <div style="padding:18px 20px;border-bottom:1px solid var(--tu-ink-100);">
      <div style="font-weight:800;font-size:15px;">Donner un accès admin</div>
      <div id="grantModalName" style="font-size:12.5px;color:var(--tu-ink-300);margin-top:2px;"></div>
    </div>
    <form method="post">
      <input type="hidden" name="action" value="grant_access">
      <input type="hidden" name="volunteer_id" id="grantVolunteerId">
      <div style="padding:20px;">
        <div class="tu-form-field">
          <span class="tu-lbl">Rôle</span>
          <select name="role" class="tu-input">
            <option value="admin">Admin</option>
            <option value="admin_plus">Admin+ (accès gestion utilisateurs)</option>
            <?php if (in_array('super_admin', $allowedRoles, true)): ?>
              <option value="super_admin">Super admin (accès migrations SQL)</option>
            <?php endif; ?>
          </select>
        </div>
        <div style="font-size:12px;color:var(--tu-ink-300);margin-top:10px;">
          Un code à 8 chiffres sera généré automatiquement et affiché une seule fois.
        </div>
      </div>
      <div style="padding:14px 20px;border-top:1px solid var(--tu-ink-100);display:flex;justify-content:flex-end;gap:8px;">
        <button type="button" class="tu-btn tu-btn-s" onclick="closeGrantModal()">Annuler</button>
        <button type="submit" class="tu-btn tu-btn-p">Attribuer</button>
      </div>
    </form>
  </div>
</div>

<script>
function openCreateModal() { document.getElementById('createModalOverlay').style.display = 'flex'; }
function closeCreateModal() { document.getElementById('createModalOverlay').style.display = 'none'; }

function openGrantModal(id, name) {
  document.getElementById('grantVolunteerId').value = id;
  document.getElementById('grantModalName').textContent = name;
  document.getElementById('grantModalOverlay').style.display = 'flex';
}
function closeGrantModal() { document.getElementById('grantModalOverlay').style.display = 'none'; }

function openEditProfileModal(id, currentFunction, currentStatus, name, firstName, lastName, email, phone) {
  document.getElementById('editProfileVolunteerId').value = id;
  document.getElementById('editProfileName').textContent = name;
  document.getElementById('editFirstName').value = firstName || '';
  document.getElementById('editLastName').value = lastName || '';
  document.getElementById('editEmail').value = email || '';
  document.getElementById('editPhone').value = phone || '';
  document.getElementById('editPhone').dispatchEvent(new Event('input'));

  const fnSelect = document.getElementById('editFunctionSelect');
  const fnCustom = document.getElementById('editFunctionCustom');
  const known = Array.from(fnSelect.options).some(o => o.value === currentFunction);
  if (currentFunction && !known) {
    fnSelect.value = '__custom';
    fnCustom.style.display = 'block';
    fnCustom.value = currentFunction;
  } else {
    fnSelect.value = currentFunction || '';
    fnCustom.style.display = 'none';
    fnCustom.value = '';
  }

  if (fnSelect._syncCustomSelect) fnSelect._syncCustomSelect();

  const presSelect = document.getElementById('editPresenceSelect');
  presSelect.value = currentStatus || 'permanent';
  if (presSelect._syncCustomSelect) presSelect._syncCustomSelect();

  document.getElementById('editProfileModalOverlay').style.display = 'flex';
}
function closeEditProfileModal() { document.getElementById('editProfileModalOverlay').style.display = 'none'; }

<?php if ($editTarget): ?>
document.addEventListener('DOMContentLoaded', function () {
  switchUserTab(<?= json_encode($editTarget['presence_status'] === 'temporaire' ? 'temporaire' : 'permanent') ?>);
  openEditProfileModal(
    <?= (int)$editTarget['id'] ?>,
    <?= json_encode($editTarget['member_function'], JSON_HEX_APOS | JSON_HEX_QUOT) ?>,
    <?= json_encode($editTarget['presence_status'], JSON_HEX_APOS | JSON_HEX_QUOT) ?>,
    <?= json_encode(trim($editTarget['first_name'] . ' ' . $editTarget['last_name']), JSON_HEX_APOS | JSON_HEX_QUOT) ?>,
    <?= json_encode($editTarget['first_name'], JSON_HEX_APOS | JSON_HEX_QUOT) ?>,
    <?= json_encode($editTarget['last_name'], JSON_HEX_APOS | JSON_HEX_QUOT) ?>,
    <?= json_encode($editTarget['email'], JSON_HEX_APOS | JSON_HEX_QUOT) ?>,
    <?= json_encode($editTarget['phone'], JSON_HEX_APOS | JSON_HEX_QUOT) ?>
  );
});
<?php endif; ?>
</script>

</div><!-- /tu-main -->
</body>
</html>
