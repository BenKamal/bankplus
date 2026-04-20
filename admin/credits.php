<?php
/**
 * admin/credits.php — Créditer / Débiter un wallet utilisateur — BankPlus
 */
declare(strict_types=1);
ini_set('session.cookie_httponly', '1');
ini_set('session.cookie_samesite', 'Strict');
session_start();

if (empty($_SESSION['auth']) || $_SESSION['auth'] !== true || ($_SESSION['role'] ?? '') !== 'admin') {
    header('Location: ../login.php'); exit;
}

require_once __DIR__ . '/../config/connect_db.php';
$currentPage = 'credits';
$adminId     = (int)($_SESSION['admin_id'] ?? 0);

$msg = $msgType = '';

// ── Traitement POST ───────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action   = $_POST['action']      ?? '';
    $walletId = (int)($_POST['wallet_id'] ?? 0);
    $montant  = (float)str_replace([' ',','], ['','.'], $_POST['montant'] ?? '0');
    $devise   = strtoupper(trim($_POST['devise'] ?? 'XOF'));
    $desc     = trim($_POST['description'] ?? '');

    $errors = [];
    if ($walletId <= 0)   $errors[] = 'Wallet introuvable.';
    if ($montant <= 0)    $errors[] = 'Le montant doit être supérieur à 0.';
    if (!$desc)           $errors[] = 'La description/motif est obligatoire.';
    if (!in_array($action, ['credit','debit'])) $errors[] = 'Action invalide.';

    if (empty($errors)) {
        try {
            $spName = $action === 'credit' ? 'sp_credit_admin' : 'sp_debit_admin';

            // Credit admin
            if ($action === 'credit') {
                $stmt = $pdo->prepare(
                    "CALL sp_credit_admin(:admin, :wallet, :montant, :devise, :desc, @ref, @msg)"
                );
                $stmt->execute([
                    ':admin'  => $adminId,
                    ':wallet' => $walletId,
                    ':montant'=> $montant,
                    ':devise' => $devise,
                    ':desc'   => $desc,
                ]);
                $out = $pdo->query("SELECT @ref AS ref, @msg AS msg")->fetch();
                $msg = 'Crédit effectué. Référence : <strong>' . htmlspecialchars($out['ref'] ?? '—') . '</strong>';
                $msgType = 'success';
            } else {
                // Débit manuel (pas de SP définie → INSERT direct)
                $pdo->beginTransaction();
                $ref = 'DEB-'.date('Ymd').'-'.strtoupper(bin2hex(random_bytes(4)));

                // Vérifier solde
                $wRow = $pdo->prepare("SELECT solde, devise FROM wallets WHERE id=? AND deleted_at IS NULL FOR UPDATE");
                $wRow->execute([$walletId]);
                $w = $wRow->fetch();

                if (!$w) { $pdo->rollBack(); $errors[] = 'Wallet introuvable.'; }
                elseif ((float)$w['solde'] < $montant) {
                    $pdo->rollBack(); $errors[] = 'Solde insuffisant.';
                } else {
                    $pdo->prepare("UPDATE wallets SET solde=solde-:m, updated_at=NOW() WHERE id=:id")
                        ->execute([':m'=>$montant, ':id'=>$walletId]);

                    $pdo->prepare("INSERT INTO transactions
                        (reference, wallet_source_id, admin_id, type, montant,
                         devise_source, devise_destination, montant_converti, frais,
                         statut, description, validee_le)
                        VALUES (?,?,?,'debit_admin',?,?,?,?,0,'validee',?,NOW())")
                        ->execute([$ref, $walletId, $adminId, $montant,
                                   $devise, $devise, $montant, $desc]);

                    $pdo->commit();
                    $msg = 'Débit effectué. Référence : <strong>' . htmlspecialchars($ref) . '</strong>';
                    $msgType = 'success';
                }
            }
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            $errors[] = 'Erreur serveur : ' . $e->getMessage();
        }
    }

    if (!empty($errors)) {
        $msg = implode('<br>', $errors);
        $msgType = 'danger';
    }
}

// ── Recherche utilisateur ─────────────────────────────────────
$search   = trim($_GET['q'] ?? '');
$selUser  = null;
$selWallet= null;
$selUserId= (int)($_GET['uid'] ?? 0);

