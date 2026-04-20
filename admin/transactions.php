<?php
/**
 * admin/transactions.php — Historique complet des transactions BankPlus
 */
declare(strict_types=1);
ini_set('session.cookie_httponly', '1');
ini_set('session.cookie_samesite', 'Strict');
session_start();

if (empty($_SESSION['auth']) || $_SESSION['auth'] !== true || ($_SESSION['role'] ?? '') !== 'admin') {
    header('Location: ../login.php'); exit;
}

require_once __DIR__ . '/../config/connect_db.php';
$currentPage = 'transactions';

// ── Filtres ───────────────────────────────────────────────────
$search  = trim($_GET['q']      ?? '');
$type    = $_GET['type']         ?? '';
$statut  = $_GET['statut']       ?? '';
$dateD   = $_GET['date_debut']   ?? '';
$dateF   = $_GET['date_fin']     ?? '';
$page    = max(1, (int)($_GET['p'] ?? 1));
$perPage = 20;
$offset  = ($page - 1) * $perPage;

$where  = ['t.deleted_at IS NULL'];
$params = [];

if ($search) {
    $where[]    = "(t.reference LIKE :q OR u_src.email LIKE :q OR u_dst.email LIKE :q
                   OR u_src.nom LIKE :q OR u_dst.nom LIKE :q)";
    $params[':q'] = "%$search%";
}
if ($type)   { $where[] = "t.type=:type";     $params[':type']=$type; }
if ($statut) { $where[] = "t.statut=:statut"; $params[':statut']=$statut; }
if ($dateD)  { $where[] = "DATE(t.created_at)>=:dd"; $params[':dd']=$dateD; }
if ($dateF)  { $where[] = "DATE(t.created_at)<=:df"; $params[':df']=$dateF; }

$joins = "
    LEFT JOIN wallets w_src     ON w_src.id  = t.wallet_source_id
    LEFT JOIN wallets w_dst     ON w_dst.id  = t.wallet_destination_id
    LEFT JOIN utilisateurs u_src ON u_src.id = w_src.user_id
    LEFT JOIN utilisateurs u_dst ON u_dst.id = w_dst.user_id
";
$whereStr = implode(' AND ', $where);

$countStmt = $pdo->prepare("SELECT COUNT(*) FROM transactions t $joins WHERE $whereStr");
$countStmt->execute($params);
$total = (int)$countStmt->fetchColumn();
$pages = max(1, (int)ceil($total / $perPage));

$stmt = $pdo->prepare("
    SELECT t.*,
           u_src.nom AS nom_src, u_src.prenom AS prenom_src, u_src.email AS email_src,
           u_dst.nom AS nom_dst, u_dst.prenom AS prenom_dst, u_dst.email AS email_dst,
           w_src.numero_compte AS num_src, w_dst.numero_compte AS num_dst,
           a.nom AS nom_admin, a.prenom AS prenom_admin
    FROM transactions t
    $joins
    LEFT JOIN administrateurs a ON a.id = t.admin_id
    WHERE $whereStr
    ORDER BY t.created_at DESC
    LIMIT $perPage OFFSET $offset
");
$stmt->execute($params);
$txList = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];

