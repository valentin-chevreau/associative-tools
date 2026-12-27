<?php
declare(strict_types=1);
/**
 * shared/suite_nav.php
 * Sidebar unifiée de la suite
 */

require_once __DIR__ . '/bootstrap.php';

if (!function_exists('suite_nav_scripts')) {
    /** Scripts communs de l'interface (sélecteurs, menus, téléphone). */
    function suite_nav_scripts(string $base): void {
        $root = dirname(__DIR__);
        foreach (['tu_icons', 'tu_select', 'tu_menu', 'tu_phone', 'tu_confirm'] as $js) {
            echo '<script src="' . htmlspecialchars($base, ENT_QUOTES, 'UTF-8') . '/assets/js/' . $js . '.js?v='
               . (int)@filemtime($root . '/assets/js/' . $js . '.js') . '" defer></script>' . "\n";
        }
    }
}

if (!function_exists('suite_nav_public_render')) {
    /** Visiteur non connecté : pas de sidebar, une barre fine (logo + Connexion). */
    function suite_nav_public_render(string $base, string $loginUrl): void {
        $e = static fn(string $v): string => htmlspecialchars($v, ENT_QUOTES, 'UTF-8');
        $logo = function_exists('suite_logo_data_uri') ? suite_logo_data_uri() : null;
        ?>
<header class="tu-pubbar">
  <a href="<?= $e($base . '/planning/events.php') ?>" class="tu-pubbar-brand">
    <?php if ($logo): ?>
      <span class="tu-pubbar-logo"><img src="<?= $e($logo) ?>" alt=""></span>
    <?php else: ?>
      <span class="tu-pubbar-logo tu-pubbar-logo-txt"><?= htmlspecialchars(suite_org_initials()) ?></span>
    <?php endif; ?>
    <span class="tu-pubbar-name"><?= htmlspecialchars(suite_org_short()) ?></span>
  </a>
  <a href="<?= $e($loginUrl) ?>" class="tu-btn tu-btn-s tu-btn-sm">Connexion</a>
</header>
<?php
        suite_nav_scripts($base);
    }
}

