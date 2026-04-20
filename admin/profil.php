<?php
/**
 * profil.php — Page profil utilisateur / administrateur BankPlus
 */
declare(strict_types=1);
ini_set('session.cookie_httponly', '1');
ini_set('session.cookie_samesite', 'Strict');
session_start();

if (empty($_SESSION['auth']) || $_SESSION['auth'] !== true) {
    header('Location: login.php'); exit;
}

$isAdmin  = ($_SESSION['role'] ?? '') === 'admin';
$basePath = $isAdmin ? '../' : '';
require_once __DIR__ . '/' . $basePath . 'config/connect_db.php';

$currentPage = 'profil';
$msg = $msgType = '';

// ── Chargement profil ─────────────────────────────────────────
if ($isAdmin) {
    $id   = (int)($_SESSION['admin_id'] ?? 0);
    $stmt = $pdo->prepare("SELECT * FROM administrateurs WHERE id=? AND deleted_at IS NULL");
    $stmt->execute([$id]);
    $profil = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];
} else {
    $id   = (int)($_SESSION['user_id'] ?? 0);
    $stmt = $pdo->prepare("
        SELECT u.*, w.numero_compte, w.solde, w.devise AS w_devise,
               w.statut AS wallet_statut, d.symbole
        FROM utilisateurs u
        LEFT JOIN wallets w ON w.user_id=u.id AND w.deleted_at IS NULL
        LEFT JOIN devises d ON d.code=w.devise
        WHERE u.id=? AND u.deleted_at IS NULL LIMIT 1
    ");
    $stmt->execute([$id]);
    $profil = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];
}

if (!$profil) { header('Location: login.php'); exit; }

// ── Traitement POST ───────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';

    if ($action === 'update_profil') {
        $errors = [];

        if ($isAdmin) {
            $nom    = trim($_POST['nom']    ?? '');
            $prenom = trim($_POST['prenom'] ?? '');
            if (!$nom || !$prenom) $errors[] = 'Nom et prénom obligatoires.';
            if (empty($errors)) {
                $pdo->prepare("UPDATE administrateurs SET nom=?,prenom=?,updated_at=NOW() WHERE id=?")
                    ->execute([$nom, $prenom, $id]);
                $_SESSION['admin_nom']    = $nom;
                $_SESSION['admin_prenom'] = $prenom;
                $msg = 'Profil mis à jour avec succès.'; $msgType = 'success';
                // Reload
                $stmt->execute([$id]);
                $profil = $stmt->fetch(PDO::FETCH_ASSOC) ?: $profil;
            }
        } else {
            $telephone = trim($_POST['telephone'] ?? '');
            $ville     = trim($_POST['ville']     ?? '');
            $adresse   = trim($_POST['adresse']   ?? '');

            if (!preg_match('/^\+?[0-9]{8,15}$/', $telephone)) $errors[] = 'Numéro de téléphone invalide.';
            if (!$ville)   $errors[] = 'Ville obligatoire.';
            if (!$adresse) $errors[] = 'Adresse obligatoire.';

            if (empty($errors)) {
                // Vérifier unicité téléphone
                $dup = $pdo->prepare("SELECT id FROM utilisateurs WHERE telephone=? AND id<>? AND deleted_at IS NULL");
                $dup->execute([$telephone, $id]);
                if ($dup->fetch()) {
                    $errors[] = 'Ce numéro de téléphone est déjà utilisé par un autre compte.';
                } else {
                    $pdo->prepare("UPDATE utilisateurs SET telephone=?,ville=?,adresse=?,updated_at=NOW() WHERE id=?")
                        ->execute([$telephone, $ville, $adresse, $id]);
                    $msg = 'Profil mis à jour avec succès.'; $msgType = 'success';
                    $profil['telephone'] = $telephone;
                    $profil['ville']     = $ville;
                    $profil['adresse']   = $adresse;
                }
            }
        }
        if (!empty($errors)) { $msg = implode(' ', $errors); $msgType = 'danger'; }
    }
}