if ($selUserId > 0) {
    $su = $pdo->prepare("
        SELECT u.id, u.nom, u.prenom, u.email, u.telephone, u.type_compte, u.statut,
               u.kyc_verifie, u.pays,
               w.id AS wallet_id, w.solde, w.solde_bloque,
               (w.solde - w.solde_bloque) AS disponible,
               w.numero_compte, w.devise, w.statut AS wallet_statut,
               d.symbole
        FROM utilisateurs u
        LEFT JOIN wallets w ON w.user_id=u.id AND w.deleted_at IS NULL
        LEFT JOIN devises d ON d.code=w.devise AND d.deleted_at IS NULL
        WHERE u.id=? AND u.deleted_at IS NULL LIMIT 1
    ");
    $su->execute([$selUserId]);
    $selUser = $su->fetch(PDO::FETCH_ASSOC);
    if ($selUser) $selWallet = $selUser;
}

$userResults = [];
if ($search && !$selUserId) {
    $sr = $pdo->prepare("
        SELECT u.id, u.nom, u.prenom, u.email, u.telephone, u.type_compte,
               w.numero_compte, w.solde, w.devise
        FROM utilisateurs u
        LEFT JOIN wallets w ON w.user_id=u.id AND w.deleted_at IS NULL
        WHERE u.deleted_at IS NULL AND u.statut='actif'
          AND (u.nom LIKE :q OR u.prenom LIKE :q OR u.email LIKE :q
               OR u.telephone LIKE :q OR w.numero_compte LIKE :q)
        LIMIT 10
    ");
    $sr->execute([':q' => "%$search%"]);
    $userResults = $sr->fetchAll(PDO::FETCH_ASSOC) ?: [];
}

// ── Historique crédits/débits admin ──────────────────────────
$histFilter = $selUserId > 0 ? "AND (w_src.user_id=:uid OR w_dst.user_id=:uid)" : "";
$histParams = [];
if ($selUserId > 0) $histParams[':uid'] = $selUserId;

$history = $pdo->prepare("
    SELECT t.*, a.nom AS nom_admin, a.prenom AS prenom_admin,
           u.nom AS nom_user, u.prenom AS prenom_user,
           w_dst.numero_compte AS num_dst
    FROM transactions t
    LEFT JOIN administrateurs a ON a.id = t.admin_id
    LEFT JOIN wallets w_src ON w_src.id = t.wallet_source_id
    LEFT JOIN wallets w_dst ON w_dst.id = t.wallet_destination_id
    LEFT JOIN utilisateurs u ON u.id = COALESCE(w_src.user_id, w_dst.user_id)
    WHERE t.type IN ('credit_admin','debit_admin') AND t.deleted_at IS NULL
    $histFilter
    ORDER BY t.created_at DESC LIMIT 30
");
$history->execute($histParams);
$histList = $history->fetchAll(PDO::FETCH_ASSOC) ?: [];

$devises = $pdo->query("SELECT code, nom, symbole FROM devises WHERE actif=1 AND deleted_at IS NULL ORDER BY code")
    ->fetchAll(PDO::FETCH_ASSOC) ?: [['code'=>'XOF','nom'=>'Franc CFA','symbole'=>'FCFA']];
?>
<!DOCTYPE html>
<html lang="fr">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width,initial-scale=1.0">
<title>BankPlus Admin — Créditer</title>
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/bootstrap/5.3.3/css/bootstrap.min.css">
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.2/css/all.min.css">
<link href="https://fonts.googleapis.com/css2?family=Syne:wght@400;600;700;800&family=DM+Sans:wght@300;400;500;600&display=swap" rel="stylesheet">
<link rel="stylesheet" href="../layouts/style.css">
<style>
.layout-2{display:grid;grid-template-columns:420px 1fr;gap:22px;align-items:start}
@media(max-width:1199px){.layout-2{grid-template-columns:1fr}}

.panel{background:var(--bg2);border:1px solid var(--border);border-radius:var(--radius-lg);overflow:hidden}
.panel-hd{padding:16px 20px 14px;border-bottom:1px solid var(--border)}
.panel-title{font-family:var(--font-display);font-size:15px;font-weight:700}
.panel-sub{font-size:11.5px;color:var(--muted);margin-top:2px}
.panel-body{padding:20px}

/* Recherche user */
.search-bar{position:relative;display:flex;gap:8px;margin-bottom:18px}
.search-bar .si-ico{position:absolute;left:12px;top:50%;transform:translateY(-50%);
  color:var(--muted);font-size:13px;pointer-events:none}
.search-bar input{flex:1;background:var(--bg3);border:1px solid var(--border);
  border-radius:9px;color:var(--text);font-size:13.5px;padding:10px 14px 10px 38px;
  outline:none;transition:border-color var(--t);font-family:var(--font-body)}
.search-bar input:focus{border-color:var(--border-o)}
.search-bar input::placeholder{color:var(--muted)}
.search-bar button{background:var(--orange);border:none;border-radius:9px;
  color:var(--bg);padding:10px 16px;font-size:13px;font-weight:600;cursor:pointer;
  transition:all var(--t);white-space:nowrap}
.search-bar button:hover{background:var(--orange-lt)}

/* Résultats recherche */
.user-result{display:flex;align-items:center;gap:12px;padding:11px 14px;
  border-radius:10px;border:1px solid var(--border);background:rgba(255,255,255,.02);
  cursor:pointer;transition:all var(--t);text-decoration:none;color:inherit;margin-bottom:8px}
.user-result:hover{border-color:var(--border-o);background:var(--orange-dim)}
.ua{width:34px;height:34px;border-radius:9px;flex-shrink:0;
  background:linear-gradient(135deg,var(--orange-dk),var(--orange));
  display:flex;align-items:center;justify-content:center;
  font-family:var(--font-display);font-size:13px;font-weight:700;color:var(--bg)}
.ur-name{font-size:13.5px;font-weight:600}
.ur-email{font-size:11.5px;color:var(--muted)}
.ur-bal{font-family:var(--font-display);font-size:14px;font-weight:700;
  margin-left:auto;color:var(--orange-lt)}

/* Carte user sélectionné */
.user-card{background:rgba(249,115,22,.07);border:1px solid rgba(249,115,22,.22);
  border-radius:12px;padding:16px;margin-bottom:20px}
.uc-name{font-family:var(--font-display);font-size:18px;font-weight:700;margin-bottom:4px}
.uc-row{display:flex;gap:16px;margin-top:10px;flex-wrap:wrap}
.uc-stat{text-align:center}
.uc-stat-val{font-family:var(--font-display);font-size:16px;font-weight:700}
.uc-stat-lbl{font-size:11px;color:var(--muted);text-transform:uppercase;letter-spacing:.06em}
.uc-num{font-family:monospace;font-size:12px;color:var(--muted);margin-top:4px}

/* Formulaire montant */
.form-group{margin-bottom:18px}
.form-label{font-size:11px;font-weight:700;text-transform:uppercase;letter-spacing:.09em;
  color:var(--muted);display:block;margin-bottom:8px}
.form-input{width:100%;background:rgba(255,255,255,.05);border:1px solid var(--border);
  border-radius:9px;color:var(--text);font-family:var(--font-body);font-size:14px;
  padding:11px 14px;outline:none;transition:all var(--t)}
.form-input:focus{border-color:var(--orange);background:rgba(249,115,22,.05);
  box-shadow:0 0 0 3px rgba(249,115,22,.1)}
.form-input::placeholder{color:var(--muted)}
.form-select{width:100%;background:var(--bg3);border:1px solid var(--border);
  border-radius:9px;color:var(--text);font-family:var(--font-body);font-size:13.5px;
  padding:11px 14px;outline:none;transition:border-color var(--t);cursor:pointer}
.form-select:focus{border-color:var(--orange)}
.form-select option{background:var(--bg2)}

.action-tabs{display:flex;gap:6px;margin-bottom:20px}
.at-btn{flex:1;padding:10px;border-radius:9px;border:1px solid var(--border);
  background:rgba(255,255,255,.03);color:var(--text3);font-family:var(--font-body);
  font-size:13.5px;font-weight:600;cursor:pointer;transition:all var(--t);text-align:center}
.at-btn:hover{color:var(--text);border-color:var(--border2)}
.at-btn.active-credit{background:var(--success-dim);border-color:rgba(34,197,94,.3);color:var(--success)}
.at-btn.active-debit {background:var(--danger-dim); border-color:rgba(239,68,68,.3); color:var(--danger)}

.btn-submit{width:100%;padding:13px;border:none;border-radius:9px;
  font-family:var(--font-display);font-size:15px;font-weight:700;cursor:pointer;
  transition:all var(--t);display:flex;align-items:center;justify-content:center;gap:8px}
.btn-credit{background:linear-gradient(135deg,#16A34A,var(--success));color:var(--bg)}
.btn-credit:hover{opacity:.9;transform:translateY(-1px)}
.btn-debit{background:linear-gradient(135deg,#DC2626,var(--danger));color:var(--white)}
.btn-debit:hover{opacity:.9;transform:translateY(-1px)}

.msg-banner{padding:12px 18px;border-radius:var(--radius);margin-bottom:18px;
  display:flex;align-items:flex-start;gap:10px;font-size:13.5px;font-weight:500;
  border:1px solid transparent}
.msg-success{background:var(--success-dim);border-color:rgba(34,197,94,.25);color:var(--success)}
.msg-danger {background:var(--danger-dim);border-color:rgba(239,68,68,.25);color:var(--danger)}

/* Table historique */
.adm-table{width:100%;border-collapse:collapse}
.adm-table th{font-size:10.5px;font-weight:700;text-transform:uppercase;letter-spacing:.09em;
  color:var(--muted);padding:10px 16px;text-align:left;border-bottom:1px solid var(--border)}
.adm-table td{padding:11px 16px;font-size:13px;border-bottom:1px solid var(--border);vertical-align:middle}
.adm-table tr:last-child td{border-bottom:none}
.adm-table tr:hover td{background:rgba(255,255,255,.02)}
.mono{font-family:monospace;font-size:12px;color:var(--muted)}
.badge-green{background:var(--success-dim);color:var(--success);display:inline-flex;
  align-items:center;font-size:10.5px;font-weight:600;padding:3px 9px;border-radius:100px}
.badge-red{background:var(--danger-dim);color:var(--danger);display:inline-flex;
  align-items:center;font-size:10.5px;font-weight:600;padding:3px 9px;border-radius:100px}
</style>
</head>
<body>
<div class="bp-layout">
<?php require_once __DIR__ . '/../layouts/sidebar.php'; ?>

<main class="bp-main">
<div class="page-body">

  <?php if ($msg): ?>
  <div class="msg-banner msg-<?= htmlspecialchars($msgType) ?>">
    <i class="fa-solid <?= $msgType==='success'?'fa-circle-check':'fa-circle-xmark' ?>"></i>
    <div><?= $msg ?></div>
  </div>
  <?php endif; ?>

  <div class="layout-2">

    <!-- ── Colonne gauche : formulaire ───────────────────── -->
    <div>

      <!-- Recherche utilisateur -->
      <div class="panel" style="margin-bottom:20px">
        <div class="panel-hd">
          <div class="panel-title">Rechercher un utilisateur</div>
          <div class="panel-sub">Par nom, email, téléphone ou numéro de compte</div>
        </div>
        <div class="panel-body">
          <form method="GET" class="search-bar">
            <i class="fa-solid fa-magnifying-glass si-ico"></i>
            <input type="text" name="q" value="<?= htmlspecialchars($search) ?>"
                   placeholder="alice.martin@email.com…" autofocus>
            <button type="submit">
              <i class="fa-solid fa-magnifying-glass"></i> Chercher
            </button>
          </form>

          <?php if ($search && empty($userResults) && !$selUser): ?>
          <p style="font-size:13px;color:var(--muted);text-align:center;padding:12px 0">
            Aucun utilisateur actif trouvé pour « <?= htmlspecialchars($search) ?> »
          </p>
          <?php endif; ?>

          <?php foreach ($userResults as $r): ?>
          <a href="?uid=<?= $r['id'] ?>" class="user-result">
            <div class="ua"><?= strtoupper(substr($r['prenom'],0,1).substr($r['nom'],0,1)) ?></div>
            <div style="flex:1;min-width:0">
              <div class="ur-name"><?= htmlspecialchars($r['prenom'].' '.$r['nom']) ?></div>
              <div class="ur-email"><?= htmlspecialchars($r['email']) ?></div>
              <?php if ($r['numero_compte']): ?>
              <div class="mono"><?= htmlspecialchars($r['numero_compte']) ?></div>
              <?php endif; ?>
            </div>
            <div class="ur-bal">
              <?= number_format((float)$r['solde'],0,',',' ') ?>
              <small style="font-size:10px;font-weight:400"><?= htmlspecialchars($r['devise']) ?></small>
            </div>
          </a>
          <?php endforeach; ?>
        </div>
      </div>

      <!-- Formulaire crédit/débit -->
      <?php if ($selUser && $selWallet): ?>
      <div class="panel">
        <div class="panel-hd">
          <div class="panel-title">Opération sur le wallet</div>
        </div>
        <div class="panel-body">

          <!-- Carte utilisateur -->
          <div class="user-card">
            <div style="display:flex;align-items:center;gap:12px;margin-bottom:6px">
              <div class="ua" style="width:42px;height:42px;font-size:16px">
                <?= strtoupper(substr($selUser['prenom'],0,1).substr($selUser['nom'],0,1)) ?>
              </div>
              <div>
                <div class="uc-name"><?= htmlspecialchars($selUser['prenom'].' '.$selUser['nom']) ?></div>
                <div class="uc-num"><?= htmlspecialchars($selWallet['numero_compte'] ?? '—') ?></div>
              </div>
            </div>
            <div class="uc-row">
              <div class="uc-stat">
                <div class="uc-stat-val"><?= number_format((float)$selWallet['solde'],0,',',' ') ?></div>
                <div class="uc-stat-lbl">Solde total</div>
              </div>
              <div class="uc-stat">
                <div class="uc-stat-val" style="color:var(--success)">
                  <?= number_format((float)($selWallet['disponible']??$selWallet['solde']),0,',',' ') ?>
                </div>
                <div class="uc-stat-lbl">Disponible</div>
              </div>
              <div class="uc-stat">
                <div class="uc-stat-val"><?= htmlspecialchars($selWallet['devise']) ?></div>
                <div class="uc-stat-lbl">Devise</div>
              </div>
              <div class="uc-stat">
                <div class="uc-stat-val"><?= htmlspecialchars($selUser['type_compte']) ?></div>
                <div class="uc-stat-lbl">Type</div>
              </div>
            </div>
          </div>

          <!-- Type d'opération -->
          <div id="actionType" style="display:none">credit</div>
          <div class="action-tabs">
            <button type="button" class="at-btn active-credit" id="tabCredit"
                    onclick="setAction('credit')">
              <i class="fa-solid fa-arrow-down-to-line"></i> Crédit
            </button>
            <button type="button" class="at-btn" id="tabDebit"
                    onclick="setAction('debit')">
              <i class="fa-solid fa-arrow-up-from-line"></i> Débit
            </button>
          </div>

          <form method="POST" id="opForm">
            <input type="hidden" name="action"    id="actionInput" value="credit">
            <input type="hidden" name="wallet_id" value="<?= (int)$selWallet['wallet_id'] ?>">

            <div class="form-group">
              <label class="form-label">Montant <span style="color:var(--orange)">*</span></label>
              <input type="text" name="montant" class="form-input"
                     placeholder="Ex: 50000" required>
            </div>

            <div class="form-group">
              <label class="form-label">Devise</label>
              <select name="devise" class="form-select">
                <?php foreach ($devises as $d): ?>
                <option value="<?= $d['code'] ?>"
                  <?= $d['code']===$selWallet['devise']?'selected':'' ?>>
                  <?= $d['code'] ?> — <?= htmlspecialchars($d['nom']) ?>
                </option>
                <?php endforeach; ?>
              </select>
            </div>

            <div class="form-group">
              <label class="form-label">Description / Motif <span style="color:var(--orange)">*</span></label>
              <textarea name="description" class="form-input" rows="3"
                        placeholder="Crédit initial, bonus, correction de solde…" required
                        style="resize:vertical;min-height:80px"></textarea>
            </div>

            <button type="submit" class="btn-submit btn-credit" id="submitBtn">
              <i class="fa-solid fa-arrow-down-to-line" id="submitIcon"></i>
              <span id="submitText">Créditer le wallet</span>
            </button>
          </form>
        </div>
      </div>
      <?php elseif (!$search): ?>
      <div class="panel">
        <div class="panel-body" style="text-align:center;padding:40px 20px;color:var(--muted)">
          <i class="fa-solid fa-magnifying-glass" style="font-size:36px;opacity:.3;display:block;margin-bottom:14px"></i>
          <p style="font-size:14px">Recherchez un utilisateur pour effectuer une opération sur son wallet.</p>
        </div>
      </div>
      <?php endif; ?>

    </div><!-- /.col gauche -->

    <!-- ── Colonne droite : historique ────────────────────── -->
    <div class="panel">
      <div class="panel-hd">
        <div>
          <div class="panel-title">
            Historique des opérations
            <?php if ($selUser): ?>
            <span style="font-size:12px;font-weight:400;color:var(--muted);margin-left:6px">
              — <?= htmlspecialchars($selUser['prenom'].' '.$selUser['nom']) ?>
            </span>
            <?php endif; ?>
          </div>
          <div class="panel-sub">Crédits et débits admin · 30 derniers</div>
        </div>
        <?php if ($selUser): ?>
        <a href="credits.php" style="font-size:12px;color:var(--muted);text-decoration:none">
          <i class="fa-solid fa-xmark"></i> Effacer filtre
        </a>
        <?php endif; ?>
      </div>
      <div class="table-responsive">
        <table class="adm-table">
          <thead>
            <tr>
              <th>Référence</th>
              <th>Type</th>
              <th>Utilisateur</th>
              <th>Montant</th>
              <th>Admin</th>
              <th>Description</th>
              <th>Date</th>
            </tr>
          </thead>
          <tbody>
            <?php if (empty($histList)): ?>
            <tr>
              <td colspan="7" style="text-align:center;padding:36px;color:var(--muted)">
                <i class="fa-regular fa-folder-open" style="font-size:26px;display:block;margin-bottom:10px;opacity:.4"></i>
                Aucune opération trouvée
              </td>
            </tr>
            <?php endif; ?>
            <?php foreach ($histList as $h):
              $isCredit = $h['type'] === 'credit_admin';
            ?>
            <tr>
              <td><span class="mono"><?= htmlspecialchars(substr($h['reference'],0,16)) ?>…</span></td>
              <td>
                <?php if ($isCredit): ?>
                <span class="badge-green"><i class="fa-solid fa-arrow-down" style="font-size:9px"></i> Crédit</span>
                <?php else: ?>
                <span class="badge-red"><i class="fa-solid fa-arrow-up" style="font-size:9px"></i> Débit</span>
                <?php endif; ?>
              </td>
              <td>
                <div style="font-size:13px;font-weight:600">
                  <?= htmlspecialchars(trim(($h['prenom_user']??'').' '.($h['nom_user']??''))) ?: '—' ?>
                </div>
                <?php if ($h['num_dst']): ?>
                <div class="mono" style="font-size:10.5px"><?= htmlspecialchars($h['num_dst']) ?></div>
                <?php endif; ?>
              </td>
              <td>
                <span style="font-family:var(--font-display);font-size:14px;font-weight:700;
                  color:<?= $isCredit?'var(--success)':'var(--danger)' ?>">
                  <?= $isCredit?'+':'-' ?><?= number_format((float)$h['montant'],0,',',' ') ?>
                </span>
                <span style="font-size:10.5px;color:var(--muted)"> <?= htmlspecialchars($h['devise_source']) ?></span>
              </td>
              <td>
                <span style="font-size:13px">
                  <?= htmlspecialchars(trim(($h['prenom_admin']??'').' '.($h['nom_admin']??''))) ?: '—' ?>
                </span>
              </td>
              <td>
                <span style="font-size:12.5px;color:var(--text2);max-width:180px;display:inline-block;
                  white-space:nowrap;overflow:hidden;text-overflow:ellipsis"
                  title="<?= htmlspecialchars($h['description']??'') ?>">
                  <?= htmlspecialchars($h['description'] ?? '—') ?>
                </span>
              </td>
              <td>
                <span style="font-size:12px"><?= date('d/m/Y', strtotime($h['created_at'])) ?></span><br>
                <small style="color:var(--muted)"><?= date('H:i', strtotime($h['created_at'])) ?></small>
              </td>
            </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    </div>

  </div><!-- /.layout-2 -->

</div>
</main>
</div>

<script src="https://cdnjs.cloudflare.com/ajax/libs/bootstrap/5.3.3/js/bootstrap.bundle.min.js"></script>
<script>
function setAction(type) {
  document.getElementById('actionInput').value = type;
  const isCredit = type === 'credit';
  document.getElementById('tabCredit').className = 'at-btn' + (isCredit ? ' active-credit' : '');
  document.getElementById('tabDebit').className  = 'at-btn' + (!isCredit? ' active-debit'  : '');
  document.getElementById('submitBtn').className = 'btn-submit ' + (isCredit ? 'btn-credit' : 'btn-debit');
  document.getElementById('submitIcon').className = 'fa-solid ' + (isCredit ? 'fa-arrow-down-to-line' : 'fa-arrow-up-from-line');
  document.getElementById('submitText').textContent = isCredit ? 'Créditer le wallet' : 'Débiter le wallet';
}
// Validation montant : chiffres seulement
document.querySelector('[name="montant"]')?.addEventListener('input', function() {
  this.value = this.value.replace(/[^0-9., ]/g, '');
});
</script>
</body>
</html>