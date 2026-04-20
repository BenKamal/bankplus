<?php
/**
 * admin/utilisateurs.php — Gestion des utilisateurs BankPlus
 */
declare(strict_types=1);
ini_set('session.cookie_httponly', '1');
ini_set('session.cookie_samesite', 'Strict');
session_start();

if (empty($_SESSION['auth']) || $_SESSION['auth'] !== true || ($_SESSION['role'] ?? '') !== 'admin') {
    header('Location: ../login.php'); exit;
}

require_once __DIR__ . '/../config/connect_db.php';

$currentPage = 'utilisateurs';

// ── Actions POST ──────────────────────────────────────────────
$msg = $msgType = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';
    $uid    = (int)($_POST['user_id'] ?? 0);

    if ($uid > 0) {
        switch ($action) {
            case 'kyc_valider':
                $pdo->prepare("UPDATE utilisateurs SET kyc_verifie=1, kyc_verifie_le=NOW(),
                               kyc_admin_id=? WHERE id=? AND deleted_at IS NULL")
                    ->execute([$_SESSION['admin_id'] ?? null, $uid]);
                $msg = 'KYC validé avec succès.'; $msgType = 'success';
                break;
            case 'activer':
                $pdo->prepare("UPDATE utilisateurs SET statut='actif' WHERE id=? AND deleted_at IS NULL")
                    ->execute([$uid]);
                $msg = 'Compte activé.'; $msgType = 'success';
                break;
            case 'suspendre':
                $pdo->prepare("UPDATE utilisateurs SET statut='suspendu' WHERE id=? AND deleted_at IS NULL")
                    ->execute([$uid]);
                $msg = 'Compte suspendu.'; $msgType = 'warning';
                break;
            case 'supprimer':
                $pdo->prepare("UPDATE utilisateurs SET deleted_at=NOW() WHERE id=? AND deleted_at IS NULL")
                    ->execute([$uid]);
                $msg = 'Utilisateur supprimé (soft delete).'; $msgType = 'danger';
                break;
        }
    }
    header('Location: utilisateurs.php?msg=' . urlencode($msg) . '&type=' . $msgType); exit;
}

if (isset($_GET['msg'])) { $msg = $_GET['msg']; $msgType = $_GET['type'] ?? 'success'; }

// ── Filtres & pagination ──────────────────────────────────────
$search  = trim($_GET['q']       ?? '');
$filtre  = $_GET['filtre']       ?? 'tous';
$page    = max(1, (int)($_GET['p'] ?? 1));
$perPage = 15;
$offset  = ($page - 1) * $perPage;

$where = ["u.deleted_at IS NULL"];
$params = [];

if ($search) {
    $where[]    = "(u.nom LIKE :q OR u.prenom LIKE :q OR u.email LIKE :q OR u.telephone LIKE :q OR w.numero_compte LIKE :q)";
    $params[':q'] = "%$search%";
}
switch ($filtre) {
    case 'actif':      $where[] = "u.statut='actif'";      break;
    case 'en_attente': $where[] = "u.statut='en_attente'"; break;
    case 'suspendu':   $where[] = "u.statut='suspendu'";   break;
    case 'kyc':        $where[] = "u.kyc_verifie=0 AND u.statut='actif'"; break;
}

$whereStr = implode(' AND ', $where);

