<?php
/**
 * admin/gestion_equipe.php — Gestion de l'équipe BankPlus
 * Réservé au super_admin : CRUD membres + rôles + permissions
 */
declare(strict_types=1);
ini_set('session.cookie_httponly', '1');
ini_set('session.cookie_samesite', 'Strict');
session_start();

if (empty($_SESSION['auth']) || $_SESSION['auth'] !== true || ($_SESSION['role'] ?? '') !== 'admin') {
    header('Location: ../login.php'); exit;
}

require_once __DIR__ . '/../config/connect_db.php';
$currentPage  = 'equipe';
$adminId      = (int)($_SESSION['admin_id']  ?? 0);
$adminRole    = $_SESSION['admin_role']       ?? 'admin';
$isSuperAdmin = $adminRole === 'super_admin';
$msg = $msgType = '';

// ── Chargement des rôles ──────────────────────────────────────
$roles = $pdo->query(
    "SELECT * FROM roles WHERE actif=1 AND deleted_at IS NULL ORDER BY id ASC"
)->fetchAll(PDO::FETCH_ASSOC) ?: [];

$rolesByCode = array_column($roles, null, 'code');

// ── Traitement POST ───────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $isSuperAdmin) {
    $action = $_POST['action'] ?? '';

    // ── Créer / Modifier ──────────────────────────────────────
    if (in_array($action, ['creer','modifier'])) {
        $nom      = trim($_POST['nom']      ?? '');
        $prenom   = trim($_POST['prenom']   ?? '');
        $email    = strtolower(trim($_POST['email'] ?? ''));
        $tel      = trim($_POST['telephone'] ?? '');
        $rolCode  = trim($_POST['role_code'] ?? '');
        $mdp      = $_POST['mdp']            ?? '';
        $mdp2     = $_POST['mdp2']           ?? '';
        $editId   = (int)($_POST['edit_id'] ?? 0);

        $errors = [];
        if (!$nom)    $errors[] = 'Nom obligatoire.';
        if (!$prenom) $errors[] = 'Prénom obligatoire.';
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) $errors[] = 'Email invalide.';
        if (!isset($rolesByCode[$rolCode])) $errors[] = 'Rôle invalide.';
        // Empêcher d'attribuer super_admin à quelqu'un d'autre si on n'est pas super_admin
        // (déjà couvert car seul super_admin accède à cette page)

        if ($action === 'creer') {
            if (strlen($mdp) < 8) $errors[] = 'Mot de passe : 8 caractères minimum.';
            if ($mdp !== $mdp2)   $errors[] = 'Les mots de passe ne correspondent pas.';
        } elseif ($mdp !== '') {
            if (strlen($mdp) < 8) $errors[] = 'Nouveau mot de passe : 8 caractères minimum.';
            if ($mdp !== $mdp2)   $errors[] = 'Les mots de passe ne correspondent pas.';
        }

        if (empty($errors)) {
            // Unicité email
            $dup = $pdo->prepare(
                "SELECT id FROM administrateurs WHERE email=? AND id<>? AND deleted_at IS NULL"
            );
            $dup->execute([$email, $editId]);
            if ($dup->fetch()) $errors[] = 'Cet email est déjà utilisé.';
        }

        if (empty($errors)) {
            $roleRow = $rolesByCode[$rolCode];
            $roleId  = (int)$roleRow['id'];

            if ($action === 'creer') {
                $hash = password_hash($mdp, PASSWORD_BCRYPT, ['cost'=>12]);
                $pdo->prepare(
                    "INSERT INTO administrateurs
                     (nom,prenom,email,telephone,mot_de_passe,role,role_id,statut,created_by)
                     VALUES (?,?,?,?,?,?,?,'actif',?)"
                )->execute([$nom,$prenom,$email,$tel,$hash,$rolCode,$roleId,$adminId]);
                $msg = "Membre <strong>$prenom $nom</strong> créé avec succès.";
                $msgType = 'success';
            } else {
                $sets   = "nom=?,prenom=?,email=?,telephone=?,role=?,role_id=?,updated_at=NOW()";
                $params = [$nom,$prenom,$email,$tel,$rolCode,$roleId];
                if ($mdp !== '') {
                    $sets    .= ',mot_de_passe=?';
                    $params[] = password_hash($mdp, PASSWORD_BCRYPT, ['cost'=>12]);
                }
                $params[] = $editId;
                $pdo->prepare("UPDATE administrateurs SET $sets WHERE id=? AND deleted_at IS NULL")
                    ->execute($params);
                $msg = "Membre <strong>$prenom $nom</strong> mis à jour.";
                $msgType = 'success';
            }
        } else {
            $msg = implode('<br>', $errors);
            $msgType = 'danger';
        }
    }

    // ── Changer statut ────────────────────────────────────────
    if ($action === 'statut') {
        $tid    = (int)($_POST['mid'] ?? 0);
        $statut = $_POST['statut']    ?? '';
        if ($tid && $tid !== $adminId && in_array($statut, ['actif','suspendu','inactif'])) {
            $chk = $pdo->prepare("SELECT role FROM administrateurs WHERE id=? AND deleted_at IS NULL");
            $chk->execute([$tid]);
            $t = $chk->fetch();
            if ($t && $t['role'] !== 'super_admin') {
                $pdo->prepare("UPDATE administrateurs SET statut=?,updated_at=NOW() WHERE id=?")
                    ->execute([$statut,$tid]);
                $msg = 'Statut mis à jour.';
                $msgType = $statut==='actif' ? 'success' : 'warning';
            } else {
                $msg = 'Impossible de modifier le statut d\'un super-administrateur.';
                $msgType = 'danger';
            }
        }
    }

    // ── Supprimer (soft) ──────────────────────────────────────
    if ($action === 'supprimer') {
        $tid = (int)($_POST['mid'] ?? 0);
        if ($tid && $tid !== $adminId) {
            $chk = $pdo->prepare("SELECT role FROM administrateurs WHERE id=? AND deleted_at IS NULL");
            $chk->execute([$tid]);
            $t = $chk->fetch();
            if ($t && $t['role'] !== 'super_admin') {
                $pdo->prepare("UPDATE administrateurs SET deleted_at=NOW() WHERE id=?")
                    ->execute([$tid]);
                $msg = 'Membre supprimé.'; $msgType = 'danger';
            } else {
                $msg = 'Impossible de supprimer un super-administrateur.'; $msgType = 'danger';
            }
        }
    }

    if (empty($msg)) { header('Location: gestion_equipe.php'); exit; }
}

