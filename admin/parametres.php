<?php
/**
 * admin/parametres.php — Paramètres de la plateforme BankPlus
 */
declare(strict_types=1);
ini_set('session.cookie_httponly', '1');
ini_set('session.cookie_samesite', 'Strict');
session_start();

if (empty($_SESSION['auth']) || $_SESSION['auth'] !== true || ($_SESSION['role'] ?? '') !== 'admin') {
    header('Location: ../login.php'); exit;
}

require_once __DIR__ . '/../config/connect_db.php';
$currentPage = 'parametres';
$adminRole   = $_SESSION['admin_role'] ?? 'admin';
$isSuperAdmin = $adminRole === 'super_admin';
$msg = $msgType = '';

// ── Chargement des limites ────────────────────────────────────
$limites = $pdo->query("
    SELECT * FROM limites_transaction
    WHERE actif=1 ORDER BY type_compte, operation
")->fetchAll(PDO::FETCH_ASSOC) ?: [];

// Indexer par [type_compte][operation]
$limIdx = [];
foreach ($limites as $l) {
    $limIdx[$l['type_compte']][$l['operation']] = $l;
}

// ── Statistiques plateforme ───────────────────────────────────
$platStats = $pdo->query("
    SELECT
        (SELECT COUNT(*) FROM utilisateurs WHERE deleted_at IS NULL)     AS nb_users,
        (SELECT COUNT(*) FROM wallets WHERE deleted_at IS NULL)          AS nb_wallets,
        (SELECT COUNT(*) FROM transactions WHERE deleted_at IS NULL)     AS nb_tx,
        (SELECT COUNT(*) FROM devises WHERE actif=1 AND deleted_at IS NULL) AS nb_devises,
        (SELECT COALESCE(SUM(solde),0) FROM wallets WHERE deleted_at IS NULL) AS vol_total,
        (SELECT COUNT(*) FROM administrateurs WHERE deleted_at IS NULL AND statut='actif') AS nb_admins
")->fetch(PDO::FETCH_ASSOC) ?: [];

// ── Administrateurs ───────────────────────────────────────────
$admins = $pdo->query("
    SELECT id, nom, prenom, email, role, statut, created_at
    FROM administrateurs WHERE deleted_at IS NULL
    ORDER BY role, nom
")->fetchAll(PDO::FETCH_ASSOC) ?: [];

// ── Traitement POST ───────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';

    // Mise à jour limites de transaction
    if ($action === 'update_limites' && $isSuperAdmin) {
        $pdo->beginTransaction();
        try {
            foreach (['standard','premium','entreprise'] as $tc) {
                foreach (['virement','retrait','depot'] as $op) {
                    $key = "{$tc}_{$op}";
                    $min     = (float)str_replace(',','.',($_POST["min_$key"]     ?? 0));
                    $maxJ    = (float)str_replace(',','.',($_POST["maxj_$key"]    ?? 0));
                    $maxM    = (float)str_replace(',','.',($_POST["maxm_$key"]    ?? 0));
                    $nbMaxJ  = !empty($_POST["nbj_$key"]) ? (int)$_POST["nbj_$key"] : null;

                    if (isset($limIdx[$tc][$op])) {
                        $pdo->prepare("UPDATE limites_transaction
                            SET montant_min=?,montant_max_journee=?,montant_max_mensuel=?,
                                nb_max_journee=?,updated_at=NOW()
                            WHERE type_compte=? AND operation=?")
                            ->execute([$min,$maxJ,$maxM,$nbMaxJ,$tc,$op]);
                    } else {
                        $pdo->prepare("INSERT INTO limites_transaction
                            (type_compte,operation,montant_min,montant_max_journee,
                             montant_max_mensuel,nb_max_journee,actif)
                            VALUES (?,?,?,?,?,?,1)")
                            ->execute([$tc,$op,$min,$maxJ,$maxM,$nbMaxJ]);
                    }
                }
            }
            $pdo->commit();
            $msg = 'Limites de transaction mises à jour.'; $msgType = 'success';
        } catch (Throwable $e) {
            $pdo->rollBack();
            $msg = 'Erreur : ' . $e->getMessage(); $msgType = 'danger';
        }
        // Recharger
        $limites = $pdo->query("SELECT * FROM limites_transaction WHERE actif=1 ORDER BY type_compte, operation")->fetchAll(PDO::FETCH_ASSOC) ?: [];
        $limIdx = [];
        foreach ($limites as $l) { $limIdx[$l['type_compte']][$l['operation']] = $l; }
    }

    // Modifier statut admin
    if ($action === 'toggle_admin' && $isSuperAdmin) {
        $aid = (int)($_POST['admin_id'] ?? 0);
        if ($aid !== (int)($_SESSION['admin_id'] ?? 0)) {
            $pdo->prepare("UPDATE administrateurs SET statut=CASE WHEN statut='actif' THEN 'inactif' ELSE 'actif' END WHERE id=?")
                ->execute([$aid]);
            $msg = 'Statut admin modifié.'; $msgType = 'success';
        }
    }

    if (empty($msg)) { header('Location: parametres.php'); exit; }
}

function fmt(float $n): string { return number_format($n, 0, ',', ' '); }
?>
<!DOCTYPE html>
<html lang="fr">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width,initial-scale=1.0">
<title>BankPlus Admin — Paramètres</title>
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/bootstrap/5.3.3/css/bootstrap.min.css">
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.2/css/all.min.css">
<link href="https://fonts.googleapis.com/css2?family=Syne:wght@400;600;700;800&family=DM+Sans:wght@300;400;500;600&display=swap" rel="stylesheet">
<link rel="stylesheet" href="../layouts/style.css">
<style>
/* ── Onglets ────────────────────────────────────────────────── */
.tabs{display:flex;gap:4px;background:rgba(255,255,255,.03);border:1px solid var(--border);
  border-radius:12px;padding:4px;margin-bottom:24px;flex-wrap:wrap}
.tab-btn{flex:1;min-width:120px;padding:10px 16px;border-radius:9px;border:none;
  background:transparent;color:var(--text3);font-family:var(--font-body);
  font-size:13px;font-weight:600;cursor:pointer;transition:all var(--t);
  display:flex;align-items:center;justify-content:center;gap:7px}
.tab-btn:hover{color:var(--text);background:rgba(255,255,255,.04)}
.tab-btn.active{background:var(--orange-dim);color:var(--orange-lt);
  border:1px solid var(--border-o)}
.tab-pane{display:none}
.tab-pane.active{display:block}

/* ── Panels ─────────────────────────────────────────────────── */
.panel{background:var(--bg2);border:1px solid var(--border);
  border-radius:var(--radius-lg);overflow:hidden;margin-bottom:20px}
.panel:last-child{margin-bottom:0}
.panel-hd{display:flex;align-items:center;justify-content:space-between;
  padding:16px 20px 14px;border-bottom:1px solid var(--border)}
.panel-title{font-family:var(--font-display);font-size:15px;font-weight:700}
.panel-sub{font-size:11.5px;color:var(--muted);margin-top:2px}

/* ── Stats plateforme ───────────────────────────────────────── */
.plat-stats{display:grid;grid-template-columns:repeat(3,1fr);gap:16px;margin-bottom:24px}
@media(max-width:900px){.plat-stats{grid-template-columns:1fr 1fr}}
.ps-card{background:var(--bg2);border:1px solid var(--border);border-radius:var(--radius);
  padding:18px;display:flex;align-items:center;gap:14px}
.ps-ico{width:40px;height:40px;border-radius:10px;display:flex;align-items:center;
  justify-content:center;font-size:17px;flex-shrink:0}
.ps-val{font-family:var(--font-display);font-size:22px;font-weight:800}
.ps-lbl{font-size:11px;text-transform:uppercase;letter-spacing:.07em;color:var(--muted);margin-top:2px}

/* ── Tableau limites ────────────────────────────────────────── */
.lim-table{width:100%;border-collapse:collapse}
.lim-table th{font-size:10.5px;font-weight:700;text-transform:uppercase;letter-spacing:.08em;
  color:var(--muted);padding:10px 14px;text-align:left;border-bottom:1px solid var(--border);
  white-space:nowrap}
.lim-table td{padding:10px 14px;border-bottom:1px solid var(--border);vertical-align:middle}
.lim-table tr:last-child td{border-bottom:none}

.lim-input{width:100%;min-width:90px;background:rgba(255,255,255,.04);
  border:1px solid var(--border);border-radius:7px;color:var(--text);
  font-family:var(--font-body);font-size:12.5px;padding:6px 10px;
  outline:none;transition:all var(--t)}
.lim-input:focus{border-color:var(--orange);box-shadow:0 0 0 2px rgba(249,115,22,.1)}
.lim-input:disabled{opacity:.35;cursor:not-allowed}

.tc-header{font-family:var(--font-display);font-size:14px;font-weight:700;
  padding:12px 14px;background:rgba(255,255,255,.025);
  border-bottom:1px solid var(--border);display:flex;align-items:center;gap:8px}
.tc-badge{display:inline-flex;align-items:center;font-size:11px;font-weight:700;
  padding:3px 10px;border-radius:100px}
.op-label{font-size:12.5px;font-weight:600;display:flex;align-items:center;gap:7px}
.op-ico{width:26px;height:26px;border-radius:7px;display:flex;align-items:center;
  justify-content:center;font-size:11px;flex-shrink:0}

/* ── Admins ─────────────────────────────────────────────────── */
.adm-item{display:flex;align-items:center;gap:14px;padding:14px 20px;
  border-bottom:1px solid var(--border)}
.adm-item:last-child{border-bottom:none}
.adm-ava{width:38px;height:38px;border-radius:10px;flex-shrink:0;
  display:flex;align-items:center;justify-content:center;
  font-family:var(--font-display);font-size:14px;font-weight:800;color:var(--bg)}
.adm-info{flex:1;min-width:0}
.adm-name{font-size:13.5px;font-weight:700}
.adm-email{font-size:11.5px;color:var(--muted)}
.role-badge{display:inline-flex;align-items:center;gap:4px;font-size:11px;font-weight:700;
  padding:3px 9px;border-radius:100px}
.rb-sa{background:linear-gradient(135deg,rgba(249,115,22,.2),rgba(249,115,22,.08));
  color:var(--orange);border:1px solid var(--border-o)}
.rb-a {background:var(--info-dim);color:var(--info)}
.rb-ag{background:rgba(255,255,255,.06);color:var(--muted)}

/* Statut toggle */
.st-tog{display:flex;align-items:center;gap:6px;font-size:12px;font-weight:600;
  padding:5px 11px;border-radius:7px;border:none;cursor:pointer;transition:all var(--t)}
.stt-ok  {background:var(--success-dim);color:var(--success)}
.stt-off {background:var(--warning-dim);color:var(--warning)}

/* Sauvegarde */
.save-bar{display:flex;align-items:center;justify-content:space-between;
  padding:16px 20px;border-top:1px solid var(--border);flex-wrap:wrap;gap:10px}
.btn-save{display:inline-flex;align-items:center;gap:8px;padding:11px 22px;
  background:linear-gradient(135deg,var(--orange-dk),var(--orange));color:var(--bg);
  border:none;border-radius:9px;font-family:var(--font-display);
  font-size:14px;font-weight:700;cursor:pointer;transition:all var(--t)}
.btn-save:hover{opacity:.92;transform:translateY(-1px)}
.btn-save:disabled{opacity:.4;cursor:not-allowed;transform:none}

/* Messages */
.msg-banner{padding:12px 18px;border-radius:var(--radius);margin-bottom:18px;
  display:flex;align-items:center;gap:10px;font-size:13.5px;font-weight:500;
  border:1px solid transparent}
.msg-success{background:var(--success-dim);border-color:rgba(34,197,94,.25);color:var(--success)}
.msg-warning{background:var(--warning-dim);border-color:rgba(234,179,8,.25);color:var(--warning)}
.msg-danger {background:var(--danger-dim);border-color:rgba(239,68,68,.25);color:var(--danger)}

.restricted-notice{background:rgba(249,115,22,.06);border:1px solid rgba(249,115,22,.2);
  border-radius:var(--radius-sm);padding:10px 14px;display:flex;align-items:center;gap:8px;
  font-size:12.5px;color:var(--orange-lt);margin-bottom:14px}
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

  <!-- ── Statistiques plateforme ──────────────────────────── -->
  <div class="plat-stats">
    <?php
    $pstats=[
      [(int)$platStats['nb_users'],   'Utilisateurs', 'fa-users',               'var(--orange-dim)','var(--orange)'],
      [(int)$platStats['nb_wallets'], 'Wallets',      'fa-wallet',              'var(--info-dim)',  'var(--info)'],
      [(int)$platStats['nb_tx'],      'Transactions', 'fa-arrow-right-arrow-left','var(--success-dim)','var(--success)'],
      [(int)$platStats['nb_devises'], 'Devises',      'fa-coins',               'var(--teal-dim)',  'var(--teal)'],
      [round((float)$platStats['vol_total']/1000000,1).'M', 'Volume (MXOF)','fa-vault','var(--purple-dim)','var(--purple)'],
      [(int)$platStats['nb_admins'],  'Admins',       'fa-user-shield',         'var(--warning-dim)','var(--warning)'],
    ];
    foreach ($pstats as [$v,$l,$i,$bg,$col]):
    ?>
    <div class="ps-card">
      <div class="ps-ico" style="background:<?= $bg ?>;color:<?= $col ?>">
        <i class="fa-solid <?= $i ?>"></i>
      </div>
      <div>
        <div class="ps-val"><?= is_numeric($v)?number_format((int)$v):$v ?></div>
        <div class="ps-lbl"><?= $l ?></div>
      </div>
    </div>
    <?php endforeach; ?>
  </div>

  <!-- ── Onglets ────────────────────────────────────────────── -->
  <div class="tabs" role="tablist">
    <button class="tab-btn active" onclick="switchTab('limites')" role="tab">
      <i class="fa-solid fa-sliders"></i> Limites transactions
    </button>
    <button class="tab-btn" onclick="switchTab('admins')" role="tab">
      <i class="fa-solid fa-user-shield"></i> Administrateurs
    </button>
    <button class="tab-btn" onclick="switchTab('plateforme')" role="tab">
      <i class="fa-solid fa-server"></i> Informations
    </button>
  </div>

  <!-- ════════════════════════════════════════════════════════
       ONGLET : Limites de transaction
  ════════════════════════════════════════════════════════════ -->
  <div id="tab-limites" class="tab-pane active">

    <?php if (!$isSuperAdmin): ?>
    <div class="restricted-notice">
      <i class="fa-solid fa-circle-info"></i>
      En lecture seule. Seul un super-administrateur peut modifier les limites.
    </div>
    <?php endif; ?>

    <form method="POST" id="limitesForm">
      <input type="hidden" name="action" value="update_limites">

      <?php foreach (['standard'=>['Standard','var(--orange)'],'premium'=>['Premium','var(--info)'],'entreprise'=>['Entreprise','var(--purple)']] as $tc=>[$tcLabel,$tcColor]): ?>
      <div class="panel" style="margin-bottom:18px">
        <div class="tc-header">
          <i class="fa-solid fa-layer-group" style="color:<?= $tcColor ?>"></i>
          <?= $tcLabel ?>
          <span class="tc-badge" style="background:<?= $tcColor ?>22;color:<?= $tcColor ?>;border:1px solid <?= $tcColor ?>33">
            Compte <?= $tcLabel ?>
          </span>
        </div>
        <div class="table-responsive">
          <table class="lim-table">
            <thead>
              <tr>
                <th>Opération</th>
                <th>Montant min (XOF)</th>
                <th>Max/jour (XOF)</th>
                <th>Max/mois (XOF)</th>
                <th>Nb max/jour</th>
              </tr>
            </thead>
            <tbody>
              <?php foreach ([
                'virement'=>['Virement',    'fa-paper-plane',     'var(--info-dim)',   'var(--info)'],
                'retrait' =>['Retrait',     'fa-arrow-up',        'var(--danger-dim)', 'var(--danger)'],
                'depot'   =>['Dépôt',       'fa-arrow-down',      'var(--success-dim)','var(--success)'],
              ] as $op=>[$opLabel,$opIco,$opBg,$opCol]):
                $lim = $limIdx[$tc][$op] ?? [];
                $k   = "{$tc}_{$op}";
              ?>
              <tr>
                <td>
                  <div class="op-label">
                    <div class="op-ico" style="background:<?= $opBg ?>;color:<?= $opCol ?>">
                      <i class="fa-solid <?= $opIco ?>"></i>
                    </div>
                    <?= $opLabel ?>
                  </div>
                </td>
                <td>
                  <input type="number" name="min_<?= $k ?>" class="lim-input"
                         value="<?= $lim['montant_min'] ?? 500 ?>"
                         min="0" step="100" <?= !$isSuperAdmin?'disabled':'' ?>>
                </td>
                <td>
                  <input type="number" name="maxj_<?= $k ?>" class="lim-input"
                         value="<?= $lim['montant_max_journee'] ?? '' ?>"
                         min="0" step="10000" <?= !$isSuperAdmin?'disabled':'' ?>>
                </td>
                <td>
                  <input type="number" name="maxm_<?= $k ?>" class="lim-input"
                         value="<?= $lim['montant_max_mensuel'] ?? '' ?>"
                         min="0" step="100000" <?= !$isSuperAdmin?'disabled':'' ?>>
                </td>
                <td>
                  <input type="number" name="nbj_<?= $k ?>" class="lim-input"
                         value="<?= $lim['nb_max_journee'] ?? '' ?>"
                         min="1" step="1" placeholder="Illimité"
                         <?= !$isSuperAdmin?'disabled':'' ?>>
                </td>
              </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        </div>
      </div>
      <?php endforeach; ?>

      <div class="save-bar">
        <div style="font-size:12.5px;color:var(--muted)">
          <i class="fa-solid fa-circle-info"></i>
          Les modifications s'appliquent immédiatement aux nouvelles transactions.
        </div>
        <button type="submit" class="btn-save" <?= !$isSuperAdmin?'disabled':'' ?>>
          <i class="fa-solid fa-floppy-disk"></i> Enregistrer les limites
        </button>
      </div>
    </form>
  </div>

  <!-- ════════════════════════════════════════════════════════
       ONGLET : Administrateurs
  ════════════════════════════════════════════════════════════ -->
  <div id="tab-admins" class="tab-pane">
    <div class="panel">
      <div class="panel-hd">
        <div>
          <div class="panel-title">Équipe d'administration</div>
          <div class="panel-sub"><?= count($admins) ?> membre<?= count($admins)>1?'s':'' ?> actif<?= count($admins)>1?'s':'' ?></div>
        </div>
        <?php if ($isSuperAdmin): ?>
        <a href="ajouter_admin.php" style="display:inline-flex;align-items:center;gap:6px;
          padding:7px 14px;background:var(--orange-dim);border:1px solid var(--border-o);
          color:var(--orange);border-radius:8px;font-size:12.5px;font-weight:600;text-decoration:none;
          transition:all var(--t)" onmouseover="this.style.background='rgba(249,115,22,.2)'"
          onmouseout="this.style.background='var(--orange-dim)'">
          <i class="fa-solid fa-plus"></i> Ajouter
        </a>
        <?php endif; ?>
      </div>
      <?php foreach ($admins as $a):
        $roleMap=['super_admin'=>['rb-sa','<i class="fa-solid fa-star" style="font-size:8px"></i> Super Admin'],
                  'admin'=>['rb-a','Admin'],'agent'=>['rb-ag','Agent']];
        [$rbc,$rbl]=$roleMap[$a['role']]??['rb-ag',ucfirst($a['role'])];
        $initA=strtoupper(substr($a['prenom'],0,1).substr($a['nom'],0,1));
        $avatarGrad=['super_admin'=>'linear-gradient(135deg,#B45309,#F59E0B)',
                     'admin'=>'linear-gradient(135deg,#0891B2,#0EA5E9)',
                     'agent'=>'linear-gradient(135deg,#4F46E5,#7C3AED)'][$a['role']]
                    ?? 'linear-gradient(135deg,var(--orange-dk),var(--orange))';
        $isSelf=(int)$a['id']===(int)($_SESSION['admin_id']??0);
      ?>
      <div class="adm-item">
        <div class="adm-ava" style="background:<?= $avatarGrad ?>"><?= $initA ?></div>
        <div class="adm-info">
          <div class="adm-name">
            <?= htmlspecialchars($a['prenom'].' '.$a['nom']) ?>
            <?php if ($isSelf): ?>
              <span style="font-size:10px;color:var(--muted);font-weight:500"> (vous)</span>
            <?php endif; ?>
          </div>
          <div class="adm-email"><?= htmlspecialchars($a['email']) ?></div>
        </div>
        <span class="role-badge <?= $rbc ?>"><?= $rbl ?></span>
        <span style="margin-left:10px;font-size:12px;font-weight:600;
          color:<?= $a['statut']==='actif'?'var(--success)':'var(--warning)' ?>">
          <i class="fa-solid fa-circle" style="font-size:7px"></i>
          <?= ucfirst($a['statut']) ?>
        </span>
        <?php if ($isSuperAdmin && !$isSelf): ?>
        <form method="POST" style="display:inline;margin-left:10px">
          <input type="hidden" name="action" value="toggle_admin">
          <input type="hidden" name="admin_id" value="<?= $a['id'] ?>">
          <button class="st-tog <?= $a['statut']==='actif'?'stt-ok':'stt-off' ?>"
                  title="<?= $a['statut']==='actif'?'Désactiver':'Activer' ?>">
            <i class="fa-solid <?= $a['statut']==='actif'?'fa-toggle-on':'fa-toggle-off' ?>"></i>
          </button>
        </form>
        <?php endif; ?>
      </div>
      <?php endforeach; ?>
    </div>
  </div>

  <!-- ════════════════════════════════════════════════════════
       ONGLET : Informations plateforme
  ════════════════════════════════════════════════════════════ -->
  <div id="tab-plateforme" class="tab-pane">
    <div style="display:grid;grid-template-columns:1fr 1fr;gap:20px">

      <div class="panel">
        <div class="panel-hd"><div class="panel-title">Environnement</div></div>
        <?php
        $envInfos=[
          ['PHP Version',  phpversion()],
          ['Serveur',      $_SERVER['SERVER_SOFTWARE'] ?? 'N/A'],
          ['Fuseau horaire',date_default_timezone_get()],
          ['Date serveur', date('d/m/Y H:i:s')],
          ['Mémoire limite',ini_get('memory_limit')],
        ];
        foreach ($envInfos as [$k,$v]):
        ?>
        <div style="display:flex;padding:10px 20px;border-bottom:1px solid var(--border)">
          <div style="font-size:11px;font-weight:700;text-transform:uppercase;letter-spacing:.06em;
            color:var(--muted);width:150px;flex-shrink:0"><?= $k ?></div>
          <div style="font-size:13px;font-family:monospace"><?= htmlspecialchars($v) ?></div>
        </div>
        <?php endforeach; ?>
        <div style="display:flex;padding:10px 20px">
          <div style="font-size:11px;font-weight:700;text-transform:uppercase;letter-spacing:.06em;
            color:var(--muted);width:150px;flex-shrink:0">PDO drivers</div>
          <div style="font-size:12.5px"><?= implode(', ',PDO::getAvailableDrivers()) ?></div>
        </div>
      </div>

      <div class="panel">
        <div class="panel-hd"><div class="panel-title">Base de données</div></div>
        <?php
        $dbVersion = $pdo->query("SELECT VERSION() AS v")->fetchColumn();
        $dbSize = $pdo->query("
            SELECT ROUND(SUM(data_length+index_length)/1024/1024,2) AS mb
            FROM information_schema.tables
            WHERE table_schema=DATABASE()
        ")->fetchColumn();
        $dbTables = $pdo->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE()")->fetchColumn();
        $dbInfos = [
          ['Moteur BD',    $dbVersion ?? 'MySQL'],
          ['Base de données','bankplus'],
          ['Taille totale', ($dbSize ?? 0).' Mo'],
          ['Nb tables',     $dbTables ?? '—'],
          ['Connexion',     'PDO / MySQLi'],
          ['Charset',       'utf8mb4_unicode_ci'],
        ];
        foreach ($dbInfos as [$k,$v]):
        ?>
        <div style="display:flex;padding:10px 20px;border-bottom:1px solid var(--border)">
          <div style="font-size:11px;font-weight:700;text-transform:uppercase;letter-spacing:.06em;
            color:var(--muted);width:150px;flex-shrink:0"><?= $k ?></div>
          <div style="font-size:13px"><?= htmlspecialchars((string)$v) ?></div>
        </div>
        <?php endforeach; ?>
      </div>

      <div class="panel">
        <div class="panel-hd"><div class="panel-title">Application</div></div>
        <?php
        $appInfos=[
          ['Nom',          'BankPlus'],
          ['Version',      '2.1.0'],
          ['Environnement','Production'],
          ['Session durée','3600 secondes'],
          ['Blocage MDP',  '5 tentatives / 15 min'],
          ['Transferts',   '4 paliers de 25%'],
          ['Codes valid.', 'Valables 30 minutes'],
        ];
        foreach ($appInfos as [$k,$v]):
        ?>
        <div style="display:flex;padding:10px 20px;border-bottom:1px solid var(--border)">
          <div style="font-size:11px;font-weight:700;text-transform:uppercase;letter-spacing:.06em;
            color:var(--muted);width:150px;flex-shrink:0"><?= $k ?></div>
          <div style="font-size:13px"><?= htmlspecialchars($v) ?></div>
        </div>
        <?php endforeach; ?>
      </div>

      <div class="panel">
        <div class="panel-hd"><div class="panel-title">Actions maintenance</div></div>
        <div style="padding:18px;display:flex;flex-direction:column;gap:10px">
          <div style="font-size:13px;color:var(--muted);margin-bottom:4px">
            Ces actions sont irréversibles. Utilisez avec précaution.
          </div>
          <?php
          $maintenanceActions=[
            ['Nettoyer logs expiré (>90j)',   'fa-broom',   'var(--warning-dim)', 'var(--warning)', 'clean_logs'],
            ['Expirer les codes obsolètes',   'fa-key',     'var(--danger-dim)',  'var(--danger)',  'expire_codes'],
            ['Recalculer soldes',             'fa-calculator','var(--info-dim)',  'var(--info)',    'recalc'],
          ];
          foreach ($maintenanceActions as [$label,$ico,$bg,$col,$act]):
          ?>
          <form method="POST" onsubmit="return confirm('Confirmer l\'action : <?= $label ?> ?')">
            <input type="hidden" name="action" value="<?= $act ?>">
            <button type="submit" style="width:100%;display:flex;align-items:center;gap:10px;
              padding:10px 14px;background:<?= $bg ?>;border:1px solid <?= $col ?>33;
              color:<?= $col ?>;border-radius:9px;font-size:13px;font-weight:600;
              cursor:pointer;transition:all var(--t)"
              <?= !$isSuperAdmin?'disabled':'' ?>>
              <i class="fa-solid <?= $ico ?>"></i> <?= $label ?>
            </button>
          </form>
          <?php endforeach; ?>
          <?php if (!$isSuperAdmin): ?>
          <div style="font-size:11.5px;color:var(--muted);margin-top:4px">
            <i class="fa-solid fa-lock"></i> Réservé au super-administrateur.
          </div>
          <?php endif; ?>
        </div>
      </div>

    </div>
  </div>

</div>
</main>
</div>
<script src="https://cdnjs.cloudflare.com/ajax/libs/bootstrap/5.3.3/js/bootstrap.bundle.min.js"></script>
<script>
function switchTab(id) {
  document.querySelectorAll('.tab-btn').forEach((btn,i)=>{
    const names=['limites','admins','plateforme'];
    btn.classList.toggle('active', names[i]===id);
  });
  document.querySelectorAll('.tab-pane').forEach(pane=>{
    pane.classList.toggle('active', pane.id==='tab-'+id);
  });
}
// Persist tab on reload
const savedTab = sessionStorage.getItem('settings_tab');
if (savedTab) switchTab(savedTab);
document.querySelectorAll('.tab-btn').forEach((btn,i)=>{
  const names=['limites','admins','plateforme'];
  btn.addEventListener('click',()=>sessionStorage.setItem('settings_tab',names[i]));
});
</script>
</body>
</html>