if (!function_exists('suite_nav_render')) {

function suite_nav_render(string $activeModule = '', string $activeItem = ''): void {
    $base        = function_exists('suite_base') ? suite_base() : '';
    $role        = function_exists('current_role') ? current_role() : 'public';
    $isAdmin      = in_array($role, ['admin', 'admin_plus', 'super_admin'], true);
    $isAdminPlus  = in_array($role, ['admin_plus', 'super_admin'], true);
    $isSuperAdmin = ($role === 'super_admin');

    if (!$isAdmin) {
        $loginUrl = function_exists('suite_login_url') ? suite_login_url() : ($base . '/admin/login.php');
        suite_nav_public_render($base, $loginUrl);
        return;
    }

    // Accès aux modules (droits gérés par le super admin). Un visiteur non
    // connecté ne voit que le planning : seules les pages du planning sont
    // publiques (voir « PROTECTION GLOBALE » dans bootstrap.php).
    $can = static function (string $module) use ($isAdmin): bool {
        if (!$isAdmin) return $module === 'planning';
        return module_access($module);
    };
    $showGestion = $can('adhesions') || $can('subventions') || $can('donations') || $can('prospection') || $can('mailing') || $can('documents') || $can('reports');

    $roleLabel = match($role) {
        'super_admin' => 'Super admin',
        'admin_plus'  => 'Admin+',
        'admin'       => 'Admin',
        default       => 'Bénévole',
    };
    $roleDotClass = match($role) {
        'super_admin' => 'admin-plus',
        'admin_plus'  => 'admin-plus',
        'admin'       => '',
        default       => 'public',
    };

    $volunteerName = function_exists('current_volunteer_name') ? current_volunteer_name() : '';
    $displayName   = ($isAdmin && $volunteerName !== '' && $volunteerName !== 'Inconnu') ? $volunteerName : null;

    $loginUrl  = function_exists('suite_login_url')  ? suite_login_url()  : ($base . '/admin/login.php');
    $logoutUrl = function_exists('suite_logout_url') ? suite_logout_url() : ($base . '/admin/logout.php');

    function _nav_active(string $key, string $activeItem, string $activeModule, string $module): string {
        if ($key === $activeItem) return 'tu-active';
        if ($activeItem === '' && $module === $activeModule) return 'tu-active';
        return '';
    }
    function _mod_active(string $module, string $activeModule): string {
        return $module === $activeModule ? 'tu-active' : '';
    }
    function h2(string $s): string { return htmlspecialchars($s, ENT_QUOTES, 'UTF-8'); }
    ?>
<aside class="tu-sb" id="tu-sidebar">

  <a href="<?= h2($base . '/index.php') ?>" class="tu-sb-brand" style="justify-content:center;">
    <?php $suiteLogo = function_exists('suite_logo_data_uri') ? suite_logo_data_uri() : null; ?>
    <?php if ($suiteLogo): ?>
      <div class="tu-sb-logo" style="background:#fff;padding:3px;"><img src="<?= $suiteLogo ?>" alt="" style="width:100%;height:100%;object-fit:contain;display:block;"></div>
    <?php else: ?>
      <div class="tu-sb-logo"><?= htmlspecialchars(suite_org_initials()) ?></div>
    <?php endif; ?>
    <div class="tu-sb-name" style="font-size:14px;"><?= htmlspecialchars(suite_org_short()) ?></div>
  </a>

  <nav class="tu-sb-nav">
    <span class="tu-sb-sec">Terrain</span>

    <?php if ($can('planning')): ?>
    <!-- PLANNING -->
    <a href="<?= h2($base . '/planning/events.php') ?>"
       class="tu-sb-item <?= _mod_active('planning', $activeModule) ?>"
       id="snav-planning">
      <svg class="tu-sb-ico" viewBox="0 0 24 24">
        <rect x="3" y="4" width="18" height="18" rx="2"/>
        <path d="M16 2v4M8 2v4M3 10h18"/>
      </svg>
      Planning
    </a>
    <?php if ($activeModule === 'planning'): ?>
    <div class="tu-sb-sub-nav">
      <a href="<?= h2($base . '/planning/events.php') ?>"
         class="tu-sb-item <?= _nav_active('planning-vol', $activeItem, $activeModule, 'planning') ?>">
        Vue bénévoles
      </a>
      <?php if ($isAdmin): ?>
      <a href="<?= h2($base . '/planning/admin/events_list.php') ?>"
         class="tu-sb-item <?= _nav_active('planning-admin', $activeItem, $activeModule, 'planning') ?>">
        Gestion événements
      </a>
      <a href="<?= h2($base . '/planning/admin/event_edit.php') ?>"
         class="tu-sb-item <?= _nav_active('planning-create', $activeItem, $activeModule, 'planning') ?>">
        Créer un événement
      </a>
      <a href="<?= h2($base . '/planning/admin/poster.php') ?>"
         class="tu-sb-item <?= _nav_active('planning-posters', $activeItem, $activeModule, 'planning') ?>">
        Affiches
      </a>
      <?php endif; ?>
    </div>
    <?php endif; ?>
    <?php endif; ?>

    <?php if ($can('caisse')): ?>
    <!-- CAISSE -->
    <a href="<?= h2($base . '/caisse/index.php') ?>"
       class="tu-sb-item <?= _mod_active('caisse', $activeModule) ?>"
       id="snav-caisse">
      <svg class="tu-sb-ico" viewBox="0 0 24 24">
        <rect x="3" y="7" width="18" height="10" rx="1"/>
        <circle cx="8" cy="12" r="2"/>
        <path d="M13 10h4M13 12h3"/>
      </svg>
      Caisse
    </a>
    <?php if ($activeModule === 'caisse'): ?>
    <div class="tu-sb-sub-nav">
      <a href="<?= h2($base . '/caisse/index.php') ?>"
         class="tu-sb-item <?= _nav_active('caisse-pdv', $activeItem, $activeModule, 'caisse') ?>">
        Point de vente
      </a>
      <a href="<?= h2($base . '/caisse/evenements.php') ?>"
         class="tu-sb-item <?= _nav_active('caisse-events', $activeItem, $activeModule, 'caisse') ?>">
        Événements
      </a>
      <?php if ($isAdmin): ?>
      <a href="<?= h2($base . '/caisse/dashboard.php') ?>"
         class="tu-sb-item <?= _nav_active('caisse-dash', $activeItem, $activeModule, 'caisse') ?>">
        Dashboard
      </a>
      <a href="<?= h2($base . '/caisse/stock.php') ?>"
         class="tu-sb-item <?= _nav_active('caisse-stock', $activeItem, $activeModule, 'caisse') ?>">
        Stock produits
      </a>
      <a href="<?= h2($base . '/caisse/retraits_caisse.php') ?>"
         class="tu-sb-item <?= _nav_active('caisse-retraits', $activeItem, $activeModule, 'caisse') ?>">
        Retraits
      </a>
      <?php endif; ?>
    </div>
    <?php endif; ?>
    <?php endif; ?>

    <?php if ($can('logistique')): ?>
    <!-- LOGISTIQUE -->
    <a href="<?= h2($base . '/logistique/index.php') ?>"
       class="tu-sb-item <?= _mod_active('logistique', $activeModule) ?>"
       id="snav-logistique">
      <svg class="tu-sb-ico" viewBox="0 0 24 24">
        <path d="M3 7h11v10H3zM14 10h4l2 3v4h-6z"/>
        <circle cx="7" cy="17" r="2"/>
        <circle cx="17" cy="17" r="2"/>
      </svg>
      Convois
    </a>
    <?php if ($activeModule === 'logistique'): ?>
    <div class="tu-sb-sub-nav">
      <a href="<?= h2($base . '/logistique/index.php') ?>"
         class="tu-sb-item <?= _nav_active('logistique-convois', $activeItem, $activeModule, 'logistique') ?>">
        Convois
      </a>
      <a href="<?= h2($base . '/logistique/categories/view.php') ?>"
         class="tu-sb-item <?= _nav_active('logistique-categories', $activeItem, $activeModule, 'logistique') ?>">
        Catégories
      </a>
      <a href="<?= h2($base . '/logistique/families/index.php') ?>"
         class="tu-sb-item <?= _nav_active('logistique-families', $activeItem, $activeModule, 'logistique') ?>">
        Familles
      </a>
      <a href="<?= h2($base . '/logistique/stats.php') ?>"
         class="tu-sb-item <?= _nav_active('logistique-stats', $activeItem, $activeModule, 'logistique') ?>">
        Statistiques
      </a>
    </div>
    <?php endif; ?>

    <?php endif; ?>

    <?php if ($can('annuaire')): ?>
    <!-- ANNUAIRE -->
    <a href="<?= h2($base . '/logistique/families/index.php') ?>"
       class="tu-sb-item <?= _mod_active('annuaire', $activeModule) ?>"
       id="snav-annuaire">
      <svg class="tu-sb-ico" viewBox="0 0 24 24">
        <path d="M17 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"/>
        <circle cx="9" cy="7" r="4"/>
        <path d="M23 21v-2a4 4 0 0 0-3-3.87M16 3.13a4 4 0 0 1 0 7.75"/>
      </svg>
      Annuaire
    </a>
    <?php endif; ?>

    <?php if ($showGestion): ?>
    <div class="tu-sb-div"></div>
    <span class="tu-sb-sec">Gestion associative</span>
    <?php endif; ?>

    <?php if ($can('adhesions')): ?>
    <!-- ADHÉSIONS -->
    <a href="<?= h2($base . '/adhesions/index.php') ?>"
       class="tu-sb-item <?= _mod_active('adhesions', $activeModule) ?>"
       id="snav-adhesions">
      <svg class="tu-sb-ico" viewBox="0 0 24 24">
        <rect x="3" y="6" width="18" height="12" rx="2"/>
        <circle cx="9" cy="11" r="2"/>
        <path d="M14 10h4M14 12h4"/>
      </svg>
      Adhésions
    </a>
    <?php if ($activeModule === 'adhesions'): ?>
    <div class="tu-sb-sub-nav">
      <a href="<?= h2($base . '/adhesions/index.php') ?>"
         class="tu-sb-item <?= _nav_active('adhesions-list', $activeItem, $activeModule, 'adhesions') ?>">
        Liste membres
      </a>
      <?php if ($isAdminPlus): ?>
      <a href="<?= h2($base . '/adhesions/statistiques.php') ?>"
         class="tu-sb-item <?= _nav_active('adhesions-stats', $activeItem, $activeModule, 'adhesions') ?>">
        Statistiques
      </a>
      <?php endif; ?>
    </div>
    <?php endif; ?>
    <?php endif; ?>

    <?php if ($can('subventions')): ?>
    <!-- SUBVENTIONS -->
    <a href="<?= h2($base . '/subventions/index.php') ?>"
       class="tu-sb-item <?= _mod_active('subventions', $activeModule) ?>"
       id="snav-subventions">
      <svg class="tu-sb-ico" viewBox="0 0 24 24">
        <rect x="4" y="7" width="16" height="13" rx="2"/>
        <path d="M8 7V5a2 2 0 0 1 2-2h4a2 2 0 0 1 2 2v2M4 13h16"/>
      </svg>
      Subventions
    </a>
    <?php if ($activeModule === 'subventions'): ?>
    <div class="tu-sb-sub-nav">
      <a href="<?= h2($base . '/subventions/index.php') ?>"
         class="tu-sb-item <?= _nav_active('subventions-list', $activeItem, $activeModule, 'subventions') ?>">
        Liste demandes
      </a>
    </div>
    <?php endif; ?>
    <?php endif; ?>

    <?php if ($can('donations')): ?>
    <!-- DONS (module autonome — extrait de planning, base unifiée) -->
    <a href="<?= h2($base . '/donations/index.php') ?>"
       class="tu-sb-item <?= _mod_active('donations', $activeModule) ?>"
       id="snav-donations">
      <svg class="tu-sb-ico" viewBox="0 0 24 24">
        <path d="M20 12v9H4v-9"/>
        <path d="M2 7h20v5H2z"/>
        <path d="M12 22V7"/>
        <path d="M12 7H7.5a2.5 2.5 0 0 1 0-5C11 2 12 7 12 7z"/>
        <path d="M12 7h4.5a2.5 2.5 0 0 0 0-5C13 2 12 7 12 7z"/>
      </svg>
      Dons
    </a>
    <?php endif; ?>

    <?php if ($can('prospection')): ?>
    <!-- PROSPECTION -->
    <?php
      // Catégories listées en dur (comme nav.config.php) pour éviter une requête
      // BDD à chaque chargement de page. Si une catégorie est ajoutée dans
      // prospection/schema.sql, ajoute la ligne correspondante ici aussi.
      $prospectionCategoriesNav = [
          'jouets_magasins_fr'              => 'Jouets — Magasins',
          'jouets_grandes_surfaces'         => 'Jouets — Grandes surfaces',
          'jouets_ludotheques_ecoles_ville' => 'Jouets — Ludothèques - écoles - ville',
          'epi'                             => 'EPI',
          'medic_ephad'                     => 'Médical — EHPAD',
          'medic_ssiad'                     => 'Médical — SSIAD',
          'medic_fr_materiel'               => 'Médical — Matériel médical - FR',
          'reeduc_salles_sport_muscu'       => 'Médical — Salles de sport - musculation',
          'filets_anti_drones'              => 'Filets anti-drones',
      ];
    ?>
    <a href="<?= h2($base . '/prospection/index.php') ?>"
       class="tu-sb-item <?= _mod_active('prospection', $activeModule) ?>"
       id="snav-prospection">
      <svg class="tu-sb-ico" viewBox="0 0 24 24">
        <path d="M21 8v13H3V8M1 3h22l-3 5H4l-3-5z"/>
        <path d="M10 12h4"/>
      </svg>
      Prospection
    </a>
    <?php if ($activeModule === 'prospection'): ?>
    <div class="tu-sb-sub-nav">
      <a href="<?= h2($base . '/prospection/index.php') ?>"
         class="tu-sb-item <?= _nav_active('prospection-toutes', $activeItem, $activeModule, 'prospection') ?>">
        Toutes les fiches
      </a>
      <?php foreach ($prospectionCategoriesNav as $pCode => $pLabel): ?>
      <a href="<?= h2($base . '/prospection/index.php?categorie=' . urlencode($pCode)) ?>"
         class="tu-sb-item <?= _nav_active('prospection-' . $pCode, $activeItem, $activeModule, 'prospection') ?>"
         style="font-size:12.5px;padding-left:34px;">
        <?= h2($pLabel) ?>
      </a>
      <?php endforeach; ?>
      <a href="<?= h2($base . '/prospection/import.php') ?>"
         class="tu-sb-item <?= _nav_active('prospection-import', $activeItem, $activeModule, 'prospection') ?>">
        Importer un CSV
      </a>
    </div>
    <?php endif; ?>
    <?php endif; ?>

    <?php if ($can('mailing')): ?>
    <!-- MAILING -->
    <a href="<?= h2($base . '/mailing/index.php') ?>"
       class="tu-sb-item <?= _mod_active('mailing', $activeModule) ?>"
       id="snav-mailing">
      <svg class="tu-sb-ico" viewBox="0 0 24 24">
        <rect x="3" y="5" width="18" height="14" rx="2"/>
        <path d="M3 7l9 6 9-6"/>
      </svg>
      Mailing
    </a>
    <?php if ($activeModule === 'mailing'): ?>
    <div class="tu-sb-sub-nav">
      <a href="<?= h2($base . '/mailing/compose.php') ?>"
         class="tu-sb-item <?= _nav_active('mailing-compose', $activeItem, $activeModule, 'mailing') ?>">
        Nouvelle newsletter
      </a>
      <a href="<?= h2($base . '/mailing/lists.php') ?>"
         class="tu-sb-item <?= _nav_active('mailing-lists', $activeItem, $activeModule, 'mailing') ?>">
        Listes de diffusion
      </a>
      <a href="<?= h2($base . '/mailing/index.php') ?>"
         class="tu-sb-item <?= _nav_active('mailing-history', $activeItem, $activeModule, 'mailing') ?>">
        Historique
      </a>
      <a href="<?= h2($base . '/mailing/automations.php') ?>"
         class="tu-sb-item <?= _nav_active('mailing-auto', $activeItem, $activeModule, 'mailing') ?>">
        Automatiques
      </a>
      <?php if (function_exists('is_super_admin') && is_super_admin()): ?>
      <a href="<?= h2($base . '/mailing/queue.php') ?>"
         class="tu-sb-item <?= _nav_active('mailing-queue', $activeItem, $activeModule, 'mailing') ?>">
        File d'envoi
      </a>
      <?php endif; ?>
    </div>
    <?php endif; ?>
    <?php endif; ?>

    <!-- DOCUMENTS -->
    <?php if ($can('documents')): ?>
    <a href="<?= h2($base . '/documents/index.php') ?>"
       class="tu-sb-item <?= _mod_active('documents', $activeModule) ?>"
       id="snav-documents">
      <svg class="tu-sb-ico" viewBox="0 0 24 24">
        <path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/>
        <polyline points="14 2 14 8 20 8"/>
        <line x1="9" y1="13" x2="15" y2="13"/>
        <line x1="9" y1="17" x2="13" y2="17"/>
      </svg>
      Documents
    </a>
    <?php if ($activeModule === 'documents'): ?>
    <div class="tu-sb-sub-nav">
      <a href="<?= h2($base . '/documents/index.php') ?>"
         class="tu-sb-item <?= _nav_active('documents-list', $activeItem, $activeModule, 'documents') ?>">
        Tous les documents
      </a>
      <?php if ($isAdminPlus): ?>
      <a href="<?= h2($base . '/documents/signatories.php') ?>"
         class="tu-sb-item <?= _nav_active('documents-signatories', $activeItem, $activeModule, 'documents') ?>">
        Signataires
      </a>
      <a href="<?= h2($base . '/documents/settings.php') ?>"
         class="tu-sb-item <?= _nav_active('documents-settings', $activeItem, $activeModule, 'documents') ?>">
        Entête / pied de page
      </a>
      <?php endif; ?>
    </div>
    <?php endif; ?>
    <?php endif; ?>

    <?php if ($can('reports')): ?>
    <!-- RAPPORTS -->
    <a href="<?= h2($base . '/reports/index.php') ?>"
       class="tu-sb-item <?= _mod_active('reports', $activeModule) ?>"
       id="snav-reports">
      <svg class="tu-sb-ico" viewBox="0 0 24 24">
        <path d="M3 3v18h18"/>
        <rect x="7" y="12" width="3" height="6" rx="0.5"/>
        <rect x="12" y="8" width="3" height="10" rx="0.5"/>
        <rect x="17" y="5" width="3" height="13" rx="0.5"/>
      </svg>
      Rapports
    </a>
    <?php if ($activeModule === 'reports'): ?>
    <div class="tu-sb-sub-nav">
      <a href="<?= h2($base . '/reports/index.php') ?>"
         class="tu-sb-item <?= _nav_active('reports-home', $activeItem, $activeModule, 'reports') ?>">
        Vue d'ensemble
      </a>
      <a href="<?= h2($base . '/reports/activity.php') ?>"
         class="tu-sb-item <?= _nav_active('reports-cra', $activeItem, $activeModule, 'reports') ?>">
        Compte-rendu d'activité
      </a>
      <a href="<?= h2($base . '/reports/volunteers.php') ?>"
         class="tu-sb-item <?= _nav_active('reports-vol', $activeItem, $activeModule, 'reports') ?>">
        Bilan bénévoles
      </a>
      <a href="<?= h2($base . '/reports/donations.php') ?>"
         class="tu-sb-item <?= _nav_active('reports-don', $activeItem, $activeModule, 'reports') ?>">
        Bilan dons
      </a>
    </div>
    <?php endif; ?>
    <?php endif; ?>

    <?php if ($isAdmin): ?>
    <div class="tu-sb-div"></div>
    <span class="tu-sb-sec">Administration</span>

    <!-- UTILISATEURS -->
    <a href="<?= h2($base . '/admin/users.php') ?>"
       class="tu-sb-item <?= _mod_active('users', $activeModule) ?>"
       id="snav-users">
      <svg class="tu-sb-ico" viewBox="0 0 24 24">
        <path d="M17 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"/>
        <circle cx="9" cy="7" r="4"/>
        <path d="M23 21v-2a4 4 0 0 0-3-3.87M16 3.13a4 4 0 0 1 0 7.75"/>
      </svg>
      Utilisateurs
    </a>

    <?php if ($isAdminPlus): ?>
    <!-- ASSOCIATION -->
    <a href="<?= h2($base . '/admin/organisation.php') ?>"
       class="tu-sb-item <?= _mod_active('organisation', $activeModule) ?>"
       id="snav-organisation">
      <svg class="tu-sb-ico" viewBox="0 0 24 24">
        <path d="M3 21h18M5 21V8l7-5 7 5v13"/>
        <path d="M9 21v-6h6v6M9 11h.01M15 11h.01"/>
      </svg>
      Association
    </a>
    <?php endif; ?>

    <?php if ($isSuperAdmin): ?>
    <!-- JOURNAL D'AUDIT -->
    <a href="<?= h2($base . '/admin/audit_log.php') ?>"
       class="tu-sb-item <?= _mod_active('audit', $activeModule) ?>"
       id="snav-audit">
      <svg class="tu-sb-ico" viewBox="0 0 24 24">
        <path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/>
        <polyline points="14 2 14 8 20 8"/>
        <line x1="16" y1="13" x2="8" y2="13"/>
        <line x1="16" y1="17" x2="8" y2="17"/>
      </svg>
      Journal d'audit
    </a>
    <?php endif; ?>

    <?php if ($isSuperAdmin): ?>
    <!-- ALERTES DE CONNEXION -->
    <a href="<?= h2($base . '/admin/login_alerts.php') ?>"
       class="tu-sb-item <?= _mod_active('login-alerts', $activeModule) ?>"
       id="snav-login-alerts">
      <svg class="tu-sb-ico" viewBox="0 0 24 24">
        <path d="M18 8a6 6 0 0 0-12 0c0 7-3 9-3 9h18s-3-2-3-9"/>
        <path d="M13.73 21a2 2 0 0 1-3.46 0"/>
      </svg>
      Alertes de connexion
    </a>
    <?php endif; ?>

    <?php if ($isSuperAdmin): ?>
    <!-- MIGRATIONS SQL -->
    <a href="<?= h2($base . '/admin/migrations.php') ?>"
       class="tu-sb-item <?= _mod_active('migrations', $activeModule) ?>"
       id="snav-migrations">
      <svg class="tu-sb-ico" viewBox="0 0 24 24">
        <ellipse cx="12" cy="5" rx="9" ry="3"/>
        <path d="M21 12c0 1.66-4 3-9 3s-9-1.34-9-3"/>
        <path d="M3 5v14c0 1.66 4 3 9 3s9-1.34 9-3V5"/>
      </svg>
      Migrations SQL
    </a>
    <?php endif; ?>

    <?php if ($can('site_backoffice') && SITE_BACKOFFICE_URL !== ''): ?>
    <!-- BACKOFFICE DU SITE INTERNET (nouvel onglet) -->
    <a href="<?= h2(SITE_BACKOFFICE_URL) ?>" target="_blank" rel="noopener"
       class="tu-sb-item"
       id="snav-site-backoffice">
      <svg class="tu-sb-ico" viewBox="0 0 24 24">
        <circle cx="12" cy="12" r="9"/>
        <path d="M3 12h18M12 3a14 14 0 0 1 0 18M12 3a14 14 0 0 0 0 18"/>
      </svg>
      Backoffice du site
    </a>
    <?php endif; ?>

    <?php endif; ?>

    <?php if ($isAdmin): ?>
    <!-- AIDE -->
    <div class="tu-sb-div"></div>
    <a href="<?= h2($base . '/help/index.php') ?>"
       class="tu-sb-item <?= _mod_active('aide', $activeModule) ?>"
       id="snav-aide">
      <svg class="tu-sb-ico" viewBox="0 0 24 24">
        <circle cx="12" cy="12" r="10"/>
        <path d="M9.09 9a3 3 0 0 1 5.83 1c0 2-3 3-3 3"/>
        <line x1="12" y1="17" x2="12.01" y2="17"/>
      </svg>
      Aide
    </a>
    <?php endif; ?>

  </nav>

  <div class="tu-sb-foot">
    <div class="tu-role-row">
      <div class="tu-role-dot <?= h2($roleDotClass) ?>"></div>
      <span class="tu-role-lbl">
        <?php if ($displayName): ?>
          <?= h2($displayName) ?>
          <span style="opacity:.6;font-weight:400;">· <?= h2($roleLabel) ?></span>
        <?php else: ?>
          <?= h2($roleLabel) ?>
        <?php endif; ?>
      </span>
      <?php if ($isAdmin): ?>
        <a href="<?= h2($logoutUrl) ?>" class="tu-logout-btn">Déco</a>
      <?php else: ?>
        <a href="<?= h2($loginUrl) ?>" class="tu-logout-btn" style="color:rgba(255,255,255,.5);">Connexion</a>
      <?php endif; ?>
    </div>
  </div>

</aside>

<!-- Hamburger : APRÈS l'aside (pas d'ancêtre avec transform) -->
<button class="tu-hamburger" id="tu-hamburger" onclick="tuSidebarOpen()" aria-label="Ouvrir le menu" type="button">
  <span></span><span></span><span></span>
</button>

<!-- Overlay -->
<div class="tu-overlay" id="tu-overlay" onclick="tuSidebarClose()"></div>

<script>
(function() {
  var sidebar   = document.getElementById('tu-sidebar');
  var overlay   = document.getElementById('tu-overlay');

  var closeBtn = document.createElement('button');
  closeBtn.className = 'tu-sb-close';
  closeBtn.setAttribute('aria-label', 'Fermer le menu');
  closeBtn.setAttribute('type', 'button');
  closeBtn.innerHTML = '<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><path d="M18 6 6 18M6 6l12 12"/></svg>';
  closeBtn.onclick = function() { tuSidebarClose(); };
  document.body.appendChild(closeBtn);

  window.tuSidebarOpen = function() {
    sidebar.classList.add('tu-open');
    overlay.classList.add('tu-open');
    document.body.classList.add('tu-sb-open');
  };
  window.tuSidebarClose = function() {
    sidebar.classList.remove('tu-open');
    overlay.classList.remove('tu-open');
    document.body.classList.remove('tu-sb-open');
  };

  document.addEventListener('keydown', function(e) {
    if (e.key === 'Escape') tuSidebarClose();
  });

  sidebar.querySelectorAll('a').forEach(function(link) {
    link.addEventListener('click', function() {
      if (window.innerWidth <= 900) tuSidebarClose();
    });
  });
})();
</script>
<?php suite_nav_scripts($base); ?>
<?php
    // Centre d'aide : bouton « ? » + panneau latéral (admins connectés, hors page Aide)
    require_once __DIR__ . '/help.php';
    help_widget($activeModule);
} // end suite_nav_render

} // end if !function_exists

// Alias rétrocompatibilité
if (!function_exists('suite_nav_v2_render')) {
    function suite_nav_v2_render(string $activeModule = '', string $activeItem = ''): void {
        suite_nav_render($activeModule, $activeItem);
    }
}
