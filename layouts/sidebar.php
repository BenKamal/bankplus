<?php
/**
 * layouts/sidebar.php — Navigation latérale + Topbar BankPlus v2.2
 *
 * Corrections v2.2 :
 *  - Entrée "Mon équipe" ajoutée au menu admin (super_admin only)
 *  - $adminRole lu depuis $_SESSION['admin_role'] pour afficher le bon badge
 *  - Chemin logout corrigé selon isAdminFolder
 *  - Titre "equipe" ajouté dans $pageTitles
 *  - Notifications admin (transferts en attente) dans la topbar
 */

if (empty($_SESSION['auth']) || $_SESSION['auth'] !== true) {
    $self      = $_SERVER['PHP_SELF'] ?? '';
    $loginPath = (strpos($self, '/admin/') !== false) ? '../login.php' : 'login.php';
    header('Location: ' . $loginPath);
    exit;
}

// ── Données session ───────────────────────────────────────────
$isAdmin = ($_SESSION['role'] ?? '') === 'admin';
$nom     = $isAdmin ? ($_SESSION['admin_nom']    ?? '') : ($_SESSION['user_nom']    ?? '');
$prenom  = $isAdmin ? ($_SESSION['admin_prenom'] ?? '') : ($_SESSION['user_prenom'] ?? '');
$email   = $isAdmin ? ($_SESSION['admin_email']  ?? '') : ($_SESSION['user_email']  ?? '');

// Rôle affiché : pour les admins on lit admin_role (super_admin, admin, agent, auditeur)
$adminRoleCode = $_SESSION['admin_role'] ?? 'admin';
$roleLabel     = $isAdmin
    ? ucfirst(str_replace('_', ' ', $adminRoleCode))
    : ucfirst($_SESSION['type_compte'] ?? 'Standard');

$initiales     = ($prenom || $nom) ? strtoupper(substr($prenom,0,1).substr($nom,0,1)) : '??';
$currentPage   = $currentPage ?? 'dashboard';
$self          = $_SERVER['PHP_SELF'] ?? '';
$isAdminFolder = (strpos($self, '/admin/') !== false);

// ── Notifications ─────────────────────────────────────────────
$nbNotifs = 0;
$uid      = null;

if (!$isAdmin && isset($pdo) && $pdo instanceof PDO) {
    // Notifications utilisateur
    try {
        $uid = (int)($_SESSION['user_id'] ?? 0);
        if ($uid > 0) {
            $s = $pdo->prepare(
                "SELECT COUNT(*) FROM notifications
                 WHERE user_id=? AND lu=0 AND deleted_at IS NULL"
            );
            $s->execute([$uid]);
            $nbNotifs = (int)$s->fetchColumn();
        }
    } catch (Exception $e) { $nbNotifs = 0; }
} elseif ($isAdmin && isset($pdo) && $pdo instanceof PDO) {
    // Notif admin : transferts en attente de code
    try {
        $s = $pdo->prepare(
            "SELECT COUNT(*) FROM transferts_en_cours
             WHERE statut='en_attente_code' AND deleted_at IS NULL"
        );
        $s->execute();
        $nbNotifs = (int)$s->fetchColumn();
    } catch (Exception $e) { $nbNotifs = 0; }
}

// ── Menu utilisateur ──────────────────────────────────────────
$menuUser = [
    ['id'=>'dashboard',    'icon'=>'fa-gauge-high',           'label'=>'Tableau de bord',  'href'=>'dashboard_user.php'],
    ['id'=>'wallet',       'icon'=>'fa-wallet',               'label'=>'Mon Wallet',        'href'=>'wallet.php'],
    ['id'=>'transfert',    'icon'=>'fa-paper-plane',          'label'=>'Nouveau transfert', 'href'=>'transfert.php'],
    ['id'=>'transactions', 'icon'=>'fa-clock-rotate-left',    'label'=>'Historique',        'href'=>'historique.php'],
    ['id'=>'devises',      'icon'=>'fa-coins',                'label'=>'Devises',           'href'=>'devises.php'],
    ['id'=>'profil',       'icon'=>'fa-circle-user',          'label'=>'Mon profil',        'href'=>'profil.php'],
    ['id'=>'support',      'icon'=>'fa-headset',              'label'=>'Support',           'href'=>'support.php'],
];