// ── Agrégats (filtres actuels) ────────────────────────────────
$aggStmt = $pdo->prepare("
    SELECT
      COUNT(*) AS nb,
      COALESCE(SUM(CASE WHEN t.statut='validee' THEN t.montant ELSE 0 END),0) AS vol_valid,
      SUM(t.statut='validee')    AS nb_valid,
      SUM(t.statut='en_attente') AS nb_att,
      SUM(t.statut='echouee')    AS nb_fail
    FROM transactions t $joins WHERE $whereStr
");
$aggStmt->execute($params);
$agg = $aggStmt->fetch(PDO::FETCH_ASSOC) ?: [];

function fmtNum(float $n): string { return number_format($n, 0, ',', ' '); }

$typeMeta = [
    'virement'     => ['Virement',     'badge-blue'],
    'credit_admin' => ['Crédit admin', 'badge-green'],
    'debit_admin'  => ['Débit admin',  'badge-red'],
    'depot'        => ['Dépôt',        'badge-teal'],
    'retrait'      => ['Retrait',      'badge-orange'],
];
$statutMeta = [
    'validee'    => ['Validée',    'st-ok'],
    'en_attente' => ['En attente', 'st-wait'],
    'en_cours'   => ['En cours',   'st-wait'],
    'echouee'    => ['Échouée',    'st-fail'],
    'annulee'    => ['Annulée',    'st-fail'],
    'remboursee' => ['Remboursée', 'st-info'],
];
?>
<!DOCTYPE html>
<html lang="fr">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width,initial-scale=1.0">
<title>BankPlus Admin — Transactions</title>
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/bootstrap/5.3.3/css/bootstrap.min.css">
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.2/css/all.min.css">
<link href="https://fonts.googleapis.com/css2?family=Syne:wght@400;600;700;800&family=DM+Sans:wght@300;400;500;600&display=swap" rel="stylesheet">
<link rel="stylesheet" href="../layouts/style.css">
<style>
.agg-row{display:grid;grid-template-columns:repeat(4,1fr);gap:14px;margin-bottom:20px}
@media(max-width:900px){.agg-row{grid-template-columns:1fr 1fr}}
.agg-card{background:var(--bg2);border:1px solid var(--border);border-radius:var(--radius);
  padding:16px;display:flex;align-items:center;gap:13px}
.agg-ico{width:36px;height:36px;border-radius:9px;display:flex;align-items:center;
  justify-content:center;font-size:15px;flex-shrink:0}
.agg-lbl{font-size:11px;font-weight:600;text-transform:uppercase;letter-spacing:.08em;color:var(--muted)}
.agg-val{font-family:var(--font-display);font-size:20px;font-weight:800;margin-top:2px}

.panel{background:var(--bg2);border:1px solid var(--border);border-radius:var(--radius-lg);overflow:hidden}
.panel-hd{padding:16px 20px 14px;border-bottom:1px solid var(--border)}
.panel-hd-top{display:flex;align-items:center;justify-content:space-between;
  flex-wrap:wrap;gap:10px;margin-bottom:12px}
.panel-title{font-family:var(--font-display);font-size:15px;font-weight:700}

.filters{display:flex;align-items:center;gap:8px;flex-wrap:wrap}
.fi{background:var(--bg3);border:1px solid var(--border);border-radius:8px;
  color:var(--text);font-family:var(--font-body);font-size:12.5px;
  padding:7px 11px;outline:none;transition:border-color var(--t);cursor:pointer}
.fi:focus{border-color:var(--border-o)}
.fi option{background:var(--bg2)}
.fi-date{width:130px}

.si{position:relative;display:flex;align-items:center}
.si-ico{position:absolute;left:10px;color:var(--muted);font-size:12px;pointer-events:none}
.si input{background:var(--bg3);border:1px solid var(--border);border-radius:8px;
  color:var(--text);font-size:12.5px;padding:7px 11px 7px 32px;
  outline:none;transition:border-color var(--t);min-width:200px;font-family:var(--font-body)}
.si input:focus{border-color:var(--border-o)}
.si input::placeholder{color:var(--muted)}

.btn-filter{display:inline-flex;align-items:center;gap:6px;padding:7px 14px;
  background:var(--orange);color:var(--bg);border:none;border-radius:8px;
  font-size:12.5px;font-weight:600;cursor:pointer;transition:all var(--t)}
.btn-filter:hover{background:var(--orange-lt)}
.btn-reset{display:inline-flex;align-items:center;gap:6px;padding:7px 14px;
  background:rgba(255,255,255,.05);color:var(--text2);border:1px solid var(--border);
  border-radius:8px;font-size:12.5px;font-weight:500;cursor:pointer;transition:all var(--t);text-decoration:none}
.btn-reset:hover{background:rgba(255,255,255,.1);color:var(--text)}

.adm-table{width:100%;border-collapse:collapse}
.adm-table th{font-size:10.5px;font-weight:700;text-transform:uppercase;letter-spacing:.09em;
  color:var(--muted);padding:10px 16px;text-align:left;border-bottom:1px solid var(--border);white-space:nowrap}
.adm-table td{padding:12px 16px;font-size:13px;border-bottom:1px solid var(--border);vertical-align:middle}
.adm-table tr:last-child td{border-bottom:none}
.adm-table tr:hover td{background:rgba(255,255,255,.02)}
.mono{font-family:monospace;font-size:12px;color:var(--muted)}

.badge-pill{display:inline-flex;align-items:center;font-size:10.5px;font-weight:600;
  padding:3px 9px;border-radius:100px;white-space:nowrap}
.badge-blue  {background:var(--info-dim);color:var(--info)}
.badge-green {background:var(--success-dim);color:var(--success)}
.badge-red   {background:var(--danger-dim);color:var(--danger)}
.badge-teal  {background:var(--teal-dim);color:var(--teal)}
.badge-orange{background:var(--orange-dim);color:var(--orange-lt)}
.badge-gray  {background:rgba(255,255,255,.06);color:var(--muted)}

.st-badge{display:inline-flex;align-items:center;font-size:10.5px;font-weight:600;
  padding:3px 9px;border-radius:100px;white-space:nowrap}
.st-ok  {background:var(--success-dim);color:var(--success)}
.st-wait{background:var(--warning-dim);color:var(--warning)}
.st-fail{background:var(--danger-dim);color:var(--danger)}
.st-info{background:var(--info-dim);color:var(--info)}

.ua-sm{width:28px;height:28px;border-radius:7px;flex-shrink:0;
  background:linear-gradient(135deg,var(--orange-dk),var(--orange));
  display:flex;align-items:center;justify-content:center;
  font-size:11px;font-weight:700;color:var(--bg)}

.amount-in {color:var(--success);font-family:var(--font-display);font-weight:700}
.amount-out{color:var(--orange-lt);font-family:var(--font-display);font-weight:700}

.pagination{display:flex;align-items:center;gap:5px;padding:14px 16px;border-top:1px solid var(--border);flex-wrap:wrap}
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

  <!-- ── Agrégats ──────────────────────────────────────────── -->
  <div class="agg-row">
    <div class="agg-card">
      <div class="agg-ico" style="background:var(--orange-dim);color:var(--orange)">
        <i class="fa-solid fa-arrow-right-arrow-left"></i>
      </div>
      <div>
        <div class="agg-lbl">Total (filtre)</div>
        <div class="agg-val"><?= number_format((int)$agg['nb']) ?></div>
      </div>
    </div>
    <div class="agg-card">
      <div class="agg-ico" style="background:var(--success-dim);color:var(--success)">
        <i class="fa-solid fa-circle-check"></i>
      </div>
      <div>
        <div class="agg-lbl">Validées</div>
        <div class="agg-val" style="color:var(--success)"><?= number_format((int)$agg['nb_valid']) ?></div>
      </div>
    </div>
    <div class="agg-card">
      <div class="agg-ico" style="background:var(--warning-dim);color:var(--warning)">
        <i class="fa-solid fa-clock"></i>
      </div>
      <div>
        <div class="agg-lbl">En attente</div>
        <div class="agg-val" style="color:var(--warning)"><?= number_format((int)$agg['nb_att']) ?></div>
      </div>
    </div>
    <div class="agg-card">
      <div class="agg-ico" style="background:var(--info-dim);color:var(--info)">
        <i class="fa-solid fa-coins"></i>
      </div>
      <div>
        <div class="agg-lbl">Volume validé</div>
        <div class="agg-val"><?= fmtNum((float)$agg['vol_valid']) ?></div>
      </div>
    </div>
  </div>

  <!-- ── Panel ─────────────────────────────────────────────── -->
  <div class="panel">
    <div class="panel-hd">
      <div class="panel-hd-top">
        <div class="panel-title">
          Transactions
          <span style="font-size:12px;font-weight:400;color:var(--muted);margin-left:8px">
            <?= number_format($total) ?> résultat<?= $total>1?'s':'' ?>
          </span>
        </div>
      </div>
      <!-- Filtres -->
      <form method="GET" class="filters">
        <div class="si">
          <i class="fa-solid fa-magnifying-glass si-ico"></i>
          <input type="text" name="q" value="<?= htmlspecialchars($search) ?>"
                 placeholder="Référence, email, nom…">
        </div>
        <select name="type" class="fi">
          <option value="">Type</option>
          <option value="virement"     <?= $type==='virement'?'selected':''     ?>>Virement</option>
          <option value="credit_admin" <?= $type==='credit_admin'?'selected':'' ?>>Crédit admin</option>
          <option value="debit_admin"  <?= $type==='debit_admin'?'selected':''  ?>>Débit admin</option>
          <option value="depot"        <?= $type==='depot'?'selected':''        ?>>Dépôt</option>
          <option value="retrait"      <?= $type==='retrait'?'selected':''      ?>>Retrait</option>
        </select>
        <select name="statut" class="fi">
          <option value="">Statut</option>
          <option value="validee"    <?= $statut==='validee'?'selected':''    ?>>Validée</option>
          <option value="en_attente" <?= $statut==='en_attente'?'selected':'' ?>>En attente</option>
          <option value="echouee"    <?= $statut==='echouee'?'selected':''    ?>>Échouée</option>
          <option value="annulee"    <?= $statut==='annulee'?'selected':''    ?>>Annulée</option>
        </select>
        <input type="date" name="date_debut" value="<?= htmlspecialchars($dateD) ?>"
               class="fi fi-date" title="Date début">
        <input type="date" name="date_fin"   value="<?= htmlspecialchars($dateF) ?>"
               class="fi fi-date" title="Date fin">
        <button type="submit" class="btn-filter">
          <i class="fa-solid fa-magnifying-glass"></i> Filtrer
        </button>
        <a href="transactions.php" class="btn-reset">
          <i class="fa-solid fa-xmark"></i> Annuler
        </a>
      </form>
    </div>

    <div class="table-responsive">
      <table class="adm-table">
        <thead>
          <tr>
            <th>Référence</th>
            <th>Type</th>
            <th>Expéditeur</th>
            <th>Destinataire</th>
            <th>Montant</th>
            <th>Devise</th>
            <th>Frais</th>
            <th>Statut</th>
            <th>Date</th>
          </tr>
        </thead>
        <tbody>
          <?php if (empty($txList)): ?>
          <tr>
            <td colspan="9" style="text-align:center;padding:40px;color:var(--muted)">
              <i class="fa-regular fa-folder-open" style="font-size:28px;display:block;margin-bottom:10px;opacity:.4"></i>
              Aucune transaction trouvée
            </td>
          </tr>
          <?php endif; ?>
          <?php foreach ($txList as $tx):
            [$tl,$tc]  = $typeMeta[$tx['type']]   ?? [$tx['type'],  'badge-gray'];
            [$sl,$sc]  = $statutMeta[$tx['statut']] ?? [$tx['statut'],'st-wait'];
            $isAdmin   = $tx['admin_id'] !== null;
            $srcName   = $isAdmin
              ? ('Admin : '.htmlspecialchars(($tx['prenom_admin']??'').' '.($tx['nom_admin']??'')))
              : htmlspecialchars(trim(($tx['prenom_src']??'').' '.($tx['nom_src']??'')));
            $dstName   = htmlspecialchars(trim(($tx['prenom_dst']??'').' '.($tx['nom_dst']??'')));
          ?>
          <tr>
            <td>
              <span class="mono"><?= htmlspecialchars(substr($tx['reference'],0,18)) ?>…</span>
            </td>
            <td><span class="badge-pill <?= $tc ?>"><?= $tl ?></span></td>
            <td>
              <?php if ($srcName && $srcName !== ' '): ?>
              <div style="display:flex;align-items:center;gap:8px">
                <div class="ua-sm"><?= strtoupper(substr($srcName,0,2)) ?></div>
                <div>
                  <div style="font-size:13px;font-weight:600"><?= $srcName ?></div>
                  <?php if ($tx['num_src']): ?>
                  <div class="mono" style="font-size:10.5px"><?= htmlspecialchars($tx['num_src']) ?></div>
                  <?php endif; ?>
                </div>
              </div>
              <?php else: ?>
              <span class="mono" style="opacity:.4">—</span>
              <?php endif; ?>
            </td>
            <td>
              <?php if ($dstName && $dstName !== ' '): ?>
              <div style="display:flex;align-items:center;gap:8px">
                <div class="ua-sm" style="background:linear-gradient(135deg,#0891B2,var(--teal))">
                  <?= strtoupper(substr($dstName,0,2)) ?>
                </div>
                <div>
                  <div style="font-size:13px;font-weight:600"><?= $dstName ?></div>
                  <?php if ($tx['num_dst']): ?>
                  <div class="mono" style="font-size:10.5px"><?= htmlspecialchars($tx['num_dst']) ?></div>
                  <?php endif; ?>
                </div>
              </div>
              <?php else: ?>
              <span class="mono" style="opacity:.4">—</span>
              <?php endif; ?>
            </td>
            <td>
              <span style="font-family:var(--font-display);font-size:14px;font-weight:700">
                <?= fmtNum((float)$tx['montant']) ?>
              </span>
            </td>
            <td>
              <span style="font-size:11.5px;font-weight:600;color:var(--muted)">
                <?= htmlspecialchars($tx['devise_source']) ?>
                <?php if ($tx['devise_source']!==$tx['devise_destination']): ?>
                → <?= htmlspecialchars($tx['devise_destination']) ?>
                <?php endif; ?>
              </span>
            </td>
            <td>
              <span style="font-size:12px;color:var(--muted)">
                <?= $tx['frais']>0 ? fmtNum((float)$tx['frais']) : '—' ?>
              </span>
            </td>
            <td><span class="st-badge <?= $sc ?>"><?= $sl ?></span></td>
            <td>
              <span style="font-size:12px"><?= date('d/m/Y', strtotime($tx['created_at'])) ?></span><br>
              <small style="color:var(--muted)"><?= date('H:i', strtotime($tx['created_at'])) ?></small>
            </td>
          </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>

    <?php if ($pages > 1): ?>
    <div class="pagination">
      <a href="?p=<?= max(1,$page-1) ?>&<?= http_build_query(compact('search','type','statut','dateD','dateF')) ?>"
         class="pg-btn <?= $page<=1?'disabled':'' ?>">
        <i class="fa-solid fa-chevron-left"></i>
      </a>
      <?php for ($i=1;$i<=$pages;$i++):
        if ($i<=2||$i>=$pages-1||abs($i-$page)<=1): ?>
      <a href="?p=<?= $i ?>&<?= http_build_query(compact('search','type','statut','dateD','dateF')) ?>"
         class="pg-btn <?= $i===$page?'active':'' ?>"><?= $i ?></a>
      <?php elseif(abs($i-$page)==2): ?>
        <span style="color:var(--muted);padding:0 4px">…</span>
      <?php endif; endfor; ?>
      <a href="?p=<?= min($pages,$page+1) ?>&<?= http_build_query(compact('search','type','statut','dateD','dateF')) ?>"
         class="pg-btn <?= $page>=$pages?'disabled':'' ?>">
        <i class="fa-solid fa-chevron-right"></i>
      </a>
      <span class="pg-info">
        Page <?= $page ?>/<?= $pages ?> · <?= number_format($total) ?> transaction<?= $total>1?'s':'' ?>
      </span>
    </div>
    <?php endif; ?>
  </div>

</div>
</main>
</div>
<script src="https://cdnjs.cloudflare.com/ajax/libs/bootstrap/5.3.3/js/bootstrap.bundle.min.js"></script>
</body>
</html>