$countStmt = $pdo->prepare("
    SELECT COUNT(DISTINCT u.id) FROM utilisateurs u
    LEFT JOIN wallets w ON w.user_id=u.id AND w.deleted_at IS NULL
    WHERE $whereStr
");
$countStmt->execute($params);
$total = (int)$countStmt->fetchColumn();
$pages = max(1, (int)ceil($total / $perPage));

$stmt = $pdo->prepare("
    SELECT u.id, u.nom, u.prenom, u.email, u.telephone, u.pays, u.ville,
           u.type_compte, u.devise, u.statut, u.kyc_verifie, u.email_verifie,
           u.created_at, u.derniere_connexion,
           w.id AS wallet_id, w.solde, w.solde_bloque,
           (w.solde - w.solde_bloque) AS disponible,
           w.numero_compte, w.statut AS wallet_statut
    FROM utilisateurs u
    LEFT JOIN wallets w ON w.user_id=u.id AND w.deleted_at IS NULL
    WHERE $whereStr
    ORDER BY u.created_at DESC
    LIMIT $perPage OFFSET $offset
");
$stmt->execute($params);
$users = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];

// ── KPIs ─────────────────────────────────────────────────────
$kpis = $pdo->query("
    SELECT
      COUNT(*) AS total,
      SUM(statut='actif') AS actifs,
      SUM(statut='en_attente') AS attente,
      SUM(statut='suspendu') AS suspendus,
      SUM(kyc_verifie=0 AND statut='actif') AS kyc_pending
    FROM utilisateurs WHERE deleted_at IS NULL
")->fetch(PDO::FETCH_ASSOC) ?: [];

function fmtDate(string $d): string {
    return $d ? date('d/m/Y', strtotime($d)) : '—';
}
function statutBadge(string $s): string {
    $m=['actif'=>['success','Actif'],'en_attente'=>['warning','En attente'],
        'suspendu'=>['danger','Suspendu'],'bloque'=>['danger','Bloqué']];
    [$c,$l]=$m[$s]??['info',ucfirst($s)];
    return "<span class=\"sbadge sbadge-$c\">$l</span>";
}
?>
<!DOCTYPE html>
<html lang="fr">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width,initial-scale=1.0">
<title>BankPlus Admin — Utilisateurs</title>
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/bootstrap/5.3.3/css/bootstrap.min.css">
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.2/css/all.min.css">
<link href="https://fonts.googleapis.com/css2?family=Syne:wght@400;600;700;800&family=DM+Sans:wght@300;400;500;600&display=swap" rel="stylesheet">
<link rel="stylesheet" href="../layouts/style.css">
<style>
.krow{display:grid;grid-template-columns:repeat(5,1fr);gap:14px;margin-bottom:22px}
@media(max-width:1199px){.krow{grid-template-columns:repeat(3,1fr)}}
@media(max-width:640px) {.krow{grid-template-columns:1fr 1fr}}

.kc{background:var(--bg2);border:1px solid var(--border);border-radius:var(--radius);
  padding:16px 16px 14px;position:relative;overflow:hidden;cursor:default}
.kc:hover{border-color:var(--border2)}
.kc-top{display:flex;justify-content:space-between;align-items:center;margin-bottom:10px}
.kc-ico{width:34px;height:34px;border-radius:9px;display:flex;align-items:center;
  justify-content:center;font-size:14px;flex-shrink:0}
.kc-lbl{font-size:10.5px;font-weight:700;text-transform:uppercase;letter-spacing:.09em;color:var(--muted)}
.kc-val{font-family:var(--font-display);font-size:24px;font-weight:800}
.kc-sub{font-size:11px;color:var(--muted);margin-top:3px}

.panel{background:var(--bg2);border:1px solid var(--border);border-radius:var(--radius-lg);overflow:hidden}
.panel-hd{display:flex;align-items:center;justify-content:space-between;
  padding:16px 20px 14px;border-bottom:1px solid var(--border);flex-wrap:wrap;gap:10px}
.panel-title{font-family:var(--font-display);font-size:15px;font-weight:700}

.filter-bar{display:flex;align-items:center;gap:8px;flex-wrap:wrap}
.filter-btn{padding:6px 14px;border-radius:100px;font-size:12.5px;font-weight:600;
  border:1px solid var(--border);background:rgba(255,255,255,.03);
  color:var(--text3);cursor:pointer;transition:all var(--t);text-decoration:none;white-space:nowrap}
.filter-btn:hover{border-color:var(--border2);color:var(--text)}
.filter-btn.active{background:var(--orange-dim);border-color:var(--border-o);color:var(--orange-lt)}

.search-wrap{position:relative;display:flex;align-items:center}
.search-ico{position:absolute;left:12px;color:var(--muted);font-size:13px;pointer-events:none}
.search-input{background:var(--bg3);border:1px solid var(--border);border-radius:9px;
  color:var(--text);font-family:var(--font-body);font-size:13px;
  padding:8px 14px 8px 36px;outline:none;transition:all var(--t);min-width:220px}
.search-input:focus{border-color:var(--border-o);background:var(--orange-gl2)}
.search-input::placeholder{color:var(--muted)}

.adm-table{width:100%;border-collapse:collapse}
.adm-table th{font-size:10.5px;font-weight:700;text-transform:uppercase;letter-spacing:.09em;
  color:var(--muted);padding:10px 16px;text-align:left;border-bottom:1px solid var(--border);white-space:nowrap}
.adm-table td{padding:12px 16px;font-size:13px;border-bottom:1px solid var(--border);vertical-align:middle}
.adm-table tr:last-child td{border-bottom:none}
.adm-table tr:hover td{background:rgba(255,255,255,.02)}

.ua{width:34px;height:34px;border-radius:9px;flex-shrink:0;
  background:linear-gradient(135deg,var(--orange-dk),var(--orange));
  display:flex;align-items:center;justify-content:center;
  font-family:var(--font-display);font-size:13px;font-weight:700;color:var(--bg)}
.u-info{flex:1;min-width:0}
.u-name{font-size:13.5px;font-weight:600}
.u-email{font-size:11.5px;color:var(--muted);white-space:nowrap;overflow:hidden;text-overflow:ellipsis;max-width:180px}
.mono{font-family:monospace;font-size:12px;color:var(--muted)}

.sbadge{display:inline-flex;align-items:center;font-size:10.5px;font-weight:600;
  padding:3px 9px;border-radius:100px}
.sbadge-success{background:var(--success-dim);color:var(--success)}
.sbadge-warning{background:var(--warning-dim);color:var(--warning)}
.sbadge-danger {background:var(--danger-dim);color:var(--danger)}
.sbadge-info   {background:var(--info-dim);color:var(--info)}

.kyc-ok  {color:var(--success);font-size:13px}
.kyc-no  {color:var(--danger);font-size:13px}
.email-ok{color:var(--success);font-size:13px}
.email-no{color:var(--muted);font-size:13px}

.act-wrap{display:flex;gap:6px;align-items:center}
.act-btn{display:inline-flex;align-items:center;gap:4px;padding:5px 10px;
  border-radius:6px;font-size:11.5px;font-weight:600;border:1px solid transparent;
  cursor:pointer;transition:all var(--t);text-decoration:none;white-space:nowrap;background:none}
.act-ok   {background:var(--success-dim);border-color:rgba(34,197,94,.25);color:var(--success)}
.act-ok:hover{background:rgba(34,197,94,.22)}
.act-warn {background:var(--warning-dim);border-color:rgba(234,179,8,.25);color:var(--warning)}
.act-warn:hover{background:rgba(234,179,8,.22)}
.act-info {background:var(--info-dim);border-color:rgba(14,165,233,.25);color:var(--info)}
.act-info:hover{background:rgba(14,165,233,.22)}
.act-del  {background:var(--danger-dim);border-color:rgba(239,68,68,.2);color:var(--danger)}
.act-del:hover{background:rgba(239,68,68,.2)}

.pagination{display:flex;align-items:center;gap:6px;padding:14px 16px;border-top:1px solid var(--border)}
.pg-btn{width:32px;height:32px;border-radius:7px;border:1px solid var(--border);
  display:flex;align-items:center;justify-content:center;font-size:12.5px;font-weight:600;
  background:rgba(255,255,255,.03);color:var(--text2);cursor:pointer;transition:all var(--t);text-decoration:none}
.pg-btn:hover{background:var(--orange-dim);border-color:var(--border-o);color:var(--orange)}
.pg-btn.active{background:var(--orange);color:var(--bg);border-color:var(--orange)}
.pg-btn.disabled{opacity:.35;pointer-events:none}
.pg-info{font-size:12px;color:var(--muted);margin-left:auto}

.msg-banner{padding:12px 18px;border-radius:var(--radius);margin-bottom:18px;
  display:flex;align-items:center;gap:10px;font-size:13.5px;font-weight:500;
  border:1px solid transparent}
.msg-success{background:var(--success-dim);border-color:rgba(34,197,94,.25);color:var(--success)}
.msg-warning{background:var(--warning-dim);border-color:rgba(234,179,8,.25);color:var(--warning)}
.msg-danger {background:var(--danger-dim);border-color:rgba(239,68,68,.25);color:var(--danger)}

.type-badge{display:inline-flex;align-items:center;font-size:10.5px;font-weight:600;
  padding:3px 8px;border-radius:100px}
.type-standard  {background:var(--orange-dim);color:var(--orange-lt)}
.type-premium   {background:var(--info-dim);color:var(--info)}
.type-entreprise{background:var(--purple-dim);color:var(--purple)}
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
    <?= htmlspecialchars($msg) ?>
  </div>
  <?php endif; ?>

  <!-- ── KPIs ──────────────────────────────────────────────── -->
  <div class="krow">
    <?php
    $kcards = [
      ['Total', (int)$kpis['total'], 'fa-users', 'var(--orange-dim)', 'var(--orange)', 'tous'],
      ['Actifs', (int)$kpis['actifs'], 'fa-circle-check', 'var(--success-dim)', 'var(--success)', 'actif'],
      ['En attente', (int)$kpis['attente'], 'fa-clock', 'var(--warning-dim)', 'var(--warning)', 'en_attente'],
      ['Suspendus', (int)$kpis['suspendus'], 'fa-ban', 'var(--danger-dim)', 'var(--danger)', 'suspendu'],
      ['KYC en attente', (int)$kpis['kyc_pending'], 'fa-id-card', 'var(--info-dim)', 'var(--info)', 'kyc'],
    ];
    foreach ($kcards as [$lbl, $val, $ico, $bg, $col, $f]):
    ?>
    <a href="?filtre=<?= $f ?>&q=<?= urlencode($search) ?>"
       class="kc" style="text-decoration:none;color:inherit">
      <div class="kc-top">
        <span class="kc-lbl"><?= $lbl ?></span>
        <div class="kc-ico" style="background:<?= $bg ?>;color:<?= $col ?>">
          <i class="fa-solid <?= $ico ?>"></i>
        </div>
      </div>
      <div class="kc-val" style="color:<?= $filtre===$f?$col:'var(--text)' ?>"><?= number_format($val) ?></div>
    </a>
    <?php endforeach; ?>
  </div>

  <!-- ── Panel liste ───────────────────────────────────────── -->
  <div class="panel">
    <div class="panel-hd">
      <div class="panel-title">
        Utilisateurs
        <span style="font-size:12px;font-weight:400;color:var(--muted);margin-left:8px">
          <?= number_format($total) ?> résultat<?= $total>1?'s':'' ?>
        </span>
      </div>
      <div style="display:flex;align-items:center;gap:10px;flex-wrap:wrap">
        <!-- Recherche -->
        <form method="GET" style="display:flex;align-items:center;gap:0">
          <input type="hidden" name="filtre" value="<?= htmlspecialchars($filtre) ?>">
          <div class="search-wrap">
            <i class="fa-solid fa-magnifying-glass search-ico"></i>
            <input type="text" name="q" value="<?= htmlspecialchars($search) ?>"
                   class="search-input" placeholder="Nom, email, téléphone, compte…">
          </div>
        </form>
        <!-- Filtres -->
        <div class="filter-bar">
          <?php
          $filtres = ['tous'=>'Tous','actif'=>'Actifs','en_attente'=>'En attente',
                      'suspendu'=>'Suspendus','kyc'=>'KYC'];
          foreach ($filtres as $k=>$v):
          ?>
          <a href="?filtre=<?= $k ?>&q=<?= urlencode($search) ?>"
             class="filter-btn <?= $filtre===$k?'active':'' ?>"><?= $v ?></a>
          <?php endforeach; ?>
        </div>
      </div>
    </div>

    <div class="table-responsive">
      <table class="adm-table">
        <thead>
          <tr>
            <th>Utilisateur</th>
            <th>Compte</th>
            <th>Type</th>
            <th>Solde</th>
            <th>Statut</th>
            <th>KYC</th>
            <th>Inscription</th>
            <th>Actions</th>
          </tr>
        </thead>
        <tbody>
          <?php if (empty($users)): ?>
          <tr>
            <td colspan="8" style="text-align:center;padding:40px;color:var(--muted)">
              <i class="fa-regular fa-folder-open" style="font-size:28px;display:block;margin-bottom:10px;opacity:.4"></i>
              Aucun utilisateur trouvé
            </td>
          </tr>
          <?php endif; ?>
          <?php foreach ($users as $u): ?>
          <tr>
            <td>
              <div style="display:flex;align-items:center;gap:11px">
                <div class="ua"><?= strtoupper(substr($u['prenom'],0,1).substr($u['nom'],0,1)) ?></div>
                <div class="u-info">
                  <div class="u-name"><?= htmlspecialchars($u['prenom'].' '.$u['nom']) ?></div>
                  <div class="u-email"><?= htmlspecialchars($u['email']) ?></div>
                  <div style="font-size:11px;color:var(--muted)"><?= htmlspecialchars($u['telephone']) ?></div>
                </div>
              </div>
            </td>
            <td>
              <?php if ($u['numero_compte']): ?>
              <span class="mono"><?= htmlspecialchars($u['numero_compte']) ?></span><br>
              <span style="font-size:11px;color:var(--muted)"><?= htmlspecialchars($u['devise']) ?></span>
              <?php else: ?>
              <span class="mono" style="opacity:.4">—</span>
              <?php endif; ?>
            </td>
            <td>
              <span class="type-badge type-<?= $u['type_compte'] ?>">
                <?= ucfirst($u['type_compte']) ?>
              </span>
            </td>
            <td>
              <?php if ($u['wallet_id']): ?>
              <span style="font-family:var(--font-display);font-size:13.5px;font-weight:700">
                <?= number_format((float)$u['solde'],0,',',' ') ?>
              </span>
              <span style="font-size:10px;color:var(--muted)"> <?= htmlspecialchars($u['devise']) ?></span>
              <?php if ((float)$u['solde_bloque']>0): ?>
              <br><span style="font-size:11px;color:var(--warning)">
                bloqué : <?= number_format((float)$u['solde_bloque'],0,',',' ') ?>
              </span>
              <?php endif; ?>
              <?php else: ?>—<?php endif; ?>
            </td>
            <td><?= statutBadge($u['statut']) ?></td>
            <td style="text-align:center">
              <?php if ($u['kyc_verifie']): ?>
                <i class="fa-solid fa-circle-check kyc-ok" title="KYC validé"></i>
              <?php else: ?>
                <i class="fa-solid fa-circle-xmark kyc-no" title="KYC non validé"></i>
              <?php endif; ?>
            </td>
            <td>
              <span style="font-size:12px"><?= fmtDate($u['created_at']) ?></span>
              <?php if ($u['derniere_connexion']): ?>
              <br><span style="font-size:10.5px;color:var(--muted)">
                Dern. cnx : <?= fmtDate($u['derniere_connexion']) ?>
              </span>
              <?php endif; ?>
            </td>
            <td>
              <div class="act-wrap">
                <?php if (!$u['kyc_verifie'] && $u['statut']==='actif'): ?>
                <form method="POST" style="display:inline">
                  <input type="hidden" name="action" value="kyc_valider">
                  <input type="hidden" name="user_id" value="<?= $u['id'] ?>">
                  <button class="act-btn act-ok" title="Valider KYC">
                    <i class="fa-solid fa-id-card"></i> KYC
                  </button>
                </form>
                <?php endif; ?>
                <?php if ($u['statut']==='suspendu' || $u['statut']==='en_attente'): ?>
                <form method="POST" style="display:inline">
                  <input type="hidden" name="action" value="activer">
                  <input type="hidden" name="user_id" value="<?= $u['id'] ?>">
                  <button class="act-btn act-ok" title="Activer">
                    <i class="fa-solid fa-circle-check"></i>
                  </button>
                </form>
                <?php endif; ?>
                <?php if ($u['statut']==='actif'): ?>
                <form method="POST" style="display:inline">
                  <input type="hidden" name="action" value="suspendre">
                  <input type="hidden" name="user_id" value="<?= $u['id'] ?>">
                  <button class="act-btn act-warn" title="Suspendre">
                    <i class="fa-solid fa-ban"></i>
                  </button>
                </form>
                <?php endif; ?>
                <a href="utilisateur_detail.php?id=<?= $u['id'] ?>"
                   class="act-btn act-info" title="Voir détail">
                  <i class="fa-solid fa-eye"></i>
                </a>
                <form method="POST" style="display:inline"
                      onsubmit="return confirm('Supprimer définitivement cet utilisateur ?')">
                  <input type="hidden" name="action" value="supprimer">
                  <input type="hidden" name="user_id" value="<?= $u['id'] ?>">
                  <button class="act-btn act-del" title="Supprimer">
                    <i class="fa-solid fa-trash"></i>
                  </button>
                </form>
              </div>
            </td>
          </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>

    <!-- Pagination -->
    <?php if ($pages > 1): ?>
    <div class="pagination">
      <a href="?p=<?= max(1,$page-1) ?>&filtre=<?= $filtre ?>&q=<?= urlencode($search) ?>"
         class="pg-btn <?= $page<=1?'disabled':'' ?>">
        <i class="fa-solid fa-chevron-left"></i>
      </a>
      <?php for ($i=1; $i<=$pages; $i++):
        if ($i<=2 || $i>=$pages-1 || abs($i-$page)<=1):
      ?>
      <a href="?p=<?= $i ?>&filtre=<?= $filtre ?>&q=<?= urlencode($search) ?>"
         class="pg-btn <?= $i===$page?'active':'' ?>"><?= $i ?></a>
      <?php elseif (abs($i-$page)==2): ?>
        <span style="color:var(--muted);padding:0 4px">…</span>
      <?php endif; endfor; ?>
      <a href="?p=<?= min($pages,$page+1) ?>&filtre=<?= $filtre ?>&q=<?= urlencode($search) ?>"
         class="pg-btn <?= $page>=$pages?'disabled':'' ?>">
        <i class="fa-solid fa-chevron-right"></i>
      </a>
      <span class="pg-info">
        Page <?= $page ?>/<?= $pages ?> · <?= number_format($total) ?> utilisateur<?= $total>1?'s':'' ?>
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