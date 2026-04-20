<?php
/**
 * admin/devises.php — Gestion des devises BankPlus
 */
declare(strict_types=1);
ini_set('session.cookie_httponly', '1');
ini_set('session.cookie_samesite', 'Strict');
session_start();

if (empty($_SESSION['auth']) || $_SESSION['auth'] !== true || ($_SESSION['role'] ?? '') !== 'admin') {
    header('Location: ../login.php'); exit;
}

require_once __DIR__ . '/../config/connect_db.php';
$currentPage = 'devises';
$msg = $msgType = '';

// ── Actions POST ──────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';

    // Ajouter / modifier une devise
    if (in_array($action, ['ajouter', 'modifier'])) {
        $code     = strtoupper(trim($_POST['code']     ?? ''));
        $nom      = trim($_POST['nom']      ?? '');
        $symbole  = trim($_POST['symbole']  ?? '');
        $taux     = (float)str_replace(',', '.', $_POST['taux_base'] ?? '0');
        $pays     = strtoupper(trim($_POST['pays_code'] ?? ''));
        $actif    = isset($_POST['actif']) ? 1 : 0;
        $defaut   = isset($_POST['est_defaut']) ? 1 : 0;

        $errors = [];
        if (!preg_match('/^[A-Z]{3,4}$/', $code)) $errors[] = 'Code devise invalide (3-4 lettres majuscules).';
        if (!$nom)    $errors[] = 'Nom obligatoire.';
        if (!$symbole)$errors[] = 'Symbole obligatoire.';
        if ($taux <= 0) $errors[] = 'Taux doit être > 0.';

        if (empty($errors)) {
            if ($defaut) {
                $pdo->prepare("UPDATE devises SET est_defaut=0 WHERE 1")->execute();
            }
            if ($action === 'ajouter') {
                $dup = $pdo->prepare("SELECT id FROM devises WHERE code=? AND deleted_at IS NULL");
                $dup->execute([$code]);
                if ($dup->fetch()) { $errors[] = "La devise $code existe déjà."; }
                else {
                    $pdo->prepare("INSERT INTO devises (code,nom,symbole,taux_base,pays_code,actif,est_defaut)
                        VALUES (?,?,?,?,?,?,?)")
                        ->execute([$code,$nom,$symbole,$taux,$pays?:null,$actif,$defaut]);
                    $msg = "Devise $code ajoutée avec succès."; $msgType = 'success';
                }
            } else {
                $id = (int)($_POST['devise_id'] ?? 0);
                $pdo->prepare("UPDATE devises SET code=?,nom=?,symbole=?,taux_base=?,
                    pays_code=?,actif=?,est_defaut=?,updated_at=NOW() WHERE id=?")
                    ->execute([$code,$nom,$symbole,$taux,$pays?:null,$actif,$defaut,$id]);
                $msg = "Devise $code mise à jour."; $msgType = 'success';
            }
        }
        if (!empty($errors)) { $msg = implode(' ', $errors); $msgType = 'danger'; }
    }

    // Mise à jour du taux uniquement
    if ($action === 'update_taux') {
        $id   = (int)($_POST['devise_id'] ?? 0);
        $taux = (float)str_replace(',', '.', $_POST['taux_base'] ?? '0');
        if ($id > 0 && $taux > 0) {
            $pdo->prepare("UPDATE devises SET taux_base=?,updated_at=NOW() WHERE id=?")
                ->execute([$taux, $id]);
            $msg = 'Taux mis à jour.'; $msgType = 'success';
        }
    }

    // Toggle actif
    if ($action === 'toggle_actif') {
        $id = (int)($_POST['devise_id'] ?? 0);
        $pdo->prepare("UPDATE devises SET actif=NOT actif WHERE id=?")->execute([$id]);
        $msg = 'Statut modifié.'; $msgType = 'success';
    }

    // Soft delete
    if ($action === 'supprimer') {
        $id = (int)($_POST['devise_id'] ?? 0);
        $pdo->prepare("UPDATE devises SET deleted_at=NOW() WHERE id=? AND est_defaut=0")
            ->execute([$id]);
        $msg = 'Devise supprimée.'; $msgType = 'warning';
    }

    if (empty($msg)) { header('Location: devises.php'); exit; }
}

// ── Données ───────────────────────────────────────────────────
$devises = $pdo->query("
    SELECT d.*,
           COUNT(DISTINCT w.id) AS nb_wallets,
           COUNT(DISTINCT u.id) AS nb_users
    FROM devises d
    LEFT JOIN wallets w ON w.devise = d.code AND w.deleted_at IS NULL
    LEFT JOIN utilisateurs u ON u.devise = d.code AND u.deleted_at IS NULL
    WHERE d.deleted_at IS NULL
    GROUP BY d.id
    ORDER BY d.est_defaut DESC, d.actif DESC, d.code ASC
")->fetchAll(PDO::FETCH_ASSOC) ?: [];

$deviseEdit = null;
if (isset($_GET['edit'])) {
    $editId = (int)$_GET['edit'];
    foreach ($devises as $d) { if ($d['id']==$editId) { $deviseEdit=$d; break; } }
}

$defaultDevise = current(array_filter($devises, fn($d)=>$d['est_defaut']));

// ── Statistiques rapides ──────────────────────────────────────
$totalDevises = count($devises);
$devisesActives = count(array_filter($devises, fn($d)=>$d['actif']));
?>
<!DOCTYPE html>
<html lang="fr">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width,initial-scale=1.0">
<title>BankPlus Admin — Devises</title>
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/bootstrap/5.3.3/css/bootstrap.min.css">
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.2/css/all.min.css">
<link href="https://fonts.googleapis.com/css2?family=Syne:wght@400;600;700;800&family=DM+Sans:wght@300;400;500;600&display=swap" rel="stylesheet">
<link rel="stylesheet" href="../layouts/style.css">
<style>
.layout-2{display:grid;grid-template-columns:1fr 380px;gap:22px;align-items:start}
@media(max-width:1199px){.layout-2{grid-template-columns:1fr}}

.panel{background:var(--bg2);border:1px solid var(--border);border-radius:var(--radius-lg);
  overflow:hidden;margin-bottom:20px}
.panel:last-child{margin-bottom:0}
.panel-hd{display:flex;align-items:center;justify-content:space-between;
  padding:16px 20px 14px;border-bottom:1px solid var(--border)}
.panel-title{font-family:var(--font-display);font-size:15px;font-weight:700}

/* Stats bar */
.stats-bar{display:flex;gap:20px;margin-bottom:20px;flex-wrap:wrap}
.sb-item{background:var(--bg2);border:1px solid var(--border);border-radius:var(--radius);
  padding:16px 20px;flex:1;min-width:140px}
.sb-val{font-family:var(--font-display);font-size:24px;font-weight:800}
.sb-lbl{font-size:11px;text-transform:uppercase;letter-spacing:.08em;color:var(--muted);margin-top:3px}

/* Table devises */
.adm-table{width:100%;border-collapse:collapse}
.adm-table th{font-size:10.5px;font-weight:700;text-transform:uppercase;letter-spacing:.09em;
  color:var(--muted);padding:10px 18px;text-align:left;border-bottom:1px solid var(--border)}
.adm-table td{padding:14px 18px;font-size:13px;border-bottom:1px solid var(--border);vertical-align:middle}
.adm-table tr:last-child td{border-bottom:none}
.adm-table tr:hover td{background:rgba(255,255,255,.02)}

.code-badge{display:inline-flex;align-items:center;justify-content:center;
  min-width:52px;padding:4px 10px;border-radius:8px;
  font-family:var(--font-display);font-size:14px;font-weight:800;letter-spacing:.04em;
  background:var(--orange-dim);color:var(--orange-lt);border:1px solid var(--border-o)}
.code-badge.default{background:linear-gradient(135deg,rgba(249,115,22,.25),rgba(249,115,22,.1));
  color:var(--orange);box-shadow:0 0 12px rgba(249,115,22,.2)}

.symbole-chip{font-size:18px;font-weight:700;color:var(--text);min-width:30px;text-align:center}

.taux-cell{font-family:var(--font-display);font-size:15px;font-weight:700;color:var(--text)}
.taux-base-ref{font-size:11px;color:var(--muted)}

.toggle{position:relative;display:inline-block;width:40px;height:22px;cursor:pointer}
.toggle input{opacity:0;width:0;height:0}
.toggle-track{position:absolute;inset:0;border-radius:11px;
  background:rgba(255,255,255,.1);transition:background var(--t)}
.toggle input:checked+.toggle-track{background:var(--orange)}
.toggle-thumb{position:absolute;top:3px;left:3px;width:16px;height:16px;border-radius:50%;
  background:var(--text);transition:transform var(--t);pointer-events:none}
.toggle input:checked~.toggle-thumb{transform:translateX(18px)}

.act-wrap{display:flex;gap:6px;align-items:center}
.act-btn{display:inline-flex;align-items:center;gap:4px;padding:5px 10px;border-radius:6px;
  font-size:11.5px;font-weight:600;border:1px solid transparent;
  cursor:pointer;transition:all var(--t);text-decoration:none;background:none}
.ab-edit{background:var(--info-dim);border-color:rgba(14,165,233,.25);color:var(--info)}
.ab-edit:hover{background:rgba(14,165,233,.22);color:var(--info)}
.ab-del {background:var(--danger-dim);border-color:rgba(239,68,68,.2);color:var(--danger)}
.ab-del:hover{background:rgba(239,68,68,.2)}

/* Formulaire */
.form-panel{background:var(--bg2);border:1px solid var(--border);border-radius:var(--radius-lg);
  overflow:hidden;position:sticky;top:calc(var(--topbar-h) + 18px)}
.form-hd{display:flex;align-items:center;justify-content:space-between;
  padding:16px 20px 14px;border-bottom:1px solid var(--border)}
.form-title{font-family:var(--font-display);font-size:15px;font-weight:700}
.form-body{padding:20px}
.fg{margin-bottom:16px}
.fl{font-size:11px;font-weight:700;text-transform:uppercase;letter-spacing:.09em;
  color:var(--muted);display:block;margin-bottom:7px}
.fl span{color:var(--orange)}
.fi{width:100%;background:rgba(255,255,255,.04);border:1px solid var(--border);
  border-radius:9px;color:var(--text);font-family:var(--font-body);font-size:13.5px;
  padding:10px 13px;outline:none;transition:all var(--t)}
.fi:focus{border-color:var(--orange);background:rgba(249,115,22,.05);box-shadow:0 0 0 3px rgba(249,115,22,.1)}
.fi::placeholder{color:var(--muted)}
.fi-row{display:grid;grid-template-columns:1fr 1fr;gap:12px}

.check-wrap{display:flex;align-items:center;gap:9px;cursor:pointer;
  font-size:13.5px;color:var(--text2);user-select:none;margin-bottom:14px}
.check-wrap input{display:none}
.custom-chk{width:18px;height:18px;border:1.5px solid var(--border2);border-radius:5px;
  display:flex;align-items:center;justify-content:center;transition:all var(--t);flex-shrink:0}
.check-wrap input:checked~.custom-chk{background:var(--orange);border-color:var(--orange)}
.check-wrap input:checked~.custom-chk::after{content:'\f00c';font-family:'Font Awesome 6 Free';
  font-weight:900;font-size:9px;color:var(--bg)}

.btn-submit{width:100%;padding:12px;border:none;border-radius:9px;
  background:linear-gradient(135deg,var(--orange-dk),var(--orange));
  color:var(--bg);font-family:var(--font-display);font-size:14.5px;font-weight:700;
  cursor:pointer;transition:all var(--t)}
.btn-submit:hover{opacity:.92;transform:translateY(-1px)}

.btn-cancel{display:block;text-align:center;padding:10px;margin-top:8px;
  color:var(--muted);font-size:13px;text-decoration:none;
  border:1px solid var(--border);border-radius:9px;transition:all var(--t)}
.btn-cancel:hover{background:rgba(255,255,255,.04);color:var(--text)}

.msg-banner{padding:12px 18px;border-radius:var(--radius);margin-bottom:18px;
  display:flex;align-items:center;gap:10px;font-size:13.5px;font-weight:500;
  border:1px solid transparent}
.msg-success{background:var(--success-dim);border-color:rgba(34,197,94,.25);color:var(--success)}
.msg-warning{background:var(--warning-dim);border-color:rgba(234,179,8,.25);color:var(--warning)}
.msg-danger {background:var(--danger-dim);border-color:rgba(239,68,68,.25);color:var(--danger)}

.default-tag{display:inline-flex;align-items:center;gap:4px;font-size:10px;font-weight:700;
  padding:2px 7px;border-radius:100px;
  background:linear-gradient(135deg,var(--orange-dim),rgba(249,115,22,.05));
  color:var(--orange);border:1px solid var(--border-o);margin-left:6px}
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

  <!-- Stats bar -->
  <div class="stats-bar">
    <div class="sb-item">
      <div class="sb-val"><?= $totalDevises ?></div>
      <div class="sb-lbl">Devises totales</div>
    </div>
    <div class="sb-item">
      <div class="sb-val" style="color:var(--success)"><?= $devisesActives ?></div>
      <div class="sb-lbl">Actives</div>
    </div>
    <div class="sb-item">
      <div class="sb-val" style="color:var(--warning)"><?= $totalDevises - $devisesActives ?></div>
      <div class="sb-lbl">Inactives</div>
    </div>
    <?php if ($defaultDevise): ?>
    <div class="sb-item" style="border-color:var(--border-o);background:rgba(249,115,22,.05)">
      <div class="sb-val" style="color:var(--orange)"><?= htmlspecialchars($defaultDevise['code']) ?></div>
      <div class="sb-lbl">Devise par défaut</div>
    </div>
    <?php endif; ?>
  </div>

  <div class="layout-2">

    <!-- ── Liste devises ─────────────────────────────────── -->
    <div>
      <div class="panel">
        <div class="panel-hd">
          <div class="panel-title">Devises configurées</div>
          <a href="devises.php?new=1" class="act-btn ab-edit" style="font-size:13px;padding:7px 14px">
            <i class="fa-solid fa-plus"></i> Nouvelle devise
          </a>
        </div>
        <div class="table-responsive">
          <table class="adm-table">
            <thead>
              <tr>
                <th>Code</th>
                <th>Symbole</th>
                <th>Nom</th>
                <th>Taux / XOF</th>
                <th>Wallets</th>
                <th>Statut</th>
                <th>Màj</th>
                <th>Actions</th>
              </tr>
            </thead>
            <tbody>
              <?php foreach ($devises as $d): ?>
              <tr>
                <td>
                  <span class="code-badge <?= $d['est_defaut']?'default':'' ?>">
                    <?= htmlspecialchars($d['code']) ?>
                  </span>
                  <?php if ($d['est_defaut']): ?>
                    <span class="default-tag"><i class="fa-solid fa-star" style="font-size:8px"></i> Défaut</span>
                  <?php endif; ?>
                </td>
                <td><span class="symbole-chip"><?= htmlspecialchars($d['symbole']) ?></span></td>
                <td>
                  <div style="font-size:13.5px;font-weight:600"><?= htmlspecialchars($d['nom']) ?></div>
                  <?php if ($d['pays_code']): ?>
                  <div style="font-size:11px;color:var(--muted)"><?= htmlspecialchars($d['pays_code']) ?></div>
                  <?php endif; ?>
                </td>
                <td>
                  <?php if ($d['code']==='XOF'): ?>
                    <span class="taux-cell">1.00</span>
                    <div class="taux-base-ref">Base</div>
                  <?php else: ?>
                    <span class="taux-cell"><?= number_format((float)$d['taux_base'],4,',','') ?></span>
                    <div class="taux-base-ref">XOF = <?= number_format(1/(float)$d['taux_base'],6,',','') ?> <?= $d['code'] ?></div>
                  <?php endif; ?>
                </td>
                <td>
                  <span style="font-family:var(--font-display);font-size:14px;font-weight:700">
                    <?= (int)$d['nb_wallets'] ?>
                  </span>
                  <span style="font-size:11px;color:var(--muted)"> wallet<?= $d['nb_wallets']>1?'s':'' ?></span>
                </td>
                <td>
                  <form method="POST" style="display:inline-flex;align-items:center;gap:8px">
                    <input type="hidden" name="action" value="toggle_actif">
                    <input type="hidden" name="devise_id" value="<?= $d['id'] ?>">
                    <label class="toggle">
                      <input type="checkbox" <?= $d['actif']?'checked':'' ?> onchange="this.form.submit()">
                      <div class="toggle-track"></div>
                      <div class="toggle-thumb"></div>
                    </label>
                  </form>
                  <span style="font-size:11.5px;color:<?= $d['actif']?'var(--success)':'var(--muted)' ?>">
                    <?= $d['actif']?'Actif':'Inactif' ?>
                  </span>
                </td>
                <td style="font-size:11.5px;color:var(--muted)">
                  <?= $d['updated_at'] ? date('d/m/y', strtotime($d['updated_at'])) : '—' ?>
                </td>
                <td>
                  <div class="act-wrap">
                    <a href="?edit=<?= $d['id'] ?>" class="act-btn ab-edit" title="Modifier">
                      <i class="fa-solid fa-pen"></i>
                    </a>
                    <?php if (!$d['est_defaut'] && !$d['nb_wallets']): ?>
                    <form method="POST" style="display:inline"
                          onsubmit="return confirm('Supprimer la devise <?= $d['code'] ?> ?')">
                      <input type="hidden" name="action" value="supprimer">
                      <input type="hidden" name="devise_id" value="<?= $d['id'] ?>">
                      <button class="act-btn ab-del"><i class="fa-solid fa-trash"></i></button>
                    </form>
                    <?php endif; ?>
                  </div>
                </td>
              </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        </div>
      </div>

      <!-- Mise à jour rapide des taux -->
      <div class="panel">
        <div class="panel-hd">
          <div class="panel-title">Mise à jour rapide des taux</div>
          <span style="font-size:11.5px;color:var(--muted)">Taux de conversion vers XOF</span>
        </div>
        <form method="POST" style="padding:16px">
          <div style="display:grid;grid-template-columns:repeat(auto-fill,minmax(200px,1fr));gap:12px">
            <?php foreach ($devises as $d): if ($d['est_defaut'] || !$d['actif']) continue; ?>
            <div style="background:var(--bg3);border:1px solid var(--border);border-radius:10px;padding:13px">
              <div style="display:flex;align-items:center;gap:8px;margin-bottom:8px">
                <span class="code-badge" style="font-size:12px"><?= $d['code'] ?></span>
                <span style="font-size:12px;color:var(--muted)"><?= htmlspecialchars($d['symbole']) ?></span>
              </div>
              <div style="display:flex;align-items:center;gap:7px">
                <input type="number" step="0.00001" min="0.00001"
                       name="taux[<?= $d['id'] ?>]"
                       value="<?= number_format((float)$d['taux_base'],8,'.','')?>"
                       style="flex:1;background:rgba(255,255,255,.04);border:1px solid var(--border);
                         border-radius:7px;color:var(--text);font-size:13px;padding:7px 10px;
                         outline:none;font-family:var(--font-body)"
                       onfocus="this.style.borderColor='var(--orange)'"
                       onblur="this.style.borderColor='var(--border)'">
                <span style="font-size:11px;color:var(--muted)">XOF</span>
              </div>
            </div>
            <?php endforeach; ?>
          </div>
          <input type="hidden" name="action" value="bulk_taux">
          <button type="submit" style="margin-top:16px;padding:10px 20px;
            background:var(--orange);color:var(--bg);border:none;border-radius:9px;
            font-size:13.5px;font-weight:700;cursor:pointer;transition:all var(--t);
            display:inline-flex;align-items:center;gap:8px"
            onclick="return bulkUpdateTaux(event)">
            <i class="fa-solid fa-arrows-rotate"></i> Mettre à jour tous les taux
          </button>
        </form>
      </div>
    </div>

    <!-- ── Formulaire ajout/modification ────────────────── -->
    <div>
      <div class="form-panel">
        <div class="form-hd">
          <div class="form-title">
            <?php if ($deviseEdit): ?>
              <i class="fa-solid fa-pen" style="color:var(--orange);margin-right:7px"></i>
              Modifier <?= htmlspecialchars($deviseEdit['code']) ?>
            <?php else: ?>
              <i class="fa-solid fa-plus" style="color:var(--orange);margin-right:7px"></i>
              Nouvelle devise
            <?php endif; ?>
          </div>
          <?php if ($deviseEdit): ?>
          <a href="devises.php" style="font-size:12px;color:var(--muted);text-decoration:none">
            <i class="fa-solid fa-xmark"></i> Annuler
          </a>
          <?php endif; ?>
        </div>
        <div class="form-body">
          <form method="POST">
            <input type="hidden" name="action" value="<?= $deviseEdit?'modifier':'ajouter' ?>">
            <?php if ($deviseEdit): ?>
            <input type="hidden" name="devise_id" value="<?= $deviseEdit['id'] ?>">
            <?php endif; ?>

            <div class="fi-row" style="margin-bottom:16px">
              <div class="fg" style="margin-bottom:0">
                <label class="fl">Code ISO <span>*</span></label>
                <input type="text" name="code" class="fi"
                       value="<?= htmlspecialchars($deviseEdit['code']??'') ?>"
                       placeholder="XOF" maxlength="4"
                       style="text-transform:uppercase;letter-spacing:.12em;font-weight:700"
                       <?= $deviseEdit?'readonly':'required' ?>>
              </div>
              <div class="fg" style="margin-bottom:0">
                <label class="fl">Symbole <span>*</span></label>
                <input type="text" name="symbole" class="fi"
                       value="<?= htmlspecialchars($deviseEdit['symbole']??'') ?>"
                       placeholder="FCFA" maxlength="10" required>
              </div>
            </div>

            <div class="fg">
              <label class="fl">Nom complet <span>*</span></label>
              <input type="text" name="nom" class="fi"
                     value="<?= htmlspecialchars($deviseEdit['nom']??'') ?>"
                     placeholder="Franc CFA Ouest-Africain" required>
            </div>

            <div class="fi-row">
              <div class="fg">
                <label class="fl">Taux / XOF <span>*</span></label>
                <input type="number" name="taux_base" class="fi"
                       step="0.00001" min="0.00001"
                       value="<?= htmlspecialchars($deviseEdit?number_format((float)$deviseEdit['taux_base'],8,'.',''): '') ?>"
                       placeholder="655.957" required>
              </div>
              <div class="fg">
                <label class="fl">Code pays</label>
                <input type="text" name="pays_code" class="fi"
                       value="<?= htmlspecialchars($deviseEdit['pays_code']??'') ?>"
                       placeholder="FR" maxlength="5"
                       style="text-transform:uppercase">
              </div>
            </div>

            <label class="check-wrap">
              <input type="checkbox" name="actif" <?= (!$deviseEdit||$deviseEdit['actif'])?'checked':'' ?>>
              <span class="custom-chk"></span>
              <span>Devise active</span>
            </label>

            <label class="check-wrap">
              <input type="checkbox" name="est_defaut" <?= ($deviseEdit&&$deviseEdit['est_defaut'])?'checked':'' ?>>
              <span class="custom-chk"></span>
              <span>Devise par défaut de la plateforme</span>
            </label>

            <button type="submit" class="btn-submit">
              <i class="fa-solid <?= $deviseEdit?'fa-floppy-disk':'fa-plus' ?>"></i>
              <?= $deviseEdit?'Enregistrer les modifications':'Ajouter la devise' ?>
            </button>
            <?php if ($deviseEdit): ?>
            <a href="devises.php" class="btn-cancel">
              <i class="fa-solid fa-xmark"></i> Annuler
            </a>
            <?php endif; ?>
          </form>
        </div>
      </div>
    </div>

  </div>

</div>
</main>
</div>
<script src="https://cdnjs.cloudflare.com/ajax/libs/bootstrap/5.3.3/js/bootstrap.bundle.min.js"></script>
<script>
// Mise à jour en masse des taux : soumet chaque taux individuellement
function bulkUpdateTaux(e) {
  e.preventDefault();
  const inputs = document.querySelectorAll('[name^="taux["]');
  let done = 0;
  const total = inputs.length;
  if (!total) return;

  inputs.forEach(inp => {
    const match = inp.name.match(/\[(\d+)\]/);
    if (!match) return;
    const id   = match[1];
    const taux = inp.value;
    const form = document.createElement('form');
    form.method = 'POST';
    form.style.display = 'none';
    ['action','devise_id','taux_base'].forEach((k,i)=>{
      const v=['update_taux',id,taux][i];
      const h=document.createElement('input');
      h.type='hidden'; h.name=k; h.value=v;
      form.appendChild(h);
    });
    document.body.appendChild(form);
    done++;
    if (done === total) form.submit();
  });
}

// Forcer majuscules code
document.querySelector('[name="code"]')?.addEventListener('input', function(){
  this.value = this.value.toUpperCase();
});
document.querySelector('[name="pays_code"]')?.addEventListener('input', function(){
  this.value = this.value.toUpperCase();
});
</script>
</body>
</html>