// ── Chargement membres ────────────────────────────────────────
$membres = $pdo->query("
    SELECT a.*,
           r.nom     AS role_nom,
           r.couleur AS role_couleur,
           r.icone   AS role_icone,
           cb.prenom AS createur_prenom,
           cb.nom    AS createur_nom,
           (SELECT COUNT(*) FROM role_permissions rp WHERE rp.role_id=a.role_id) AS nb_perms
    FROM administrateurs a
    LEFT JOIN roles r  ON r.id  = a.role_id
    LEFT JOIN administrateurs cb ON cb.id = a.created_by
    WHERE a.deleted_at IS NULL
    ORDER BY FIELD(a.role,'super_admin','admin','agent','auditeur'), a.nom ASC
")->fetchAll(PDO::FETCH_ASSOC) ?: [];

// ── Membre à éditer ───────────────────────────────────────────
$editM = null;
if (!empty($_GET['edit'])) {
    $eid = (int)$_GET['edit'];
    foreach ($membres as $m) { if ((int)$m['id']===$eid) { $editM=$m; break; } }
}

// ── Permissions par rôle (pour JS preview) ───────────────────
$permsParRole = [];
foreach ($roles as $r) {
    $ps = $pdo->prepare(
        "SELECT p.code,p.module,p.action FROM permissions p
         JOIN role_permissions rp ON rp.permission_id=p.id
         WHERE rp.role_id=?
         ORDER BY p.module,p.action"
    );
    $ps->execute([$r['id']]);
    $permsParRole[$r['code']] = $ps->fetchAll(PDO::FETCH_ASSOC);
}

// ── Statistiques équipe ───────────────────────────────────────
$stats = $pdo->query("
    SELECT COUNT(*) AS total,
           SUM(statut='actif')    AS actifs,
           SUM(statut='suspendu') AS suspendus,
           SUM(statut='inactif')  AS inactifs
    FROM administrateurs WHERE deleted_at IS NULL
")->fetch(PDO::FETCH_ASSOC) ?: [];

// Couleurs par rôle
$rc = [
    'super_admin' => ['#F97316','rgba(249,115,22,.14)','fa-crown'],
    'admin'       => ['#0EA5E9','rgba(14,165,233,.14)', 'fa-user-shield'],
    'agent'       => ['#14B8A6','rgba(20,184,166,.14)', 'fa-user-tie'],
    'auditeur'    => ['#A855F7','rgba(168,85,247,.14)', 'fa-glasses'],
];
?>
<!DOCTYPE html>
<html lang="fr">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width,initial-scale=1.0">
<title>BankPlus — Mon équipe</title>
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/bootstrap/5.3.3/css/bootstrap.min.css">
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.2/css/all.min.css">
<link href="https://fonts.googleapis.com/css2?family=Syne:wght@400;600;700;800&family=DM+Sans:wght@300;400;500;600&display=swap" rel="stylesheet">
<link rel="stylesheet" href="../layouts/style.css">
<style>
/* ── Layout ─────────────────────────────────────────────────── */
.eq-layout{display:grid;grid-template-columns:1fr 400px;gap:22px;align-items:start}
@media(max-width:1299px){.eq-layout{grid-template-columns:1fr}}

/* ── Stats bar ──────────────────────────────────────────────── */
.eq-stats{display:grid;grid-template-columns:repeat(4,1fr);gap:14px;margin-bottom:22px}
@media(max-width:900px){.eq-stats{grid-template-columns:1fr 1fr}}
.eq-sc{background:var(--bg2);border:1px solid var(--border);border-radius:var(--radius);
  padding:16px 18px;display:flex;align-items:center;gap:12px}
.eq-sc-ico{width:36px;height:36px;border-radius:9px;display:flex;align-items:center;
  justify-content:center;font-size:15px;flex-shrink:0}
.eq-sc-val{font-family:var(--font-display);font-size:22px;font-weight:800}
.eq-sc-lbl{font-size:10.5px;text-transform:uppercase;letter-spacing:.08em;color:var(--muted);margin-top:2px}

/* ── Panel ──────────────────────────────────────────────────── */
.panel{background:var(--bg2);border:1px solid var(--border);border-radius:var(--radius-lg);
  overflow:hidden;margin-bottom:20px}
.panel:last-child{margin-bottom:0}
.panel-hd{display:flex;align-items:center;justify-content:space-between;
  padding:16px 20px 14px;border-bottom:1px solid var(--border);flex-wrap:wrap;gap:8px}
.panel-title{font-family:var(--font-display);font-size:15px;font-weight:700}

/* ── Carte membre ───────────────────────────────────────────── */
.mc{padding:15px 20px;border-bottom:1px solid var(--border);
  display:flex;align-items:flex-start;gap:13px;transition:background var(--t)}
.mc:last-child{border-bottom:none}
.mc:hover{background:rgba(255,255,255,.015)}
.mc.is-self{background:rgba(249,115,22,.04)}

.mc-ava{width:44px;height:44px;border-radius:12px;flex-shrink:0;
  display:flex;align-items:center;justify-content:center;
  font-family:var(--font-display);font-size:16px;font-weight:800;color:var(--bg);
  position:relative}
.mc-dot{position:absolute;bottom:-2px;right:-2px;width:12px;height:12px;
  border-radius:50%;border:2px solid var(--bg2)}
.mc-dot-ok  {background:var(--success)}
.mc-dot-sus {background:var(--warning)}
.mc-dot-off {background:var(--muted)}

.mc-info{flex:1;min-width:0}
.mc-name{font-size:13.5px;font-weight:700;display:flex;align-items:center;gap:7px;flex-wrap:wrap}
.mc-email{font-size:12px;color:var(--muted);margin-top:2px}
.mc-meta{display:flex;gap:10px;margin-top:7px;flex-wrap:wrap;font-size:11px;color:var(--muted)}

.role-pill{display:inline-flex;align-items:center;gap:4px;font-size:10.5px;font-weight:700;
  padding:2px 9px;border-radius:100px}
.you-badge{font-size:10px;font-weight:600;padding:2px 7px;border-radius:100px;
  background:var(--orange-dim);color:var(--orange-lt)}
.sb{display:inline-flex;font-size:10.5px;font-weight:600;padding:2px 8px;border-radius:100px}
.sb-ok  {background:var(--success-dim);color:var(--success)}
.sb-sus {background:var(--warning-dim);color:var(--warning)}
.sb-off {background:rgba(255,255,255,.06);color:var(--muted)}

.mc-acts{display:flex;gap:5px;flex-shrink:0;flex-wrap:wrap}
.ab{display:inline-flex;align-items:center;gap:4px;padding:5px 10px;border-radius:6px;
  border:1px solid transparent;font-size:11.5px;font-weight:600;
  cursor:pointer;transition:all var(--t);background:none;text-decoration:none;white-space:nowrap}
.ab-edit{background:var(--info-dim);border-color:rgba(14,165,233,.25);color:var(--info)}
.ab-edit:hover{background:rgba(14,165,233,.22);color:var(--info)}
.ab-warn{background:var(--warning-dim);border-color:rgba(234,179,8,.25);color:var(--warning)}
.ab-warn:hover{background:rgba(234,179,8,.22)}
.ab-ok  {background:var(--success-dim);border-color:rgba(34,197,94,.25);color:var(--success)}
.ab-ok:hover{background:rgba(34,197,94,.22)}
.ab-del {background:var(--danger-dim);border-color:rgba(239,68,68,.2);color:var(--danger)}
.ab-del:hover{background:rgba(239,68,68,.2)}
.locked-badge{font-size:11px;color:var(--muted);padding:5px 10px;
  background:rgba(255,255,255,.04);border-radius:6px;display:flex;align-items:center;gap:5px}

/* ── Formulaire ─────────────────────────────────────────────── */
.form-panel{background:var(--bg2);border:1px solid var(--border);
  border-radius:var(--radius-lg);overflow:hidden;
  position:sticky;top:calc(var(--topbar-h) + 16px)}
.form-hd{padding:16px 20px 14px;border-bottom:1px solid var(--border);
  display:flex;align-items:center;justify-content:space-between}
.form-hd-title{font-family:var(--font-display);font-size:15px;font-weight:700}
.form-body{padding:20px}
.fg{margin-bottom:15px}
.fl{font-size:11px;font-weight:700;text-transform:uppercase;letter-spacing:.09em;
  color:var(--muted);display:block;margin-bottom:7px}
.fl span{color:var(--orange)}
.fi{width:100%;background:rgba(255,255,255,.04);border:1px solid var(--border);
  border-radius:9px;color:var(--text);font-family:var(--font-body);font-size:13.5px;
  padding:10px 13px;outline:none;transition:all var(--t)}
.fi:focus{border-color:var(--orange);background:rgba(249,115,22,.05);
  box-shadow:0 0 0 3px rgba(249,115,22,.1)}
.fi::placeholder{color:var(--muted)}
.fi-row{display:grid;grid-template-columns:1fr 1fr;gap:12px}

/* Rôle sélecteur visuel */
.role-sel{display:flex;flex-direction:column;gap:7px;margin-bottom:15px}
.ro{display:flex;align-items:center;gap:11px;padding:10px 13px;
  background:rgba(255,255,255,.03);border:1px solid var(--border);border-radius:9px;
  cursor:pointer;transition:all var(--t);position:relative}
.ro:hover{background:rgba(255,255,255,.05);border-color:var(--border2)}
.ro.sel{border-color:var(--orange);background:rgba(249,115,22,.07)}
.ro input[type=radio]{position:absolute;opacity:0;width:0;height:0}
.ro-ico{width:32px;height:32px;border-radius:8px;display:flex;align-items:center;
  justify-content:center;font-size:13px;flex-shrink:0}
.ro-name{font-size:13px;font-weight:700}
.ro-sub{font-size:11px;color:var(--muted);margin-top:1px;line-height:1.4}
.ro-chk{width:18px;height:18px;border-radius:50%;border:2px solid var(--border);
  margin-left:auto;flex-shrink:0;transition:all var(--t);
  display:flex;align-items:center;justify-content:center}
.ro.sel .ro-chk{background:var(--orange);border-color:var(--orange)}
.ro.sel .ro-chk::after{content:'✓';font-size:10px;color:var(--bg);font-weight:800}

/* Permissions preview */
.perms-box{background:var(--bg3);border:1px solid var(--border);border-radius:9px;
  padding:10px 12px;max-height:120px;overflow-y:auto;margin-bottom:15px}
.p-tag{display:inline-flex;font-size:10px;font-weight:600;padding:2px 7px;
  border-radius:100px;background:rgba(249,115,22,.1);color:var(--orange-lt);margin:2px}

/* Champ mot de passe */
.pw-wrap{position:relative}
.pw-ico{position:absolute;left:13px;top:50%;transform:translateY(-50%);
  color:var(--muted);font-size:13px;pointer-events:none}
.pw-wrap .fi{padding-left:40px;padding-right:40px}
.pw-toggle{position:absolute;right:12px;top:50%;transform:translateY(-50%);
  background:none;border:none;color:var(--muted);cursor:pointer;padding:3px;
  font-size:13px;transition:color var(--t)}
.pw-toggle:hover{color:var(--orange)}

.btn-submit{width:100%;padding:12px;border:none;border-radius:9px;
  background:linear-gradient(135deg,var(--orange-dk),var(--orange));
  color:var(--bg);font-family:var(--font-display);font-size:14.5px;font-weight:700;
  cursor:pointer;transition:all var(--t);display:flex;align-items:center;
  justify-content:center;gap:8px}
.btn-submit:hover{opacity:.92;transform:translateY(-1px)}
.btn-cancel-lnk{display:block;text-align:center;padding:9px;color:var(--muted);
  font-size:13px;border:1px solid var(--border);border-radius:9px;margin-top:8px;
  text-decoration:none;transition:all var(--t)}
.btn-cancel-lnk:hover{background:rgba(255,255,255,.04);color:var(--text)}

/* Légende rôles */
.rl-item{display:flex;align-items:center;gap:10px;padding:10px 14px;
  background:rgba(255,255,255,.02);border:1px solid var(--border);border-radius:9px;margin-bottom:8px}
.rl-item:last-child{margin-bottom:0}
.rl-ico{width:30px;height:30px;border-radius:8px;display:flex;align-items:center;
  justify-content:center;font-size:12px;flex-shrink:0}

/* Messages */
.msg{padding:12px 18px;border-radius:var(--radius);margin-bottom:18px;
  display:flex;align-items:flex-start;gap:10px;font-size:13.5px;font-weight:500;
  border:1px solid transparent;animation:fadeUp .3s ease}
.msg-s{background:var(--success-dim);border-color:rgba(34,197,94,.25);color:var(--success)}
.msg-w{background:var(--warning-dim);border-color:rgba(234,179,8,.25);color:var(--warning)}
.msg-d{background:var(--danger-dim);border-color:rgba(239,68,68,.25);color:var(--danger)}
@keyframes fadeUp{from{opacity:0;transform:translateY(-8px)}to{opacity:1;transform:translateY(0)}}

.readonly-note{background:rgba(168,85,247,.07);border:1px solid rgba(168,85,247,.2);
  border-radius:var(--radius-sm);padding:10px 14px;
  display:flex;align-items:center;gap:8px;font-size:12.5px;color:var(--purple);margin-bottom:18px}
</style>
</head>
<body>
<div class="bp-layout">
<?php require_once __DIR__ . '/../layouts/sidebar.php'; ?>

<main class="bp-main">
<div class="page-body">

  <?php if ($msg): ?>
  <div class="msg msg-<?= htmlspecialchars($msgType[0]) ?>">
    <i class="fa-solid <?= $msgType==='success'?'fa-circle-check':($msgType==='warning'?'fa-triangle-exclamation':'fa-circle-xmark') ?>"></i>
    <div><?= $msg ?></div>
  </div>
  <?php endif; ?>

  <?php if (!$isSuperAdmin): ?>
  <div class="readonly-note">
    <i class="fa-solid fa-eye"></i>
    Accès en lecture seule. Seul le super-administrateur peut gérer l'équipe.
  </div>
  <?php endif; ?>

  <!-- ── Stats ─────────────────────────────────────────────── -->
  <div class="eq-stats">
    <?php foreach ([
      [(int)$stats['total'],    'Membres',   'fa-users',       'var(--orange-dim)', 'var(--orange)'],
      [(int)$stats['actifs'],   'Actifs',    'fa-circle-check','var(--success-dim)','var(--success)'],
      [(int)$stats['suspendus'],'Suspendus', 'fa-ban',         'var(--warning-dim)','var(--warning)'],
      [(int)$stats['inactifs'], 'Inactifs',  'fa-circle-xmark','var(--danger-dim)', 'var(--danger)'],
    ] as [$v,$l,$i,$bg,$col]): ?>
    <div class="eq-sc">
      <div class="eq-sc-ico" style="background:<?= $bg ?>;color:<?= $col ?>">
        <i class="fa-solid <?= $i ?>"></i>
      </div>
      <div>
        <div class="eq-sc-val" style="color:<?= $col ?>"><?= $v ?></div>
        <div class="eq-sc-lbl"><?= $l ?></div>
      </div>
    </div>
    <?php endforeach; ?>
  </div>

  <div class="eq-layout">

    <!-- ── Liste membres ─────────────────────────────────────── -->
    <div>
      <div class="panel">
        <div class="panel-hd">
          <div class="panel-title">
            <i class="fa-solid fa-users" style="color:var(--orange);margin-right:8px"></i>
            Membres
            <span style="font-size:12px;font-weight:400;color:var(--muted);margin-left:6px">
              <?= count($membres) ?> membre<?= count($membres)>1?'s':'' ?>
            </span>
          </div>
          <?php if ($isSuperAdmin): ?>
          <a href="?new=1" style="display:inline-flex;align-items:center;gap:6px;
            padding:7px 14px;background:var(--orange-dim);border:1px solid var(--border-o);
            color:var(--orange);border-radius:8px;font-size:12.5px;font-weight:600;
            text-decoration:none;transition:all var(--t)"
            onmouseover="this.style.background='rgba(249,115,22,.2)'"
            onmouseout="this.style.background='var(--orange-dim)'">
            <i class="fa-solid fa-plus"></i> Ajouter
          </a>
          <?php endif; ?>
        </div>

        <?php foreach ($membres as $m):
          $isSelf  = (int)$m['id'] === $adminId;
          $isProtected = $m['role'] === 'super_admin';
          [$rCol,$rBg,$rIco] = $rc[$m['role']] ?? ['#888','rgba(136,136,136,.12)','fa-user'];
          $init = strtoupper(substr($m['prenom'],0,1).substr($m['nom'],0,1));
          $dotClass = ['actif'=>'mc-dot-ok','suspendu'=>'mc-dot-sus'][$m['statut']] ?? 'mc-dot-off';
          $sbClass  = ['actif'=>'sb-ok','suspendu'=>'sb-sus'][$m['statut']] ?? 'sb-off';
        ?>
        <div class="mc <?= $isSelf?'is-self':'' ?>">
          <div class="mc-ava"
               style="background:linear-gradient(135deg,<?= $rCol ?>cc,<?= $rCol ?>)">
            <?= $init ?>
            <div class="mc-dot <?= $dotClass ?>"></div>
          </div>

          <div class="mc-info">
            <div class="mc-name">
              <?= htmlspecialchars($m['prenom'].' '.$m['nom']) ?>
              <span class="role-pill"
                    style="background:<?= $rBg ?>;color:<?= $rCol ?>;border:1px solid <?= $rCol ?>33">
                <i class="fa-solid <?= htmlspecialchars($m['role_icone']??$rIco) ?>" style="font-size:9px"></i>
                <?= htmlspecialchars($m['role_nom'] ?? ucfirst($m['role'])) ?>
              </span>
              <?php if ($isSelf): ?>
                <span class="you-badge">Vous</span>
              <?php endif; ?>
              <span class="sb <?= $sbClass ?>"><?= ucfirst($m['statut']) ?></span>
            </div>
            <div class="mc-email">
              <i class="fa-regular fa-envelope" style="font-size:10px;margin-right:4px"></i>
              <?= htmlspecialchars($m['email']) ?>
              <?php if ($m['telephone']): ?>
                &ensp;·&ensp;
                <i class="fa-solid fa-phone" style="font-size:10px;margin-right:3px"></i>
                <?= htmlspecialchars($m['telephone']) ?>
              <?php endif; ?>
            </div>
            <div class="mc-meta">
              <span>
                <i class="fa-solid fa-shield-halved" style="font-size:10px"></i>
                <?= (int)$m['nb_perms'] ?> permission<?= $m['nb_perms']>1?'s':'' ?>
              </span>
              <span>
                <i class="fa-regular fa-calendar" style="font-size:10px"></i>
                Depuis <?= date('d/m/Y', strtotime($m['created_at'])) ?>
              </span>
              <?php if ($m['createur_nom']): ?>
              <span>
                <i class="fa-solid fa-user-plus" style="font-size:10px"></i>
                par <?= htmlspecialchars($m['createur_prenom'].' '.$m['createur_nom']) ?>
              </span>
              <?php endif; ?>
            </div>
          </div>

          <?php if ($isSuperAdmin && !$isSelf): ?>
          <div class="mc-acts">
            <a href="?edit=<?= $m['id'] ?>" class="ab ab-edit">
              <i class="fa-solid fa-pen"></i>
            </a>
            <?php if (!$isProtected): ?>
              <?php if ($m['statut'] === 'actif'): ?>
              <form method="POST" style="display:inline">
                <input type="hidden" name="action" value="statut">
                <input type="hidden" name="mid"    value="<?= $m['id'] ?>">
                <input type="hidden" name="statut" value="suspendu">
                <button class="ab ab-warn" title="Suspendre"><i class="fa-solid fa-ban"></i></button>
              </form>
              <?php else: ?>
              <form method="POST" style="display:inline">
                <input type="hidden" name="action" value="statut">
                <input type="hidden" name="mid"    value="<?= $m['id'] ?>">
                <input type="hidden" name="statut" value="actif">
                <button class="ab ab-ok" title="Activer"><i class="fa-solid fa-circle-check"></i></button>
              </form>
              <?php endif; ?>
              <form method="POST" style="display:inline"
                    onsubmit="return confirm('Supprimer <?= htmlspecialchars(addslashes($m['prenom'].' '.$m['nom'])) ?> ?')">
                <input type="hidden" name="action" value="supprimer">
                <input type="hidden" name="mid"    value="<?= $m['id'] ?>">
                <button class="ab ab-del" title="Supprimer"><i class="fa-solid fa-trash"></i></button>
              </form>
            <?php else: ?>
              <div class="locked-badge"><i class="fa-solid fa-lock" style="font-size:10px"></i> Protégé</div>
            <?php endif; ?>
          </div>
          <?php endif; ?>
        </div>
        <?php endforeach; ?>
      </div>

      <!-- Légende des rôles -->
      <div class="panel">
        <div class="panel-hd">
          <div class="panel-title">
            <i class="fa-solid fa-layer-group" style="color:var(--orange);margin-right:8px"></i>
            Rôles disponibles
          </div>
        </div>
        <div style="padding:14px 18px">
          <?php foreach ($roles as $r):
            [$rCol2,$rBg2,$rIco2] = $rc[$r['code']] ?? ['#888','rgba(136,136,136,.12)','fa-user'];
            $cnt = count(array_filter($membres, fn($m)=>$m['role']===$r['code']));
          ?>
          <div class="rl-item">
            <div class="rl-ico" style="background:<?= $rBg2 ?>;color:<?= $rCol2 ?>">
              <i class="fa-solid <?= htmlspecialchars($r['icone']) ?>"></i>
            </div>
            <div style="flex:1;min-width:0">
              <div style="font-size:13px;font-weight:700"><?= htmlspecialchars($r['nom']) ?></div>
              <div style="font-size:11.5px;color:var(--muted)">
                <?= htmlspecialchars(mb_strimwidth($r['description']??'',0,70,'…')) ?>
              </div>
            </div>
            <div style="text-align:center;min-width:40px">
              <div style="font-family:var(--font-display);font-size:18px;font-weight:800;color:<?= $rCol2 ?>">
                <?= $cnt ?>
              </div>
              <div style="font-size:10px;color:var(--muted)">membre<?= $cnt>1?'s':'' ?></div>
            </div>
          </div>
          <?php endforeach; ?>
        </div>
      </div>
    </div><!-- /col gauche -->

    <!-- ── Formulaire ────────────────────────────────────────── -->
    <?php if ($isSuperAdmin): ?>
    <div>
      <div class="form-panel">
        <div class="form-hd">
          <div class="form-hd-title">
            <?php if ($editM): ?>
              <i class="fa-solid fa-pen" style="color:var(--orange);margin-right:7px"></i>
              Modifier le membre
            <?php else: ?>
              <i class="fa-solid fa-user-plus" style="color:var(--orange);margin-right:7px"></i>
              <?= isset($_GET['new']) ? 'Nouveau membre' : 'Ajouter un membre' ?>
            <?php endif; ?>
          </div>
          <?php if ($editM): ?>
          <a href="gestion_equipe.php" style="font-size:12px;color:var(--muted);text-decoration:none">
            <i class="fa-solid fa-xmark"></i>
          </a>
          <?php endif; ?>
        </div>

        <div class="form-body">
          <form method="POST" id="membreForm">
            <input type="hidden" name="action"  value="<?= $editM?'modifier':'creer' ?>">
            <?php if ($editM): ?>
            <input type="hidden" name="edit_id" value="<?= $editM['id'] ?>">
            <?php endif; ?>

            <div class="fi-row" style="margin-bottom:15px">
              <div class="fg" style="margin-bottom:0">
                <label class="fl" for="prenom">Prénom <span>*</span></label>
                <input type="text" id="prenom" name="prenom" class="fi"
                       value="<?= htmlspecialchars($editM['prenom']??'') ?>"
                       placeholder="Jean" required>
              </div>
              <div class="fg" style="margin-bottom:0">
                <label class="fl" for="nom">Nom <span>*</span></label>
                <input type="text" id="nom" name="nom" class="fi"
                       value="<?= htmlspecialchars($editM['nom']??'') ?>"
                       placeholder="DUPONT" required>
              </div>
            </div>

            <div class="fg">
              <label class="fl" for="email">Email <span>*</span></label>
              <input type="email" id="email" name="email" class="fi"
                     value="<?= htmlspecialchars($editM['email']??'') ?>"
                     placeholder="jean@bankplus.com" required>
            </div>

            <div class="fg">
              <label class="fl" for="tel">Téléphone</label>
              <input type="tel" id="tel" name="telephone" class="fi"
                     value="<?= htmlspecialchars($editM['telephone']??'') ?>"
                     placeholder="+229 90 00 00 00">
            </div>

            <!-- Sélecteur de rôle -->
            <div class="fl" style="margin-bottom:8px">Rôle <span style="color:var(--orange)">*</span></div>
            <div class="role-sel" id="roleSel">
              <?php foreach ($roles as $r):
                [$rCol3,$rBg3,$rIco3] = $rc[$r['code']] ?? ['#888','rgba(136,136,136,.12)','fa-user'];
                $sel = $editM ? $editM['role']===$r['code'] : $r['code']==='agent';
              ?>
              <label class="ro <?= $sel?'sel':'' ?>"
                     onclick="pickRole(this,'<?= $r['code'] ?>')">
                <input type="radio" name="role_code" value="<?= $r['code'] ?>"
                       <?= $sel?'checked':'' ?>>
                <div class="ro-ico" style="background:<?= $rBg3 ?>;color:<?= $rCol3 ?>">
                  <i class="fa-solid <?= htmlspecialchars($r['icone']) ?>"></i>
                </div>
                <div>
                  <div class="ro-name"><?= htmlspecialchars($r['nom']) ?></div>
                  <div class="ro-sub">
                    <?= htmlspecialchars(mb_strimwidth($r['description']??'',0,50,'…')) ?>
                  </div>
                </div>
                <div class="ro-chk"></div>
              </label>
              <?php endforeach; ?>
            </div>

            <!-- Preview permissions -->
            <div class="fl" style="margin-bottom:7px">Permissions du rôle</div>
            <div class="perms-box" id="permsBox">
              <span style="font-size:12px;color:var(--muted)">Sélectionnez un rôle…</span>
            </div>

            <!-- Mot de passe -->
            <div class="fg">
              <label class="fl" for="mdp">
                Mot de passe
                <?= $editM
                    ? '<span style="font-size:10px;font-weight:400;color:var(--muted)">(vide = inchangé)</span>'
                    : '<span>*</span>'
                ?>
              </label>
              <div class="pw-wrap">
                <i class="fa-solid fa-lock pw-ico"></i>
                <input type="password" id="mdp" name="mdp" class="fi"
                       placeholder="••••••••" <?= !$editM?'required':'' ?>>
                <button type="button" class="pw-toggle" data-t="mdp" data-i="eye1">
                  <i class="fa-regular fa-eye" id="eye1"></i>
                </button>
              </div>
            </div>
            <div class="fg">
              <label class="fl" for="mdp2">Confirmer le mot de passe</label>
              <div class="pw-wrap">
                <i class="fa-solid fa-lock-open pw-ico"></i>
                <input type="password" id="mdp2" name="mdp2" class="fi" placeholder="••••••••">
                <button type="button" class="pw-toggle" data-t="mdp2" data-i="eye2">
                  <i class="fa-regular fa-eye" id="eye2"></i>
                </button>
              </div>
              <div id="pwMatch" style="font-size:11.5px;margin-top:5px;display:none"></div>
            </div>

            <button type="submit" class="btn-submit">
              <i class="fa-solid <?= $editM?'fa-floppy-disk':'fa-user-plus' ?>"></i>
              <?= $editM ? 'Enregistrer' : 'Ajouter le membre' ?>
            </button>
            <?php if ($editM): ?>
            <a href="gestion_equipe.php" class="btn-cancel-lnk">
              <i class="fa-solid fa-xmark"></i> Annuler
            </a>
            <?php endif; ?>
          </form>
        </div>
      </div>
    </div><!-- /col droite -->
    <?php endif; ?>

  </div><!-- /eq-layout -->
</div>
</main>
</div>

<script src="https://cdnjs.cloudflare.com/ajax/libs/bootstrap/5.3.3/js/bootstrap.bundle.min.js"></script>
<script>
const permsData = <?= json_encode($permsParRole) ?>;

function pickRole(el, code) {
  document.querySelectorAll('.ro').forEach(r => r.classList.remove('sel'));
  el.classList.add('sel');
  el.querySelector('input').checked = true;
  renderPerms(code);
}

function renderPerms(code) {
  const box  = document.getElementById('permsBox');
  if (!box) return;
  const perms = permsData[code] || [];
  if (!perms.length) { box.innerHTML='<span style="font-size:12px;color:var(--muted)">Aucune permission.</span>'; return; }
  const moduleLabels = {
    utilisateurs:'Utilisateurs', transactions:'Transactions', credits:'Crédits',
    transferts:'Transferts', devises:'Devises', codes:'Codes', rapports:'Rapports',
    equipe:'Équipe', parametres:'Paramètres'
  };
  const grouped = {};
  perms.forEach(p => {
    const mod = p.module;
    if (!grouped[mod]) grouped[mod] = [];
    grouped[mod].push(p.action);
  });
  let html = '';
  for (const [mod,actions] of Object.entries(grouped)) {
    html += `<span style="font-size:10px;color:var(--muted);display:block;margin:4px 0 2px">
               ${moduleLabels[mod]||mod} :
             </span>`;
    actions.forEach(a => { html += `<span class="p-tag">${a}</span>`; });
  }
  box.innerHTML = html;
}

// Init avec rôle sélectionné
const initSelected = document.querySelector('.ro.sel input')?.value;
if (initSelected) renderPerms(initSelected);

// Toggle mots de passe
document.querySelectorAll('.pw-toggle').forEach(btn => {
  btn.addEventListener('click', () => {
    const inp = document.getElementById(btn.dataset.t);
    const ico = document.getElementById(btn.dataset.i);
    const show = inp.type==='password';
    inp.type = show ? 'text' : 'password';
    ico.className = show ? 'fa-regular fa-eye-slash' : 'fa-regular fa-eye';
  });
});

// Correspondance mots de passe
document.getElementById('mdp2')?.addEventListener('input', () => {
  const p1 = document.getElementById('mdp')?.value;
  const p2 = document.getElementById('mdp2')?.value;
  const el = document.getElementById('pwMatch');
  if (!el || !p2) return;
  el.style.display='block';
  el.textContent = p1===p2 ? '✓ Correspondent' : '✗ Ne correspondent pas';
  el.style.color  = p1===p2 ? 'var(--success)' : 'var(--danger)';
});

// Scroll vers formulaire si édition
<?php if ($editM || isset($_GET['new'])): ?>
setTimeout(() => document.querySelector('.form-panel')?.scrollIntoView({behavior:'smooth',block:'start'}), 200);
<?php endif; ?>
</script>
</body>
</html>