$initiales = strtoupper(substr($profil['prenom'] ?? '',0,1) . substr($profil['nom'] ?? '',0,1)) ?: '??';

function fd(string $d): string { return $d ? date('d/m/Y', strtotime($d)) : '—'; }
function fdt(string $d): string { return $d ? date('d/m/Y H:i', strtotime($d)) : '—'; }

$statutColors = [
    'actif'      => ['var(--success)', 'Actif'],
    'en_attente' => ['var(--warning)', 'En attente'],
    'suspendu'   => ['var(--danger)',  'Suspendu'],
    'bloque'     => ['var(--danger)',  'Bloqué'],
];
[$sColor, $sLabel] = $statutColors[$profil['statut'] ?? 'actif'] ?? ['var(--muted)', '—'];

$pays_liste = ['Bénin','Togo','Sénégal','Côte d\'Ivoire','Mali','Burkina Faso','Niger',
               'Ghana','Nigeria','Cameroun','Guinée','Maroc','France','Belgique','Canada',
               'États-Unis','Royaume-Uni','Allemagne','Espagne','Italie','Autre'];
?>
<!DOCTYPE html>
<html lang="fr">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width,initial-scale=1.0">
<title>BankPlus — Mon profil</title>
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/bootstrap/5.3.3/css/bootstrap.min.css">
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.2/css/all.min.css">
<link href="https://fonts.googleapis.com/css2?family=Syne:wght@400;600;700;800&family=DM+Sans:wght@300;400;500;600&display=swap" rel="stylesheet">
<link rel="stylesheet" href="../layouts/style.css">
<style>
.page-grid{display:grid;grid-template-columns:320px 1fr;gap:22px;align-items:start}
@media(max-width:1199px){.page-grid{grid-template-columns:1fr}}

/* ── Panel générique ───────────────────────────────────────── */
.panel{background:var(--bg2);border:1px solid var(--border);
  border-radius:var(--radius-lg);overflow:hidden;margin-bottom:20px}
.panel:last-child{margin-bottom:0}
.panel-hd{display:flex;align-items:center;justify-content:space-between;
  padding:16px 20px 14px;border-bottom:1px solid var(--border)}
.panel-title{font-family:var(--font-display);font-size:15px;font-weight:700}
.panel-body{padding:20px}

/* ── Carte profil ──────────────────────────────────────────── */
.profile-card{background:linear-gradient(135deg,rgba(249,115,22,.1),rgba(249,115,22,.03));
  border:1px solid var(--border-o);border-radius:var(--radius-lg);padding:28px 24px;
  text-align:center;position:relative;overflow:hidden;margin-bottom:20px}
.profile-card::before{content:'';position:absolute;top:0;left:0;right:0;height:3px;
  background:linear-gradient(90deg,var(--orange),var(--orange-lt),transparent)}
.pf-avatar{width:90px;height:90px;border-radius:22px;margin:0 auto 16px;
  background:linear-gradient(135deg,var(--orange-dk),var(--orange));
  display:flex;align-items:center;justify-content:center;
  font-family:var(--font-display);font-size:34px;font-weight:800;color:var(--bg);
  box-shadow:0 6px 24px rgba(249,115,22,.4)}
.pf-name{font-family:var(--font-display);font-size:20px;font-weight:800;
  letter-spacing:-.01em;margin-bottom:4px}
.pf-email{font-size:13px;color:var(--muted);margin-bottom:14px}
.pf-tags{display:flex;gap:7px;justify-content:center;flex-wrap:wrap}
.pf-tag{display:inline-flex;align-items:center;gap:5px;font-size:11px;font-weight:600;
  padding:3px 10px;border-radius:100px}
