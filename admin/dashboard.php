<?php
/**
 * admin/dashboard.php — Tableau de bord Administrateur BankPlus v2.2
 *
 * Corrections v2.2 :
 *  - Lecture de $_SESSION['admin_role'] pour afficher le rôle exact
 *  - Salutation personnalisée avec le prénom
 *  - Lien "Gérer l'équipe" affiché si super_admin
 *  - Suppression topbar inline (générée par sidebar.php)
 *  - session_regenerate_id() supprimé (uniquement au login)
 *  - $currentPage défini AVANT require sidebar
 */
declare(strict_types=1);
ini_set('session.cookie_httponly', '1');
ini_set('session.cookie_samesite', 'Strict');
session_start();

if (empty($_SESSION['auth']) || $_SESSION['auth'] !== true || ($_SESSION['role'] ?? '') !== 'admin') {
    header('Location: ../login.php'); exit;
}

require_once __DIR__ . '/../config/connect_db.php';

// ── $currentPage AVANT le require sidebar ────────────────────
$currentPage   = 'dashboard';
$adminPrenom   = $_SESSION['admin_prenom'] ?? 'Admin';
$adminNom      = $_SESSION['admin_nom']    ?? '';
$adminRole     = $_SESSION['admin_role']   ?? 'admin';
$isSuperAdmin  = $adminRole === 'super_admin';
$heure         = (int)date('H');
$salut         = $heure < 12 ? 'Bonjour' : ($heure < 18 ? 'Bon après-midi' : 'Bonsoir');