// ── Menu admin (commun à tous les rôles admin) ────────────────
$menuAdmin = [
    ['id'=>'dashboard',    'icon'=>'fa-gauge-high',            'label'=>'Tableau de bord',  'href'=>'dashboard.php'],
    ['id'=>'utilisateurs', 'icon'=>'fa-users',                 'label'=>'Utilisateurs',      'href'=>'utilisateurs.php'],
    ['id'=>'transactions', 'icon'=>'fa-arrow-right-arrow-left','label'=>'Transactions',      'href'=>'transactions.php'],
    ['id'=>'transferts',   'icon'=>'fa-clock-rotate-left',     'label'=>'Transferts',        'href'=>'transferts.php'],
    ['id'=>'credits',      'icon'=>'fa-hand-holding-dollar',   'label'=>'Créditer',          'href'=>'credits.php'],
    ['id'=>'devises',      'icon'=>'fa-coins',                 'label'=>'Devises',           'href'=>'devises.php'],
    ['id'=>'codes',        'icon'=>'fa-key',                   'label'=>'Codes validation',  'href'=>'codes.php'],
    ['id'=>'rapports',     'icon'=>'fa-chart-bar',             'label'=>'Rapports',          'href'=>'rapports.php'],
    ['id'=>'parametres',   'icon'=>'fa-sliders',               'label'=>'Paramètres',        'href'=>'parametres.php'],
];

// Ajouter "Mon équipe" uniquement pour super_admin
if ($isAdmin && $adminRoleCode === 'super_admin') {
    $menuAdmin[] = ['id'=>'equipe','icon'=>'fa-users-gear','label'=>'Mon équipe','href'=>'gestion_equipe.php'];
}

$menu       = $isAdmin ? $menuAdmin : $menuUser;
$logoutHref = $isAdminFolder ? '../logout.php' : 'logout.php';

// ── Titres de pages ───────────────────────────────────────────
$pageTitles = [
    'dashboard'    => ['Tableau de bord',    "Vue d'ensemble de la plateforme"],
    'utilisateurs' => ['Utilisateurs',       'Gestion des comptes clients'],
    'transactions' => ['Transactions',       'Historique de toutes les opérations'],
    'transferts'   => ['Transferts',         'Gestion des transferts par paliers'],
    'credits'      => ['Créditer',           'Créditer un wallet utilisateur'],
    'devises'      => ['Devises',            'Taux et conversions de devises'],
    'codes'        => ['Codes validation',   'Générer les codes de déblocage'],
    'rapports'     => ['Rapports',           'Statistiques et analyses'],
    'parametres'   => ['Paramètres',         'Configuration de la plateforme'],
    'equipe'       => ["Mon équipe",         'Gestion des membres et des rôles'],
    'wallet'       => ['Mon Wallet',         'Solde et détails de votre portefeuille'],
    'transfert'    => ['Nouveau transfert',  'Envoyer des fonds en toute sécurité'],
    'historique'   => ['Historique',         'Toutes vos opérations'],
    'profil'       => ['Mon profil',         'Informations et paramètres du compte'],
    'securite'     => ['Sécurité',           'Mot de passe et protection du compte'],
    'support'      => ['Support',            'Assistance et contact'],
];
$pageTitle = $pageTitles[$currentPage] ?? ['BankPlus', ''];

date_default_timezone_set('Africa/Porto-Novo');

// ── Couleurs de rôle admin (Uniformisé : Thème Vert) ──────────────
$roleDisplay = [
    'super_admin' => ['#10B981', 'fa-crown', 'Super Admin'],      // Vert Émeraude (Principal)
    'admin'       => ['#0EA5E9', 'fa-user-shield', 'Administrateur'], // Cyan/Bleu
    'agent'       => ['#14B8A6', 'fa-user-tie', 'Agent'],            // Teal/Menthe
    'auditeur'    => ['#A855F7', 'fa-glasses', 'Auditeur'],          // Violet (Accent)
];

// Fallback sur le Cyan en cas de rôle inconnu
[$rColor, $rIcon, $rLabel] = $roleDisplay[$adminRoleCode] ?? ['#0EA5E9', 'fa-user-shield', 'Admin'];

