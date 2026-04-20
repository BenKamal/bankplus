<?php
/**
 * admin/utilisateur_detail.php — Fiche détaillée d'un utilisateur BankPlus
 */
declare(strict_types=1);

ini_set('session.cookie_httponly', '1');
ini_set('session.cookie_samesite', 'Strict');
session_start();

// ── Sécurité session ──────────────────────────────────────────
if (
    empty($_SESSION['auth']) ||
    $_SESSION['auth'] !== true ||
    ($_SESSION['role'] ?? '') !== 'admin'
) {
    header('Location: ../login.php');
    exit;
}

require_once __DIR__ . '/../config/connect_db.php';

$currentPage = 'utilisateurs';
$adminId     = (int)($_SESSION['admin_id'] ?? 0);

// ── ID utilisateur ────────────────────────────────────────────
$userId = isset($_GET['id']) ? (int)$_GET['id'] : 0;
if ($userId <= 0) {
    header('Location: utilisateurs.php');
    exit;
}

$msg = '';
$msgType = '';

// ── Actions POST ──────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    $action = $_POST['action'] ?? '';

    switch ($action) {

        case 'kyc_valider':
            $stmt = $pdo->prepare("
                UPDATE utilisateurs 
                SET kyc_verifie = 1,
                    kyc_verifie_le = NOW(),
                    kyc_admin_id = ?
                WHERE id = ? AND deleted_at IS NULL
            ");
            $stmt->execute([$adminId, $userId]);

            $msg = 'KYC validé avec succès.';
            $msgType = 'success';
            break;

        case 'activer':
            $pdo->prepare("
                UPDATE utilisateurs 
                SET statut = 'actif'
                WHERE id = ? AND deleted_at IS NULL
            ")->execute([$userId]);

            $msg = 'Compte activé.';
            $msgType = 'success';
            break;

        case 'suspendre':
            $pdo->prepare("
                UPDATE utilisateurs 
                SET statut = 'suspendu'
                WHERE id = ? AND deleted_at IS NULL
            ")->execute([$userId]);

            $msg = 'Compte suspendu.';
            $msgType = 'warning';
            break;

        case 'debloquer':
            $pdo->prepare("
                UPDATE utilisateurs 
                SET statut = 'actif',
                    tentatives_echouees = 0,
                    bloque_jusqu_au = NULL
                WHERE id = ? AND deleted_at IS NULL
            ")->execute([$userId]);

            $msg = 'Compte débloqué.';
            $msgType = 'success';
            break;

        case 'reset_tentatives':
            $pdo->prepare("
                UPDATE utilisateurs 
                SET tentatives_echouees = 0,
                    bloque_jusqu_au = NULL
                WHERE id = ?
            ")->execute([$userId]);

            $msg = 'Compteur de tentatives réinitialisé.';
            $msgType = 'success';
            break;
    }

    header("Location: utilisateur_detail.php?id=" . $userId . "&msg=" . urlencode($msg) . "&type=" . $msgType);
    exit;
}

// ── Message GET sécurisé ──────────────────────────────────────
if (isset($_GET['msg'])) {
    $msg = htmlspecialchars($_GET['msg']);
    $msgType = htmlspecialchars($_GET['type'] ?? 'success');
}

// ── Chargement utilisateur ────────────────────────────────────
$uStmt = $pdo->prepare("
    SELECT u.*,
           a.nom AS admin_kyc_nom,
           a.prenom AS admin_kyc_prenom
    FROM utilisateurs u
    LEFT JOIN administrateurs a ON a.id = u.kyc_admin_id
    WHERE u.id = ? AND u.deleted_at IS NULL
");

$uStmt->execute([$userId]);
$u = $uStmt->fetch(PDO::FETCH_ASSOC);

if (!$u) {
    header('Location: utilisateurs.php');
    exit;
}

// ── Wallets ───────────────────────────────────────────────────
$walletStmt = $pdo->prepare("
    SELECT w.*,
           (w.solde - w.solde_bloque) AS disponible,
           d.symbole,
           d.nom AS nom_devise
    FROM wallets w
    LEFT JOIN devises d ON d.code = w.devise AND d.deleted_at IS NULL
    WHERE w.user_id = ? AND w.deleted_at IS NULL
");

$walletStmt->execute([$userId]);
$walletList = $walletStmt->fetchAll(PDO::FETCH_ASSOC) ?: [];

$wallet   = $walletList[0] ?? null;
$walletId = $wallet ? (int)$wallet['id'] : 0;

// ── Statistiques transactions ─────────────────────────────────
$statsData = [];

if ($walletId > 0) {

    $stats = $pdo->prepare("
        SELECT 
            COUNT(*) AS total_tx,

            COALESCE(SUM(
                CASE 
                    WHEN wallet_destination_id = :wid1 AND statut = 'validee' 
                    THEN montant_converti 
                END
            ), 0) AS total_recu,

            COALESCE(SUM(
                CASE 
                    WHEN wallet_source_id = :wid2 AND statut = 'validee' 
                    THEN montant 
                END
            ), 0) AS total_envoye,

            COALESCE(SUM(
                CASE 
                    WHEN statut = 'echouee' THEN 1 
                    ELSE 0 
                END
            ), 0) AS nb_echec,

            COALESCE(SUM(
                CASE 
                    WHEN wallet_destination_id = :wid3 
                    AND statut = 'validee'
                    AND created_at >= DATE_SUB(NOW(), INTERVAL 30 DAY)
                    THEN montant_converti 
                END
            ), 0) AS recu_30j

        FROM transactions
        WHERE (wallet_source_id = :wid4 OR wallet_destination_id = :wid5)
          AND deleted_at IS NULL
    ");

    $stats->execute([
        ':wid1' => $walletId,
        ':wid2' => $walletId,
        ':wid3' => $walletId,
        ':wid4' => $walletId,
        ':wid5' => $walletId,
    ]);

    $statsData = $stats->fetch(PDO::FETCH_ASSOC) ?: [];
}

// ── Dernières transactions ────────────────────────────────────
$txList = [];

if ($walletId > 0) {

    $txStmt = $pdo->prepare("
        SELECT t.*,
               u_src.nom AS nom_src,
               u_src.prenom AS prenom_src,
               u_dst.nom AS nom_dst,
               u_dst.prenom AS prenom_dst
        FROM transactions t
        LEFT JOIN wallets w_src ON w_src.id = t.wallet_source_id
        LEFT JOIN wallets w_dst ON w_dst.id = t.wallet_destination_id
        LEFT JOIN utilisateurs u_src ON u_src.id = w_src.user_id
        LEFT JOIN utilisateurs u_dst ON u_dst.id = w_dst.user_id
        WHERE (t.wallet_source_id = :wid1 OR t.wallet_destination_id = :wid2)
          AND t.deleted_at IS NULL
        ORDER BY t.created_at DESC
        LIMIT 15
    ");

    $txStmt->execute([
        ':wid1' => $walletId,
        ':wid2' => $walletId
    ]);

    $txList = $txStmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
}

// ── Transferts en cours ───────────────────────────────────────
$tecList = [];

if ($walletId > 0) {

    $tecStmt = $pdo->prepare("
        SELECT t.*,
               u_dst.nom AS nom_dst,
               u_dst.prenom AS prenom_dst
        FROM transferts_en_cours t
        JOIN wallets w_dst ON w_dst.id = t.wallet_destination_id
        JOIN utilisateurs u_dst ON u_dst.id = w_dst.user_id
        WHERE t.wallet_source_id = ?
          AND t.deleted_at IS NULL
        ORDER BY t.created_at DESC
        LIMIT 5
    ");

    $tecStmt->execute([$walletId]);
    $tecList = $tecStmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
}

// ── Notifications ─────────────────────────────────────────────
$notifStmt = $pdo->prepare("
    SELECT * FROM notifications
    WHERE user_id = ?
      AND deleted_at IS NULL
    ORDER BY created_at DESC
    LIMIT 10
");

$notifStmt->execute([$userId]);
$notifList = $notifStmt->fetchAll(PDO::FETCH_ASSOC) ?: [];

// ── Helpers ───────────────────────────────────────────────────
function fmt(float $n, string $sym = ''): string {
    return number_format($n, 0, ',', ' ') . ($sym ? " $sym" : '');
}

function fd(?string $d): string {
    return $d ? date('d/m/Y', strtotime($d)) : '—';
}

function fdt(?string $d): string {
    return $d ? date('d/m/Y H:i', strtotime($d)) : '—';
}

// ── Statut utilisateur ────────────────────────────────────────
$statutColor = [
    'actif'      => ['var(--success)', 'Actif'],
    'en_attente' => ['var(--warning)', 'En attente'],
    'suspendu'   => ['var(--danger)',  'Suspendu'],
    'bloque'     => ['var(--danger)',  'Bloqué'],
];

[$sColor, $sLabel] = $statutColor[$u['statut'] ?? ''] 
    ?? ['var(--muted)', ucfirst($u['statut'] ?? 'Inconnu')];

// ── Initiales sécurisées ──────────────────────────────────────
$initiales = strtoupper(
    substr($u['prenom'] ?? '', 0, 1) .
    substr($u['nom'] ?? '', 0, 1)
);

// ── Types transactions ────────────────────────────────────────
$typeMeta = [
    'virement'     => ['Virement',     'badge-blue'],
    'credit_admin' => ['Crédit admin', 'badge-green'],
    'debit_admin'  => ['Débit admin',  'badge-red'],
    'depot'        => ['Dépôt',        'badge-teal'],
    'retrait'      => ['Retrait',      'badge-orange'],
];

$stMeta = [
    'validee'    => ['Validée',    'st-ok'],
    'en_attente' => ['En attente', 'st-wait'],
    'echouee'    => ['Échouée',    'st-fail'],
    'annulee'    => ['Annulée',    'st-fail'],
    'en_cours'   => ['En cours',   'st-wait'],
    'remboursee' => ['Remboursée', 'st-info'],
];
?>
<!DOCTYPE html>
<html lang="fr">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width,initial-scale=1.0">
<title>BankPlus Admin — <?= htmlspecialchars($u['prenom'].' '.$u['nom']) ?></title>
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/bootstrap/5.3.3/css/bootstrap.min.css">
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.2/css/all.min.css">
<link href="https://fonts.googleapis.com/css2?family=Syne:wght@400;600;700;800&family=DM+Sans:wght@300;400;500;600&display=swap" rel="stylesheet">
<link rel="stylesheet" href="../layouts/style.css">
<style>
/* ── Hero profil ───────────────────────────────────────────── */
.hero{background:linear-gradient(135deg,rgba(249,115,22,.1),rgba(249,115,22,.03));
  border:1px solid var(--border-o);border-radius:var(--radius-lg);
  padding:28px 28px 22px;margin-bottom:22px;position:relative;overflow:hidden}
.hero::before{content:'';position:absolute;top:0;left:0;right:0;height:3px;
  background:linear-gradient(90deg,var(--orange),var(--orange-lt),transparent)}
.hero-top{display:flex;align-items:flex-start;gap:20px;margin-bottom:20px;flex-wrap:wrap}
.hero-avatar{width:72px;height:72px;border-radius:18px;flex-shrink:0;
  background:linear-gradient(135deg,var(--orange-dk),var(--orange));
  display:flex;align-items:center;justify-content:center;
  font-family:var(--font-display);font-size:26px;font-weight:800;color:var(--bg);
  box-shadow:0 4px 20px rgba(249,115,22,.35)}
.hero-info{flex:1;min-width:0}
.hero-name{font-family:var(--font-display);font-size:24px;font-weight:800;
  letter-spacing:-.02em;margin-bottom:4px}
.hero-email{font-size:14px;color:var(--muted);margin-bottom:8px}
.hero-tags{display:flex;gap:7px;flex-wrap:wrap}
.htag{display:inline-flex;align-items:center;gap:5px;font-size:11px;font-weight:600;
  padding:3px 10px;border-radius:100px}
.htag-orange{background:var(--orange-dim);color:var(--orange-lt);border:1px solid var(--border-o)}
.htag-green {background:var(--success-dim);color:var(--success)}
.htag-red   {background:var(--danger-dim);color:var(--danger)}
.htag-warn  {background:var(--warning-dim);color:var(--warning)}
.htag-info  {background:var(--info-dim);color:var(--info)}
.htag-gray  {background:rgba(255,255,255,.06);color:var(--muted)}
.hero-actions{display:flex;gap:8px;flex-wrap:wrap;margin-top:16px;
  padding-top:16px;border-top:1px solid var(--border)}

/* ── KPIs ──────────────────────────────────────────────────── */
.krow{display:grid;grid-template-columns:repeat(5,1fr);gap:14px;margin-bottom:22px}
@media(max-width:1299px){.krow{grid-template-columns:repeat(3,1fr)}}
@media(max-width:640px) {.krow{grid-template-columns:1fr 1fr}}
.kc{background:var(--bg2);border:1px solid var(--border);border-radius:var(--radius);
  padding:16px;cursor:default;transition:all var(--t)}
.kc:hover{border-color:var(--border2)}
.kc-hd{display:flex;justify-content:space-between;align-items:center;margin-bottom:10px}
.kc-lbl{font-size:10.5px;font-weight:700;text-transform:uppercase;letter-spacing:.09em;color:var(--muted)}
.kc-ico{width:32px;height:32px;border-radius:8px;display:flex;align-items:center;
  justify-content:center;font-size:13px;flex-shrink:0}
.kc-val{font-family:var(--font-display);font-size:20px;font-weight:800}
.kc-sub{font-size:11px;color:var(--muted);margin-top:3px}

/* ── Layout 2 colonnes ─────────────────────────────────────── */
.detail-grid{display:grid;grid-template-columns:340px 1fr;gap:20px;align-items:start}
@media(max-width:1199px){.detail-grid{grid-template-columns:1fr}}

/* ── Panels ────────────────────────────────────────────────── */
.panel{background:var(--bg2);border:1px solid var(--border);border-radius:var(--radius-lg);
  overflow:hidden;margin-bottom:20px}
.panel:last-child{margin-bottom:0}
.panel-hd{display:flex;align-items:center;justify-content:space-between;
  padding:15px 20px 13px;border-bottom:1px solid var(--border)}
.panel-title{font-family:var(--font-display);font-size:14px;font-weight:700}
.panel-lnk{font-size:12px;color:var(--orange);font-weight:600;text-decoration:none;
  display:inline-flex;align-items:center;gap:4px;transition:opacity var(--t)}
.panel-lnk:hover{opacity:.75;color:var(--orange)}

/* ── Info rows ─────────────────────────────────────────────── */
.info-row{display:flex;align-items:baseline;padding:10px 18px;
  border-bottom:1px solid var(--border)}
.info-row:last-child{border-bottom:none}
.info-key{font-size:11.5px;font-weight:600;text-transform:uppercase;
  letter-spacing:.06em;color:var(--muted);width:140px;flex-shrink:0}
.info-val{font-size:13.5px;color:var(--text);flex:1;word-break:break-word}

/* ── Wallet card ───────────────────────────────────────────── */
.wallet-card{background:linear-gradient(135deg,rgba(249,115,22,.1),rgba(249,115,22,.03));
  border:1px solid var(--border-o);border-radius:var(--radius);
  padding:18px;margin:14px 18px 4px}
.wc-num{font-family:monospace;font-size:12px;color:var(--muted);margin-bottom:8px;letter-spacing:.12em}
.wc-solde{font-family:var(--font-display);font-size:28px;font-weight:800;
  background:linear-gradient(135deg,var(--orange-lt),var(--text));
  -webkit-background-clip:text;-webkit-text-fill-color:transparent;background-clip:text}
.wc-row{display:flex;gap:18px;margin-top:12px}
.wc-item{text-align:center}
.wc-item-val{font-size:14px;font-weight:700}
.wc-item-lbl{font-size:10px;text-transform:uppercase;letter-spacing:.06em;color:var(--muted);margin-top:2px}

/* ── Boutons actions ───────────────────────────────────────── */
.act-btn{display:inline-flex;align-items:center;gap:6px;padding:8px 14px;
  border-radius:8px;border:1px solid transparent;font-size:13px;font-weight:600;
  cursor:pointer;transition:all var(--t)}
.ab-ok  {background:var(--success-dim);border-color:rgba(34,197,94,.3);color:var(--success)}
.ab-ok:hover{background:rgba(34,197,94,.22)}
.ab-warn{background:var(--warning-dim);border-color:rgba(234,179,8,.3);color:var(--warning)}
.ab-warn:hover{background:rgba(234,179,8,.22)}
.ab-info{background:var(--info-dim);border-color:rgba(14,165,233,.3);color:var(--info)}
.ab-info:hover{background:rgba(14,165,233,.22)}
.ab-danger{background:var(--danger-dim);border-color:rgba(239,68,68,.3);color:var(--danger)}
.ab-danger:hover{background:rgba(239,68,68,.22)}
.ab-orange{background:var(--orange-dim);border-color:var(--border-o);color:var(--orange)}
.ab-orange:hover{background:rgba(249,115,22,.2)}

/* ── Table compact ─────────────────────────────────────────── */
.ct{width:100%;border-collapse:collapse}
.ct th{font-size:10px;font-weight:700;text-transform:uppercase;letter-spacing:.09em;
  color:var(--muted);padding:9px 16px;text-align:left;border-bottom:1px solid var(--border)}
.ct td{padding:10px 16px;font-size:12.5px;border-bottom:1px solid var(--border);vertical-align:middle}
.ct tr:last-child td{border-bottom:none}
.ct tr:hover td{background:rgba(255,255,255,.02)}

.badge-pill{display:inline-flex;font-size:10px;font-weight:600;
  padding:2px 8px;border-radius:100px}
.badge-blue  {background:var(--info-dim);color:var(--info)}
.badge-green {background:var(--success-dim);color:var(--success)}
.badge-red   {background:var(--danger-dim);color:var(--danger)}
.badge-teal  {background:var(--teal-dim);color:var(--teal)}
.badge-orange{background:var(--orange-dim);color:var(--orange-lt)}
.badge-gray  {background:rgba(255,255,255,.06);color:var(--muted)}

.st-badge{display:inline-flex;font-size:10px;font-weight:600;
  padding:2px 8px;border-radius:100px}
.st-ok  {background:var(--success-dim);color:var(--success)}
.st-wait{background:var(--warning-dim);color:var(--warning)}
.st-fail{background:var(--danger-dim);color:var(--danger)}
.st-info{background:var(--info-dim);color:var(--info)}

.amount-in {color:var(--success);font-family:var(--font-display);font-weight:700;font-size:13px}
.amount-out{color:var(--orange-lt);font-family:var(--font-display);font-weight:700;font-size:13px}
.mono{font-family:monospace;font-size:11px;color:var(--muted)}

/* ── Notification item ─────────────────────────────────────── */
.notif-item{display:flex;align-items:flex-start;gap:11px;padding:11px 18px;
  border-bottom:1px solid var(--border)}
.notif-item:last-child{border-bottom:none}
.notif-ico{width:30px;height:30px;border-radius:8px;display:flex;align-items:center;
  justify-content:center;font-size:12px;flex-shrink:0;margin-top:1px}
.notif-title{font-size:13px;font-weight:600}
.notif-msg{font-size:11.5px;color:var(--muted);margin-top:2px;line-height:1.5}
.notif-date{font-size:10.5px;color:var(--muted);margin-top:3px}
.notif-unread{background:rgba(249,115,22,.04)}

/* ── Palier progress ───────────────────────────────────────── */
.pal-bar{height:6px;border-radius:3px;background:rgba(255,255,255,.07);overflow:hidden;margin-top:6px}
.pal-fill{height:100%;border-radius:3px;background:linear-gradient(90deg,var(--orange-dk),var(--orange))}
.status-badge{display:inline-flex;align-items:center;gap:5px;font-size:11px;
  font-weight:600;padding:3px 9px;border-radius:100px}

/* ── Message banner ────────────────────────────────────────── */
.msg-banner{padding:12px 18px;border-radius:var(--radius);margin-bottom:18px;
  display:flex;align-items:center;gap:10px;font-size:13.5px;font-weight:500;
  border:1px solid transparent}
.msg-success{background:var(--success-dim);border-color:rgba(34,197,94,.25);color:var(--success)}
.msg-warning{background:var(--warning-dim);border-color:rgba(234,179,8,.25);color:var(--warning)}
.msg-danger {background:var(--danger-dim);border-color:rgba(239,68,68,.25);color:var(--danger)}
</style>
</head>
<body>
<div class="bp-layout">
<?php require_once __DIR__ . '/../layouts/sidebar.php'; ?>

<main class="bp-main">
<div class="page-body">

  <!-- Breadcrumb -->
  <div style="display:flex;align-items:center;gap:8px;font-size:13px;color:var(--muted);margin-bottom:18px">
    <a href="utilisateurs.php" style="color:var(--orange);text-decoration:none">
      <i class="fa-solid fa-users"></i> Utilisateurs
    </a>
    <i class="fa-solid fa-chevron-right" style="font-size:10px"></i>
    <span><?= htmlspecialchars($u['prenom'].' '.$u['nom']) ?></span>
  </div>

  <?php if ($msg): ?>
  <div class="msg-banner msg-<?= htmlspecialchars($msgType) ?>">
    <i class="fa-solid <?= $msgType==='success'?'fa-circle-check':($msgType==='danger'?'fa-circle-xmark':'fa-triangle-exclamation') ?>"></i>
    <?= htmlspecialchars($msg) ?>
  </div>
  <?php endif; ?>

  <!-- ── Hero ──────────────────────────────────────────────── -->
  <div class="hero">
    <div class="hero-top">
      <div class="hero-avatar"><?= $initiales ?></div>
      <div class="hero-info">
        <div class="hero-name"><?= htmlspecialchars($u['prenom'].' '.$u['nom']) ?></div>
        <div class="hero-email">
          <i class="fa-regular fa-envelope" style="margin-right:5px;opacity:.5"></i>
          <?= htmlspecialchars($u['email']) ?>
          &nbsp;·&nbsp;
          <i class="fa-solid fa-phone" style="margin-right:5px;opacity:.5"></i>
          <?= htmlspecialchars($u['telephone']) ?>
        </div>
        <div class="hero-tags">
          <span class="htag htag-orange"><?= ucfirst($u['type_compte']) ?></span>
          <span class="htag" style="background:rgba(0,0,0,.2);color:<?= $sColor ?>;border:1px solid <?= $sColor ?>44">
            <i class="fa-solid fa-circle" style="font-size:6px"></i>
            <?= $sLabel ?>
          </span>
          <?php if ($u['kyc_verifie']): ?>
            <span class="htag htag-green"><i class="fa-solid fa-shield-check"></i> KYC validé</span>
          <?php else: ?>
            <span class="htag htag-red"><i class="fa-solid fa-shield-xmark"></i> KYC en attente</span>
          <?php endif; ?>
          <?php if ($u['email_verifie']): ?>
            <span class="htag htag-info"><i class="fa-solid fa-envelope-circle-check"></i> Email vérifié</span>
          <?php endif; ?>
          <span class="htag htag-gray"><i class="fa-solid fa-globe"></i> <?= htmlspecialchars($u['pays']) ?></span>
        </div>
      </div>
    </div>

    <!-- Actions -->
    <div class="hero-actions">
      <?php if (!$u['kyc_verifie'] && $u['statut']==='actif'): ?>
      <form method="POST" style="display:inline">
        <input type="hidden" name="action" value="kyc_valider">
        <button class="act-btn ab-ok"><i class="fa-solid fa-id-card"></i> Valider KYC</button>
      </form>
      <?php endif; ?>
      <?php if (in_array($u['statut'],['suspendu','bloque','en_attente'])): ?>
      <form method="POST" style="display:inline">
        <input type="hidden" name="action" value="activer">
        <button class="act-btn ab-ok"><i class="fa-solid fa-circle-check"></i> Activer</button>
      </form>
      <?php endif; ?>
      <?php if ($u['statut']==='actif'): ?>
      <form method="POST" style="display:inline">
        <input type="hidden" name="action" value="suspendre">
        <button class="act-btn ab-warn"><i class="fa-solid fa-ban"></i> Suspendre</button>
      </form>
      <?php endif; ?>
      <?php if ($u['bloque_jusqu_au'] && strtotime($u['bloque_jusqu_au'])>time()): ?>
      <form method="POST" style="display:inline">
        <input type="hidden" name="action" value="debloquer">
        <button class="act-btn ab-info">
          <i class="fa-solid fa-unlock"></i> Débloquer
          <span style="font-size:10.5px;opacity:.7">(<?= (int)ceil((strtotime($u['bloque_jusqu_au'])-time())/60) ?>min)</span>
        </button>
      </form>
      <?php endif; ?>
      <?php if ((int)$u['tentatives_echouees']>0): ?>
      <form method="POST" style="display:inline">
        <input type="hidden" name="action" value="reset_tentatives">
        <button class="act-btn ab-info">
          <i class="fa-solid fa-rotate-left"></i>
          Reset tentatives (<?= $u['tentatives_echouees'] ?>)
        </button>
      </form>
      <?php endif; ?>
      <a href="credits.php?uid=<?= $userId ?>"
         class="act-btn ab-orange" style="text-decoration:none">
        <i class="fa-solid fa-coins"></i> Créditer / Débiter
      </a>
    </div>
  </div>

  <!-- ── KPIs ──────────────────────────────────────────────── -->
  <?php if ($walletId): ?>
  <div class="krow">
    <?php
    $ks=[
      ['Solde total',   fmt((float)($wallet['solde']??0),$wallet['symbole']??''),   'fa-wallet',             'var(--orange-dim)','var(--orange)'],
      ['Disponible',    fmt((float)($wallet['disponible']??0),$wallet['symbole']??''),'fa-circle-check',     'var(--success-dim)','var(--success)'],
      ['Total reçu',    fmt((float)($statsData['total_recu']??0)),       'fa-arrow-down-to-line','var(--success-dim)','var(--success)'],
      ['Total envoyé',  fmt((float)($statsData['total_envoye']??0)),     'fa-arrow-up-from-line','var(--danger-dim)','var(--danger)'],
      ['Transactions',  (int)($statsData['total_tx']??0),                'fa-receipt',           'var(--info-dim)','var(--info)'],
    ];
    foreach ($ks as [$lbl,$val,$ico,$bg,$col]):
    ?>
    <div class="kc">
      <div class="kc-hd">
        <span class="kc-lbl"><?= $lbl ?></span>
        <div class="kc-ico" style="background:<?= $bg ?>;color:<?= $col ?>">
          <i class="fa-solid <?= $ico ?>"></i>
        </div>
      </div>
      <div class="kc-val" style="color:<?= $col ?>"><?= is_numeric($val) ? number_format((int)$val) : $val ?></div>
    </div>
    <?php endforeach; ?>
  </div>
  <?php endif; ?>

  <!-- ── Grille détail ─────────────────────────────────────── -->
  <div class="detail-grid">

    <!-- Colonne gauche -->
    <div>

      <!-- Infos personnelles -->
      <div class="panel">
        <div class="panel-hd">
          <div class="panel-title"><i class="fa-solid fa-circle-user" style="margin-right:7px;color:var(--orange)"></i>Informations personnelles</div>
        </div>
        <?php
        $infos = [
          ['Nom complet',      $u['prenom'].' '.$u['nom']],
          ['Email',            $u['email']],
          ['Téléphone',        $u['telephone']],
          ['Sexe',             $u['sexe']==='M'?'Masculin':($u['sexe']==='F'?'Féminin':'Autre')],
          ['Naissance',        fd($u['date_naissance'])],
          ['Pays',             $u['pays']],
          ['Ville',            $u['ville']],
          ['Adresse',          $u['adresse']],
          ['Type pièce',       ucfirst(str_replace('_',' ',$u['type_piece']))],
          ['N° pièce',         $u['numero_piece']],
          ['Inscription',      fdt($u['created_at'])],
          ['Dernière cnx',     $u['derniere_connexion'] ? fdt($u['derniere_connexion']) : '—'],
        ];
        foreach ($infos as [$k,$v]):
        ?>
        <div class="info-row">
          <div class="info-key"><?= $k ?></div>
          <div class="info-val"><?= htmlspecialchars($v ?: '—') ?></div>
        </div>
        <?php endforeach; ?>
      </div>

      <!-- Sécurité -->
      <div class="panel">
        <div class="panel-hd">
          <div class="panel-title"><i class="fa-solid fa-shield-halved" style="margin-right:7px;color:var(--orange)"></i>Sécurité</div>
        </div>
        <?php
        $sec = [
          ['Tentatives échouées', $u['tentatives_echouees'].' / 5'],
          ['Bloqué jusqu\'au',    $u['bloque_jusqu_au'] ? fdt($u['bloque_jusqu_au']) : '—'],
          ['Email vérifié',       $u['email_verifie'] ? '✓ Oui' : '✗ Non'],
          ['KYC vérifié',         $u['kyc_verifie']   ? '✓ Oui — '.fdt($u['kyc_verifie_le']??'') : '✗ Non'],
          ['Validé par admin',    $u['admin_kyc_nom']  ? $u['admin_kyc_prenom'].' '.$u['admin_kyc_nom'] : '—'],
        ];
        foreach ($sec as [$k,$v]):
        ?>
        <div class="info-row">
          <div class="info-key"><?= $k ?></div>
          <div class="info-val" style="color:<?= str_starts_with($v,'✓')?'var(--success)':(str_starts_with($v,'✗')?'var(--danger)':'var(--text)') ?>">
            <?= htmlspecialchars($v) ?>
          </div>
        </div>
        <?php endforeach; ?>
      </div>

      <!-- Wallet -->
      <?php if ($wallet): ?>
      <div class="panel">
        <div class="panel-hd">
          <div class="panel-title"><i class="fa-solid fa-wallet" style="margin-right:7px;color:var(--orange)"></i>Wallet</div>
        </div>
        <div class="wallet-card">
          <div class="wc-num"><?= htmlspecialchars($wallet['numero_compte']) ?></div>
          <div class="wc-solde"><?= fmt((float)$wallet['solde'], $wallet['symbole']??'') ?></div>
          <div class="wc-row">
            <div class="wc-item">
              <div class="wc-item-val" style="color:var(--success)"><?= fmt((float)$wallet['disponible'], $wallet['symbole']??'') ?></div>
              <div class="wc-item-lbl">Disponible</div>
            </div>
            <div class="wc-item">
              <div class="wc-item-val" style="color:var(--warning)"><?= fmt((float)$wallet['solde_bloque'], $wallet['symbole']??'') ?></div>
              <div class="wc-item-lbl">Bloqué</div>
            </div>
            <div class="wc-item">
              <div class="wc-item-val"><?= htmlspecialchars($wallet['devise']) ?></div>
              <div class="wc-item-lbl">Devise</div>
            </div>
          </div>
        </div>
        <div style="padding:10px 18px 14px">
          <div class="info-row" style="padding:8px 0 0">
            <div class="info-key">Statut wallet</div>
            <div class="info-val">
              <span class="st-badge <?= $wallet['statut']==='actif'?'st-ok':'st-fail' ?>">
                <?= ucfirst($wallet['statut']) ?>
              </span>
            </div>
          </div>
          <div class="info-row" style="padding:8px 0 0;border:none">
            <div class="info-key">Créé le</div>
            <div class="info-val"><?= fdt($wallet['created_at']) ?></div>
          </div>
        </div>
      </div>
      <?php endif; ?>

      <!-- Notifications -->
      <div class="panel">
        <div class="panel-hd">
          <div class="panel-title"><i class="fa-regular fa-bell" style="margin-right:7px;color:var(--orange)"></i>Notifications récentes</div>
          <span style="font-size:11px;color:var(--muted)"><?= count($notifList) ?> entrées</span>
        </div>
        <?php if (empty($notifList)): ?>
        <div style="text-align:center;padding:24px;color:var(--muted);font-size:13px">Aucune notification</div>
        <?php endif; ?>
        <?php foreach ($notifList as $n):
          $nicoMap=['transaction_recue'=>['fa-arrow-down','var(--success-dim)','var(--success)'],
            'transaction_envoyee'=>['fa-arrow-up','var(--orange-dim)','var(--orange)'],
            'credit_admin'=>['fa-coins','var(--success-dim)','var(--success)'],
            'kyc'=>['fa-id-card','var(--info-dim)','var(--info)'],
            'securite'=>['fa-shield-halved','var(--warning-dim)','var(--warning)'],
            'systeme'=>['fa-gear','rgba(255,255,255,.06)','var(--muted)']];
          [$nico,$nbg,$ncol]=$nicoMap[$n['type']]??['fa-bell','rgba(255,255,255,.06)','var(--muted)'];
        ?>
        <div class="notif-item <?= !$n['lu']?'notif-unread':'' ?>">
          <div class="notif-ico" style="background:<?= $nbg ?>;color:<?= $ncol ?>">
            <i class="fa-solid <?= $nico ?>"></i>
          </div>
          <div style="flex:1;min-width:0">
            <div class="notif-title"><?= htmlspecialchars($n['titre']) ?></div>
            <div class="notif-msg"><?= htmlspecialchars(mb_strimwidth($n['message'],0,80,'…')) ?></div>
            <div class="notif-date"><?= fdt($n['created_at']) ?><?= !$n['lu']?' · <span style="color:var(--orange)">Non lu</span>':'' ?></div>
          </div>
        </div>
        <?php endforeach; ?>
      </div>

    </div><!-- /col gauche -->

    <!-- Colonne droite -->
    <div>

      <!-- Transactions récentes -->
      <div class="panel">
        <div class="panel-hd">
          <div class="panel-title"><i class="fa-solid fa-clock-rotate-left" style="margin-right:7px;color:var(--orange)"></i>Transactions récentes</div>
          <a href="transactions.php?q=<?= urlencode($u['email']) ?>" class="panel-lnk">
            Voir tout <i class="fa-solid fa-arrow-right"></i>
          </a>
        </div>
        <?php if (empty($txList)): ?>
        <div style="text-align:center;padding:36px;color:var(--muted)">
          <i class="fa-regular fa-folder-open" style="font-size:28px;display:block;margin-bottom:10px;opacity:.3"></i>
          Aucune transaction
        </div>
        <?php else: ?>
        <div class="table-responsive">
          <table class="ct">
            <thead>
              <tr>
                <th>Référence</th><th>Type</th><th>Contrepartie</th>
                <th>Montant</th><th>Statut</th><th>Date</th>
              </tr>
            </thead>
            <tbody>
              <?php foreach ($txList as $tx):
                $isIn  = $tx['wallet_destination_id']==$walletId;
                $isAdm = in_array($tx['type'],['credit_admin','debit_admin']);
                $contre= $isAdm?'Admin':($isIn
                  ?htmlspecialchars(trim(($tx['prenom_src']??'').' '.($tx['nom_src']??'')))
                  :htmlspecialchars(trim(($tx['prenom_dst']??'').' '.($tx['nom_dst']??''))));
                [$tl,$tc]=$typeMeta[$tx['type']]??[$tx['type'],'badge-gray'];
                [$sl,$sc]=$stMeta[$tx['statut']]??[$tx['statut'],'st-wait'];
              ?>
              <tr>
                <td><span class="mono"><?= htmlspecialchars(substr($tx['reference'],0,14)) ?>…</span></td>
                <td><span class="badge-pill <?= $tc ?>"><?= $tl ?></span></td>
                <td><span style="font-size:12.5px"><?= $contre?:'—' ?></span></td>
                <td>
                  <span class="<?= $isIn?'amount-in':'amount-out' ?>">
                    <?= $isIn?'+':'-' ?><?= number_format((float)$tx['montant'],0,',',' ') ?>
                    <small style="font-size:10px"><?= $tx['devise_source'] ?></small>
                  </span>
                </td>
                <td><span class="st-badge <?= $sc ?>"><?= $sl ?></span></td>
                <td style="font-size:11.5px"><?= date('d/m/y H:i',strtotime($tx['created_at'])) ?></td>
              </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        </div>
        <?php endif; ?>
      </div>

      <!-- Transferts par paliers -->
      <?php if (!empty($tecList)): ?>
      <div class="panel">
        <div class="panel-hd">
          <div class="panel-title"><i class="fa-solid fa-arrow-right-arrow-left" style="margin-right:7px;color:var(--orange)"></i>Transferts par paliers</div>
          <a href="transferts.php?statut=tous&q=<?= urlencode($u['email']) ?>" class="panel-lnk">Voir tout</a>
        </div>
        <?php foreach ($tecList as $tec):
          $pal=(int)$tec['palier_actuel'];
          $pctFait=max(0,($pal-1))*25;
          $stMap=['en_attente_code'=>['Code requis','st-wait'],'complete'=>['Complété','st-ok'],
                  'annule'=>['Annulé','st-fail'],'expire'=>['Expiré','st-fail']];
          [$stl,$stc]=$stMap[$tec['statut']]??[$tec['statut'],'st-wait'];
        ?>
        <div style="padding:14px 18px;border-bottom:1px solid var(--border)">
          <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:8px">
            <span class="mono"><?= htmlspecialchars($tec['reference']) ?></span>
            <span class="st-badge <?= $stc ?>"><?= $stl ?></span>
          </div>
          <div style="font-size:13px;font-weight:600;margin-bottom:4px">
            Vers <?= htmlspecialchars($tec['prenom_dst'].' '.$tec['nom_dst']) ?>
            · <span style="color:var(--orange-lt)"><?= number_format((float)$tec['montant_total'],0,',',' ') ?> <?= $tec['devise_source'] ?></span>
          </div>
          <div style="display:flex;align-items:center;gap:10px">
            <span style="font-size:11.5px;color:var(--muted)">Palier <?= $pal ?>/4</span>
            <div style="flex:1;height:6px;background:rgba(255,255,255,.07);border-radius:3px;overflow:hidden">
              <div class="pal-fill" style="width:<?= $pctFait ?>%"></div>
            </div>
            <span style="font-size:11.5px;color:var(--orange-lt)"><?= $pctFait ?>%</span>
          </div>
        </div>
        <?php endforeach; ?>
      </div>
      <?php endif; ?>

    </div><!-- /col droite -->
  </div><!-- /detail-grid -->

</div>
</main>
</div>
<script src="https://cdnjs.cloudflare.com/ajax/libs/bootstrap/5.3.3/js/bootstrap.bundle.min.js"></script>
</body>
</html>