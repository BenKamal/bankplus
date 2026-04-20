<?php
/**
 * admin/transferts.php — Gestion des transferts par paliers BankPlus
 * Génération des codes de validation + suivi en temps réel
 */
declare(strict_types=1);

ini_set('session.cookie_httponly', '1');
ini_set('session.cookie_samesite', 'Strict');
session_start();

if (
    empty($_SESSION['auth']) ||
    $_SESSION['auth'] !== true ||
    ($_SESSION['role'] ?? '') !== 'admin'
) {
    header('Location: ../login.php');
    exit;
}

require_once __DIR__ . '/../config/connect_db.php';

/**
 * Uniformisation connexion MySQL
 */
$pdo->exec("SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci");

$currentPage = 'transferts';
$adminId = (int)($_SESSION['admin_id'] ?? 0);

$msg = '';
$msgType = '';

// ── Actions POST ──────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    $action = $_POST['action'] ?? '';
    $ref    = trim($_POST['reference'] ?? '');

    // ── Générer code ──────────────────────────────────────────
    if ($action === 'generer_code' && $ref !== '') {

        $stmt = $pdo->prepare("
            CALL sp_generer_code_admin(
                :admin, 
                :ref,
                @code, 
                @msg
            )
        ");

        $refUtf8 = mb_convert_encoding($ref, 'UTF-8', 'UTF-8');

        $stmt->bindValue(':admin', $adminId, PDO::PARAM_INT);
        $stmt->bindValue(':ref', $refUtf8, PDO::PARAM_STR);

        $stmt->execute();

        $out  = $pdo->query("SELECT @code AS code, @msg AS msg")->fetch();

        $code = $out['code'] ?? null;
        $msg  = $out['msg']  ?? 'Erreur inconnue';
        $msgType = $code ? 'success' : 'danger';

        if ($code) {
            $msg = "Code généré pour <strong>$ref</strong> : 
                    <span class='gen-code'>$code</span> — valable 30 minutes.";
        }
    }

    // ── Annuler transfert ─────────────────────────────────────
    if ($action === 'annuler' && $ref !== '') {

        $stmt = $pdo->prepare("
            CALL sp_annuler_transfert(:ref, :admin, @msg)
        ");

        $refUtf8 = mb_convert_encoding($ref, 'UTF-8', 'UTF-8');

        $stmt->bindValue(':ref', $refUtf8, PDO::PARAM_STR);
        $stmt->bindValue(':admin', $adminId, PDO::PARAM_INT);

        $stmt->execute();

        $out  = $pdo->query("SELECT @msg AS msg")->fetch();
        $msg  = $out['msg'] ?? 'Opération terminée';
        $msgType = 'warning';
    }
}

// ── Filtres ───────────────────────────────────────────────────
$statutFilter = $_GET['statut'] ?? 'en_attente_code';
$search       = trim($_GET['q'] ?? '');
$page         = max(1, (int)($_GET['p'] ?? 1));
$perPage      = 15;
$offset       = ($page - 1) * $perPage;

$where  = ['t.deleted_at IS NULL'];
$params = [];

// ── Filtre statut ─────────────────────────────────────────────
if ($statutFilter !== 'tous') {
    $where[]           = "t.statut = :statut";
    $params[':statut'] = $statutFilter;
}

// ── Recherche ─────────────────────────────────────────────────
if ($search !== '') {

    $where[] = "(
        t.reference COLLATE utf8mb4_unicode_ci LIKE :q1 
        OR u_src.email COLLATE utf8mb4_unicode_ci LIKE :q2 
        OR u_dst.email COLLATE utf8mb4_unicode_ci LIKE :q3
        OR u_src.nom COLLATE utf8mb4_unicode_ci LIKE :q4 
        OR u_src.prenom COLLATE utf8mb4_unicode_ci LIKE :q5
    )";

    $params[':q1'] = "%$search%";
    $params[':q2'] = "%$search%";
    $params[':q3'] = "%$search%";
    $params[':q4'] = "%$search%";
    $params[':q5'] = "%$search%";
}

// ── Jointures ─────────────────────────────────────────────────
$joins = "
    JOIN wallets w_src ON w_src.id = t.wallet_source_id
    JOIN wallets w_dst ON w_dst.id = t.wallet_destination_id
    JOIN utilisateurs u_src ON u_src.id = w_src.user_id
    JOIN utilisateurs u_dst ON u_dst.id = w_dst.user_id