?>

<!-- SIDEBAR ─────────────────────────────────────────────────── -->
<aside class="sidebar" id="sidebar">

  <!-- Logo -->
  <div class="sb-logo">
    <div class="sb-brand-icon"><i class="fa-solid fa-landmark-dome"></i></div>
    <span class="sb-brand-name">Bank<span>Plus</span></span>
    <button class="sb-close d-lg-none" id="sidebarClose" aria-label="Fermer">
      <i class="fa-solid fa-xmark"></i>
    </button>
  </div>

  <!-- Profil mini -->
  <div class="sb-profile">
    <div class="sb-avatar"
         style="<?= $isAdmin ? "background:linear-gradient(135deg,{$rColor}cc,{$rColor})" : '' ?>">
      <?= htmlspecialchars($initiales) ?>
    </div>
    <div class="sb-profile-info">
      <div class="sb-name"><?= htmlspecialchars(trim("$prenom $nom")) ?></div>
      <div class="sb-role">
        <?php if ($isAdmin): ?>
          <span class="sb-badge-admin"
                style="background:<?= $rColor ?>1a;color:<?= $rColor ?>;border-color:<?= $rColor ?>44">
            <i class="fa-solid <?= $rIcon ?>"></i> <?= htmlspecialchars($rLabel) ?>
          </span>
        <?php else: ?>
          <span class="sb-badge-user"><?= htmlspecialchars($roleLabel) ?></span>
        <?php endif; ?>
      </div>
    </div>
  </div>

  <div class="sb-divider"></div>

  <!-- Navigation -->
  <nav class="sb-nav">
    <div class="sb-section-label">Navigation</div>
    <ul class="sb-menu">
      <?php foreach ($menu as $item): ?>
      <li class="sb-item <?= $currentPage === $item['id'] ? 'active' : '' ?>">
        <a href="<?= htmlspecialchars($item['href']) ?>" class="sb-link">
          <span class="sb-icon"><i class="fa-solid <?= $item['icon'] ?>"></i></span>
          <span class="sb-label"><?= htmlspecialchars($item['label']) ?></span>
          <?php if ($item['id'] === 'transferts' && $isAdmin && $nbNotifs > 0): ?>
            <span class="sb-notif-dot"><?= $nbNotifs > 9 ? '9+' : $nbNotifs ?></span>
          <?php endif; ?>
          <?php if ($item['id'] === 'transactions' && !$isAdmin && $nbNotifs > 0): ?>
            <span class="sb-notif-dot"><?= $nbNotifs > 9 ? '9+' : $nbNotifs ?></span>
          <?php endif; ?>
          <?php if ($currentPage === $item['id']): ?>
            <span class="sb-active-bar"></span>
          <?php endif; ?>
        </a>
      </li>
      <?php endforeach; ?>
    </ul>
  </nav>

  <!-- Footer -->
  <div class="sb-footer">
    <div class="sb-divider"></div>
    <a href="<?= $logoutHref ?>" class="sb-logout">
      <span class="sb-icon"><i class="fa-solid fa-right-from-bracket"></i></span>
      <span class="sb-label">Déconnexion</span>
    </a>
    <div class="sb-version">BankPlus v2.2 · <?= date('Y') ?></div>
  </div>
</aside>

<!-- Overlay mobile -->
<div class="sb-overlay" id="sbOverlay"></div>

