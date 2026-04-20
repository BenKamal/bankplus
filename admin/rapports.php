<?php
/**
 * admin/rapports.php — Rapports & Analytiques BankPlus
 */
declare(strict_types=1);
ini_set('session.cookie_httponly', '1');
ini_set('session.cookie_samesite', 'Strict');
session_start();

if (empty($_SESSION['auth']) || $_SESSION['auth'] !== true || ($_SESSION['role'] ?? '') !== 'admin') {
    header('Location: ../login.php'); exit;
}

require_once __DIR__ . '/../config/connect_db.php';
$currentPage = 'rapports';

// ── Paramètres période ────────────────────────────────────────
$periodes = ['7'=>'7 jours','30'=>'30 jours','90'=>'90 jours','365'=>'12 mois'];
$periode  = array_key_exists($_GET['periode'] ?? '', $periodes) ? $_GET['periode'] : '30';
$dateDebut= $_GET['debut'] ?? date('Y-m-d', strtotime("-{$periode} days"));
$dateFin  = $_GET['fin']   ?? date('Y-m-d');
// Sécuriser les dates
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateDebut)) $dateDebut = date('Y-m-d', strtotime('-30 days'));
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateFin))   $dateFin   = date('Y-m-d');

// ── KPIs globaux ──────────────────────────────────────────────
$kpi = $pdo->query("
    SELECT
      (SELECT COUNT(*) FROM utilisateurs WHERE deleted_at IS NULL)                    AS total_users,
      (SELECT COUNT(*) FROM utilisateurs WHERE statut='actif' AND deleted_at IS NULL) AS users_actifs,
      (SELECT COUNT(*) FROM utilisateurs
       WHERE created_at >= DATE_SUB(NOW(),INTERVAL 30 DAY) AND deleted_at IS NULL)    AS new_users_30j,
      (SELECT COALESCE(SUM(solde),0) FROM wallets WHERE deleted_at IS NULL)            AS volume_total,
      (SELECT COUNT(*) FROM transactions WHERE deleted_at IS NULL)                    AS total_tx,
      (SELECT COALESCE(SUM(montant),0) FROM transactions
       WHERE statut='validee' AND deleted_at IS NULL)                                 AS volume_valide,
      (SELECT COUNT(*) FROM transactions WHERE statut='validee' AND deleted_at IS NULL) AS tx_validees,
      (SELECT COUNT(*) FROM transactions WHERE statut='echouee' AND deleted_at IS NULL) AS tx_echouees,
      (SELECT COUNT(*) FROM transactions
       WHERE created_at >= DATE_SUB(NOW(),INTERVAL 7 DAY) AND deleted_at IS NULL)    AS tx_7j,
      (SELECT COUNT(*) FROM transactions WHERE DATE(created_at)=CURDATE() AND deleted_at IS NULL) AS tx_today
")->fetch(PDO::FETCH_ASSOC) ?: [];

// ── Évolution transactions ────────────────────────────────────
$evolTx = $pdo->prepare("
    SELECT DATE(created_at) AS jour,
           COUNT(*) AS nb,
           SUM(CASE WHEN statut='validee' THEN montant ELSE 0 END) AS volume,
           SUM(CASE WHEN statut='echouee' THEN 1 ELSE 0 END) AS echecs
    FROM transactions
    WHERE DATE(created_at) BETWEEN :d AND :f AND deleted_at IS NULL
    GROUP BY jour ORDER BY jour ASC
");
$evolTx->execute([':d' => $dateDebut, ':f' => $dateFin]);
$evolData = $evolTx->fetchAll(PDO::FETCH_ASSOC) ?: [];

// ── Inscriptions par jour ─────────────────────────────────────
$evolUsers = $pdo->prepare("
    SELECT DATE(created_at) AS jour, COUNT(*) AS nb
    FROM utilisateurs
    WHERE DATE(created_at) BETWEEN :d AND :f AND deleted_at IS NULL
    GROUP BY jour ORDER BY jour ASC
");
$evolUsers->execute([':d' => $dateDebut, ':f' => $dateFin]);
$usersData = $evolUsers->fetchAll(PDO::FETCH_ASSOC) ?: [];

// ── Répartition par type ──────────────────────────────────────
$byType = $pdo->query("
    SELECT type, COUNT(*) AS nb,
           SUM(CASE WHEN statut='validee' THEN montant ELSE 0 END) AS volume
    FROM transactions WHERE deleted_at IS NULL
    GROUP BY type ORDER BY nb DESC
")->fetchAll(PDO::FETCH_ASSOC) ?: [];

// ── Top 10 utilisateurs ───────────────────────────────────────
$topUsers = $pdo->query("
    SELECT u.nom, u.prenom, u.email, u.type_compte,
           w.solde, w.devise,
           COUNT(DISTINCT t.id) AS nb_tx
    FROM utilisateurs u
    JOIN wallets w ON w.user_id=u.id AND w.deleted_at IS NULL
    LEFT JOIN transactions t ON (t.wallet_source_id=w.id OR t.wallet_destination_id=w.id)
                               AND t.deleted_at IS NULL
    WHERE u.deleted_at IS NULL AND u.statut='actif'
    GROUP BY u.id, w.id
    ORDER BY w.solde DESC LIMIT 10
")->fetchAll(PDO::FETCH_ASSOC) ?: [];

// ── Répartition devises ───────────────────────────────────────
$byDevise = $pdo->query("
    SELECT w.devise, COUNT(*) AS nb_wallets,
           COALESCE(SUM(w.solde),0) AS volume_total, d.symbole
    FROM wallets w
    LEFT JOIN devises d ON d.code=w.devise
    WHERE w.deleted_at IS NULL
    GROUP BY w.devise ORDER BY volume_total DESC
")->fetchAll(PDO::FETCH_ASSOC) ?: [];

$totalTx      = (int)($kpi['total_tx']     ?? 0);
$txValidees   = (int)($kpi['tx_validees']  ?? 0);
$txEchouees   = (int)($kpi['tx_echouees']  ?? 0);
$txSuccesRate = $totalTx > 0 ? round($txValidees / $totalTx * 100, 1) : 0;

function fmt(float $n): string { return number_format($n, 0, ',', ' '); }
function fmtM(float $n): string {
    if ($n>=1e9) return number_format($n/1e9,1,',','').'G';
    if ($n>=1e6) return number_format($n/1e6,1,',','').'M';
    if ($n>=1e3) return number_format($n/1e3,1,',','').'K';
    return fmt($n);
}
?>
<!DOCTYPE html>
<html lang="fr">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width,initial-scale=1.0">
<title>BankPlus Admin — Rapports</title>
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/bootstrap/5.3.3/css/bootstrap.min.css">
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.2/css/all.min.css">
<link href="https://fonts.googleapis.com/css2?family=Syne:wght@400;600;700;800&family=DM+Sans:wght@300;400;500;600&display=swap" rel="stylesheet">
<link rel="stylesheet" href="../layouts/style.css">
<style>
/* ── KPI Row ───────────────────────────────────────────────── */
.kpi-row{display:grid;grid-template-columns:repeat(4,1fr);gap:16px;margin-bottom:22px}
@media(max-width:1199px){.kpi-row{grid-template-columns:repeat(2,1fr)}}
@media(max-width:575px) {.kpi-row{grid-template-columns:1fr 1fr}}

.kc{background:var(--bg2);border:1px solid var(--border);border-radius:var(--radius);
  padding:20px 18px;transition:all var(--t);position:relative;overflow:hidden}
.kc:hover{border-color:var(--border2);transform:translateY(-2px);box-shadow:var(--shadow)}
.kc::after{content:'';position:absolute;top:0;left:0;right:0;height:2px;
  border-radius:2px 2px 0 0;background:var(--kc-c,var(--orange));opacity:.55}
.kc-hd{display:flex;justify-content:space-between;align-items:flex-start;margin-bottom:12px}
.kc-lbl{font-size:10.5px;font-weight:700;text-transform:uppercase;letter-spacing:.09em;color:var(--muted)}
.kc-ico{width:36px;height:36px;border-radius:9px;display:flex;align-items:center;
  justify-content:center;font-size:15px;flex-shrink:0}
.kc-val{font-family:var(--font-display);font-size:26px;font-weight:800;letter-spacing:-.02em}
.kc-trend{display:inline-flex;align-items:center;gap:5px;font-size:11.5px;font-weight:600;
  margin-top:6px;padding:2px 8px;border-radius:100px}
.tr-up  {background:var(--success-dim);color:var(--success)}
.tr-flat{background:rgba(255,255,255,.06);color:var(--muted)}

/* ── Période ────────────────────────────────────────────────── */
.period-bar{display:flex;align-items:center;gap:8px;margin-bottom:20px;flex-wrap:wrap}
.pb-btn{padding:7px 16px;border-radius:100px;font-size:12.5px;font-weight:600;
  border:1px solid var(--border);background:rgba(255,255,255,.03);
  color:var(--text3);text-decoration:none;transition:all var(--t);white-space:nowrap}
.pb-btn:hover{border-color:var(--border2);color:var(--text)}
.pb-btn.active{background:var(--orange-dim);border-color:var(--border-o);color:var(--orange-lt)}
.pb-custom{display:flex;align-items:center;gap:6px;flex-wrap:wrap}
.pb-inp{background:var(--bg3);border:1px solid var(--border);border-radius:8px;
  color:var(--text);font-size:12.5px;padding:7px 10px;outline:none;
  transition:border-color var(--t);font-family:var(--font-body)}
.pb-inp:focus{border-color:var(--border-o)}
.pb-sub{background:var(--orange);border:none;border-radius:8px;color:var(--bg);
  padding:7px 13px;font-size:12.5px;font-weight:600;cursor:pointer}

/* ── Graphiques ─────────────────────────────────────────────── */
.chart-grid{display:grid;grid-template-columns:1.6fr 1fr;gap:20px;margin-bottom:20px}
@media(max-width:1199px){.chart-grid{grid-template-columns:1fr}}
.data-grid{display:grid;grid-template-columns:1fr 1fr;gap:20px;margin-bottom:20px}
@media(max-width:1199px){.data-grid{grid-template-columns:1fr}}

.panel{background:var(--bg2);border:1px solid var(--border);border-radius:var(--radius-lg);overflow:hidden}
.panel-hd{display:flex;align-items:center;justify-content:space-between;
  padding:16px 20px 14px;border-bottom:1px solid var(--border)}
.panel-title{font-family:var(--font-display);font-size:15px;font-weight:700}
.panel-sub{font-size:11.5px;color:var(--muted);margin-top:2px}
.chart-wrap{padding:16px 20px;height:260px}

.select-sm{background:var(--bg3);border:1px solid var(--border2);border-radius:7px;
  color:var(--text2);font-size:12px;padding:5px 10px;outline:none;cursor:pointer;
  transition:border-color var(--t);font-family:var(--font-body)}
.select-sm:focus{border-color:var(--border-o)}

/* ── Gauge ──────────────────────────────────────────────────── */
.gauge-wrap{display:flex;flex-direction:column;align-items:center;padding:22px 20px;gap:14px}
.gauge-ring{position:relative;width:130px;height:130px}
.gs{width:130px;height:130px;transform:rotate(-90deg)}
.g-track{fill:none;stroke:rgba(255,255,255,.06);stroke-width:11;stroke-linecap:round}
.g-fill {fill:none;stroke-width:11;stroke-linecap:round}
.g-center{position:absolute;inset:0;display:flex;flex-direction:column;
  align-items:center;justify-content:center}
.g-pct{font-family:var(--font-display);font-size:24px;font-weight:800}
.g-lbl{font-size:11px;color:var(--muted)}
.gauge-stats{display:flex;gap:22px;text-align:center}
.gs-val{font-family:var(--font-display);font-size:18px;font-weight:700}
.gs-lbl{font-size:10.5px;text-transform:uppercase;letter-spacing:.07em;color:var(--muted);margin-top:2px}

/* ── Types ──────────────────────────────────────────────────── */
.type-row{display:flex;align-items:center;gap:11px;padding:10px 18px;border-bottom:1px solid var(--border)}
.type-row:last-child{border-bottom:none}
.type-ico{width:30px;height:30px;border-radius:8px;display:flex;align-items:center;
  justify-content:center;font-size:12px;flex-shrink:0}
.type-bar-wrap{flex:1;height:5px;background:rgba(255,255,255,.07);border-radius:3px;overflow:hidden}
.type-bar{height:100%;border-radius:3px}
.type-nb{font-family:var(--font-display);font-size:14px;font-weight:700;min-width:40px;text-align:right}

/* ── Top users table ────────────────────────────────────────── */
.top-table{width:100%;border-collapse:collapse}
.top-table th{font-size:10px;font-weight:700;text-transform:uppercase;letter-spacing:.09em;
  color:var(--muted);padding:9px 16px;text-align:left;border-bottom:1px solid var(--border)}
.top-table td{padding:11px 16px;font-size:12.5px;border-bottom:1px solid var(--border);vertical-align:middle}
.top-table tr:last-child td{border-bottom:none}
.top-table tr:hover td{background:rgba(255,255,255,.02)}
.rank{width:26px;height:26px;border-radius:7px;display:flex;align-items:center;
  justify-content:center;font-family:var(--font-display);font-size:12px;font-weight:800}
.r1{background:linear-gradient(135deg,#F59E0B,#FCD34D);color:#0D0F14}
.r2{background:linear-gradient(135deg,#9CA3AF,#D1D5DB);color:#0D0F14}
.r3{background:linear-gradient(135deg,#B45309,#D97706);color:#0D0F14}
.rn{background:rgba(255,255,255,.07);color:var(--muted)}

/* ── Devises ────────────────────────────────────────────────── */
.dev-row{display:flex;align-items:center;gap:12px;padding:11px 18px;border-bottom:1px solid var(--border)}
.dev-row:last-child{border-bottom:none}
.dev-code{font-family:var(--font-display);font-size:14px;font-weight:800;
  color:var(--orange-lt);min-width:48px}
.dev-bar-wrap{flex:1;height:5px;background:rgba(255,255,255,.07);border-radius:3px;overflow:hidden}
.dev-bar{height:100%;border-radius:3px;background:linear-gradient(90deg,var(--orange-dk),var(--orange))}

/* ── Export ─────────────────────────────────────────────────── */
.exp-bar{display:flex;gap:7px;flex-wrap:wrap}
.exp-btn{display:inline-flex;align-items:center;gap:6px;padding:7px 14px;border-radius:8px;
  font-size:12.5px;font-weight:600;border:1px solid var(--border);
  background:rgba(255,255,255,.04);color:var(--text2);cursor:pointer;
  transition:all var(--t);text-decoration:none}
.exp-btn:hover{background:rgba(255,255,255,.08);color:var(--text)}
</style>
</head>
<body>
<div class="bp-layout">
<?php require_once __DIR__ . '/../layouts/sidebar.php'; ?>

<main class="bp-main">
<div class="page-body">

  <!-- ── Période + Export ──────────────────────────────────── -->
  <div style="display:flex;align-items:center;justify-content:space-between;
    flex-wrap:wrap;gap:12px;margin-bottom:20px">
    <div class="period-bar" style="margin-bottom:0">
      <?php foreach ($periodes as $j=>$l): ?>
      <a href="?periode=<?= $j ?>"
         class="pb-btn <?= $periode===$j&&empty($_GET['debut'])?'active':'' ?>"><?= $l ?></a>
      <?php endforeach; ?>
      <form method="GET" class="pb-custom">
        <input type="date" name="debut" value="<?= htmlspecialchars($dateDebut) ?>" class="pb-inp">
        <span style="font-size:12px;color:var(--muted)">→</span>
        <input type="date" name="fin"   value="<?= htmlspecialchars($dateFin) ?>"   class="pb-inp">
        <button type="submit" class="pb-sub"><i class="fa-solid fa-magnifying-glass"></i></button>
      </form>
    </div>
    <div class="exp-bar">
      <button onclick="exportCSV()" class="exp-btn">
        <i class="fa-solid fa-file-csv"></i> Export CSV
      </button>
      <button onclick="window.print()" class="exp-btn">
        <i class="fa-solid fa-print"></i> Imprimer
      </button>
    </div>
  </div>

  <!-- ── KPIs ──────────────────────────────────────────────── -->
  <div class="kpi-row">
    <div class="kc" style="--kc-c:var(--orange)">
      <div class="kc-hd">
        <span class="kc-lbl">Utilisateurs actifs</span>
        <div class="kc-ico" style="background:var(--orange-dim);color:var(--orange)">
          <i class="fa-solid fa-users"></i>
        </div>
      </div>
      <div class="kc-val"><?= fmt((int)($kpi['users_actifs']??0)) ?></div>
      <div class="kc-trend tr-up">
        <i class="fa-solid fa-arrow-trend-up" style="font-size:9px"></i>
        +<?= fmt((int)($kpi['new_users_30j']??0)) ?> ce mois
      </div>
    </div>

    <div class="kc" style="--kc-c:var(--teal)">
      <div class="kc-hd">
        <span class="kc-lbl">Volume wallets</span>
        <div class="kc-ico" style="background:var(--teal-dim);color:var(--teal)">
          <i class="fa-solid fa-vault"></i>
        </div>
      </div>
      <div class="kc-val"><?= fmtM((float)($kpi['volume_total']??0)) ?></div>
      <div class="kc-trend tr-flat"><i class="fa-solid fa-coins" style="font-size:9px"></i> XOF total</div>
    </div>

    <div class="kc" style="--kc-c:var(--success)">
      <div class="kc-hd">
        <span class="kc-lbl">Volume validé</span>
        <div class="kc-ico" style="background:var(--success-dim);color:var(--success)">
          <i class="fa-solid fa-circle-check"></i>
        </div>
      </div>
      <div class="kc-val"><?= fmtM((float)($kpi['volume_valide']??0)) ?></div>
      <div class="kc-trend tr-up">
        <i class="fa-solid fa-receipt" style="font-size:9px"></i>
        <?= fmt((int)($kpi['tx_today']??0)) ?> aujourd'hui
      </div>
    </div>

    <div class="kc" style="--kc-c:var(--purple)">
      <div class="kc-hd">
        <span class="kc-lbl">Transactions</span>
        <div class="kc-ico" style="background:var(--purple-dim);color:var(--purple)">
          <i class="fa-solid fa-chart-simple"></i>
        </div>
      </div>
      <div class="kc-val"><?= fmt((int)($kpi['total_tx']??0)) ?></div>
      <div class="kc-trend tr-up">
        <i class="fa-solid fa-clock" style="font-size:9px"></i>
        <?= fmt((int)($kpi['tx_7j']??0)) ?> cette semaine
      </div>
    </div>
  </div>

  <!-- ── Graphique évolution + Taux de succès ─────────────── -->
  <div class="chart-grid">

    <div class="panel">
      <div class="panel-hd">
        <div>
          <div class="panel-title">Activité du <?= htmlspecialchars($dateDebut) ?> au <?= htmlspecialchars($dateFin) ?></div>
          <div class="panel-sub">Transactions par jour</div>
        </div>
        <select id="chartMetric" class="select-sm" onchange="switchMetric(this.value)">
          <option value="nb">Nombre</option>
          <option value="volume">Volume XOF</option>
          <option value="echecs">Échecs</option>
        </select>
      </div>
      <div class="chart-wrap"><canvas id="chartEvol"></canvas></div>
    </div>

    <div class="panel">
      <div class="panel-hd"><div class="panel-title">Taux de succès</div></div>
      <?php
      $c = 2 * M_PI * 50;
      $off = $c * (1 - $txSuccesRate / 100);
      $gc  = $txSuccesRate >= 90 ? '#22C55E' : ($txSuccesRate >= 70 ? '#EAB308' : '#EF4444');
      $gl  = $txSuccesRate >= 90 ? 'Excellent' : ($txSuccesRate >= 70 ? 'Moyen' : 'Faible');
      ?>
      <div class="gauge-wrap">
        <div class="gauge-ring">
          <svg class="gs" viewBox="0 0 120 120">
            <circle class="g-track" cx="60" cy="60" r="50"/>
            <circle class="g-fill" cx="60" cy="60" r="50"
                    stroke="<?= $gc ?>"
                    stroke-dasharray="<?= $c ?>"
                    stroke-dashoffset="<?= $off ?>"/>
          </svg>
          <div class="g-center">
            <div class="g-pct" style="color:<?= $gc ?>"><?= $txSuccesRate ?>%</div>
            <div class="g-lbl"><?= $gl ?></div>
          </div>
        </div>
        <div class="gauge-stats">
          <div>
            <div class="gs-val" style="color:var(--success)"><?= fmt($txValidees) ?></div>
            <div class="gs-lbl">Validées</div>
          </div>
          <div>
            <div class="gs-val" style="color:var(--danger)"><?= fmt($txEchouees) ?></div>
            <div class="gs-lbl">Échouées</div>
          </div>
          <div>
            <div class="gs-val"><?= fmt($totalTx - $txValidees - $txEchouees) ?></div>
            <div class="gs-lbl">Autres</div>
          </div>
        </div>
      </div>
    </div>

  </div>

  <!-- ── Inscriptions + Types ──────────────────────────────── -->
  <div class="chart-grid">

    <div class="panel">
      <div class="panel-hd">
        <div class="panel-title">Inscriptions</div>
        <div class="panel-sub">Nouveaux comptes sur la période</div>
      </div>
      <div class="chart-wrap"><canvas id="chartUsers"></canvas></div>
    </div>

    <div class="panel">
      <div class="panel-hd">
        <div class="panel-title">Par type d'opération</div>
        <div class="panel-sub">Nombre et volume</div>
      </div>
      <?php
      $typeMap=[
        'virement'=>['Virement','fa-paper-plane','var(--info)','var(--info-dim)'],
        'credit_admin'=>['Crédit admin','fa-coins','var(--success)','var(--success-dim)'],
        'debit_admin' =>['Débit admin','fa-arrow-up','var(--danger)','var(--danger-dim)'],
        'depot'       =>['Dépôt','fa-arrow-down','var(--teal)','var(--teal-dim)'],
        'retrait'     =>['Retrait','fa-arrow-right','var(--warning)','var(--warning-dim)'],
      ];
      $maxNb = max(array_column($byType,'nb') ?: [1]);
      foreach ($byType as $bt):
        [$tl,$ti,$tc,$tbg] = $typeMap[$bt['type']] ?? [$bt['type'],'fa-circle','var(--muted)','rgba(255,255,255,.06)'];
      ?>
      <div class="type-row">
        <div class="type-ico" style="background:<?= $tbg ?>;color:<?= $tc ?>">
          <i class="fa-solid <?= $ti ?>"></i>
        </div>
        <div style="flex:1;min-width:0">
          <div style="display:flex;justify-content:space-between;margin-bottom:5px">
            <span style="font-size:13px;font-weight:600"><?= $tl ?></span>
            <span style="font-size:11.5px;color:var(--muted)"><?= fmtM((float)$bt['volume']) ?></span>
          </div>
          <div class="type-bar-wrap">
            <div class="type-bar" style="width:<?= round($bt['nb']/$maxNb*100) ?>%;background:<?= $tc ?>"></div>
          </div>
        </div>
        <div class="type-nb" style="color:<?= $tc ?>"><?= fmt((int)$bt['nb']) ?></div>
      </div>
      <?php endforeach; ?>
    </div>
  </div>

  <!-- ── Top utilisateurs + Répartition devises ─────────────── -->
  <div class="data-grid">

    <div class="panel">
      <div class="panel-hd">
        <div class="panel-title">Top 10 — Solde wallet</div>
        <div class="panel-sub">Utilisateurs actifs par solde</div>
      </div>
      <table class="top-table">
        <thead>
          <tr><th>#</th><th>Utilisateur</th><th>Type</th><th>Solde</th><th>Transactions</th></tr>
        </thead>
        <tbody>
          <?php foreach ($topUsers as $i=>$u): ?>
          <tr>
            <td><div class="rank <?= ['r1','r2','r3'][$i] ?? 'rn' ?>"><?= $i+1 ?></div></td>
            <td>
              <div style="font-size:13px;font-weight:600"><?= htmlspecialchars($u['prenom'].' '.$u['nom']) ?></div>
              <div style="font-size:11px;color:var(--muted)"><?= htmlspecialchars($u['email']) ?></div>
            </td>
            <td>
              <span style="font-size:11px;font-weight:600;padding:2px 8px;border-radius:100px;
                background:<?= ['standard'=>'var(--orange-dim)','premium'=>'var(--info-dim)','entreprise'=>'var(--purple-dim)'][$u['type_compte']]??'rgba(255,255,255,.06)' ?>;
                color:<?= ['standard'=>'var(--orange-lt)','premium'=>'var(--info)','entreprise'=>'var(--purple)'][$u['type_compte']]??'var(--muted)' ?>">
                <?= ucfirst($u['type_compte']) ?>
              </span>
            </td>
            <td>
              <span style="font-family:var(--font-display);font-size:14px;font-weight:700;color:var(--orange-lt)">
                <?= fmtM((float)$u['solde']) ?>
              </span>
              <small style="font-size:10px;color:var(--muted)"> <?= $u['devise'] ?></small>
            </td>
            <td><span style="font-family:var(--font-display);font-size:14px;font-weight:700"><?= fmt((int)$u['nb_tx']) ?></span></td>
          </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>

    <div class="panel">
      <div class="panel-hd">
        <div class="panel-title">Répartition par devise</div>
        <div class="panel-sub">Volume et wallets actifs</div>
      </div>
      <?php $maxVol = max(array_column($byDevise,'volume_total') ?: [1]); ?>
      <?php foreach ($byDevise as $d): ?>
      <div class="dev-row">
        <div class="dev-code"><?= htmlspecialchars($d['devise']) ?></div>
        <div style="flex:1;min-width:0">
          <div style="display:flex;justify-content:space-between;margin-bottom:5px">
            <span style="font-size:12px;font-weight:600"><?= fmt((int)$d['nb_wallets']) ?> wallets</span>
            <span style="font-size:11.5px;color:var(--muted)"><?= fmtM((float)$d['volume_total']) ?></span>
          </div>
          <div class="dev-bar-wrap">
            <div class="dev-bar" style="width:<?= round($d['volume_total']/$maxVol*100) ?>%"></div>
          </div>
        </div>
        <span style="font-size:11px;color:var(--muted);min-width:32px;text-align:right">
          <?= htmlspecialchars($d['symbole']??'') ?>
        </span>
      </div>
      <?php endforeach; ?>
    </div>

  </div>

</div>
</main>
</div>

<script src="https://cdnjs.cloudflare.com/ajax/libs/bootstrap/5.3.3/js/bootstrap.bundle.min.js"></script>
<script src="https://cdnjs.cloudflare.com/ajax/libs/Chart.js/4.4.1/chart.umd.min.js"></script>
<script>
const ed  = <?= json_encode($evolData) ?>;
const ud  = <?= json_encode($usersData) ?>;
const toL = d => new Date(d).toLocaleDateString('fr-FR',{day:'2-digit',month:'short'});

const ds = {
  nb:     {label:'Nb transactions', data:ed.map(r=>+r.nb||0),
           backgroundColor:'rgba(249,115,22,.72)',borderRadius:4,borderSkipped:false},
  volume: {label:'Volume (XOF)',    data:ed.map(r=>+r.volume||0),
           backgroundColor:'rgba(14,165,233,.72)',borderRadius:4,borderSkipped:false},
  echecs: {label:'Échecs',          data:ed.map(r=>+r.echecs||0),
           backgroundColor:'rgba(239,68,68,.72)', borderRadius:4,borderSkipped:false},
};
const baseOpt = {responsive:true,maintainAspectRatio:false,
  plugins:{legend:{labels:{color:'rgba(255,255,255,.55)',font:{size:11}}}},
  scales:{
    x:{grid:{color:'rgba(255,255,255,.04)'},ticks:{color:'rgba(255,255,255,.4)',font:{size:10},maxTicksLimit:14}},
    y:{grid:{color:'rgba(255,255,255,.04)'},ticks:{color:'rgba(255,255,255,.4)',font:{size:11},
        callback:v=>new Intl.NumberFormat('fr-FR',{notation:'compact'}).format(v)}}
  }};

const ec = new Chart(document.getElementById('chartEvol').getContext('2d'),{
  type:'bar',data:{labels:ed.map(r=>toL(r.jour)),datasets:[ds.nb]},options:baseOpt
});
function switchMetric(m){ec.data.datasets=[ds[m]];ec.update()}

new Chart(document.getElementById('chartUsers').getContext('2d'),{
  type:'line',
  data:{labels:ud.map(r=>toL(r.jour)),datasets:[{
    label:'Inscriptions',data:ud.map(r=>+r.nb||0),
    borderColor:'rgba(34,197,94,.85)',backgroundColor:'rgba(34,197,94,.08)',
    borderWidth:2,pointRadius:3,pointBackgroundColor:'#22C55E',fill:true,tension:.4
  }]},options:{...baseOpt,scales:{...baseOpt.scales,y:{...baseOpt.scales.y,ticks:{...baseOpt.scales.y.ticks,
    stepSize:1,callback:v=>Number.isInteger(v)?v:''}}}}
});

function exportCSV(){
  const rows=[['Date','Nb Tx','Volume','Échecs']];
  ed.forEach(r=>rows.push([r.jour,r.nb,r.volume,r.echecs]));
  const csv=rows.map(r=>r.join(';')).join('\n');
  const a=document.createElement('a');
  a.href=URL.createObjectURL(new Blob(['\uFEFF'+csv],{type:'text/csv;charset=utf-8'}));
  a.download='bankplus_<?= date('Ymd') ?>.csv';a.click();
}
</script>
</body>
</html>