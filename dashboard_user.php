<?php
/**
 * dashboard_user.php — Tableau de bord Utilisateur BankPlus
 */

declare(strict_types=1);

ini_set('session.cookie_httponly', '1');
ini_set('session.cookie_samesite', 'Strict');

session_start();

// ✅ Timezone (corrige problème de date)
date_default_timezone_set('Africa/Porto-Novo');

// ── Sécurité accès ───────────────────────────────────────────
if (
    empty($_SESSION['auth']) ||
    $_SESSION['auth'] !== true ||
    ($_SESSION['role'] ?? '') !== 'utilisateur'
) {
    header('Location: login.php');
    exit;
}

// ── Connexion DB ─────────────────────────────────────────────
require_once __DIR__ . '/config/connect_db.php';

// Vérification PDO
if (!isset($pdo) || !$pdo instanceof PDO) {
    die('Erreur connexion base de données');
}

// ── Page active (AVANT sidebar) ──────────────────────────────
$currentPage = 'dashboard';

// ── Données utilisateur ──────────────────────────────────────
$userId   = (int)($_SESSION['user_id']   ?? 0);
$walletId = (int)($_SESSION['wallet_id'] ?? 0);

$prenom = $_SESSION['user_prenom'] ?? '';
$nom    = $_SESSION['user_nom']    ?? '';

// ── Salutation dynamique ─────────────────────────────────────
$heure = (int)date('H');
$salut = ($heure < 12)
    ? 'Bonjour'
    : (($heure < 18) ? 'Bon après-midi' : 'Bonsoir');