// ── KPIs plateforme ───────────────────────────────────────────
$kpi = $pdo->query("
    SELECT
        COUNT(DISTINCT u.id)                                                    AS total_users,
        SUM(u.statut = 'actif')                                                 AS users_actifs,
        SUM(u.statut = 'en_attente')                                            AS users_attente,
        COUNT(DISTINCT w.id)                                                    AS total_wallets,
        COALESCE(SUM(DISTINCT w.solde), 0)                                      AS volume_total,
        COUNT(DISTINCT t.id)                                                    AS total_tx,
        SUM(DATE(t.created_at) = CURDATE())                                     AS tx_today,
        COALESCE(SUM(CASE WHEN t.statut='validee' THEN t.montant ELSE 0 END),0) AS volume_tx,
        (SELECT COUNT(*) FROM transferts_en_cours
         WHERE statut='en_attente_code' AND deleted_at IS NULL)                 AS transferts_attente,
        SUM(u.kyc_verifie = 0 AND u.statut = 'actif')                          AS kyc_attente
    FROM utilisateurs u
    LEFT JOIN wallets w ON w.user_id = u.id AND w.deleted_at IS NULL
    LEFT JOIN transactions t ON (t.wallet_source_id = w.id OR t.wallet_destination_id = w.id)
                              AND t.deleted_at IS NULL
    WHERE u.deleted_at IS NULL
")->fetch(PDO::FETCH_ASSOC) ?: [];

// ── Transactions récentes ─────────────────────────────────────
$txRecentes = $pdo->query("
    SELECT t.*,
           u_src.nom AS nom_src, u_src.prenom AS prenom_src,
           u_dst.nom AS nom_dst, u_dst.prenom AS prenom_dst,
           w_src.numero_compte AS num_src,
           w_dst.numero_compte AS num_dst
    FROM transactions t
    LEFT JOIN wallets w_src ON w_src.id = t.wallet_source_id
    LEFT JOIN wallets w_dst ON w_dst.id = t.wallet_destination_id
    LEFT JOIN utilisateurs u_src ON u_src.id = w_src.user_id
    LEFT JOIN utilisateurs u_dst ON u_dst.id = w_dst.user_id
    WHERE t.deleted_at IS NULL
    ORDER BY t.created_at DESC LIMIT 10
")->fetchAll(PDO::FETCH_ASSOC) ?: [];

// ── KYC à valider ─────────────────────────────────────────────
$usersKyc = $pdo->query("
    SELECT id, nom, prenom, email, telephone, type_compte, pays, created_at
    FROM utilisateurs
    WHERE kyc_verifie=0 AND statut='actif' AND deleted_at IS NULL
    ORDER BY created_at DESC LIMIT 5
")->fetchAll(PDO::FETCH_ASSOC) ?: [];

// ── Transferts en attente ──────────────────────────────────────
$transfertsAtt = $pdo->query("
    SELECT t.reference, t.palier_actuel, t.montant_total,
           t.devise_source, t.code_expire_le, t.created_at,
           u_src.nom AS nom_src, u_src.prenom AS prenom_src,
           u_dst.nom AS nom_dst, u_dst.prenom AS prenom_dst
    FROM transferts_en_cours t
    JOIN wallets w_src ON w_src.id = t.wallet_source_id
    JOIN wallets w_dst ON w_dst.id = t.wallet_destination_id
    JOIN utilisateurs u_src ON u_src.id = w_src.user_id
    JOIN utilisateurs u_dst ON u_dst.id = w_dst.user_id
    WHERE t.statut='en_attente_code' AND t.deleted_at IS NULL
    ORDER BY t.created_at DESC LIMIT 5
")->fetchAll(PDO::FETCH_ASSOC) ?: [];

// ── Graphique 6 mois ──────────────────────────────────────────
$graphData = $pdo->query("
    SELECT DATE_FORMAT(created_at,'%Y-%m') AS mois,
           COUNT(*) AS nb_tx,
           SUM(CASE WHEN statut='validee' THEN montant ELSE 0 END) AS volume
    FROM transactions
    WHERE created_at >= DATE_SUB(NOW(), INTERVAL 6 MONTH)
      AND deleted_at IS NULL
    GROUP BY mois ORDER BY mois ASC
")->fetchAll(PDO::FETCH_ASSOC) ?: [];

// ── Répartition comptes ────────────────────────────────────────
$repartition = $pdo->query("
    SELECT type_compte, COUNT(*) AS nb
    FROM utilisateurs
    WHERE deleted_at IS NULL AND statut='actif'
    GROUP BY type_compte
")->fetchAll(PDO::FETCH_ASSOC) ?: [];

// ── Membres de l'équipe (super_admin seulement) ───────────────
$equipeStats = [];
if ($isSuperAdmin) {
    $equipeStats = $pdo->query("
        SELECT
            COUNT(*) AS total,
            SUM(statut='actif') AS actifs,
            SUM(statut='suspendu') AS suspendus
        FROM administrateurs WHERE deleted_at IS NULL
    ")->fetch(PDO::FETCH_ASSOC) ?: [];
}

// ── Helpers ───────────────────────────────────────────────────
function fmt($n, string $sym = ''): string {
    return number_format((float)$n, 0, ',', ' ') . ($sym ? " $sym" : '');
}
function statusBadge(string $s): string {
    $map = [
        'validee'    => ['st-ok',   'Validée'],
        'en_attente' => ['st-wait', 'En attente'],
        'echouee'    => ['st-fail', 'Échouée'],
        'annulee'    => ['st-fail', 'Annulée'],
        'en_cours'   => ['st-wait', 'En cours'],
        'remboursee' => ['st-info', 'Remboursée'],
    ];
    [$c,$l] = $map[$s] ?? ['st-wait', ucfirst($s)];
    return '<span class="st-badge '.$c.'">'.htmlspecialchars($l).'</span>';
}
?>
<!DOCTYPE html>
<html lang="fr">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width,initial-scale=1.0">
<title>BankPlus Admin — Tableau de bord</title>
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/bootstrap/5.3.3/css/bootstrap.min.css">
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.2/css/all.min.css">
<link href="https://fonts.googleapis.com/css2?family=Syne:wght@400;600;700;800&family=DM+Sans:wght@300;400;500;600&display=swap" rel="stylesheet">
<link rel="stylesheet" href="../layouts/style.css">
<style>
/* ── KPI Row (5 colonnes) ──────────────────────────────────── */
.kpi-row{display:grid;grid-template-columns:repeat(5,1fr);gap:16px;margin-bottom:24px}
@media(max-width:1399px){.kpi-row{grid-template-columns:repeat(3,1fr)}}
@media(max-width:767px) {.kpi-row{grid-template-columns:1fr 1fr}}
@media(max-width:480px) {.kpi-row{grid-template-columns:1fr}}

.kpi-adm{background:var(--bg2);border:1px solid var(--border);border-radius:var(--radius);
  padding:20px 18px;position:relative;overflow:hidden;transition:all var(--t)}
.kpi-adm::after{content:'';position:absolute;top:0;left:0;right:0;height:2px;
  border-radius:2px 2px 0 0;background:var(--accent,var(--orange));opacity:.55}
.kpi-adm:hover{border-color:var(--border2);transform:translateY(-2px);box-shadow:var(--shadow)}
.kpi-adm.kc-teal  {--accent:var(--teal)}
.kpi-adm.kc-green {--accent:var(--success)}
.kpi-adm.kc-purple{--accent:var(--purple)}
.kpi-adm.kc-red   {--accent:var(--danger)}

.kpi-hd{display:flex;justify-content:space-between;align-items:flex-start;margin-bottom:12px}
.kpi-lbl{font-size:11px;font-weight:600;text-transform:uppercase;letter-spacing:.09em;color:var(--muted)}
.kpi-ico{width:38px;height:38px;border-radius:10px;display:flex;align-items:center;
  justify-content:center;font-size:16px;flex-shrink:0}
.ico-orange{background:var(--orange-dim);color:var(--orange)}
.ico-teal  {background:var(--teal-dim);color:var(--teal)}
.ico-green {background:var(--success-dim);color:var(--success)}
.ico-purple{background:var(--purple-dim);color:var(--purple)}
.ico-red   {background:var(--danger-dim);color:var(--danger)}
.kpi-val{font-family:var(--font-display);font-size:26px;font-weight:800;letter-spacing:-.02em;margin-bottom:6px}
.kpi-val-lg{font-size:22px}
.kpi-val-red{color:var(--danger)!important}
.kpi-inf{font-size:11.5px;color:var(--muted);display:flex;align-items:center;gap:5px;flex-wrap:wrap}
.kpi-inf .up{color:var(--success)}
.kpi-inf .dn{color:var(--danger)}

/* ── Grilles ─────────────────────────────────────────────── */
.grid-2-1{display:grid;grid-template-columns:2fr 1fr;gap:20px;margin-bottom:24px}
.grid-1-1{display:grid;grid-template-columns:1fr 1fr;gap:20px;margin-bottom:24px}
@media(max-width:1199px){.grid-2-1,.grid-1-1{grid-template-columns:1fr}}

/* ── Panels ──────────────────────────────────────────────── */
.panel{background:var(--bg2);border:1px solid var(--border);border-radius:var(--radius-lg);overflow:hidden}
.panel-hd{display:flex;align-items:center;justify-content:space-between;
  padding:18px 22px 14px;border-bottom:1px solid var(--border)}
.panel-title{font-family:var(--font-display);font-size:15px;font-weight:700}
.panel-sub{font-size:11.5px;color:var(--muted);margin-top:2px}
.panel-lnk{font-size:12px;color:var(--orange);font-weight:600;text-decoration:none;
  display:inline-flex;align-items:center;gap:4px;transition:opacity var(--t);white-space:nowrap}
.panel-lnk:hover{opacity:.75;color:var(--orange)}

/* ── Table ───────────────────────────────────────────────── */
.adm-table{width:100%;border-collapse:collapse}
.adm-table th{font-size:10.5px;font-weight:700;text-transform:uppercase;letter-spacing:.09em;
  color:var(--muted);padding:10px 18px;text-align:left;border-bottom:1px solid var(--border2)}
.adm-table td{padding:12px 18px;font-size:13px;border-bottom:1px solid var(--border);vertical-align:middle}
.adm-table tr:last-child td{border-bottom:none}
.adm-table tr:hover td{background:rgba(255,255,255,.02)}

/* ── Badges statut ───────────────────────────────────────── */
.st-badge{display:inline-flex;align-items:center;font-size:10.5px;font-weight:600;
  padding:3px 9px;border-radius:100px;white-space:nowrap}
.st-ok  {background:var(--success-dim);color:var(--success)}
.st-wait{background:var(--orange-dim);color:var(--orange-lt)}
.st-fail{background:var(--danger-dim);color:var(--danger)}
.st-info{background:var(--info-dim);color:var(--info)}

/* ── Avatars ─────────────────────────────────────────────── */
.ua{width:32px;height:32px;border-radius:9px;flex-shrink:0;
  background:linear-gradient(135deg,var(--orange-dk),var(--orange));
  display:flex;align-items:center;justify-content:center;
  font-family:var(--font-display);font-size:12px;font-weight:700;color:var(--bg)}
.ua-teal{background:linear-gradient(135deg,#0891B2,var(--teal))}
.user-row-info{display:flex;align-items:center;gap:10px}
.user-name-sm{font-size:13px;font-weight:600}
.user-email-sm{font-size:11.5px;color:var(--muted)}

/* ── Boutons petits ──────────────────────────────────────── */
.btn-sm-act{display:inline-flex;align-items:center;gap:5px;font-size:11.5px;font-weight:600;
  padding:5px 11px;border-radius:6px;border:1px solid transparent;
  cursor:pointer;transition:all var(--t);text-decoration:none;white-space:nowrap;background:none}
.btn-sm-ok  {background:var(--success-dim);border-color:rgba(34,197,94,.25);color:var(--success)}
.btn-sm-ok:hover{background:rgba(34,197,94,.2)}
.btn-sm-code{background:var(--orange-dim);border-color:var(--border-o);color:var(--orange)}
.btn-sm-code:hover{background:rgba(249,115,22,.2)}

/* ── Palier badge ────────────────────────────────────────── */
.palier-badge{display:inline-flex;align-items:center;justify-content:center;
  width:28px;height:28px;border-radius:8px;font-size:12px;font-weight:700;
  background:var(--orange-dim);color:var(--orange-lt);flex-shrink:0}

/* ── Bannière urgente ────────────────────────────────────── */
.urgent-banner{background:linear-gradient(90deg,rgba(249,115,22,.1),rgba(249,115,22,.04));
  border:1px solid rgba(249,115,22,.28);border-radius:var(--radius);
  padding:14px 18px;display:flex;align-items:center;gap:14px;
  margin-bottom:22px;flex-wrap:wrap}
.ub-icon{width:40px;height:40px;border-radius:10px;background:var(--orange-dim);
  display:flex;align-items:center;justify-content:center;font-size:17px;
  color:var(--orange);flex-shrink:0}
.ub-body{flex:1;min-width:0}
.ub-title{font-size:14px;font-weight:700}
.ub-sub{font-size:12.5px;color:var(--muted);margin-top:2px}

/* ── Carte équipe ────────────────────────────────────────── */
.equipe-card{background:linear-gradient(135deg,rgba(249,115,22,.08),rgba(249,115,22,.02));
  border:1px solid var(--border-o);border-radius:var(--radius);
  padding:16px 20px;display:flex;align-items:center;gap:16px;
  margin-bottom:22px;flex-wrap:wrap;text-decoration:none;transition:all var(--t)}
.equipe-card:hover{background:rgba(249,115,22,.12);transform:translateY(-1px)}
.ec-ico{width:42px;height:42px;border-radius:11px;background:var(--orange-dim);
  display:flex;align-items:center;justify-content:center;font-size:18px;
  color:var(--orange);flex-shrink:0}
.ec-body{flex:1;min-width:0}
.ec-title{font-family:var(--font-display);font-size:14px;font-weight:700;color:var(--text)}
.ec-sub{font-size:12px;color:var(--muted);margin-top:2px}
.ec-stats{display:flex;gap:16px;flex-shrink:0;flex-wrap:wrap}
.ec-stat{text-align:center}
.ec-stat-val{font-family:var(--font-display);font-size:20px;font-weight:800;color:var(--orange)}
.ec-stat-lbl{font-size:10px;color:var(--muted);text-transform:uppercase;letter-spacing:.07em}

/* ── Donut ───────────────────────────────────────────────── */
.legend-item{display:flex;align-items:center;gap:9px;font-size:13px;padding:5px 0}
.legend-dot{width:10px;height:10px;border-radius:50%;flex-shrink:0}

/* ── Colonne droite ──────────────────────────────────────── */
.col-stack{display:flex;flex-direction:column;gap:20px}
.mono{font-family:monospace;font-size:12px;color:var(--muted)}

/* ── Salutation ──────────────────────────────────────────── */
.greeting-bar{display:flex;align-items:center;justify-content:space-between;
  margin-bottom:20px;flex-wrap:wrap;gap:10px}
.greeting-text{font-family:var(--font-display);font-size:20px;font-weight:700}
.greeting-sub{font-size:13px;color:var(--muted);margin-top:3px}
.greeting-role{display:inline-flex;align-items:center;gap:6px;font-size:11.5px;
  font-weight:700;padding:4px 12px;border-radius:100px;
  background:var(--orange-dim);color:var(--orange-lt);border:1px solid var(--border-o)}
</style>
</head>
<body>
<div class="bp-layout">

<?php require_once __DIR__ . '/../layouts/sidebar.php'; ?>

<main class="bp-main" id="bpMain">
<div class="page-body">

  <!-- ── Salutation + rôle ─────────────────────────────────── -->
  <div class="greeting-bar">
    <div>
      <div class="greeting-text">
        <?= $salut ?>, <?= htmlspecialchars($adminPrenom) ?> 
      </div>
      <div class="greeting-sub">
      <?php
$jours = ['Sunday' => 'Dimanche', 'Monday' => 'Lundi', 'Tuesday' => 'Mardi', 'Wednesday' => 'Mercredi', 'Thursday' => 'Jeudi', 'Friday' => 'Vendredi', 'Saturday' => 'Samedi'];
$mois = ['January' => 'Janvier', 'February' => 'Février', 'March' => 'Mars', 'April' => 'Avril', 'May' => 'Mai', 'June' => 'Juin', 'July' => 'Juillet', 'August' => 'Août', 'September' => 'Septembre', 'October' => 'Octobre', 'November' => 'Novembre', 'December' => 'Décembre'];

$dateEn = date('l j F Y'); // Récupère la date en anglais
$dateFr = strtr($dateEn, array_merge($jours, $mois)); // Remplace les mots anglais par les français
?>

        <?= $dateFr ?> — Vue d'ensemble de la plateforme
      </div>
    </div>
    <span class="greeting-role">
      <i class="fa-solid <?= [
        'super_admin'=>'fa-crown',
        'admin'=>'fa-user-shield',
        'agent'=>'fa-user-tie',
        'auditeur'=>'fa-glasses'
      ][$adminRole] ?? 'fa-user-shield' ?>"></i>
      <?= htmlspecialchars(ucfirst(str_replace('_',' ',$adminRole))) ?>
    </span>
  </div>

  <!-- ── Bannière urgente : transferts en attente ──────────── -->
  <?php if ((int)($kpi['transferts_attente'] ?? 0) > 0): ?>
  <div class="urgent-banner">
    <div class="ub-icon"><i class="fa-solid fa-triangle-exclamation"></i></div>
    <div class="ub-body">
      <div class="ub-title">
        <?= (int)$kpi['transferts_attente'] ?> transfert(s) en attente de code
      </div>
      <div class="ub-sub">
        Des utilisateurs attendent votre code de validation pour continuer leur transfert.
      </div>
    </div>
    <a href="transferts.php" class="wa-btn wa-primary">
      <i class="fa-solid fa-key"></i> Générer les codes
    </a>
  </div>
  <?php endif; ?>

  <!-- ── Carte équipe (super_admin) ────────────────────────── -->
  <?php if ($isSuperAdmin && !empty($equipeStats)): ?>
  <a href="gestion_equipe.php" class="equipe-card">
    <div class="ec-ico"><i class="fa-solid fa-users-gear"></i></div>
    <div class="ec-body">
      <div class="ec-title">Mon équipe</div>
      <div class="ec-sub">Gérer les membres, rôles et permissions</div>
    </div>
    <div class="ec-stats">
      <div class="ec-stat">
        <div class="ec-stat-val"><?= (int)$equipeStats['total'] ?></div>
        <div class="ec-stat-lbl">Membres</div>
      </div>
      <div class="ec-stat">
        <div class="ec-stat-val" style="color:var(--success)"><?= (int)$equipeStats['actifs'] ?></div>
        <div class="ec-stat-lbl">Actifs</div>
      </div>
      <?php if ((int)$equipeStats['suspendus'] > 0): ?>
      <div class="ec-stat">
        <div class="ec-stat-val" style="color:var(--warning)"><?= (int)$equipeStats['suspendus'] ?></div>
        <div class="ec-stat-lbl">Suspendus</div>
      </div>
      <?php endif; ?>
    </div>
    <i class="fa-solid fa-arrow-right" style="color:var(--orange);flex-shrink:0"></i>
  </a>
  <?php endif; ?>

  <!-- ── KPI Row ─────────────────────────────────────────────── -->
  <div class="kpi-row">

    <div class="kpi-adm">
      <div class="kpi-hd">
        <span class="kpi-lbl">Utilisateurs</span>
        <div class="kpi-ico ico-orange"><i class="fa-solid fa-users"></i></div>
      </div>
      <div class="kpi-val"><?= number_format((int)($kpi['total_users']??0)) ?></div>
      <div class="kpi-inf">
        <span class="up"><i class="fa-solid " style="font-size:8px"></i>
          <?= (int)($kpi['users_actifs']??0) ?> actifs
        </span>
        <?php if ((int)($kpi['users_attente']??0)>0): ?>
          &nbsp;·&nbsp;<span class="dn"><?= (int)$kpi['users_attente'] ?> en attente</span>
        <?php endif; ?>
      </div>
    </div>

    <div class="kpi-adm kc-teal">
      <div class="kpi-hd">
        <span class="kpi-lbl">Volume wallets</span>
        <div class="kpi-ico ico-teal"><i class="fa-solid fa-vault"></i></div>
      </div>
      <div class="kpi-val kpi-val-lg"><?= fmt((float)($kpi['volume_total']??0)) ?></div>
      <div class="kpi-inf"><span><?= (int)($kpi['total_wallets']??0) ?> wallets actifs</span></div>
    </div>

    <div class="kpi-adm kc-green">
      <div class="kpi-hd">
        <span class="kpi-lbl">Volume tx validées</span>
        <div class="kpi-ico ico-green"><i class="fa-solid fa-arrow-right-arrow-left"></i></div>
      </div>
      <div class="kpi-val kpi-val-lg"><?= fmt((float)($kpi['volume_tx']??0)) ?></div>
      <div class="kpi-inf">
        <span class="up">
          <i class="fa-solid fa-receipt" style="font-size:10px"></i>
          <?= (int)($kpi['tx_today']??0) ?> aujourd'hui
        </span>
      </div>
    </div>

    <div class="kpi-adm kc-purple">
      <div class="kpi-hd">
        <span class="kpi-lbl">Transactions</span>
        <div class="kpi-ico ico-purple"><i class="fa-solid fa-chart-simple"></i></div>
      </div>
      <div class="kpi-val"><?= number_format((int)($kpi['total_tx']??0)) ?></div>
      <div class="kpi-inf"><span>Total cumulé</span></div>
    </div>

    <div class="kpi-adm kc-red"
         style="<?= (int)($kpi['kyc_attente']??0)>0?'border-color:rgba(239,68,68,.28)':'' ?>">
      <div class="kpi-hd">
        <span class="kpi-lbl">KYC en attente</span>
        <div class="kpi-ico ico-red"><i class="fa-solid fa-id-card"></i></div>
      </div>
      <div class="kpi-val <?= (int)($kpi['kyc_attente']??0)>0?'kpi-val-red':'' ?>">
        <?= number_format((int)($kpi['kyc_attente']??0)) ?>
      </div>
      <div class="kpi-inf"><span>À vérifier</span></div>
    </div>

  </div><!-- /.kpi-row -->

  <!-- ── Graphique + Donut ─────────────────────────────────── -->
  <div class="grid-2-1">

    <div class="panel">
      <div class="panel-hd">
        <div>
          <div class="panel-title">Activité plateforme — 6 mois</div>
          <div class="panel-sub">Volume (barres) et nombre de transactions (courbe)</div>
        </div>
        <a href="transactions.php" class="panel-lnk">
          Tout voir <i class="fa-solid fa-arrow-right"></i>
        </a>
      </div>
      <div style="padding:20px;height:280px">
        <canvas id="chartPlateforme"></canvas>
      </div>
    </div>

    <div class="panel">
      <div class="panel-hd">
        <div>
          <div class="panel-title">Répartition</div>
          <div class="panel-sub">Types de comptes</div>
        </div>
      </div>
      <div style="display:flex;flex-direction:column;align-items:center;padding:20px 18px;gap:16px">
        <canvas id="chartDonut" style="max-width:165px;max-height:165px"></canvas>
        <div style="width:100%;display:flex;flex-direction:column;gap:3px">
          <?php foreach ($repartition as $r): ?>
          <div class="legend-item">
            <div class="legend-dot" style="background:<?= [
                'standard'=>'#098c60','premium'=>'#06B6D4','entreprise'=>'#8B5CF6'
            ][$r['type_compte']]??'#888' ?>"></div>
            <span><?= ucfirst(htmlspecialchars($r['type_compte'])) ?></span>
            <span style="margin-left:auto;font-weight:700;font-family:var(--font-display)">
              <?= (int)$r['nb'] ?>
            </span>
          </div>
          <?php endforeach; ?>
        </div>
      </div>
    </div>

  </div>

  <!-- ── Transactions + Panneaux droits ────────────────────── -->
  <div class="grid-1-1">

    <div class="panel">
      <div class="panel-hd">
        <div>
          <div class="panel-title">Transactions récentes</div>
          <div class="panel-sub">10 dernières opérations</div>
        </div>
        <a href="transactions.php" class="panel-lnk">
          Voir tout <i class="fa-solid fa-arrow-right"></i>
        </a>
      </div>
      <div class="table-responsive">
        <table class="adm-table">
          <thead>
            <tr>
              <th>Référence</th><th>Type</th><th>Expéditeur</th>
              <th>Montant</th><th>Statut</th><th>Date</th>
            </tr>
          </thead>
          <tbody>
            <?php if (empty($txRecentes)): ?>
            <tr>
              <td colspan="6" style="text-align:center;padding:30px;color:var(--muted)">
                <i class="fa-regular fa-folder-open"></i> Aucune transaction
              </td>
            </tr>
            <?php endif; ?>
            <?php foreach ($txRecentes as $tx):
              $tm=['virement'=>'Virement','credit_admin'=>'Crédit','debit_admin'=>'Débit',
                   'depot'=>'Dépôt','retrait'=>'Retrait'];
              $tl=$tm[$tx['type']]??$tx['type'];
              $src=trim(($tx['prenom_src']??'').' '.($tx['nom_src']??''))?:'Admin';
            ?>
            <tr>
              <td><span class="mono"><?= htmlspecialchars(substr($tx['reference'],0,14)) ?>…</span></td>
              <td>
                <span class="st-badge" style="background:rgba(255,255,255,.05);color:var(--muted)">
                  <?= htmlspecialchars($tl) ?>
                </span>
              </td>
              <td>
                <div class="user-row-info">
                  <div class="ua ua-teal"><?= strtoupper(substr($src,0,2)) ?></div>
                  <span class="user-name-sm"><?= htmlspecialchars($src) ?></span>
                </div>
              </td>
              <td>
                <span style="font-family:var(--font-display);font-weight:700;font-size:13px">
                  <?= number_format((float)$tx['montant'],0,',',' ') ?>
                  <small style="font-size:10px;color:var(--muted)"><?= $tx['devise_source'] ?></small>
                </span>
              </td>
              <td><?= statusBadge($tx['statut']) ?></td>
              <td>
                <span style="font-size:12px"><?= date('d/m/y', strtotime($tx['created_at'])) ?></span><br>
                <small style="color:var(--muted)"><?= date('H:i', strtotime($tx['created_at'])) ?></small>
              </td>
            </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    </div>

    <div class="col-stack">

      <!-- Codes à générer -->
      <div class="panel">
        <div class="panel-hd">
          <div>
            <div class="panel-title">Codes à générer</div>
            <div class="panel-sub">Transferts bloqués</div>
          </div>
          <a href="transferts.php" class="panel-lnk">Gérer</a>
        </div>
        <div style="padding:8px 0">
          <?php if (empty($transfertsAtt)): ?>
          <div style="text-align:center;padding:28px;color:var(--muted)">
            <i class="fa-solid fa-circle-check" style="font-size:26px;display:block;margin-bottom:8px;opacity:.35"></i>
            Aucun transfert en attente
          </div>
          <?php endif; ?>
          <?php foreach ($transfertsAtt as $tec):
            $expMin = max(0,(int)round((strtotime($tec['code_expire_le'])-time())/60));
          ?>
          <div style="padding:12px 18px;border-bottom:1px solid var(--border)">
            <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:7px">
              <span class="mono"><?= htmlspecialchars(substr($tec['reference'],0,20)) ?></span>
              <div class="palier-badge"><?= (int)$tec['palier_actuel'] ?>/4</div>
            </div>
            <div style="font-size:13px;font-weight:600;margin-bottom:6px">
              <?= htmlspecialchars($tec['prenom_src'].' '.$tec['nom_src']) ?>
              <i class="fa-solid fa-arrow-right" style="font-size:10px;color:var(--muted);margin:0 5px"></i>
              <?= htmlspecialchars($tec['prenom_dst'].' '.$tec['nom_dst']) ?>
            </div>
            <div style="display:flex;justify-content:space-between;align-items:center">
              <span style="font-family:var(--font-display);font-size:14px;font-weight:700;color:var(--orange-lt)">
                <?= fmt((float)$tec['montant_total'], $tec['devise_source']) ?>
              </span>
              <div style="display:flex;align-items:center;gap:8px">
                <span style="font-size:11px;color:<?= $expMin<10?'var(--danger)':'var(--muted)' ?>">
                  <i class="fa-regular fa-clock"></i> <?= $expMin ?>min
                </span>
                <a href="generer_code.php?ref=<?= urlencode($tec['reference']) ?>"
                   class="btn-sm-act btn-sm-code">
                  <i class="fa-solid fa-key"></i> Code
                </a>
              </div>
            </div>
          </div>
          <?php endforeach; ?>
        </div>
      </div>

      <!-- KYC à valider -->
      <div class="panel">
        <div class="panel-hd">
          <div>
            <div class="panel-title">KYC à valider</div>
            <div class="panel-sub">Vérifications d'identité</div>
          </div>
          <a href="utilisateurs.php?filtre=kyc" class="panel-lnk">Voir tout</a>
        </div>
        <div style="padding:8px 0">
          <?php if (empty($usersKyc)): ?>
          <div style="text-align:center;padding:28px;color:var(--muted)">
            <i class="fa-solid fa-circle-check" style="font-size:26px;display:block;margin-bottom:8px;opacity:.35"></i>
            Tous les KYC sont à jour
          </div>
          <?php endif; ?>
          <?php foreach ($usersKyc as $u): ?>
          <div style="display:flex;align-items:center;gap:12px;padding:11px 18px;
                      border-bottom:1px solid var(--border)">
            <div class="ua">
              <?= strtoupper(substr($u['prenom'],0,1).substr($u['nom'],0,1)) ?>
            </div>
            <div style="flex:1;min-width:0">
              <div class="user-name-sm"><?= htmlspecialchars($u['prenom'].' '.$u['nom']) ?></div>
              <div class="user-email-sm"><?= htmlspecialchars($u['email']) ?></div>
            </div>
            <a href="utilisateurs.php?action=kyc&id=<?= (int)$u['id'] ?>"
               class="btn-sm-act btn-sm-ok">
              <i class="fa-solid fa-check"></i> KYC
            </a>
          </div>
          <?php endforeach; ?>
        </div>
      </div>

    </div><!-- /.col-stack -->
  </div><!-- /.grid-1-1 -->

</div><!-- /.page-body -->
</main>
</div><!-- /.bp-layout -->

<script src="https://cdnjs.cloudflare.com/ajax/libs/bootstrap/5.3.3/js/bootstrap.bundle.min.js"></script>
<script src="https://cdnjs.cloudflare.com/ajax/libs/Chart.js/4.4.1/chart.umd.min.js"></script>
<script>
document.addEventListener('DOMContentLoaded', function() {
    // ── Graphique activité ────────────────────────────────────────
    (function(){
        const gd = <?= json_encode($graphData ?? []) ?>;
        const ctx = document.getElementById('chartPlateforme');
        if (!gd || !gd.length || !ctx) return;

        const labels = gd.map(r => {
            if(!r.mois) return '';
            const [y, m] = r.mois.split('-');
            return new Date(y, m - 1).toLocaleString('fr-FR', {month: 'short', year: '2-digit'});
        });

        new Chart(ctx, {
            type: 'bar',
            data: {
                labels,
                datasets: [
                    {
                        label: 'Volume',
                        data: gd.map(r => parseFloat(r.volume) || 0),
                        backgroundColor: '#10B981', // Vert Émeraude
                        borderRadius: 5,
                        yAxisID: 'y'
                    },
                    {
                        label: 'Nb Tx',
                        data: gd.map(r => parseInt(r.nb_tx) || 0),
                        type: 'line',
                        borderColor: '#06B6D4', // Cyan
                        backgroundColor: 'rgba(6, 182, 212, 0.08)',
                        borderWidth: 2,
                        pointRadius: 4,
                        pointBackgroundColor: '#06B6D4',
                        fill: true,
                        tension: .4,
                        yAxisID: 'y1'
                    }
                ]
            },
            options: {
                responsive: true,
                maintainAspectRatio: false,
                plugins: {
                    legend: { labels: { color: 'rgba(255,255,255,.55)', font: { size: 11 } } }
                },
                scales: {
                    x: { grid: { color: 'rgba(255,255,255,.04)' }, ticks: { color: 'rgba(255,255,255,.45)', font: { size: 11 } } },
                    y: { grid: { color: 'rgba(255,255,255,.04)' }, ticks: { color: 'rgba(255,255,255,.45)', font: { size: 11 }, callback: v => new Intl.NumberFormat('fr-FR', { notation: 'compact' }).format(v) } },
                    y1: { position: 'right', grid: { display: false }, ticks: { color: '#06B6D4', font: { size: 11 } } }
                }
            }
        });
    })();

    // ── Donut répartition ─────────────────────────────────────────
    (function(){
        const rp = <?= json_encode($repartition ?? []) ?>;
        const ctx = document.getElementById('chartDonut');
        if (!rp || !rp.length || !ctx) return;

        new Chart(ctx, {
            type: 'doughnut',
            data: {
                labels: rp.map(r => r.type_compte ? r.type_compte.charAt(0).toUpperCase() + r.type_compte.slice(1) : 'Inconnu'),
                datasets: [{
                    data: rp.map(r => r.nb),
                    backgroundColor: ['#098c60', '#06B6D4', '#8B5CF6'], // Vert, Cyan, Violet
                    borderWidth: 0,
                    hoverOffset: 5
                }]
            },
            options: {
                responsive: true,
                cutout: '68%',
                plugins: {
                    legend: { display: false },
                    tooltip: {
                        callbacks: {
                            label: c => ' ' + c.label + ' : ' + c.raw + ' comptes'
                        }
                    }
                }
            }
        });
    })();
});
</script>

</body>
</html>