<!-- TOPBAR ──────────────────────────────────────────────────── -->
<header class="topbar" id="topbar">
  <div class="tb-left">
    <button class="tb-toggle d-lg-none" id="sidebarToggle" aria-label="Menu">
      <i class="fa-solid fa-bars"></i>
    </button>
    <div class="tb-page-title">
      <h1 class="tb-title"><?= htmlspecialchars($pageTitle[0]) ?></h1>
      <?php if ($pageTitle[1]): ?>
        <p class="tb-subtitle"><?= htmlspecialchars($pageTitle[1]) ?></p>
      <?php endif; ?>
    </div>
    <div class="tb-date d-none d-lg-flex">
      <i class="fa-regular fa-clock"></i>
      <span><?= date('d/m/Y H:i') ?></span>
    </div>
  </div>

  <div class="tb-right">

    <!-- Barre de recherche avec bouton -->
    <form class="tb-search d-none d-md-flex" id="tbSearchForm"
          action="recherche.php" method="GET" role="search">
      <i class="fa-solid fa-magnifying-glass tb-search-ico"></i>
      <input type="text" name="q" id="tbSearchInput"
             placeholder="Rechercher… (Ctrl+K)"
             class="tb-search-input" autocomplete="off">
      <button type="submit" class="tb-search-btn" aria-label="Rechercher">
        <i class="fa-solid fa-arrow-right"></i>
      </button>
    </form>

    <!-- Notifications -->
    <div class="tb-notif-wrap">
      <button class="tb-icon-btn" id="notifBtn" aria-label="Notifications">
        <i class="fa-regular fa-bell"></i>
        <?php if ($nbNotifs > 0): ?>
          <span class="tb-notif-badge"><?= $nbNotifs > 9 ? '9+' : $nbNotifs ?></span>
        <?php endif; ?>
      </button>
      <div class="tb-dropdown" id="notifDropdown">
        <div class="tb-dropdown-header">
          <span>Notifications</span>
          <?php if ($nbNotifs > 0): ?>
            <a href="<?= $isAdmin ? 'transferts.php' : 'notifications.php' ?>"
               class="tb-dropdown-link">Voir tout</a>
          <?php endif; ?>
        </div>
        <div class="tb-dropdown-body">
          <?php if ($nbNotifs === 0): ?>
            <div class="tb-empty-notif">
              <i class="fa-regular fa-bell-slash"></i>
              <span>Aucune nouvelle notification</span>
            </div>
          <?php elseif ($isAdmin && $nbNotifs > 0): ?>
            <div class="tb-notif-item" style="cursor:default">
              <div class="tb-notif-icon-wrap" style="background:var(--orange-dim);color:var(--orange)">
                <i class="fa-solid fa-key"></i>
              </div>
              <div class="tb-notif-content">
                <div class="tb-notif-title">
                  <?= $nbNotifs ?> transfert<?= $nbNotifs > 1 ? 's' : '' ?> en attente de code
                </div>
                <div class="tb-notif-time">Code de validation requis</div>
              </div>
            </div>
          <?php elseif (!$isAdmin && isset($pdo) && isset($uid) && $uid): ?>
            <?php
            try {
                $sn = $pdo->prepare(
                    "SELECT * FROM notifications
                     WHERE user_id=? AND lu=0 AND deleted_at IS NULL
                     ORDER BY created_at DESC LIMIT 5"
                );
                $sn->execute([$uid]);
                while ($notif = $sn->fetch()):
                    $notifIcon = (strpos($notif['type'],'recue')!==false || $notif['type']==='credit_admin')
                                 ? 'fa-arrow-down' : 'fa-arrow-up';
            ?>
            <div class="tb-notif-item">
              <div class="tb-notif-icon-wrap">
                <i class="fa-solid <?= $notifIcon ?>"></i>
              </div>
              <div class="tb-notif-content">
                <div class="tb-notif-title"><?= htmlspecialchars($notif['titre']) ?></div>
                <div class="tb-notif-time"><?= date('d/m/Y H:i', strtotime($notif['created_at'])) ?></div>
              </div>
            </div>
            <?php endwhile;
            } catch (Exception $e) {} ?>
          <?php endif; ?>
        </div>
      </div>
    </div>

    <!-- Utilisateur -->
    <div class="tb-user-wrap">
      <button class="tb-user-btn" id="userBtn" aria-label="Menu compte">
        <div class="tb-user-avatar"
             style="<?= $isAdmin ? "background:linear-gradient(135deg,{$rColor}cc,{$rColor})" : '' ?>">
          <?= htmlspecialchars($initiales) ?>
        </div>
        <div class="tb-user-info d-none d-md-block">
          <div class="tb-user-name"><?= htmlspecialchars($prenom) ?></div>
          <div class="tb-user-role"><?= htmlspecialchars($isAdmin ? $rLabel : $roleLabel) ?></div>
        </div>
        <i class="fa-solid fa-chevron-down tb-chevron d-none d-md-block"></i>
      </button>
      <div class="tb-dropdown" id="userDropdown">
        <div class="tb-dropdown-header">
          <strong><?= htmlspecialchars(trim("$prenom $nom")) ?></strong>
          <small><?= htmlspecialchars($email) ?></small>
        </div>
        <div class="tb-dropdown-body">
          <a href="profil.php" class="tb-dd-item">
            <i class="fa-regular fa-circle-user"></i> Mon profil
          </a>
          <a href="securite.php" class="tb-dd-item">
            <i class="fa-solid fa-shield-halved"></i> Sécurité
          </a>
          <?php if ($isAdmin): ?>
          <a href="parametres.php" class="tb-dd-item">
            <i class="fa-solid fa-sliders"></i> Paramètres
          </a>
          <?php if ($adminRoleCode === 'super_admin'): ?>
          <a href="gestion_equipe.php" class="tb-dd-item">
            <i class="fa-solid fa-users-gear"></i> Mon équipe
          </a>
          <?php endif; ?>
          <?php endif; ?>
          <div class="tb-dd-divider"></div>
          <a href="<?= $logoutHref ?>" class="tb-dd-item tb-dd-logout">
            <i class="fa-solid fa-right-from-bracket"></i> Déconnexion
          </a>
        </div>
      </div>
    </div>
  </div>