// ── Wallet ───────────────────────────────────────────────────
$sw = $pdo->prepare("
    SELECT w.*,
           (w.solde - w.solde_bloque) AS disponible,
           d.symbole,
           d.nom AS devise_nom
    FROM wallets w
    LEFT JOIN devises d
        ON d.code = w.devise AND d.deleted_at IS NULL
    WHERE w.id = :wid
      AND w.deleted_at IS NULL
    LIMIT 1
");

$sw->execute([':wid' => $walletId]);
$wallet = $sw->fetch(PDO::FETCH_ASSOC);

// Sécurité wallet
if (!$wallet) {
    session_destroy();
    header('Location: login.php');
    exit;
}

// ── Données wallet ───────────────────────────────────────────
$devise  = $wallet['devise']     ?? 'XOF';
$symbole = $wallet['symbole']    ?? 'XOF';

$solde  = (float)($wallet['solde']        ?? 0);
$dispo  = (float)($wallet['disponible']   ?? 0);
$bloque = (float)($wallet['solde_bloque'] ?? 0);

// ── Statistiques ─────────────────────────────────────────────
$sStat = $pdo->prepare("
    SELECT
        COUNT(*) AS total_tx,

        COALESCE(SUM(
            CASE
                WHEN wallet_destination_id = :wid1 AND statut = 'validee'
                THEN montant_converti
            END
        ),0) AS total_recu,

        COALESCE(SUM(
            CASE
                WHEN wallet_source_id = :wid2 AND statut = 'validee'
                THEN montant
            END
        ),0) AS total_envoye,

        COALESCE(SUM(
            CASE WHEN statut = 'echouee' THEN 1 ELSE 0 END
        ),0) AS tx_echouees,

        COALESCE(SUM(
            CASE
                WHEN wallet_destination_id = :wid3
                 AND statut = 'validee'
                 AND created_at >= DATE_SUB(NOW(), INTERVAL 30 DAY)
                THEN montant_converti
            END
        ),0) AS recu_30j

    FROM transactions
    WHERE (wallet_source_id = :wid4 OR wallet_destination_id = :wid5)
      AND deleted_at IS NULL
");

$sStat->execute([
    ':wid1' => $walletId,
    ':wid2' => $walletId,
    ':wid3' => $walletId,
    ':wid4' => $walletId,
    ':wid5' => $walletId
]);

// ── Transfert en cours ───────────────────────────────────────
$sTec = $pdo->prepare("
    SELECT tec.*,
           u_dst.nom    AS nom_dst,
           u_dst.prenom AS prenom_dst
    FROM transferts_en_cours tec
    JOIN wallets w_dst   ON w_dst.id = tec.wallet_destination_id
    JOIN utilisateurs u_dst ON u_dst.id = w_dst.user_id
    WHERE tec.wallet_source_id = :w
      AND tec.statut = 'en_attente_code'
      AND tec.deleted_at IS NULL
    ORDER BY tec.created_at DESC
    LIMIT 1
");

$sTec->execute([':w' => $walletId]);
$tec = $sTec->fetch(PDO::FETCH_ASSOC) ?: null;

// ── Transactions récentes ────────────────────────────────────
$stTx = $pdo->prepare("
    SELECT t.*,
           w_src.numero_compte AS num_src,
           w_dst.numero_compte AS num_dst,
           u_src.nom    AS nom_src,
           u_src.prenom AS prenom_src,
           u_dst.nom    AS nom_dst,
           u_dst.prenom AS prenom_dst
    FROM transactions t
    LEFT JOIN wallets w_src ON w_src.id = t.wallet_source_id
    LEFT JOIN wallets w_dst ON w_dst.id = t.wallet_destination_id
    LEFT JOIN utilisateurs u_src ON u_src.id = w_src.user_id
    LEFT JOIN utilisateurs u_dst ON u_dst.id = w_dst.user_id
    WHERE (t.wallet_source_id = :wid1 OR t.wallet_destination_id = :wid2)
      AND t.deleted_at IS NULL
    ORDER BY t.created_at DESC
    LIMIT 10
");

$stTx->execute([
    ':wid1' => $walletId,
    ':wid2' => $walletId
]);

$transactions = $stTx->fetchAll(PDO::FETCH_ASSOC) ?: [];

// ── Graphique (6 mois) ───────────────────────────────────────
$sGraph = $pdo->prepare("
    SELECT
        DATE_FORMAT(created_at, '%Y-%m') AS mois,

        COALESCE(SUM(
            CASE
                WHEN wallet_destination_id = :wid1 AND statut = 'validee'
                THEN montant_converti
            END
        ),0) AS recu,

        COALESCE(SUM(
            CASE
                WHEN wallet_source_id = :wid2 AND statut = 'validee'
                THEN montant
            END
        ),0) AS envoye

    FROM transactions
    WHERE (wallet_source_id = :wid3 OR wallet_destination_id = :wid4)
      AND created_at >= DATE_SUB(NOW(), INTERVAL 6 MONTH)
      AND deleted_at IS NULL
    GROUP BY mois
    ORDER BY mois ASC
");

$sGraph->execute([
    ':wid1' => $walletId,
    ':wid2' => $walletId,
    ':wid3' => $walletId,
    ':wid4' => $walletId
]);

// ── Helpers ──────────────────────────────────────────────────
function fmt(float $n, string $sym = ''): string {
    return number_format($n, 0, ',', ' ') . ($sym ? " $sym" : '');
}

function typeBadge(string $t): array {
    return [
        'virement'     => ['Virement',     'badge-blue'],
        'credit_admin' => ['Crédit admin', 'badge-green'],
        'debit_admin'  => ['Débit admin',  'badge-red'],
        'depot'        => ['Dépôt',        'badge-teal'],
        'retrait'      => ['Retrait',      'badge-orange'],
    ][$t] ?? [$t, 'badge-gray'];
}

function statutBadge(string $s): array {
    return [
        'validee'    => ['Validée',    'status-green'],
        'en_attente' => ['En attente', 'status-orange'],
        'echouee'    => ['Échouée',    'status-red'],
        'annulee'    => ['Annulée',    'status-gray'],
        'en_cours'   => ['En cours',   'status-blue'],
        'remboursee' => ['Remboursée', 'status-teal'],
    ][$s] ?? [$s, 'status-gray'];
}
?>
<!DOCTYPE html>
<html lang="fr">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width,initial-scale=1.0">
<title>BankPlus — Tableau de bord</title>
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/bootstrap/5.3.3/css/bootstrap.min.css">
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.2/css/all.min.css">
<link href="https://fonts.googleapis.com/css2?family=Syne:wght@400;600;700;800&family=DM+Sans:wght@300;400;500;600&display=swap" rel="stylesheet">
<link rel="stylesheet" href="layouts/style.css">
<style>
/* ── KPI 4 colonnes ────────────────────────────────────────── */
.kpi-grid{display:grid;grid-template-columns:repeat(4,1fr);gap:16px;margin-bottom:24px}
@media(max-width:1199px){.kpi-grid{grid-template-columns:repeat(2,1fr)}}
@media(max-width:480px) {.kpi-grid{grid-template-columns:1fr 1fr}}

.kpi-card{background:var(--bg2);border:1px solid var(--border);
  border-radius:var(--radius);padding:20px 18px;
  transition:all var(--t);position:relative;overflow:hidden}
.kpi-card:hover{border-color:var(--border2);transform:translateY(-2px);box-shadow:var(--shadow)}
.kpi-card.kc-main{
  background:linear-gradient(135deg,rgba(249,115,22,.14) 0%,var(--bg2) 60%);
  border-color:var(--border-o);}
.kpi-hd{display:flex;justify-content:space-between;align-items:flex-start;margin-bottom:14px}
.kpi-lbl{font-size:11px;font-weight:600;text-transform:uppercase;
  letter-spacing:.09em;color:var(--muted)}
.kpi-ico{width:40px;height:40px;border-radius:11px;
  display:flex;align-items:center;justify-content:center;font-size:17px;flex-shrink:0}
.ico-o{background:var(--orange-dim);color:var(--orange)}
.ico-g{background:var(--success-dim);color:var(--success)}
.ico-r{background:var(--danger-dim);color:var(--danger)}
.ico-b{background:var(--info-dim);color:var(--info)}
.kpi-val{font-family:var(--font-display);font-size:24px;font-weight:800;letter-spacing:-.02em;color:var(--text)}
.kpi-val-main{font-size:28px;
  background:linear-gradient(135deg,var(--orange-lt),var(--text));
  -webkit-background-clip:text;-webkit-text-fill-color:transparent;background-clip:text}
.kpi-tag{display:inline-flex;align-items:center;gap:5px;font-size:11px;font-weight:600;
  padding:3px 9px;border-radius:100px;margin-top:8px}
.kpi-tag-green {background:var(--success-dim);color:var(--success)}
.kpi-tag-orange{background:var(--orange-dim);color:var(--orange-lt)}
.kpi-foot{font-size:11.5px;color:var(--muted);margin-top:8px;display:flex;align-items:center;gap:5px}
.kpi-wave{position:absolute;bottom:-10px;right:-10px;width:80px;height:80px;
  border-radius:50%;background:radial-gradient(circle,rgba(249,115,22,.06),transparent 70%);
  pointer-events:none}

/* ── Layout lignes ─────────────────────────────────────────── */
.user-row{display:grid;grid-template-columns:1.6fr 1fr;gap:20px;margin-bottom:20px}
@media(max-width:1199px){.user-row{grid-template-columns:1fr}}

/* ── Dash card ─────────────────────────────────────────────── */
.dc{background:var(--bg2);border:1px solid var(--border);
  border-radius:var(--radius);overflow:hidden;margin-bottom:20px}
.dc:last-child{margin-bottom:0}
.dc-hd{display:flex;align-items:center;justify-content:space-between;
  padding:16px 20px 14px;border-bottom:1px solid var(--border)}
.dc-title{font-family:var(--font-display);font-size:15px;font-weight:700}
.dc-sub{font-size:11.5px;color:var(--muted);margin-top:2px}
.dc-body{padding:0}
.chart-area{padding:16px 20px;height:240px}

/* ── Actions rapides ───────────────────────────────────────── */
.qa-list{padding:6px 0}
.qa-item{display:flex;align-items:center;gap:13px;padding:11px 20px;
  text-decoration:none;color:var(--text2);transition:background var(--t)}
.qa-item:hover{background:rgba(255,255,255,.03);color:var(--text)}
.qa-ico{width:38px;height:38px;border-radius:10px;display:flex;align-items:center;
  justify-content:center;font-size:16px;flex-shrink:0}
.qa-ico-o {background:var(--orange-dim);color:var(--orange)}
.qa-ico-t {background:var(--teal-dim);color:var(--teal)}
.qa-ico-b {background:var(--info-dim);color:var(--info)}
.qa-ico-p {background:var(--purple-dim);color:var(--purple)}
.qa-ico-gr{background:rgba(255,255,255,.05);color:var(--text3)}
.qa-info{flex:1;min-width:0}
.qa-name{font-size:13.5px;font-weight:600;display:block;line-height:1.2}
.qa-desc{font-size:11.5px;color:var(--muted);margin-top:1px;display:block}
.qa-arr{color:var(--muted);font-size:11px;transition:transform var(--t)}
.qa-item:hover .qa-arr{transform:translateX(3px)}

/* ── Alerte transfert en cours ─────────────────────────────── */
.tec-alert{display:flex;align-items:center;gap:14px;
  background:rgba(234,179,8,.07);border:1px solid rgba(234,179,8,.25);
  border-radius:var(--radius);padding:14px 18px;margin-bottom:20px;flex-wrap:wrap}
.tec-ico{width:38px;height:38px;border-radius:10px;flex-shrink:0;
  background:var(--warning-dim);color:var(--warning);
  display:flex;align-items:center;justify-content:center;font-size:17px}
.tec-body{flex:1;min-width:200px}
.tec-body strong{display:block;font-size:13.5px;color:var(--text);margin-bottom:2px}
.tec-body span{font-size:12.5px;color:var(--text3)}
.tec-btn{display:inline-flex;align-items:center;gap:7px;padding:8px 16px;
  background:var(--warning);color:var(--bg);border-radius:8px;
  font-size:13px;font-weight:600;text-decoration:none;
  transition:all var(--t);white-space:nowrap}
.tec-btn:hover{opacity:.9;transform:translateY(-1px);color:var(--bg)}

/* ── Wallet mini card dans header ──────────────────────────── */
.wallet-strip{
  background:linear-gradient(90deg,rgba(249,115,22,.1),rgba(249,115,22,.04));
  border:1px solid var(--border-o);border-radius:var(--radius);
  padding:16px 20px;display:flex;align-items:center;
  justify-content:space-between;gap:16px;margin-bottom:20px;flex-wrap:wrap}
.ws-num{font-family:monospace;font-size:13px;color:var(--muted);letter-spacing:.1em}
.ws-status{display:flex;align-items:center;gap:6px;font-size:12px;font-weight:600;color:var(--success)}
.ws-status::before{content:'';width:7px;height:7px;border-radius:50%;
  background:var(--success);box-shadow:0 0 8px var(--success)}
.ws-actions{display:flex;gap:8px}
</style>
</head>
<body>

<div class="bp-layout">

<?php require_once __DIR__ . '/layouts/sidebar.php'; ?>

<main class="bp-main" id="bpMain">
<div class="page-body">

  <!-- ── Bandeau wallet ─────────────────────────────────────── -->
  <div class="wallet-strip">
    <div style="display:flex;align-items:center;gap:16px">
      <div style="width:42px;height:42px;border-radius:12px;
        background:linear-gradient(135deg,var(--orange-dk),var(--orange));
        display:flex;align-items:center;justify-content:center;
        font-size:19px;color:var(--bg);flex-shrink:0">
        <i class="fa-solid fa-landmark-dome"></i>
      </div>
      <div>
        <div class="ws-num"><?= htmlspecialchars($wallet['numero_compte'] ?? '—') ?></div>
        <div style="font-size:22px;font-family:var(--font-display);font-weight:800;
          letter-spacing:-.02em;margin-top:2px;
          background:linear-gradient(135deg,var(--orange-lt),var(--text));
          -webkit-background-clip:text;-webkit-text-fill-color:transparent;background-clip:text">
          <?= fmt($solde, $symbole) ?>
        </div>
      </div>
    </div>
    <div style="display:flex;align-items:center;gap:20px;flex-wrap:wrap">
      <div>
        <div style="font-size:11px;text-transform:uppercase;letter-spacing:.07em;color:var(--muted);margin-bottom:2px">Disponible</div>
        <div style="font-size:14px;font-weight:700;color:var(--success)"><?= fmt($dispo, $symbole) ?></div>
      </div>
      <?php if ($bloque > 0): ?>
      <div>
        <div style="font-size:11px;text-transform:uppercase;letter-spacing:.07em;color:var(--muted);margin-bottom:2px">Bloqué</div>
        <div style="font-size:14px;font-weight:700;color:var(--warning)"><?= fmt($bloque, $symbole) ?></div>
      </div>
      <?php endif; ?>
      <div class="ws-actions">
        <a href="virement.php" class="wa-btn wa-primary"><i class="fa-solid fa-paper-plane"></i> Envoyer</a>
        <a href="historique.php" class="wa-btn wa-ghost"><i class="fa-solid fa-clock-rotate-left"></i> Historique</a>
      </div>
    </div>
    <div class="ws-status"><?= ucfirst($wallet['statut'] ?? 'actif') ?></div>
  </div>

  <!-- ── Alerte transfert en cours ──────────────────────────── -->
  <?php if ($tec): ?>
  <div class="tec-alert">
    <div class="tec-ico"><i class="fa-solid fa-triangle-exclamation"></i></div>
    <div class="tec-body">
      <strong>Transfert en attente — <?= htmlspecialchars($tec['reference']) ?></strong>
      <span>
        Palier <?= (int)$tec['palier_actuel'] ?>/4 · Destinataire :
        <?= htmlspecialchars(($tec['prenom_dst'] ?? '') . ' ' . ($tec['nom_dst'] ?? '')) ?>
        · <?= fmt((float)$tec['montant_total'], $tec['devise_source']) ?>
        <br>Contactez un administrateur pour obtenir votre code de continuation.
      </span>
    </div>
    <a href="valider_code.php?ref=<?= urlencode($tec['reference']) ?>" class="tec-btn">
      <i class="fa-solid fa-key"></i> Saisir le code
    </a>
  </div>
  <?php endif; ?>

  <!-- ── KPI Cards ──────────────────────────────────────────── -->
  <div class="kpi-grid">

    <div class="kpi-card kc-main">
      <div class="kpi-hd">
        <span class="kpi-lbl">Solde total</span>
        <div class="kpi-ico ico-o"><i class="fa-solid fa-wallet"></i></div>
      </div>
      <div class="kpi-val kpi-val-main"><?= fmt($solde, $symbole) ?></div>
      <div>
        <span class="kpi-tag kpi-tag-green">
          <i class="fa-solid fa-circle-check"></i> Dispo : <?= fmt($dispo, $symbole) ?>
        </span>
      </div>
      <div class="kpi-wave"></div>
    </div>

    <div class="kpi-card">
      <div class="kpi-hd">
        <span class="kpi-lbl">Total reçu</span>
        <div class="kpi-ico ico-g"><i class="fa-solid fa-arrow-down-to-line"></i></div>
      </div>
      <div class="kpi-val"><?= fmt((float)($stats['total_recu']??0), $symbole) ?></div>
      <div class="kpi-foot">
        <i class="fa-solid fa-arrow-trend-up" style="color:var(--success)"></i>
        Crédits + virements reçus
      </div>
    </div>

    <div class="kpi-card">
      <div class="kpi-hd">
        <span class="kpi-lbl">Total envoyé</span>
        <div class="kpi-ico ico-r"><i class="fa-solid fa-arrow-up-from-line"></i></div>
      </div>
      <div class="kpi-val"><?= fmt((float)($stats['total_envoye']??0), $symbole) ?></div>
      <div class="kpi-foot">
        <i class="fa-solid fa-arrows-up-down" style="color:var(--muted)"></i>
        Virements sortants
      </div>
    </div>

    <div class="kpi-card">
      <div class="kpi-hd">
        <span class="kpi-lbl">Transactions</span>
        <div class="kpi-ico ico-b"><i class="fa-solid fa-receipt"></i></div>
      </div>
      <div class="kpi-val"><?= number_format((int)($stats['total_tx']??0)) ?></div>
      <div class="kpi-foot">
        <?php if ((int)($stats['tx_echouees']??0) > 0): ?>
          <i class="fa-solid fa-circle-xmark" style="color:var(--danger)"></i>
          <?= (int)$stats['tx_echouees'] ?> échouée(s)
        <?php else: ?>
          <i class="fa-solid fa-circle-check" style="color:var(--success)"></i> Aucune erreur
        <?php endif; ?>
      </div>
    </div>

  </div><!-- /.kpi-grid -->

  <!-- ── Graphique + Actions rapides ───────────────────────── -->
  <div class="user-row">

    <div class="dc">
      <div class="dc-hd">
        <div>
          <div class="dc-title">Activité — 6 derniers mois</div>
          <div class="dc-sub">Flux entrants et sortants en <?= htmlspecialchars($devise) ?></div>
        </div>
        <select class="select-sm" id="chartPeriod">
          <option value="6">6 mois</option>
          <option value="3">3 mois</option>
        </select>
      </div>
      <div class="chart-area"><canvas id="activityChart"></canvas></div>
    </div>

    <div class="dc">
      <div class="dc-hd">
        <div class="dc-title">Actions rapides</div>
      </div>
      <div class="qa-list">
        <a href="virement.php" class="qa-item">
          <div class="qa-ico qa-ico-o"><i class="fa-solid fa-paper-plane"></i></div>
          <div class="qa-info"><span class="qa-name">Virement</span><span class="qa-desc">Envoyer des fonds</span></div>
          <i class="fa-solid fa-chevron-right qa-arr"></i>
        </a>
        <a href="historique.php" class="qa-item">
          <div class="qa-ico qa-ico-t"><i class="fa-solid fa-clock-rotate-left"></i></div>
          <div class="qa-info"><span class="qa-name">Historique</span><span class="qa-desc">Toutes les opérations</span></div>
          <i class="fa-solid fa-chevron-right qa-arr"></i>
        </a>
        <a href="devises.php" class="qa-item">
          <div class="qa-ico qa-ico-b"><i class="fa-solid fa-coins"></i></div>
          <div class="qa-info"><span class="qa-name">Devises</span><span class="qa-desc">Taux de change</span></div>
          <i class="fa-solid fa-chevron-right qa-arr"></i>
        </a>
        <a href="profil.php" class="qa-item">
          <div class="qa-ico qa-ico-p"><i class="fa-solid fa-circle-user"></i></div>
          <div class="qa-info"><span class="qa-name">Mon profil</span><span class="qa-desc">Paramètres du compte</span></div>
          <i class="fa-solid fa-chevron-right qa-arr"></i>
        </a>
        <a href="support.php" class="qa-item">
          <div class="qa-ico qa-ico-gr"><i class="fa-solid fa-headset"></i></div>
          <div class="qa-info"><span class="qa-name">Support</span><span class="qa-desc">Besoin d'aide ?</span></div>
          <i class="fa-solid fa-chevron-right qa-arr"></i>
        </a>
      </div>
    </div>

  </div><!-- /.user-row -->

  <!-- ── Dernières transactions ─────────────────────────────── -->
  <div class="dc">
    <div class="dc-hd">
      <div>
        <div class="dc-title">Dernières transactions</div>
        <div class="dc-sub">10 opérations les plus récentes</div>
      </div>
      <a href="historique.php" class="btn-link-orange">
        Voir tout <i class="fa-solid fa-arrow-right"></i>
      </a>
    </div>

    <?php if (empty($transactions)): ?>
    <div class="empty-state">
      <i class="fa-regular fa-folder-open"></i>
      <p>Aucune transaction pour le moment.</p>
      <a href="virement.php" class="btn-orange-sm">
        <i class="fa-solid fa-paper-plane"></i> Faire un virement
      </a>
    </div>
    <?php else: ?>
    <div class="table-responsive">
      <table class="bp-table">
        <thead>
          <tr>
            <th>Référence</th><th>Type</th><th>Contrepartie</th>
            <th>Montant</th><th>Statut</th><th>Date</th>
          </tr>
        </thead>
        <tbody>
          <?php foreach ($transactions as $tx):
            $isIn  = ($tx['wallet_destination_id'] == $walletId);
            $isAdm = in_array($tx['type'], ['credit_admin', 'debit_admin']);
            $contre = $isAdm
              ? 'Administrateur'
              : ($isIn
                ? htmlspecialchars(trim(($tx['prenom_src']??'').' '.($tx['nom_src']??'')))
                : htmlspecialchars(trim(($tx['prenom_dst']??'').' '.($tx['nom_dst']??''))));
            [$tl, $tc] = typeBadge($tx['type']);
            [$sl, $sc] = statutBadge($tx['statut']);
          ?>
          <tr class="bp-table-row">
            <td><span class="tx-ref"><?= htmlspecialchars(substr($tx['reference'],0,16)) ?>…</span></td>
            <td><span class="badge-pill <?= $tc ?>"><?= $tl ?></span></td>
            <td>
              <div class="tx-party">
                <div class="tx-avatar"><?= strtoupper(substr($contre ?: '??', 0, 2)) ?></div>
                <span style="font-size:13px"><?= $contre ?: '—' ?></span>
              </div>
            </td>
            <td>
              <span class="tx-amount <?= $isIn ? 'amount-in' : 'amount-out' ?>">
                <?= $isIn ? '+' : '-' ?><?= number_format((float)$tx['montant'], 0, ',', ' ') ?>
                <small><?= htmlspecialchars($tx['devise_source']) ?></small>
              </span>
            </td>
            <td><span class="status-dot <?= $sc ?>"><?= $sl ?></span></td>
            <td>
              <span class="tx-date">
                <?= date('d/m/Y', strtotime($tx['created_at'])) ?><br>
                <small><?= date('H:i', strtotime($tx['created_at'])) ?></small>
              </span>
            </td>
          </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
    <?php endif; ?>
  </div>

</div><!-- /.page-body -->
</main>

</div><!-- /.bp-layout -->

<script src="https://cdnjs.cloudflare.com/ajax/libs/bootstrap/5.3.3/js/bootstrap.bundle.min.js"></script>
<script src="https://cdnjs.cloudflare.com/ajax/libs/Chart.js/4.4.1/chart.umd.min.js"></script>
<script>
(function(){
  const gd=<?= json_encode($graphData) ?>;
  if(!gd.length) return;
  const lbl=gd.map(r=>{const[y,m]=r.mois.split('-');return new Date(y,m-1).toLocaleString('fr-FR',{month:'short',year:'2-digit'})});
  const rec=gd.map(r=>parseFloat(r.recu)||0);
  const env=gd.map(r=>parseFloat(r.envoye)||0);
  const cfg={responsive:true,maintainAspectRatio:false,
    plugins:{legend:{labels:{color:'rgba(255,255,255,.55)',font:{size:11}}},
      tooltip:{callbacks:{label:c=>c.dataset.label+' : '+new Intl.NumberFormat('fr-FR').format(c.raw)+' <?= htmlspecialchars($devise) ?>'}}},
    scales:{
      x:{grid:{color:'rgba(255,255,255,.04)'},ticks:{color:'rgba(255,255,255,.45)',font:{size:11}}},
      y:{grid:{color:'rgba(255,255,255,.04)'},ticks:{color:'rgba(255,255,255,.45)',font:{size:11},
          callback:v=>new Intl.NumberFormat('fr-FR',{notation:'compact'}).format(v)}}
    }};
  const chart=new Chart(document.getElementById('activityChart').getContext('2d'),{
    type:'bar',
    data:{labels:lbl,datasets:[
      {label:'Reçu',data:rec,backgroundColor:'rgba(34,197,94,.7)',borderRadius:5,borderSkipped:false},
      {label:'Envoyé',data:env,backgroundColor:'rgba(249,115,22,.7)',borderRadius:5,borderSkipped:false}
    ]},options:cfg});
  document.getElementById('chartPeriod')?.addEventListener('change',function(){
    const n=parseInt(this.value),s=gd.length-n;
    chart.data.labels=lbl.slice(s);
    chart.data.datasets[0].data=rec.slice(s);
    chart.data.datasets[1].data=env.slice(s);
    chart.update();
  });
})();
</script>
</body>
</html>