.tag-orange{background:var(--orange-dim);color:var(--orange-lt);border:1px solid var(--border-o)}
.tag-green {background:var(--success-dim);color:var(--success)}
.tag-red   {background:var(--danger-dim);color:var(--danger)}
.tag-info  {background:var(--info-dim);color:var(--info)}
.tag-gray  {background:rgba(255,255,255,.06);color:var(--muted)}

/* ── Wallet mini ───────────────────────────────────────────── */
.wallet-mini{background:var(--bg3);border:1px solid var(--border);border-radius:var(--radius);
  padding:16px;margin-bottom:20px}
.wm-num{font-family:monospace;font-size:11.5px;color:var(--muted);letter-spacing:.1em;margin-bottom:6px}
.wm-solde{font-family:var(--font-display);font-size:24px;font-weight:800;
  background:linear-gradient(135deg,var(--orange-lt),var(--text));
  -webkit-background-clip:text;-webkit-text-fill-color:transparent;background-clip:text}
.wm-row{display:flex;gap:16px;margin-top:10px;flex-wrap:wrap}
.wm-item-val{font-size:14px;font-weight:700}
.wm-item-lbl{font-size:10px;text-transform:uppercase;letter-spacing:.06em;color:var(--muted)}

/* ── Infos readonly ────────────────────────────────────────── */
.info-row{display:flex;align-items:baseline;padding:10px 20px;
  border-bottom:1px solid var(--border)}
.info-row:last-child{border-bottom:none}
.info-key{font-size:11px;font-weight:700;text-transform:uppercase;letter-spacing:.06em;
  color:var(--muted);width:130px;flex-shrink:0}
.info-val{font-size:13.5px;color:var(--text);flex:1;word-break:break-word}

/* ── Formulaire ────────────────────────────────────────────── */
.form-section{margin-bottom:22px}
.fs-title{font-size:11px;font-weight:700;text-transform:uppercase;letter-spacing:.1em;
  color:var(--orange);margin-bottom:14px;display:flex;align-items:center;gap:7px}
.fg{margin-bottom:16px}
.fl{font-size:11px;font-weight:700;text-transform:uppercase;letter-spacing:.09em;
  color:var(--muted);display:block;margin-bottom:7px}
.fl span{color:var(--orange)}
.fi{width:100%;background:rgba(255,255,255,.04);border:1px solid var(--border);
  border-radius:9px;color:var(--text);font-family:var(--font-body);font-size:13.5px;
  padding:10px 13px;outline:none;transition:all var(--t)}
.fi:focus{border-color:var(--orange);background:rgba(249,115,22,.05);
  box-shadow:0 0 0 3px rgba(249,115,22,.1)}
.fi::placeholder{color:var(--muted)}
.fi:read-only{opacity:.5;cursor:default}
.fi:read-only:focus{border-color:var(--border);background:rgba(255,255,255,.04);box-shadow:none}
.fg-2{display:grid;grid-template-columns:1fr 1fr;gap:14px}
@media(max-width:640px){.fg-2{grid-template-columns:1fr}}

.btn-save{display:inline-flex;align-items:center;gap:8px;padding:11px 22px;
  background:linear-gradient(135deg,var(--orange-dk),var(--orange));color:var(--bg);
  border:none;border-radius:9px;font-family:var(--font-display);font-size:14px;font-weight:700;
  cursor:pointer;transition:all var(--t)}
.btn-save:hover{opacity:.92;transform:translateY(-1px)}
.btn-save:active{transform:translateY(0)}

/* ── Message ───────────────────────────────────────────────── */
.msg-banner{padding:12px 18px;border-radius:var(--radius);margin-bottom:20px;
  display:flex;align-items:center;gap:10px;font-size:13.5px;font-weight:500;
  border:1px solid transparent;animation:fadeIn .3s ease}
.msg-success{background:var(--success-dim);border-color:rgba(34,197,94,.25);color:var(--success)}
.msg-danger {background:var(--danger-dim);border-color:rgba(239,68,68,.25);color:var(--danger)}
@keyframes fadeIn{from{opacity:0;transform:translateY(-8px)}to{opacity:1;transform:translateY(0)}}