</header>

<style>
.tb-date{display:flex;align-items:center;gap:7px;font-size:12px;color:var(--muted);
  padding:6px 12px;background:rgba(255,255,255,.03);border:1px solid var(--border);
  border-radius:8px;white-space:nowrap;flex-shrink:0}
.tb-date i{font-size:11px}
/* Barre recherche avec bouton */
.tb-search{overflow:hidden;padding:0;border-radius:9px}
.tb-search-ico{padding:0 10px 0 14px;color:var(--muted);font-size:13px;flex-shrink:0;pointer-events:none}
.tb-search-input{padding:9px 0;flex:1;background:none;border:none;outline:none;
  color:var(--text);font-family:var(--font-body);font-size:13px;min-width:0}
.tb-search-input::placeholder{color:var(--muted)}
.tb-search-btn{display:flex;align-items:center;justify-content:center;
  width:36px;height:36px;background:var(--orange);color:var(--bg);border:none;
  border-radius:0 8px 8px 0;cursor:pointer;transition:all var(--t);flex-shrink:0;font-size:13px}
.tb-search-btn:hover{background:var(--orange-lt)}
.tb-search:focus-within{border-color:var(--border-o)}
.tb-search:focus-within .tb-search-ico{color:var(--orange)}
</style>

<script>
(function(){
  'use strict';
  const sidebar   = document.getElementById('sidebar');
  const overlay   = document.getElementById('sbOverlay');
  const toggleBtn = document.getElementById('sidebarToggle');
  const closeBtn  = document.getElementById('sidebarClose');

  const openSb  = () => { sidebar?.classList.add('open');    overlay?.classList.add('show'); };
  const closeSb = () => { sidebar?.classList.remove('open'); overlay?.classList.remove('show'); };

  toggleBtn?.addEventListener('click', openSb);
  closeBtn?.addEventListener('click',  closeSb);
  overlay?.addEventListener('click',   closeSb);

  document.querySelectorAll('.sb-link').forEach(l =>
    l.addEventListener('click', () => { if (window.innerWidth < 992) closeSb(); })
  );

  function setupDrop(btnId, dropId) {
    const btn  = document.getElementById(btnId);
    const drop = document.getElementById(dropId);
    if (!btn || !drop) return;
    btn.addEventListener('click', e => {
      e.stopPropagation();
      const open = drop.classList.contains('show');
      document.querySelectorAll('.tb-dropdown').forEach(d => d.classList.remove('show'));
      if (!open) drop.classList.add('show');
    });
  }
  setupDrop('notifBtn', 'notifDropdown');
  setupDrop('userBtn',  'userDropdown');
  document.addEventListener('click', () =>
    document.querySelectorAll('.tb-dropdown').forEach(d => d.classList.remove('show'))
  );

  // Raccourci Ctrl+K
  document.addEventListener('keydown', e => {
    if ((e.ctrlKey || e.metaKey) && e.key === 'k') {
      e.preventDefault();
      document.getElementById('tbSearchInput')?.focus();
    }
  });
})();
</script>