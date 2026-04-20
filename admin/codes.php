<?php
/**
 * admin/codes.php — Gestion des codes de validation BankPlus
 * Génération, suivi et historique des codes de transfert par paliers
 */
declare(strict_types=1);
ini_set('session.cookie_httponly', '1');
ini_set('session.cookie_samesite', 'Strict');
session_start();

if (empty($_SESSION['auth']) || $_SESSION['auth'] !== true || ($_SESSION['role'] ?? '') !== 'admin') {
    header('Location: ../login.php'); exit;
}

require_once __DIR__ . '/../config/connect_db.php';
$currentPage = 'codes';
$adminId     = (int)($_SESSION['admin_id'] ?? 0);

$msg = $msgType = '';
$newCode = null;

// ── Actions POST ──────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';
    $ref    = trim($_POST['reference'] ?? '');

    if ($action === 'generer' && $ref) {
        $stmt = $pdo->prepare("CALL sp_generer_code_admin(:admin, :ref, @code, @msg)");
        $stmt->execute([':admin' => $adminId, ':ref' => $ref]);
        $out = $pdo->query("SELECT @code AS code, @msg AS msg")->fetch();
        if ($out['code']) {
            $newCode = $out['code'];
            $msg     = $out['msg'];
            $msgType = 'success';
        } else {
            $msg     = $out['msg'] ?? 'Erreur lors de la génération du code.';
            $msgType = 'danger';
        }
    }

    if ($action === 'invalider') {
        $codeId = (int)($_POST['code_id'] ?? 0);
        if ($codeId > 0) {
            $pdo->prepare("UPDATE codes_validation SET statut='annule' WHERE id=? AND statut='actif'")
                ->execute([$codeId]);
            $msg = 'Code invalidé.'; $msgType = 'warning';
        }
    }
}

// ── Filtres ───────────────────────────────────────────────────
$search  = trim($_GET['q']      ?? '');
$statut  = $_GET['statut']       ?? '';
$page    = max(1, (int)($_GET['p'] ?? 1));
$perPage = 20;
$offset  = ($page - 1) * $perPage;

$where  = ['cv.deleted_at IS NULL'];
$params = [];
if ($statut) { $where[] = "cv.statut=:statut"; $params[':statut']=$statut; }
if ($search) {
    $where[]    = "(tec.reference LIKE :q OR u.email LIKE :q OR u.nom LIKE :q OR cv.code LIKE :q)";
    $params[':q'] = "%$search%";
}

$joins = "
    JOIN transferts_en_cours tec ON tec.id = cv.transfert_id
    JOIN wallets w_src ON w_src.id = tec.wallet_source_id
    JOIN utilisateurs u ON u.id = w_src.user_id
    JOIN administrateurs a ON a.id = cv.admin_id
";
$whereStr = implode(' AND ', $where);

$cntStmt = $pdo->prepare("SELECT COUNT(*) FROM codes_validation cv $joins WHERE $whereStr");
$cntStmt->execute($params);
$total = (int)$cntStmt->fetchColumn();
$pages = max(1, (int)ceil($total / $perPage));