/* ── Activité ──────────────────────────────────────────────── */
.activity-item{display:flex;align-items:center;gap:12px;padding:10px 20px;
  border-bottom:1px solid var(--border)}
.activity-item:last-child{border-bottom:none}
.ai-ico{width:32px;height:32px;border-radius:9px;display:flex;align-items:center;
  justify-content:center;font-size:13px;flex-shrink:0}
.ai-text{flex:1;min-width:0}
.ai-title{font-size:13px;font-weight:600}
.ai-sub{font-size:11.5px;color:var(--muted);margin-top:1px}
.ai-time{font-size:11px;color:var(--muted);white-space:nowrap}
</style>
</head>
<body>
<div class="bp-layout">
<?php require_once __DIR__ . '/' . $basePath . 'layouts/sidebar.php'; ?>

<main class="bp-main">
<div class="page-body">

  <?php if ($msg): ?>
  <div class="msg-banner msg-<?= htmlspecialchars($msgType) ?>">
    <i class="fa-solid <?= $msgType==='success'?'fa-circle-check':'fa-circle-xmark' ?>"></i>
    <?= htmlspecialchars($msg) ?>
  </div>
  <?php endif; ?>

  <div class="page-grid">

    <!-- ── Colonne gauche ─────────────────────────────────── -->
    <div>

      <!-- Carte profil -->
      <div class="profile-card">
        <div class="pf-avatar"><?= $initiales ?></div>
        <div class="pf-name"><?= htmlspecialchars(($profil['prenom']??'').' '.($profil['nom']??'')) ?></div>
        <div class="pf-email"><?= htmlspecialchars($profil['email'] ?? '') ?></div>
        <div class="pf-tags">
          <?php if ($isAdmin): ?>
            <span class="pf-tag tag-orange">
              <i class="fa-solid fa-shield-halved"></i>
              <?= ucfirst($profil['role'] ?? 'Admin') ?>
            </span>
          <?php else: ?>
            <span class="pf-tag tag-orange"><?= ucfirst($profil['type_compte'] ?? '') ?></span>
            <span class="pf-tag" style="background:rgba(0,0,0,.2);color:<?= $sColor ?>;border:1px solid <?= $sColor ?>33">
              <i class="fa-solid fa-circle" style="font-size:6px"></i> <?= $sLabel ?>
            </span>
            <?php if ($profil['kyc_verifie'] ?? false): ?>
              <span class="pf-tag tag-green"><i class="fa-solid fa-shield-check"></i> KYC</span>
            <?php else: ?>
              <span class="pf-tag tag-red"><i class="fa-solid fa-shield-xmark"></i> KYC</span>
            <?php endif; ?>
          <?php endif; ?>
        </div>
      </div>

      <!-- Wallet mini (utilisateurs seulement) -->
      <?php if (!$isAdmin && !empty($profil['numero_compte'])): ?>
      <div class="wallet-mini">
        <div class="wm-num"><?= htmlspecialchars($profil['numero_compte']) ?></div>
        <div class="wm-solde">
          <?= number_format((float)($profil['solde']??0),0,',',' ') ?>
          <?= htmlspecialchars($profil['symbole']??$profil['w_devise']??'') ?>
        </div>
        <div class="wm-row">
          <div>
            <div class="wm-item-val"><?= htmlspecialchars($profil['w_devise']??'—') ?></div>
            <div class="wm-item-lbl">Devise</div>
          </div>
          <div>
            <div class="wm-item-val"><?= ucfirst($profil['wallet_statut']??'—') ?></div>
            <div class="wm-item-lbl">Statut</div>
          </div>
        </div>
      </div>
      <?php endif; ?>

      <!-- Informations non modifiables -->
      <div class="panel">
        <div class="panel-hd">
          <div class="panel-title">
            <i class="fa-solid fa-circle-info" style="color:var(--orange);margin-right:7px"></i>
            Informations
          </div>
        </div>
        <?php
        $readonlyInfos = $isAdmin ? [
            ['Rôle',          ucfirst($profil['role'] ?? '')],
            ['Statut',        ucfirst($profil['statut'] ?? '')],
            ['Membre depuis', fdt($profil['created_at'] ?? '')],
        ] : [
            ['Sexe',           $profil['sexe']==='M'?'Masculin':($profil['sexe']==='F'?'Féminin':'Autre')],
            ['Date naissance', fd($profil['date_naissance'] ?? '')],
            ['Pays',           $profil['pays'] ?? '—'],
            ['Type pièce',     ucfirst(str_replace('_',' ',$profil['type_piece'] ?? ''))],
            ['N° pièce',       $profil['numero_piece'] ?? '—'],
            ['Inscription',    fdt($profil['created_at'] ?? '')],
            ['Dernière cnx',   fdt($profil['derniere_connexion'] ?? '')],
        ];
        foreach ($readonlyInfos as [$k,$v]):
        ?>
        <div class="info-row">
          <div class="info-key"><?= $k ?></div>
          <div class="info-val"><?= htmlspecialchars($v ?: '—') ?></div>
        </div>
        <?php endforeach; ?>
      </div>

      <!-- Liens rapides -->
      <div class="panel">
        <div class="panel-hd">
          <div class="panel-title">Accès rapides</div>
        </div>
        <div style="padding:6px 0">
          <?php
          $links = $isAdmin ? [
              ['parametres.php','fa-sliders','var(--purple-dim)','var(--purple)','Paramètres','Configuration'],
              ['securite.php','fa-shield-halved','var(--warning-dim)','var(--warning)','Sécurité','Mot de passe'],
          ] : [
              ['securite.php','fa-shield-halved','var(--warning-dim)','var(--warning)','Sécurité','Changer le mot de passe'],
              ['historique.php','fa-clock-rotate-left','var(--info-dim)','var(--info)','Historique','Toutes les transactions'],
              ['virement.php','fa-paper-plane','var(--orange-dim)','var(--orange)','Virement','Envoyer des fonds'],
          ];
          foreach ($links as [$href,$ico,$bg,$col,$t,$s]):
          ?>
          <a href="<?= $href ?>" style="display:flex;align-items:center;gap:12px;
            padding:11px 18px;text-decoration:none;color:var(--text2);
            transition:background var(--t)" onmouseover="this.style.background='rgba(255,255,255,.03)'"
            onmouseout="this.style.background='transparent'">
            <div style="width:34px;height:34px;border-radius:9px;flex-shrink:0;
              background:<?= $bg ?>;color:<?= $col ?>;
              display:flex;align-items:center;justify-content:center;font-size:14px">
              <i class="fa-solid <?= $ico ?>"></i>
            </div>
            <div>
              <div style="font-size:13.5px;font-weight:600"><?= $t ?></div>
              <div style="font-size:11.5px;color:var(--muted)"><?= $s ?></div>
            </div>
            <i class="fa-solid fa-chevron-right" style="font-size:10px;color:var(--muted);margin-left:auto"></i>
          </a>
          <?php endforeach; ?>
        </div>
      </div>

    </div><!-- /col gauche -->

    <!-- ── Colonne droite ─────────────────────────────────── -->
    <div>

      <!-- Formulaire de modification -->
      <div class="panel">
        <div class="panel-hd">
          <div class="panel-title">
            <i class="fa-solid fa-pen-to-square" style="color:var(--orange);margin-right:7px"></i>
            Modifier mon profil
          </div>
        </div>
        <div class="panel-body">
          <form method="POST" id="profilForm">
            <input type="hidden" name="action" value="update_profil">

            <?php if ($isAdmin): ?>
            <!-- Admin : nom/prénom seulement -->
            <div class="form-section">
              <div class="fs-title"><i class="fa-solid fa-user"></i> Identité</div>
              <div class="fg-2">
                <div class="fg">
                  <label class="fl" for="nom">Nom <span>*</span></label>
                  <input type="text" id="nom" name="nom" class="fi"
                         value="<?= htmlspecialchars($profil['nom']??'') ?>" required>
                </div>
                <div class="fg">
                  <label class="fl" for="prenom">Prénom <span>*</span></label>
                  <input type="text" id="prenom" name="prenom" class="fi"
                         value="<?= htmlspecialchars($profil['prenom']??'') ?>" required>
                </div>
              </div>
            </div>
            <div class="fg">
              <label class="fl">Email</label>
              <input type="email" class="fi" value="<?= htmlspecialchars($profil['email']??'') ?>" readonly>
              <div style="font-size:11.5px;color:var(--muted);margin-top:5px">
                <i class="fa-solid fa-circle-info"></i>
                L'email ne peut être modifié que par un super-administrateur.
              </div>
            </div>

            <?php else: ?>
            <!-- Utilisateur : champs modifiables -->
            <div class="form-section">
              <div class="fs-title"><i class="fa-solid fa-user"></i> Identité</div>
              <div class="fg-2">
                <div class="fg">
                  <label class="fl">Nom</label>
                  <input class="fi" value="<?= htmlspecialchars($profil['nom']??'') ?>" readonly>
                </div>
                <div class="fg">
                  <label class="fl">Prénom</label>
                  <input class="fi" value="<?= htmlspecialchars($profil['prenom']??'') ?>" readonly>
                </div>
              </div>
              <div class="fg">
                <label class="fl">Email</label>
                <input class="fi" type="email" value="<?= htmlspecialchars($profil['email']??'') ?>" readonly>
              </div>
              <div class="fg">
                <label class="fl" for="telephone">Téléphone <span>*</span></label>
                <input type="tel" id="telephone" name="telephone" class="fi"
                       value="<?= htmlspecialchars($profil['telephone']??'') ?>"
                       placeholder="+229 90 00 00 00" required>
              </div>
            </div>

            <div class="form-section">
              <div class="fs-title"><i class="fa-solid fa-location-dot"></i> Adresse</div>
              <div class="fg-2">
                <div class="fg">
                  <label class="fl">Pays</label>
                  <input class="fi" value="<?= htmlspecialchars($profil['pays']??'') ?>" readonly>
                </div>
                <div class="fg">
                  <label class="fl" for="ville">Ville <span>*</span></label>
                  <input type="text" id="ville" name="ville" class="fi"
                         value="<?= htmlspecialchars($profil['ville']??'') ?>"
                         placeholder="Cotonou" required>
                </div>
              </div>
              <div class="fg">
                <label class="fl" for="adresse">Adresse complète <span>*</span></label>
                <textarea id="adresse" name="adresse" class="fi" rows="3"
                          style="resize:vertical;min-height:80px"
                          placeholder="Rue, quartier, ville…" required><?= htmlspecialchars($profil['adresse']??'') ?></textarea>
              </div>
            </div>

            <div class="form-section" style="margin-bottom:0">
              <div class="fs-title"><i class="fa-solid fa-id-card"></i> Pièce d'identité</div>
              <div class="fg-2">
                <div class="fg">
                  <label class="fl">Type de pièce</label>
                  <input class="fi" value="<?= htmlspecialchars(ucfirst(str_replace('_',' ',$profil['type_piece']??''))) ?>" readonly>
                </div>
                <div class="fg">
                  <label class="fl">Numéro</label>
                  <input class="fi" value="<?= htmlspecialchars($profil['numero_piece']??'') ?>" readonly>
                </div>
              </div>
              <div style="font-size:11.5px;color:var(--muted);display:flex;align-items:center;gap:6px;margin-top:4px">
                <i class="fa-solid fa-circle-info"></i>
                Les informations d'identité ne peuvent être modifiées que via une demande KYC.
              </div>
            </div>
            <?php endif; ?>

            <div style="border-top:1px solid var(--border);padding-top:20px;margin-top:20px">
              <button type="submit" class="btn-save">
                <i class="fa-solid fa-floppy-disk"></i> Enregistrer les modifications
              </button>
            </div>
          </form>
        </div>
      </div>

      <!-- Activité récente -->
      <div class="panel">
        <div class="panel-hd">
          <div class="panel-title">
            <i class="fa-solid fa-clock-rotate-left" style="color:var(--orange);margin-right:7px"></i>
            Activité récente
          </div>
        </div>
        <?php
        $activities = [];
        if (!$isAdmin) {
            // Dernières transactions
            $sAct = $pdo->prepare("
                SELECT t.type, t.montant, t.devise_source, t.statut, t.created_at
                FROM transactions t
                JOIN wallets w ON (w.id=t.wallet_source_id OR w.id=t.wallet_destination_id)
                WHERE w.user_id=? AND t.deleted_at IS NULL
                ORDER BY t.created_at DESC LIMIT 5
            ");
            $sAct->execute([$id]);
            $activities = $sAct->fetchAll(PDO::FETCH_ASSOC) ?: [];
        }

        $typeIco=[
            'virement'=>['fa-paper-plane','var(--info-dim)','var(--info)'],
            'credit_admin'=>['fa-arrow-down','var(--success-dim)','var(--success)'],
            'debit_admin'=>['fa-arrow-up','var(--danger-dim)','var(--danger)'],
            'depot'=>['fa-arrow-down','var(--teal-dim)','var(--teal)'],
            'retrait'=>['fa-arrow-up','var(--orange-dim)','var(--orange)'],
        ];
        if (empty($activities)): ?>
        <div style="text-align:center;padding:32px;color:var(--muted)">
          <i class="fa-regular fa-folder-open" style="font-size:28px;display:block;margin-bottom:10px;opacity:.35"></i>
          <p style="font-size:13.5px">Aucune activité récente.</p>
        </div>
        <?php else: ?>
        <?php foreach ($activities as $act):
          [$aico,$abg,$acol] = $typeIco[$act['type']] ?? ['fa-circle','rgba(255,255,255,.06)','var(--muted)'];
          $typeLabels=['virement'=>'Virement','credit_admin'=>'Crédit admin',
            'debit_admin'=>'Débit admin','depot'=>'Dépôt','retrait'=>'Retrait'];
        ?>
        <div class="activity-item">
          <div class="ai-ico" style="background:<?= $abg ?>;color:<?= $acol ?>">
            <i class="fa-solid <?= $aico ?>"></i>
          </div>
          <div class="ai-text">
            <div class="ai-title"><?= $typeLabels[$act['type']] ?? $act['type'] ?></div>
            <div class="ai-sub">
              <?= number_format((float)$act['montant'],0,',',' ') ?> <?= htmlspecialchars($act['devise_source']) ?>
              · <?php
                $stMap=['validee'=>['✓','var(--success)'],'echouee'=>['✗','var(--danger)'],
                        'en_attente'=>['⋯','var(--warning)']];
                [$stl,$stc]=$stMap[$act['statut']]??['·','var(--muted)'];
                echo "<span style='color:$stc'>$stl ".htmlspecialchars(ucfirst($act['statut']))."</span>";
              ?>
            </div>
          </div>
          <div class="ai-time"><?= date('d/m/y', strtotime($act['created_at'])) ?></div>
        </div>
        <?php endforeach; endif; ?>
      </div>

    </div><!-- /col droite -->
  </div><!-- /page-grid -->

</div>
</main>
</div>
<script src="https://cdnjs.cloudflare.com/ajax/libs/bootstrap/5.3.3/js/bootstrap.bundle.min.js"></script>
</body>
</html>