";

$whereStr = implode(' AND ', $where);

// ── Total ─────────────────────────────────────────────────────
$cntStmt = $pdo->prepare("
    SELECT COUNT(*) 
    FROM transferts_en_cours t 
    $joins 
    WHERE $whereStr
");

$cntStmt->execute($params);
$total = (int)$cntStmt->fetchColumn();

$pages = max(1, (int)ceil($total / $perPage));

// ── Liste ─────────────────────────────────────────────────────
$listStmt = $pdo->prepare("
    SELECT t.*,
           u_src.nom AS nom_src, u_src.prenom AS prenom_src,
           u_src.email AS email_src, u_src.telephone AS tel_src,
           u_dst.nom AS nom_dst, u_dst.prenom AS prenom_dst,
           u_dst.email AS email_dst,
           w_src.numero_compte AS num_src,
           w_dst.numero_compte AS num_dst,

           (SELECT cv.code FROM codes_validation cv
            WHERE cv.transfert_id = t.id 
              AND cv.palier = t.palier_actuel
              AND cv.statut = 'actif' 
              AND cv.expire_le > NOW()
            ORDER BY cv.created_at DESC 
            LIMIT 1) AS code_actif,

           (SELECT cv.expire_le FROM codes_validation cv
            WHERE cv.transfert_id = t.id 
              AND cv.palier = t.palier_actuel
              AND cv.statut = 'actif' 
              AND cv.expire_le > NOW()
            ORDER BY cv.created_at DESC 
            LIMIT 1) AS code_expire_le_cv

    FROM transferts_en_cours t
    $joins
    WHERE $whereStr
    ORDER BY FIELD(
        t.statut,
        'en_attente_code',
        'code_valide',
        'en_cours',
        'expire',
        'complete',
        'annule'
    ),
    t.created_at DESC
    LIMIT $perPage OFFSET $offset
");

$listStmt->execute($params);
$transferts = $listStmt->fetchAll(PDO::FETCH_ASSOC) ?: [];

// ── Compteurs ─────────────────────────────────────────────────
$counts = $pdo->query("
    SELECT statut, COUNT(*) AS nb 
    FROM transferts_en_cours
    WHERE deleted_at IS NULL 
    GROUP BY statut
")->fetchAll(PDO::FETCH_KEY_PAIR) ?: [];

// ── Métadonnées ───────────────────────────────────────────────
$statutMeta = [
    'en_attente_code' => ['Code requis',  'st-wait'],
    'code_valide'     => ['Code validé',  'st-ok'],
    'en_cours'        => ['En cours',     'st-wait'],
    'complete'        => ['Complété',     'st-ok'],
    'annule'          => ['Annulé',       'st-fail'],
    'expire'          => ['Expiré',       'st-fail'],
];

// ── Helper ────────────────────────────────────────────────────
function pct(int $a, int $b): int {
    return $b > 0 ? min(100, (int)round(($a / $b) * 100)) : 0;
}
?>
<!DOCTYPE html>
<html lang="fr">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width,initial-scale=1.0">
<title>BankPlus Admin — Transferts</title>
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/bootstrap/5.3.3/css/bootstrap.min.css">
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.2/css/all.min.css">
<link href="https://fonts.googleapis.com/css2?family=Syne:wght@400;600;700;800&family=DM+Sans:wght@300;400;500;600&display=swap" rel="stylesheet">
<link rel="stylesheet" href="../layouts/style.css">
<style>
.stat-tabs{display:flex;gap:6px;flex-wrap:wrap;margin-bottom:20px}
.st-tab{padding:7px 16px;border-radius:100px;font-size:12.5px;font-weight:600;
  border:1px solid var(--border);background:rgba(255,255,255,.03);
  color:var(--text3);cursor:pointer;transition:all var(--t);text-decoration:none;
  display:inline-flex;align-items:center;gap:6px}
.st-tab:hover{border-color:var(--border2);color:var(--text)}
.st-tab.active{background:var(--orange-dim);border-color:var(--border-o);color:var(--orange-lt)}
.st-tab .nb{font-size:10px;background:var(--orange);color:var(--bg);
  padding:1px 6px;border-radius:100px;font-weight:700}

.panel{background:var(--bg2);border:1px solid var(--border);border-radius:var(--radius-lg);overflow:hidden}
.panel-hd{display:flex;align-items:center;justify-content:space-between;
  padding:16px 20px 14px;border-bottom:1px solid var(--border);flex-wrap:wrap;gap:10px}
.panel-title{font-family:var(--font-display);font-size:15px;font-weight:700}

.si{position:relative;display:flex;align-items:center}
.si i{position:absolute;left:10px;color:var(--muted);font-size:12px;pointer-events:none}
.si input{background:var(--bg3);border:1px solid var(--border);border-radius:8px;
  color:var(--text);font-size:12.5px;padding:7px 11px 7px 32px;
  outline:none;transition:border-color var(--t);min-width:200px;font-family:var(--font-body)}
.si input:focus{border-color:var(--border-o)}
.si input::placeholder{color:var(--muted)}

.trf-card{padding:18px 20px;border-bottom:1px solid var(--border)}
.trf-card:last-child{border-bottom:none}
.trf-card:hover{background:rgba(255,255,255,.015)}

.trf-top{display:flex;align-items:flex-start;justify-content:space-between;gap:12px;margin-bottom:12px;flex-wrap:wrap}
.trf-ref{font-family:monospace;font-size:12px;color:var(--muted)}
.trf-amount{font-family:var(--font-display);font-size:18px;font-weight:800;color:var(--orange-lt)}
.trf-devise{font-size:11.5px;color:var(--muted)}

.trf-parties{display:flex;align-items:center;gap:10px;margin-bottom:12px;flex-wrap:wrap}
.trf-party{display:flex;align-items:center;gap:8px}
.ua-sm{width:30px;height:30px;border-radius:8px;flex-shrink:0;
  background:linear-gradient(135deg,var(--orange-dk),var(--orange));
  display:flex;align-items:center;justify-content:center;
  font-size:12px;font-weight:700;color:var(--bg)}
.ua-sm-teal{background:linear-gradient(135deg,#0891B2,var(--teal))}
.p-name{font-size:13px;font-weight:600}
.p-email{font-size:11.5px;color:var(--muted)}

.progress-wrap{display:flex;align-items:center;gap:10px;margin-bottom:12px}
.progress-bar{flex:1;height:8px;background:rgba(255,255,255,.07);border-radius:4px;overflow:hidden}
.progress-fill{height:100%;border-radius:4px;
  background:linear-gradient(90deg,var(--orange-dk),var(--orange));
  transition:width .5s ease}
.progress-pct{font-size:12px;font-weight:700;color:var(--orange-lt);white-space:nowrap}
.palier-dots{display:flex;gap:6px;align-items:center}
.pd{width:8px;height:8px;border-radius:50%;background:rgba(255,255,255,.12);transition:all var(--t)}
.pd.done{background:var(--orange)}
.pd.current{background:var(--warning);box-shadow:0 0 8px var(--warning)}

.trf-footer{display:flex;align-items:center;justify-content:space-between;gap:10px;flex-wrap:wrap}
.code-box{display:flex;align-items:center;gap:8px;
  background:rgba(249,115,22,.07);border:1px solid rgba(249,115,22,.2);
  border-radius:8px;padding:8px 14px}
.code-val{font-family:monospace;font-size:18px;font-weight:700;color:var(--orange-lt);
  letter-spacing:.2em}
.code-exp{font-size:11px;color:var(--muted);margin-top:2px}
.code-urgent{color:var(--danger) !important}

.trf-actions{display:flex;gap:7px;align-items:center}
.btn-gen{display:inline-flex;align-items:center;gap:6px;padding:8px 16px;
  background:var(--orange);color:var(--bg);border:none;border-radius:8px;
  font-size:13px;font-weight:700;cursor:pointer;transition:all var(--t)}
.btn-gen:hover{background:var(--orange-lt);transform:translateY(-1px)}
.btn-cancel{display:inline-flex;align-items:center;gap:6px;padding:8px 14px;
  background:rgba(239,68,68,.1);border:1px solid rgba(239,68,68,.2);
  color:var(--danger);border-radius:8px;font-size:13px;font-weight:600;
  cursor:pointer;transition:all var(--t)}
.btn-cancel:hover{background:rgba(239,68,68,.2)}

.st-badge{display:inline-flex;align-items:center;font-size:10.5px;font-weight:600;
  padding:3px 9px;border-radius:100px}
.st-ok  {background:var(--success-dim);color:var(--success)}
.st-wait{background:var(--warning-dim);color:var(--warning)}
.st-fail{background:var(--danger-dim);color:var(--danger)}
.st-info{background:var(--info-dim);color:var(--info)}

.msg-banner{padding:12px 18px;border-radius:var(--radius);margin-bottom:18px;
  display:flex;align-items:flex-start;gap:10px;font-size:13.5px;font-weight:500;
  border:1px solid transparent;flex-wrap:wrap}
.msg-success{background:var(--success-dim);border-color:rgba(34,197,94,.25);color:var(--success)}
.msg-warning{background:var(--warning-dim);border-color:rgba(234,179,8,.25);color:var(--warning)}
.msg-danger {background:var(--danger-dim);border-color:rgba(239,68,68,.25);color:var(--danger)}
.gen-code{font-family:monospace;font-size:20px;font-weight:800;
  color:var(--orange);letter-spacing:.18em;padding:2px 8px;
  background:rgba(249,115,22,.1);border-radius:6px}

.pagination{display:flex;align-items:center;gap:5px;padding:14px 16px;
  border-top:1px solid var(--border)}
.pg-btn{width:32px;height:32px;border-radius:7px;border:1px solid var(--border);
  display:flex;align-items:center;justify-content:center;font-size:12.5px;font-weight:600;
  background:rgba(255,255,255,.03);color:var(--text2);cursor:pointer;transition:all var(--t);text-decoration:none}
.pg-btn:hover{background:var(--orange-dim);border-color:var(--border-o);color:var(--orange)}
.pg-btn.active{background:var(--orange);color:var(--bg);border-color:var(--orange)}
.pg-btn.disabled{opacity:.35;pointer-events:none}
.pg-info{font-size:12px;color:var(--muted);margin-left:auto}
</style>
</head>
<body>
<div class="bp-layout">
<?php require_once __DIR__ . '/../layouts/sidebar.php'; ?>

<main class="bp-main">
<div class="page-body">

  <?php if ($msg): ?>
  <div class="msg-banner msg-<?= htmlspecialchars($msgType) ?>">
    <i class="fa-solid <?= $msgType==='success'?'fa-circle-check':($msgType==='danger'?'fa-circle-xmark':'fa-triangle-exclamation') ?>"></i>
    <div><?= $msg ?></div>
  </div>
  <?php endif; ?>

  <!-- ── Onglets statut ─────────────────────────────────────── -->
  <div class="stat-tabs">
    <?php
    $tabs = [
      'en_attente_code' => 'Code requis',
      'complete'        => 'Complétés',
      'expire'          => 'Expirés',
      'annule'          => 'Annulés',
      'tous'            => 'Tous',
    ];
    foreach ($tabs as $k=>$v):
      $nb = $k === 'tous' ? array_sum($counts) : (int)($counts[$k]??0);
    ?>
    <a href="?statut=<?= $k ?>&q=<?= urlencode($search) ?>"
       class="st-tab <?= $statutFilter===$k?'active':'' ?>">
      <?= $v ?>
      <?php if ($nb > 0): ?>
        <span class="nb"><?= $nb ?></span>
      <?php endif; ?>
    </a>
    <?php endforeach; ?>
  </div>

  <!-- ── Panel liste ───────────────────────────────────────── -->
  <div class="panel">
    <div class="panel-hd">
      <div class="panel-title">
        Transferts
        <span style="font-size:12px;font-weight:400;color:var(--muted);margin-left:8px">
          <?= number_format($total) ?> résultat<?= $total>1?'s':'' ?>
        </span>
      </div>
      <form method="GET" style="display:flex;align-items:center;gap:8px">
        <input type="hidden" name="statut" value="<?= htmlspecialchars($statutFilter) ?>">
        <div class="si">
          <i class="fa-solid fa-magnifying-glass"></i>
          <input type="text" name="q" value="<?= htmlspecialchars($search) ?>"
                 placeholder="Référence, email, nom…">
        </div>
        <button type="submit" style="background:var(--orange-dim);border:1px solid var(--border-o);
          color:var(--orange);padding:7px 13px;border-radius:8px;font-size:12.5px;font-weight:600;cursor:pointer">
          <i class="fa-solid fa-magnifying-glass"></i>
        </button>
      </form>
    </div>

    <?php if (empty($transferts)): ?>
    <div style="text-align:center;padding:48px 20px;color:var(--muted)">
      <i class="fa-solid fa-check-circle" style="font-size:40px;display:block;margin-bottom:14px;opacity:.3"></i>
      <p style="font-size:14px">Aucun transfert dans cette catégorie</p>
    </div>
    <?php endif; ?>

    <?php foreach ($transferts as $t):
      $palier  = (int)$t['palier_actuel'];
      $pTotal  = (int)$t['palier_total'];
      $expMin  = $t['code_expire_le'] ? max(0,(int)round((strtotime($t['code_expire_le'])-time())/60)) : 0;
      $expCvMin= $t['code_expire_le_cv'] ? max(0,(int)round((strtotime($t['code_expire_le_cv'])-time())/60)) : 0;
      $pctFait = ($palier > 1) ? pct($palier-1, $pTotal) : 0;
      [$sl,$sc] = $statutMeta[$t['statut']] ?? [$t['statut'],'st-wait'];
    ?>
    <div class="trf-card">
      <!-- En-tête -->
      <div class="trf-top">
        <div>
          <div class="trf-ref"><?= htmlspecialchars($t['reference']) ?></div>
          <div style="display:flex;align-items:center;gap:10px;margin-top:6px;flex-wrap:wrap">
            <div class="trf-amount"><?= number_format((float)$t['montant_total'],0,',',' ') ?></div>
            <div class="trf-devise"><?= htmlspecialchars($t['devise_source']) ?></div>
            <span class="st-badge <?= $sc ?>"><?= $sl ?></span>
          </div>
        </div>
        <div style="text-align:right">
          <div style="font-size:11.5px;color:var(--muted)">
            Initié le <?= date('d/m/Y H:i', strtotime($t['created_at'])) ?>
          </div>
          <?php if ($t['statut']==='en_attente_code' && $expMin > 0): ?>
          <div style="font-size:12px;font-weight:600;color:<?= $expMin<10?'var(--danger)':'var(--muted)' ?>;margin-top:3px">
            <i class="fa-regular fa-clock"></i>
            Expire dans <?= $expMin ?> min
          </div>
          <?php endif; ?>
        </div>
      </div>

      <!-- Parties -->
      <div class="trf-parties">
        <div class="trf-party">
          <div class="ua-sm"><?= strtoupper(substr($t['prenom_src'].$t['nom_src'],0,2)) ?></div>
          <div>
            <div class="p-name"><?= htmlspecialchars($t['prenom_src'].' '.$t['nom_src']) ?></div>
            <div class="p-email"><?= htmlspecialchars($t['email_src']) ?></div>
          </div>
        </div>
        <div style="display:flex;gap:4px;align-items:center;color:var(--muted)">
          <?php for($i=1;$i<=$pTotal;$i++): ?>
          <div class="pd <?= $i<$palier?'done':($i===$palier&&$t['statut']==='en_attente_code'?'current':'') ?>"></div>
          <?php endfor; ?>
          <i class="fa-solid fa-arrow-right" style="font-size:11px;margin:0 4px"></i>
        </div>
        <div class="trf-party">
          <div class="ua-sm ua-sm-teal"><?= strtoupper(substr($t['prenom_dst'].$t['nom_dst'],0,2)) ?></div>
          <div>
            <div class="p-name"><?= htmlspecialchars($t['prenom_dst'].' '.$t['nom_dst']) ?></div>
            <div class="p-email"><?= htmlspecialchars($t['email_dst']) ?></div>
          </div>
        </div>
      </div>

      <!-- Barre de progression -->
      <div class="progress-wrap">
        <div style="font-size:12px;color:var(--muted);white-space:nowrap">
          Palier <?= $palier ?>/<?= $pTotal ?>
        </div>
        <div class="progress-bar">
          <div class="progress-fill" style="width:<?= $pctFait ?>%"></div>
        </div>
        <div class="progress-pct"><?= $pctFait ?>%</div>
        <div style="font-size:12px;color:var(--muted)">
          <?= number_format((float)$t['montant_transfere'],0,',',' ') ?>
          / <?= number_format((float)$t['montant_total'],0,',',' ') ?>
          <?= htmlspecialchars($t['devise_source']) ?>
        </div>
      </div>

      <!-- Footer : code + actions -->
      <div class="trf-footer">
        <!-- Code en cours si disponible -->
        <?php if ($t['code_actif']): ?>
        <div class="code-box">
          <i class="fa-solid fa-key" style="color:var(--orange)"></i>
          <div>
            <div class="code-val"><?= htmlspecialchars($t['code_actif']) ?></div>
            <div class="code-exp <?= $expCvMin<5?'code-urgent':'' ?>">
              Expire dans <?= $expCvMin ?> min
            </div>
          </div>
        </div>
        <?php else: ?>
        <div style="font-size:12.5px;color:var(--muted)">
          <?php if ($t['statut']==='en_attente_code'): ?>
            <i class="fa-solid fa-circle-info"></i>
            Aucun code actif — générez un nouveau code
          <?php else: ?>
            <span class="st-badge <?= $sc ?>"><?= $sl ?></span>
          <?php endif; ?>
        </div>
        <?php endif; ?>

        <!-- Boutons actions -->
        <div class="trf-actions">
          <?php if ($t['statut']==='en_attente_code'): ?>
          <form method="POST">
            <input type="hidden" name="action" value="generer_code">
            <input type="hidden" name="reference" value="<?= htmlspecialchars($t['reference']) ?>">
            <button type="submit" class="btn-gen">
              <i class="fa-solid fa-key"></i>
              <?= $t['code_actif'] ? 'Nouveau code' : 'Générer le code' ?>
            </button>
          </form>
          <form method="POST"
                onsubmit="return confirm('Annuler ce transfert et rembourser le solde bloqué ?')">
            <input type="hidden" name="action" value="annuler">
            <input type="hidden" name="reference" value="<?= htmlspecialchars($t['reference']) ?>">
            <button type="submit" class="btn-cancel">
              <i class="fa-solid fa-xmark"></i> Annuler
            </button>
          </form>
          <?php elseif (in_array($t['statut'],['expire','annule'])): ?>
          <span style="font-size:12px;color:var(--muted)">
            <i class="fa-solid fa-circle-xmark"></i> Transfert terminé
          </span>
          <?php elseif ($t['statut']==='complete'): ?>
          <span style="font-size:12px;font-weight:600;color:var(--success)">
            <i class="fa-solid fa-circle-check"></i> Complété
          </span>
          <?php endif; ?>
        </div>
      </div>
    </div>
    <?php endforeach; ?>

    <?php if ($pages > 1): ?>
    <div class="pagination">
      <a href="?p=<?= max(1,$page-1) ?>&statut=<?= $statutFilter ?>&q=<?= urlencode($search) ?>"
         class="pg-btn <?= $page<=1?'disabled':'' ?>">
        <i class="fa-solid fa-chevron-left"></i>
      </a>
      <?php for($i=1;$i<=$pages;$i++):
        if($i<=2||$i>=$pages-1||abs($i-$page)<=1): ?>
      <a href="?p=<?= $i ?>&statut=<?= $statutFilter ?>&q=<?= urlencode($search) ?>"
         class="pg-btn <?= $i===$page?'active':'' ?>"><?= $i ?></a>
      <?php elseif(abs($i-$page)==2): ?>
        <span style="color:var(--muted);padding:0 4px">…</span>
      <?php endif; endfor; ?>
      <a href="?p=<?= min($pages,$page+1) ?>&statut=<?= $statutFilter ?>&q=<?= urlencode($search) ?>"
         class="pg-btn <?= $page>=$pages?'disabled':'' ?>">
        <i class="fa-solid fa-chevron-right"></i>
      </a>
      <span class="pg-info">Page <?= $page ?>/<?= $pages ?></span>
    </div>
    <?php endif; ?>
  </div>

</div>
</main>
</div>
<script src="https://cdnjs.cloudflare.com/ajax/libs/bootstrap/5.3.3/js/bootstrap.bundle.min.js"></script>
</body>
</html>