$codeStmt = $pdo->prepare("
    SELECT cv.*,
           tec.reference, tec.montant_total, tec.devise_source,
           tec.palier_actuel AS tec_palier,
           tec.statut AS tec_statut,
           u.nom AS nom_user, u.prenom AS prenom_user, u.email AS email_user,
           a.nom AS nom_admin, a.prenom AS prenom_admin
    FROM codes_validation cv
    $joins
    WHERE $whereStr
    ORDER BY cv.created_at DESC
    LIMIT $perPage OFFSET $offset
");
$codeStmt->execute($params);
$codes = $codeStmt->fetchAll(PDO::FETCH_ASSOC) ?: [];

// ── Stats rapides ─────────────────────────────────────────────
$stats = $pdo->query("
    SELECT
      COUNT(*) AS total,
      SUM(statut='actif' AND expire_le>NOW()) AS actifs,
      SUM(statut='utilise')  AS utilises,
      SUM(statut='expire' OR (statut='actif' AND expire_le<=NOW())) AS expires,
      SUM(statut='annule')   AS annules
    FROM codes_validation WHERE deleted_at IS NULL
")->fetch(PDO::FETCH_ASSOC) ?: [];

// ── Transferts en attente (pour formulaire rapide) ────────────
$transfertsAtt = $pdo->query("
    SELECT tec.reference, tec.montant_total, tec.devise_source,
           tec.palier_actuel, tec.code_expire_le,
           u.nom AS nom_user, u.prenom AS prenom_user, u.email AS email_user,
           (SELECT cv.code FROM codes_validation cv
            WHERE cv.transfert_id=tec.id AND cv.statut='actif' AND cv.expire_le>NOW()
            ORDER BY cv.created_at DESC LIMIT 1) AS code_actif
    FROM transferts_en_cours tec
    JOIN wallets w_src ON w_src.id = tec.wallet_source_id
    JOIN utilisateurs u ON u.id = w_src.user_id
    WHERE tec.statut='en_attente_code' AND tec.deleted_at IS NULL
    ORDER BY tec.created_at ASC
    LIMIT 10
")->fetchAll(PDO::FETCH_ASSOC) ?: [];

$statutMeta = [
    'actif'   => ['st-ok',   'Actif'],
    'utilise' => ['st-info', 'Utilisé'],
    'expire'  => ['st-fail', 'Expiré'],
    'annule'  => ['st-fail', 'Annulé'],
];
function fdt(string $d): string { return $d ? date('d/m/Y H:i', strtotime($d)) : '—'; }
function expMin(string $d): int  { return max(0,(int)round((strtotime($d)-time())/60)); }
?>
<!DOCTYPE html>
<html lang="fr">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width,initial-scale=1.0">
<title>BankPlus Admin — Codes de validation</title>
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/bootstrap/5.3.3/css/bootstrap.min.css">
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.2/css/all.min.css">
<link href="https://fonts.googleapis.com/css2?family=Syne:wght@400;600;700;800&family=DM+Sans:wght@300;400;500;600&display=swap" rel="stylesheet">
<link rel="stylesheet" href="../layouts/style.css">
<style>
/* ── Layout ─────────────────────────────────────────────────── */
.layout-2{display:grid;grid-template-columns:1fr 380px;gap:22px;align-items:start}
@media(max-width:1299px){.layout-2{grid-template-columns:1fr}}

/* ── Stats ──────────────────────────────────────────────────── */
.stats-row{display:grid;grid-template-columns:repeat(5,1fr);gap:12px;margin-bottom:22px}
@media(max-width:1199px){.stats-row{grid-template-columns:repeat(3,1fr)}}
@media(max-width:640px) {.stats-row{grid-template-columns:1fr 1fr}}
.sc{background:var(--bg2);border:1px solid var(--border);border-radius:var(--radius);
  padding:14px 16px;cursor:pointer;transition:all var(--t);text-decoration:none;color:inherit}
.sc:hover{border-color:var(--border2)}
.sc.active{border-color:var(--border-o);background:rgba(249,115,22,.05)}
.sc-val{font-family:var(--font-display);font-size:22px;font-weight:800}
.sc-lbl{font-size:10.5px;text-transform:uppercase;letter-spacing:.08em;color:var(--muted);margin-top:3px}

/* ── Panel ──────────────────────────────────────────────────── */
.panel{background:var(--bg2);border:1px solid var(--border);border-radius:var(--radius-lg);overflow:hidden}
.panel-hd{display:flex;align-items:center;justify-content:space-between;
  padding:15px 20px 13px;border-bottom:1px solid var(--border);flex-wrap:wrap;gap:10px}
.panel-title{font-family:var(--font-display);font-size:15px;font-weight:700}

/* ── Filtres ────────────────────────────────────────────────── */
.fi-bar{display:flex;gap:8px;flex-wrap:wrap;align-items:center}
.si{position:relative;display:flex;align-items:center}
.si i{position:absolute;left:10px;color:var(--muted);font-size:12px;pointer-events:none}
.si input{background:var(--bg3);border:1px solid var(--border);border-radius:8px;
  color:var(--text);font-size:12.5px;padding:7px 11px 7px 32px;
  outline:none;transition:border-color var(--t);min-width:200px;font-family:var(--font-body)}
.si input:focus{border-color:var(--border-o)}
.si input::placeholder{color:var(--muted)}
.fi-sel{background:var(--bg3);border:1px solid var(--border);border-radius:8px;
  color:var(--text);font-size:12.5px;padding:7px 11px;outline:none;cursor:pointer;
  transition:border-color var(--t);font-family:var(--font-body)}
.fi-sel:focus{border-color:var(--border-o)}
.fi-sel option{background:var(--bg2)}
.fi-go{background:var(--orange);border:none;border-radius:8px;color:var(--bg);
  padding:7px 14px;font-size:12.5px;font-weight:600;cursor:pointer;transition:all var(--t)}
.fi-go:hover{background:var(--orange-lt)}

/* ── Table ──────────────────────────────────────────────────── */
.adm-table{width:100%;border-collapse:collapse}
.adm-table th{font-size:10px;font-weight:700;text-transform:uppercase;letter-spacing:.09em;
  color:var(--muted);padding:9px 16px;text-align:left;border-bottom:1px solid var(--border);white-space:nowrap}
.adm-table td{padding:11px 16px;font-size:12.5px;border-bottom:1px solid var(--border);vertical-align:middle}
.adm-table tr:last-child td{border-bottom:none}
.adm-table tr:hover td{background:rgba(255,255,255,.02)}

.code-display{
  font-family:monospace;font-size:20px;font-weight:800;
  letter-spacing:.22em;padding:4px 12px;border-radius:8px;
  display:inline-block;
}
.code-actif{background:rgba(249,115,22,.1);color:var(--orange-lt);
  border:1px solid rgba(249,115,22,.2)}
.code-used {background:rgba(14,165,233,.1);color:var(--info);
  border:1px solid rgba(14,165,233,.15)}
.code-dead {background:rgba(255,255,255,.04);color:var(--muted);
  border:1px solid var(--border);text-decoration:line-through}

.st-badge{display:inline-flex;align-items:center;font-size:10px;font-weight:600;
  padding:2px 8px;border-radius:100px}
.st-ok  {background:var(--success-dim);color:var(--success)}
.st-wait{background:var(--warning-dim);color:var(--warning)}
.st-fail{background:var(--danger-dim);color:var(--danger)}
.st-info{background:var(--info-dim);color:var(--info)}

.mono{font-family:monospace;font-size:11px;color:var(--muted)}
.ua-xs{width:26px;height:26px;border-radius:7px;flex-shrink:0;
  background:linear-gradient(135deg,var(--orange-dk),var(--orange));
  display:flex;align-items:center;justify-content:center;
  font-size:10px;font-weight:700;color:var(--bg)}

.tentatives-bar{display:inline-flex;gap:3px;align-items:center}
.tb-dot{width:8px;height:8px;border-radius:50%}
.tb-used{background:var(--danger)}
.tb-free{background:rgba(255,255,255,.1)}

.act-btn{display:inline-flex;align-items:center;gap:4px;padding:4px 9px;
  border-radius:6px;font-size:11px;font-weight:600;border:1px solid transparent;
  cursor:pointer;transition:all var(--t);background:none}
.ab-kill{background:var(--danger-dim);border-color:rgba(239,68,68,.2);color:var(--danger)}
.ab-kill:hover{background:rgba(239,68,68,.2)}

/* ── Colonne droite : génération rapide ─────────────────────── */
.gen-panel{background:var(--bg2);border:1px solid var(--border);
  border-radius:var(--radius-lg);overflow:hidden;
  position:sticky;top:calc(var(--topbar-h)+18px)}
.gen-hd{padding:16px 20px 14px;border-bottom:1px solid var(--border)}
.gen-title{font-family:var(--font-display);font-size:15px;font-weight:700}

/* Carte transfert en attente */
.tec-card{padding:14px 18px;border-bottom:1px solid var(--border);
  transition:background var(--t)}
.tec-card:last-child{border-bottom:none}
.tec-card:hover{background:rgba(255,255,255,.015)}
.tec-ref{font-family:monospace;font-size:11.5px;color:var(--muted);margin-bottom:6px}
.tec-user{font-size:13px;font-weight:600;margin-bottom:5px}
.tec-amount{font-family:var(--font-display);font-size:15px;font-weight:800;color:var(--orange-lt)}
.tec-palier{display:inline-flex;align-items:center;justify-content:center;
  width:24px;height:24px;border-radius:6px;font-size:11px;font-weight:700;
  background:var(--orange-dim);color:var(--orange-lt);flex-shrink:0;margin-right:6px}
.tec-timer{font-size:11px;font-weight:600;display:flex;align-items:center;gap:4px}

/* Code généré (résultat) */
.result-card{background:linear-gradient(135deg,rgba(249,115,22,.12),rgba(249,115,22,.04));
  border:1px solid var(--border-o);border-radius:12px;padding:20px;
  text-align:center;margin:16px 18px}
.result-code{font-family:monospace;font-size:36px;font-weight:800;
  color:var(--orange-lt);letter-spacing:.3em;display:block;margin-bottom:8px}
.result-ref{font-size:12px;color:var(--muted);margin-bottom:4px}
.result-exp{font-size:12px;color:var(--warning)}

/* Pagination */
.pagination{display:flex;align-items:center;gap:5px;padding:13px 16px;
  border-top:1px solid var(--border)}
.pg-btn{width:32px;height:32px;border-radius:7px;border:1px solid var(--border);
  display:flex;align-items:center;justify-content:center;font-size:12.5px;font-weight:600;
  background:rgba(255,255,255,.03);color:var(--text2);cursor:pointer;
  transition:all var(--t);text-decoration:none}
.pg-btn:hover{background:var(--orange-dim);border-color:var(--border-o);color:var(--orange)}
.pg-btn.active{background:var(--orange);color:var(--bg);border-color:var(--orange)}
.pg-btn.disabled{opacity:.35;pointer-events:none}
.pg-info{font-size:11.5px;color:var(--muted);margin-left:auto}

/* Messages */
.msg-banner{padding:12px 18px;border-radius:var(--radius);margin-bottom:18px;
  display:flex;align-items:flex-start;gap:10px;font-size:13.5px;font-weight:500;
  border:1px solid transparent}
.msg-success{background:var(--success-dim);border-color:rgba(34,197,94,.25);color:var(--success)}
.msg-warning{background:var(--warning-dim);border-color:rgba(234,179,8,.25);color:var(--warning)}
.msg-danger {background:var(--danger-dim);border-color:rgba(239,68,68,.25);color:var(--danger)}

/* Empty */
.empty{text-align:center;padding:36px;color:var(--muted)}
.empty i{font-size:32px;display:block;margin-bottom:12px;opacity:.3}
.empty p{font-size:13.5px}
</style>
</head>
<body>
<div class="bp-layout">
<?php require_once __DIR__ . '/../layouts/sidebar.php'; ?>

<main class="bp-main">
<div class="page-body">

  <?php if ($msg): ?>
  <div class="msg-banner msg-<?= htmlspecialchars($msgType) ?>">
    <i class="fa-solid <?= $msgType==='success'?'fa-circle-check':($msgType==='warning'?'fa-triangle-exclamation':'fa-circle-xmark') ?>"></i>
    <?= htmlspecialchars($msg) ?>
  </div>
  <?php endif; ?>

  <!-- ── Stats rapides ─────────────────────────────────────── -->
  <div class="stats-row">
    <?php
    $scards = [
      ['','Total',   (int)$stats['total'],   'var(--orange)',  'var(--orange-dim)'],
      ['actif','Actifs',   (int)$stats['actifs'],   'var(--success)','var(--success-dim)'],
      ['utilise','Utilisés', (int)$stats['utilises'], 'var(--info)',   'var(--info-dim)'],
      ['expire','Expirés',  (int)$stats['expires'],  'var(--danger)', 'var(--danger-dim)'],
      ['annule','Annulés',  (int)$stats['annules'],  'var(--muted)',  'rgba(255,255,255,.04)'],
    ];
    foreach ($scards as [$sf,$sl,$sv,$col,$bg]):
    ?>
    <a href="?statut=<?= $sf ?>&q=<?= urlencode($search) ?>"
       class="sc <?= $statut===$sf?'active':'' ?>" style="text-decoration:none;color:inherit">
      <div class="sc-val" style="color:<?= $col ?>"><?= number_format($sv) ?></div>
      <div class="sc-lbl"><?= $sl ?></div>
    </a>
    <?php endforeach; ?>
  </div>

  <div class="layout-2">

    <!-- ── Table codes ───────────────────────────────────── -->
    <div>
      <div class="panel">
        <div class="panel-hd">
          <div class="panel-title">
            Codes de validation
            <span style="font-size:12px;font-weight:400;color:var(--muted);margin-left:6px">
              <?= number_format($total) ?> résultat<?= $total>1?'s':'' ?>
            </span>
          </div>
          <form method="GET" class="fi-bar">
            <div class="si">
              <i class="fa-solid fa-magnifying-glass"></i>
              <input type="text" name="q" value="<?= htmlspecialchars($search) ?>"
                     placeholder="Référence, email, code…">
            </div>
            <select name="statut" class="fi-sel">
              <option value="">Tous les statuts</option>
              <option value="actif"   <?= $statut==='actif'?'selected':''   ?>>Actifs</option>
              <option value="utilise" <?= $statut==='utilise'?'selected':'' ?>>Utilisés</option>
              <option value="expire"  <?= $statut==='expire'?'selected':''  ?>>Expirés</option>
              <option value="annule"  <?= $statut==='annule'?'selected':''  ?>>Annulés</option>
            </select>
            <button type="submit" class="fi-go"><i class="fa-solid fa-magnifying-glass"></i></button>
          </form>
        </div>

        <?php if (empty($codes)): ?>
        <div class="empty">
          <i class="fa-solid fa-key"></i>
          <p>Aucun code trouvé pour ces critères.</p>
        </div>
        <?php else: ?>
        <div class="table-responsive">
          <table class="adm-table">
            <thead>
              <tr>
                <th>Code</th>
                <th>Référence transfert</th>
                <th>Utilisateur</th>
                <th>Palier</th>
                <th>Tentatives</th>
                <th>Statut</th>
                <th>Expire / Utilisé</th>
                <th>Admin</th>
                <th></th>
              </tr>
            </thead>
            <tbody>
              <?php foreach ($codes as $c):
                $isActif = $c['statut']==='actif' && strtotime($c['expire_le'])>time();
                $codeCls = $isActif ? 'code-actif' : ($c['statut']==='utilise' ? 'code-used' : 'code-dead');
                [$sc,$sl] = $statutMeta[$c['statut']] ?? ['st-wait', $c['statut']];
                // Si actif mais expiré → marquer expiré
                if ($c['statut']==='actif' && strtotime($c['expire_le'])<=time()) {
                    [$sc,$sl]=['st-fail','Expiré']; $codeCls='code-dead';
                }
                $remaining = $isActif ? expMin($c['expire_le']) : 0;
              ?>
              <tr>
                <td>
                  <span class="code-display <?= $codeCls ?>"><?= htmlspecialchars($c['code']) ?></span>
                </td>
                <td>
                  <span class="mono"><?= htmlspecialchars($c['reference']) ?></span><br>
                  <span style="font-size:10.5px;color:var(--muted)">
                    <?= number_format((float)$c['montant_total'],0,',',' ') ?> <?= htmlspecialchars($c['devise_source']) ?>
                  </span>
                </td>
                <td>
                  <div style="display:flex;align-items:center;gap:8px">
                    <div class="ua-xs"><?= strtoupper(substr($c['prenom_user'],0,1).substr($c['nom_user'],0,1)) ?></div>
                    <div>
                      <div style="font-size:13px;font-weight:600">
                        <?= htmlspecialchars($c['prenom_user'].' '.$c['nom_user']) ?>
                      </div>
                      <div style="font-size:11px;color:var(--muted)"><?= htmlspecialchars($c['email_user']) ?></div>
                    </div>
                  </div>
                </td>
                <td>
                  <div style="display:inline-flex;align-items:center;justify-content:center;
                    width:28px;height:28px;border-radius:7px;
                    background:var(--orange-dim);color:var(--orange-lt);
                    font-family:var(--font-display);font-size:13px;font-weight:800">
                    <?= (int)$c['palier'] ?>
                  </div>
                </td>
                <td>
                  <div class="tentatives-bar" title="<?= (int)$c['tentatives'] ?>/<?= (int)$c['max_tentatives'] ?> tentatives">
                    <?php for ($t=1;$t<=(int)$c['max_tentatives'];$t++): ?>
                    <div class="tb-dot <?= $t<=(int)$c['tentatives']?'tb-used':'tb-free' ?>"></div>
                    <?php endfor; ?>
                  </div>
                  <div style="font-size:10.5px;color:var(--muted);margin-top:3px">
                    <?= (int)$c['tentatives'] ?>/<?= (int)$c['max_tentatives'] ?>
                  </div>
                </td>
                <td><span class="st-badge <?= $sc ?>"><?= $sl ?></span></td>
                <td>
                  <?php if ($isActif): ?>
                    <div style="font-size:12px;font-weight:600;
                      color:<?= $remaining<5?'var(--danger)':($remaining<15?'var(--warning)':'var(--success)') ?>">
                      <i class="fa-regular fa-clock"></i> <?= $remaining ?>min
                    </div>
                    <div style="font-size:10.5px;color:var(--muted)">
                      Exp. <?= fdt($c['expire_le']) ?>
                    </div>
                  <?php elseif ($c['statut']==='utilise'): ?>
                    <div style="font-size:11.5px;color:var(--info)">
                      <i class="fa-solid fa-circle-check"></i>
                      <?= fdt($c['utilise_le']) ?>
                    </div>
                  <?php else: ?>
                    <div style="font-size:11.5px;color:var(--muted)">
                      <?= fdt($c['expire_le']) ?>
                    </div>
                  <?php endif; ?>
                </td>
                <td>
                  <div style="font-size:12.5px;font-weight:600">
                    <?= htmlspecialchars($c['prenom_admin'].' '.$c['nom_admin']) ?>
                  </div>
                  <div style="font-size:10.5px;color:var(--muted)"><?= fdt($c['created_at']) ?></div>
                </td>
                <td>
                  <?php if ($isActif): ?>
                  <form method="POST" style="display:inline"
                        onsubmit="return confirm('Invalider ce code ?')">
                    <input type="hidden" name="action"  value="invalider">
                    <input type="hidden" name="code_id" value="<?= (int)$c['id'] ?>">
                    <button class="act-btn ab-kill" title="Invalider">
                      <i class="fa-solid fa-ban"></i>
                    </button>
                  </form>
                  <?php endif; ?>
                </td>
              </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        </div>

        <?php if ($pages > 1): ?>
        <div class="pagination">
          <a href="?p=<?= max(1,$page-1) ?>&statut=<?= $statut ?>&q=<?= urlencode($search) ?>"
             class="pg-btn <?= $page<=1?'disabled':'' ?>">
            <i class="fa-solid fa-chevron-left"></i>
          </a>
          <?php for($i=1;$i<=$pages;$i++):
            if($i<=2||$i>=$pages-1||abs($i-$page)<=1): ?>
          <a href="?p=<?= $i ?>&statut=<?= $statut ?>&q=<?= urlencode($search) ?>"
             class="pg-btn <?= $i===$page?'active':'' ?>"><?= $i ?></a>
          <?php elseif(abs($i-$page)==2): ?>
            <span style="color:var(--muted);padding:0 4px">…</span>
          <?php endif; endfor; ?>
          <a href="?p=<?= min($pages,$page+1) ?>&statut=<?= $statut ?>&q=<?= urlencode($search) ?>"
             class="pg-btn <?= $page>=$pages?'disabled':'' ?>">
            <i class="fa-solid fa-chevron-right"></i>
          </a>
          <span class="pg-info">Page <?= $page ?>/<?= $pages ?></span>
        </div>
        <?php endif; ?>
        <?php endif; ?>
      </div>
    </div>

    <!-- ── Colonne droite : génération rapide ─────────── -->
    <div>
      <div class="gen-panel">
        <div class="gen-hd">
          <div class="gen-title">
            <i class="fa-solid fa-key" style="color:var(--orange);margin-right:7px"></i>
            Génération rapide
          </div>
        </div>

        <!-- Code généré (affiché si POST réussi) -->
        <?php if ($newCode && $msgType === 'success'): ?>
        <div class="result-card">
          <span class="result-code"><?= htmlspecialchars($newCode) ?></span>
          <div class="result-ref"><?= htmlspecialchars($msg) ?></div>
          <div class="result-exp">
            <i class="fa-regular fa-clock"></i> Valable 30 minutes
          </div>
        </div>
        <?php endif; ?>

        <!-- Transferts en attente -->
        <?php if (empty($transfertsAtt)): ?>
        <div class="empty" style="padding:28px">
          <i class="fa-solid fa-circle-check"></i>
          <p>Aucun transfert en attente de code.</p>
        </div>
        <?php else: ?>
        <div style="padding:10px 18px 6px;font-size:11px;text-transform:uppercase;
          letter-spacing:.09em;color:var(--muted)">
          <?= count($transfertsAtt) ?> transfert<?= count($transfertsAtt)>1?'s':'' ?> en attente
        </div>
        <?php foreach ($transfertsAtt as $t):
          $rem = $t['code_expire_le'] ? expMin($t['code_expire_le']) : 0;
        ?>
        <div class="tec-card">
          <div class="tec-ref"><?= htmlspecialchars($t['reference']) ?></div>
          <div class="tec-user">
            <span class="tec-palier"><?= (int)$t['palier_actuel'] ?>/4</span>
            <?= htmlspecialchars($t['prenom_user'].' '.$t['nom_user']) ?>
          </div>
          <div style="display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:8px">
            <div>
              <div class="tec-amount">
                <?= number_format((float)$t['montant_total'],0,',',' ') ?>
                <small style="font-size:11px;font-weight:400"><?= htmlspecialchars($t['devise_source']) ?></small>
              </div>
              <div style="font-size:11px;color:var(--muted)"><?= htmlspecialchars($t['email_user']) ?></div>
            </div>
            <div style="text-align:right">
              <?php if ($t['code_actif']): ?>
              <div style="font-family:monospace;font-size:18px;font-weight:800;
                color:var(--orange-lt);letter-spacing:.18em"><?= htmlspecialchars($t['code_actif']) ?></div>
              <div class="tec-timer" style="justify-content:flex-end;
                color:<?= $rem<5?'var(--danger)':'var(--muted)' ?>">
                <i class="fa-regular fa-clock"></i> <?= $rem ?>min
              </div>
              <?php else: ?>
              <form method="POST">
                <input type="hidden" name="action"    value="generer">
                <input type="hidden" name="reference" value="<?= htmlspecialchars($t['reference']) ?>">
                <button type="submit" style="background:var(--orange);border:none;
                  border-radius:8px;color:var(--bg);padding:7px 14px;
                  font-size:12.5px;font-weight:700;cursor:pointer;transition:all var(--t);
                  display:inline-flex;align-items:center;gap:6px">
                  <i class="fa-solid fa-key"></i> Générer
                </button>
              </form>
              <?php endif; ?>
            </div>
          </div>

          <?php if ($t['code_actif']): ?>
          <form method="POST" style="margin-top:10px">
            <input type="hidden" name="action"    value="generer">
            <input type="hidden" name="reference" value="<?= htmlspecialchars($t['reference']) ?>">
            <button type="submit" style="width:100%;background:rgba(249,115,22,.08);
              border:1px solid var(--border-o);border-radius:7px;color:var(--orange);
              padding:6px;font-size:12px;font-weight:600;cursor:pointer;transition:all var(--t)">
              <i class="fa-solid fa-arrows-rotate"></i> Nouveau code
            </button>
          </form>
          <?php endif; ?>
        </div>
        <?php endforeach; ?>
        <?php endif; ?>

        <!-- Formulaire référence manuelle -->
        <div style="padding:16px 18px;border-top:1px solid var(--border)">
          <div style="font-size:11.5px;font-weight:600;text-transform:uppercase;
            letter-spacing:.08em;color:var(--muted);margin-bottom:10px">
            Référence manuelle
          </div>
          <form method="POST" style="display:flex;gap:7px">
            <input type="hidden" name="action" value="generer">
            <input type="text" name="reference"
                   style="flex:1;background:rgba(255,255,255,.04);border:1px solid var(--border);
                     border-radius:8px;color:var(--text);font-family:monospace;font-size:12.5px;
                     padding:8px 11px;outline:none;transition:border-color var(--t)"
                   placeholder="TXN-20240101-XXXXXXXX"
                   onfocus="this.style.borderColor='var(--border-o)'"
                   onblur="this.style.borderColor='var(--border)'" required>
            <button type="submit"
                    style="background:var(--orange);border:none;border-radius:8px;
                      color:var(--bg);padding:8px 14px;font-size:13px;font-weight:700;
                      cursor:pointer;transition:all var(--t);white-space:nowrap">
              <i class="fa-solid fa-key"></i>
            </button>
          </form>
        </div>

      </div>
    </div>

  </div><!-- /.layout-2 -->

</div>
</main>
</div>
<script src="https://cdnjs.cloudflare.com/ajax/libs/bootstrap/5.3.3/js/bootstrap.bundle.min.js"></script>
<script>
// Auto-refresh timer des codes actifs toutes les 30s
setInterval(() => {
  document.querySelectorAll('[data-expire]').forEach(el => {
    const rem = Math.max(0, Math.round((parseInt(el.dataset.expire) - Date.now() / 1000) / 60));
    el.textContent = rem + 'min';
    el.style.color = rem < 5 ? 'var(--danger)' : rem < 15 ? 'var(--warning)' : 'var(--success)';
  });
}, 30000);
</script>
</body>
</html>