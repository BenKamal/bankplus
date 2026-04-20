<?php
/**
 * inscription.php — Création de compte BankPlus
 * Traitement POST + affichage en un seul fichier
 */
declare(strict_types=1);
ini_set('session.cookie_httponly','1');
ini_set('session.cookie_samesite','Strict');
ini_set('session.use_strict_mode','1');
session_start();

if (isset($_SESSION['auth']) && $_SESSION['auth'] === true) {
    header('Location: ' . ($_SESSION['role']==='admin' ? 'admin/dashboard.php' : 'dashboard_user.php'));
    exit;
}

$erreur = $succes = '';
$step   = 1; // étape courante (1-3)
$fields = []; // Valeurs à repopuler

// ════════════════════════════════════════════════════════════
//  TRAITEMENT POST
// ════════════════════════════════════════════════════════════
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_once __DIR__ . '/config/connect_db.php';

    $f = fn(string $k) => trim($_POST[$k] ?? '');

    $nom            = $f('nom');
    $prenom         = $f('prenom');
    $email          = strtolower($f('email'));
    $telephone      = $f('telephone');
    $sexe           = $f('sexe');
    $date_naissance = $f('date_naissance');
    $pays           = $f('pays');
    $ville          = $f('ville');
    $adresse        = $f('adresse');
    $type_piece     = $f('type_piece');
    $numero_piece   = $f('numero_piece');
    $type_compte    = $f('type_compte');
    $devise         = $f('devise');
    $mdp            = $_POST['mot_de_passe']     ?? '';
    $mdp2           = $_POST['mot_de_passe2']    ?? '';
    $cgu            = isset($_POST['cgu']);

    $fields = compact('nom','prenom','email','telephone','sexe','date_naissance',
                      'pays','ville','adresse','type_piece','numero_piece','type_compte','devise');

    // ── Validation ──────────────────────────────────────────
    $errors = [];
    if (!$nom)            $errors[] = 'Nom requis.';
    if (!$prenom)         $errors[] = 'Prénom requis.';
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) $errors[] = 'Email invalide.';
    if (!preg_match('/^\+?[0-9]{8,15}$/', $telephone)) $errors[] = 'Téléphone invalide.';
    if (!in_array($sexe,['M','F','autre'])) $errors[] = 'Sexe invalide.';
    if (!$date_naissance || !strtotime($date_naissance)) $errors[] = 'Date de naissance invalide.';
    else {
        $age = (int)((new DateTime())->diff(new DateTime($date_naissance))->y);
        if ($age < 18) $errors[] = 'Vous devez avoir au moins 18 ans.';
    }
    if (!$pays)           $errors[] = 'Pays requis.';
    if (!$ville)          $errors[] = 'Ville requise.';
    if (!$adresse)        $errors[] = 'Adresse requise.';
    if (!$type_piece)     $errors[] = 'Type de pièce requis.';
    if (!$numero_piece)   $errors[] = 'Numéro de pièce requis.';
    if (!in_array($type_compte,['standard','premium','entreprise'])) $errors[] = 'Type de compte invalide.';
    if (!$devise)         $errors[] = 'Devise requise.';
    if (strlen($mdp) < 8) $errors[] = 'Mot de passe : 8 caractères minimum.';
    if (!preg_match('/[A-Z]/',$mdp)) $errors[] = 'Mot de passe : au moins une majuscule.';
    if (!preg_match('/[0-9]/',$mdp)) $errors[] = 'Mot de passe : au moins un chiffre.';
    if ($mdp !== $mdp2)   $errors[] = 'Les mots de passe ne correspondent pas.';
    if (!$cgu)            $errors[] = 'Vous devez accepter les conditions générales.';

    if (empty($errors)) {
        // Unicité email / téléphone
        $dup = $pdo->prepare("SELECT id FROM utilisateurs WHERE email=:e OR telephone=:t LIMIT 1");
        $dup->execute([':e'=>$email,':t'=>$telephone]);
        if ($dup->fetch()) {
            $erreur = 'Cet email ou ce numéro de téléphone est déjà utilisé.';
        } else {
            // Créer le compte via procédure stockée
            $pdo->beginTransaction();
            try {
                $hash = password_hash($mdp, PASSWORD_BCRYPT, ['cost'=>12]);

                $ins = $pdo->prepare("INSERT INTO utilisateurs
                    (nom,prenom,email,telephone,sexe,date_naissance,pays,ville,adresse,
                     type_piece,numero_piece,type_compte,devise,mot_de_passe,statut)
                    VALUES(:n,:p,:e,:t,:s,:d,:pa,:v,:a,:tp,:np,:tc,:dv,:m,'en_attente')");
                $ins->execute([':n'=>$nom,':p'=>$prenom,':e'=>$email,':t'=>$telephone,
                    ':s'=>$sexe,':d'=>$date_naissance,':pa'=>$pays,':v'=>$ville,':a'=>$adresse,
                    ':tp'=>$type_piece,':np'=>$numero_piece,':tc'=>$type_compte,':dv'=>$devise,':m'=>$hash]);
                $uid = (int)$pdo->lastInsertId();

                $num = strtoupper(substr($pays,0,2)).str_pad((string)random_int(1,999999999),9,'0',STR_PAD_LEFT).random_int(10,99);
                $pdo->prepare("INSERT INTO wallets (user_id,devise,solde,numero_compte) VALUES(:u,:d,0,:n)")
                    ->execute([':u'=>$uid,':d'=>$devise,':n'=>$num]);

                $pdo->prepare("INSERT INTO notifications(user_id,titre,message,type) VALUES(:u,:t,:m,:tp)")
                    ->execute([':u'=>$uid,
                        ':t'=>'Bienvenue sur BankPlus !',
                        ':m'=>"Bonjour $prenom, votre compte est en cours de validation. Nous vous notifierons par email.",
                        ':tp'=>'systeme']);
                $pdo->commit();
                $succes = "Compte créé avec succès ! Votre numéro de compte : <strong>$num</strong>.<br>Votre dossier est en attente de validation par notre équipe.";
                $fields = [];
            } catch (Throwable $e) {
                $pdo->rollBack();
                $erreur = 'Une erreur est survenue lors de la création du compte. Réessayez.';
                error_log('[BankPlus inscription] '.$e->getMessage());
            }
        }
    } else {
        $erreur = implode('<br>', $errors);
    }
}

// ── Devises disponibles ───────────────────────────────────────
$devisesDisp = [];
if (isset($pdo)) {
    $devisesDisp = $pdo->query("SELECT code,nom,symbole FROM devises WHERE actif=1 AND deleted_at IS NULL ORDER BY code")
        ->fetchAll(PDO::FETCH_ASSOC);
}
if (empty($devisesDisp)) {
    $devisesDisp = [
        ['code'=>'XOF','nom'=>'Franc CFA Ouest-Africain','symbole'=>'FCFA'],
        ['code'=>'EUR','nom'=>'Euro','symbole'=>'€'],
        ['code'=>'USD','nom'=>'Dollar américain','symbole'=>'$'],
    ];
}
$pays_liste = ['Bénin','Togo','Sénégal','Côte d\'Ivoire','Mali','Burkina Faso','Niger',
               'Ghana','Nigeria','Cameroun','Guinée','Maroc','France','Belgique','Canada',
               'États-Unis','Royaume-Uni','Allemagne','Espagne','Italie','Autre'];
$pieces_liste = ['carte_nationale'=>'Carte nationale d\'identité','passeport'=>'Passeport',
    'permis_conduire'=>'Permis de conduire','titre_sejour'=>'Titre de séjour','carte_consulaire'=>'Carte consulaire'];
?>
<!DOCTYPE html>
<html lang="fr">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width,initial-scale=1.0">
<title>BankPlus — Créer un compte</title>
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/bootstrap/5.3.3/css/bootstrap.min.css">
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.2/css/all.min.css">
<link href="https://fonts.googleapis.com/css2?family=Syne:wght@400;600;700;800&family=DM+Sans:wght@300;400;500;600&display=swap" rel="stylesheet">
<style> 
*,*::before,*::after{box-sizing:border-box;margin:0;padding:0} 

:root{ 
    --bg:#0D0F14;--bg2:#13161E;--bg3:#1A1E29; 
    /* Palette : Vert Émeraude */
    --orange:#10B981;
    --orange-lt:#34D399;
    --orange-dk:#059669; 
    --orange-gl:rgba(16, 185, 129, .15);
    --orange-gl2:rgba(16, 185, 129, .07); 
    --teal:#06B6D4; /* Couleur assortie Cyan */
    --green:#34D399;--red:#F87171; 
    --white:#FFFFFF;--muted:rgba(255,255,255,.42);--muted2:rgba(255,255,255,.2); 
    --border:rgba(255,255,255,.07);--border2:rgba(16, 185, 129, .25); 
    --rs:11px;--t:.26s cubic-bezier(.4,0,.2,1); 
} 

html,body{min-height:100%;font-family:'DM Sans',sans-serif;background:var(--bg);color:var(--white);overflow-x:hidden} 

/* ── Layout ────────────────────────────────────────────────── */ 
.page-wrap{min-height:100vh;display:grid;grid-template-columns:420px 1fr} 
@media(max-width:1199px){.page-wrap{grid-template-columns:1fr}} 

.lp{display:flex;flex-direction:column;justify-content:space-between; padding:52px 48px;background:var(--bg2);position:relative;overflow:hidden} 
@media(max-width:1199px){.lp{display:none}} 

.lp::before{content:'';position:absolute;inset:0; background-image:radial-gradient(circle,rgba(16, 185, 129,.05) 1px,transparent 1px); background-size:30px 30px;pointer-events:none} 

.glow{position:absolute;border-radius:50%;filter:blur(90px);pointer-events:none} 
.g1{width:400px;height:400px;background:rgba(16, 185, 129,.1);top:-100px;left:-100px;animation:d1 10s ease-in-out infinite alternate} 
.g2{width:280px;height:280px;background:rgba(6, 182, 212, .07);bottom:60px;right:-60px;animation:d2 13s ease-in-out infinite alternate} 

@keyframes d1{to{transform:translate(40px,60px) scale(1.1)}} 
@keyframes d2{to{transform:translate(-30px,-50px) scale(1.12)}} 

.brand{display:flex;align-items:center;gap:12px;position:relative;z-index:2} 
.brand-icon{width:44px;height:44px;border-radius:12px; background:linear-gradient(135deg,var(--orange),var(--orange-lt)); display:flex;align-items:center;justify-content:center;font-size:20px;color:var(--bg); box-shadow:0 4px 20px rgba(16, 185, 129, .4)} 
.brand-name{font-family:'Syne',sans-serif;font-size:24px;font-weight:700} 
.brand-name span{color:var(--orange)} 

.lp-center{position:relative;z-index:2} 
.lp-tag{display:inline-flex;align-items:center;gap:7px;font-size:11.5px;font-weight:600; letter-spacing:.1em;text-transform:uppercase;color:var(--orange); background:var(--orange-gl2);border:1px solid rgba(16, 185, 129, .18); border-radius:100px;padding:6px 14px;margin-bottom:24px} 

.lp-title{font-family:'Syne',sans-serif;font-size:clamp(32px,3vw,46px); font-weight:800;line-height:1.1;letter-spacing:-.03em;margin-bottom:18px} 
.lp-title .accent{color:var(--orange)} 
.lp-sub{font-size:15px;color:var(--muted);line-height:1.75;font-weight:300;margin-bottom:40px} 

.steps-list{display:flex;flex-direction:column;gap:12px} 
.step-item{display:flex;align-items:center;gap:12px;padding:14px 16px; background:rgba(255,255,255,.03);border:1px solid var(--border);border-radius:10px; transition:all var(--t)} 
.step-item:hover{border-color:var(--border2)} 

.step-num{width:30px;height:30px;border-radius:8px;background:var(--orange-gl); display:flex;align-items:center;justify-content:center; font-family:'Syne',sans-serif;font-size:13px;font-weight:700;color:var(--orange);flex-shrink:0} 
.step-text{font-size:13.5px;font-weight:500} 
.step-sub{font-size:11.5px;color:var(--muted);margin-top:1px} 

.lp-badges{display:flex;gap:9px;flex-wrap:wrap;position:relative;z-index:2} 
.lp-badge{display:inline-flex;align-items:center;gap:6px;font-size:11.5px;font-weight:500; color:var(--muted);background:rgba(255,255,255,.04);border:1px solid var(--border); border-radius:100px;padding:6px 12px} 
.lp-badge i{color:var(--orange);font-size:10px} 

/* ── Panneau droit ──────────────────────────────────────────── */ 
.rp{display:flex;justify-content:center;align-items:flex-start; padding:40px 24px 60px;overflow-y:auto} 
.form-box{width:100%;max-width:680px} 
.mob-brand{display:none;align-items:center;gap:12px;margin-bottom:36px} 
@media(max-width:1199px){.mob-brand{display:flex}} 

/* Stepper visuel */ 
.stepper{display:flex;align-items:center;margin-bottom:36px;gap:0} 
.step-node{display:flex;flex-direction:column;align-items:center;gap:6px;flex-shrink:0} 
.step-circle{width:38px;height:38px;border-radius:50%;border:2px solid var(--border); display:flex;align-items:center;justify-content:center;font-size:13px;font-weight:700; color:var(--muted);background:var(--bg2);transition:all var(--t);font-family:'Syne',sans-serif} 
.step-circle.active{border-color:var(--orange);color:var(--orange);background:var(--orange-gl)} 
.step-circle.done{border-color:var(--green);background:rgba(52,211,153,.1);color:var(--green)} 

.step-node-lbl{font-size:10.5px;font-weight:600;text-transform:uppercase;letter-spacing:.07em; color:var(--muted);transition:color var(--t)} 
.step-node-lbl.active{color:var(--orange)} 
.step-node-lbl.done{color:var(--green)} 

.step-line{flex:1;height:2px;background:var(--border);margin:0 8px;margin-bottom:22px; position:relative;overflow:hidden;transition:background var(--t)} 
.step-line.done{background:rgba(52,211,153,.4)} 

/* Form sections */ 
.section-card{background:var(--bg2);border:1px solid var(--border);border-radius:18px; padding:32px 36px;margin-bottom:22px;animation:fadeUp .45s ease both;position:relative} 
.section-card::before{content:'';position:absolute;top:0;left:0;right:0;height:2px; border-radius:18px 18px 0 0;background:linear-gradient(90deg,var(--orange),transparent);opacity:.4} 

.section-title{display:flex;align-items:center;gap:10px;margin-bottom:24px} 
.section-icon{width:38px;height:38px;border-radius:10px;background:var(--orange-gl); display:flex;align-items:center;justify-content:center;font-size:16px;color:var(--orange);flex-shrink:0} 

.section-title h3{font-family:'Syne',sans-serif;font-size:16px;font-weight:700} 
.section-title p{font-size:12.5px;color:var(--muted);margin-top:2px} 

@keyframes fadeUp{from{opacity:0;transform:translateY(14px)}to{opacity:1;transform:translateY(0)}} 

/* ── Form fields ────────────────────────────────────────────── */ 
.field-row{display:grid;gap:16px;margin-bottom:16px} 
.field-row.two {grid-template-columns:1fr 1fr} 
.field-row.three{grid-template-columns:1fr 1fr 1fr} 
@media(max-width:640px){.field-row.two,.field-row.three{grid-template-columns:1fr}} 

.field-group{display:flex;flex-direction:column} 
.fl{font-size:11px;font-weight:700;letter-spacing:.09em;text-transform:uppercase; color:var(--muted2);margin-bottom:7px} 
.fl-req{color:var(--orange);margin-left:2px} 

.fw{position:relative} 
.fi{position:absolute;left:14px;top:50%;transform:translateY(-50%); color:rgba(255,255,255,.2);font-size:13.5px;pointer-events:none;transition:color var(--t);z-index:2} 
.fw:focus-within .fi{color:var(--orange)} 

.finput, .fselect, .ftextarea { 
    width:100%;background:rgba(255,255,255,.04);border:1px solid rgba(255,255,255,.09); 
    border-radius:var(--rs);color:var(--white);font-family:'DM Sans',sans-serif; 
    font-size:13.5px;padding:12px 14px 12px 42px;outline:none;transition:all var(--t); 
    -webkit-appearance:none;position:relative;
} 

.finput-no-icon{padding-left:14px !important} 

.fselect{cursor:pointer} 
.fselect option{background:var(--bg2);color:var(--white)} 
.ftextarea{min-height:88px;resize:vertical;padding-left:14px} 

.finput:focus, .fselect:focus, .ftextarea:focus { 
    border-color:var(--orange);background:rgba(16, 185, 129, .05); 
    box-shadow:0 0 0 3px rgba(16, 185, 129, .1);
} 

/* ── Elements interactifs ─────────────────────────────────── */ 
.radio-group{display:flex;gap:10px} 
.radio-opt input{display:none} 
.radio-opt label{display:flex;align-items:center;gap:8px;padding:10px 16px; background:rgba(255,255,255,.04);border:1px solid rgba(255,255,255,.09); border-radius:var(--rs);cursor:pointer;font-size:13.5px;font-weight:500; transition:all var(--t)} 
.radio-opt input:checked+label{border-color:var(--orange);background:var(--orange-gl);color:var(--orange-lt)} 

.pw-strength{height:4px;border-radius:2px;background:rgba(255,255,255,.07);margin-top:8px;overflow:hidden} 
.pw-strength-fill{height:100%;width:0;border-radius:2px;transition:all var(--t)} 
.pw-hint .ok{color:var(--green)} 

.tpw{position:absolute;right:12px;top:50%;transform:translateY(-50%); background:none;border:none;color:rgba(255,255,255,.22);cursor:pointer;font-size:13.5px;transition:color var(--t)} 
.tpw:hover{color:var(--orange)} 

.cgu-wrap input:checked~.cgu-box{background:var(--orange);border-color:var(--orange)} 
.cgu-wrap input:checked~.cgu-box::after{content:'\f00c';font-family:'Font Awesome 6 Free'; font-weight:900;font-size:9px;color:var(--bg)} 
.cgu-wrap a{color:var(--orange);text-decoration:none} 

/* ── Alertes & Boutons ─────────────────────────────────────── */ 
.alert-bp{border-radius:var(--rs);padding:13px 16px;font-size:13px;font-weight:500; display:flex;align-items:flex-start;gap:10px;margin-bottom:22px; border:1px solid transparent;animation:fadeUp .3s ease both} 
.alert-e{background:rgba(248,113,113,.1);border-color:rgba(248,113,113,.25);color:#FCA5A5} 
.alert-s{background:rgba(16, 185, 129, .09);border-color:rgba(16, 185, 129, .2);color:#86EFAC} 

.btn-submit{width:100%;background:linear-gradient(135deg,var(--orange-dk),var(--orange),var(--orange-lt)); background-size:200% 200%;color:var(--bg);border:none;border-radius:var(--rs); font-family:'Syne',sans-serif;font-size:15px;font-weight:700;letter-spacing:.03em; padding:14px 24px;cursor:pointer;transition:all var(--t); display:flex;align-items:center;justify-content:center;gap:10px;position:relative} 
.btn-submit:hover{transform:translateY(-1px);box-shadow:0 8px 28px rgba(16, 185, 129, .4)} 

.form-footer-link a{color:var(--orange);font-weight:600;text-decoration:none} 
.ff a:hover{color:var(--orange)} 
/* ── CGU & Checkbox (Correction) ─────────────────────────── */
.cgu-wrap {
    display: flex;
    align-items: flex-start;
    gap: 10px;
    cursor: pointer;
    font-size: 13px;
    color: var(--muted);
    margin-top: 5px;
}
.cgu-wrap input { display: none; }
.cgu-box {
    width: 18px;
    height: 18px;
    border: 1.5px solid rgba(255,255,255,.18);
    border-radius: 5px;
    display: flex;
    align-items: center;
    justify-content: center;
    flex-shrink: 0;
    margin-top: 1px;
    transition: all var(--t);
}
.cgu-wrap input:checked ~ .cgu-box {
    background: var(--orange);
    border-color: var(--orange);
}
.cgu-wrap input:checked ~ .cgu-box::after {
    content: '\f00c';
    font-family: 'Font Awesome 6 Free';
    font-weight: 900;
    font-size: 9px;
    color: var(--bg);
}
.cgu-wrap a {
    color: var(--orange);
    font-weight: 600;
    text-decoration: none;
}
.cgu-wrap a:hover { text-decoration: underline; }

/* ── Liens sous le bouton (Correction) ───────────────────── */
.form-footer-link {
    text-align: center;
    font-size: 13px;
    color: var(--muted);
    margin-top: 20px;
}
.form-footer-link a {
    color: var(--orange);
    font-weight: 600;
    text-decoration: none;
    transition: opacity var(--t);
}
.form-footer-link a:hover {
    opacity: 0.8;
}

/* ── Petit texte de pied de page (Correction) ────────────── */
.ff {
    text-align: center;
    font-size: 11px;
    color: rgba(255,255,255,.15);
    margin-top: 24px;
    line-height: 1.9;
}
.ff a {
    color: rgba(255,255,255,.28);
    text-decoration: none;
    transition: color var(--t);
}
.ff a:hover {
    color: var(--orange);
}

/* ── Force du mot de passe (Correction) ────────────────── */
.pw-strength {
    height: 4px;
    border-radius: 2px;
    background: rgba(255, 255, 255, .07);
    margin-top: 8px;
    overflow: hidden;
}

.pw-strength-fill {
    height: 100%;
    width: 0; /* Géré par le JS généralement */
    border-radius: 2px;
    transition: all var(--t);
    background: var(--orange); /* Vert par défaut */
}

/* ── Indices sous le mot de passe (Correction) ─────────── */
.pw-hint {
    font-size: 11px;
    color: var(--muted);
    margin-top: 5px;
    display: flex;
    flex-wrap: wrap;
    gap: 10px;
}

.pw-hint span {
    display: inline-flex;
    align-items: center;
    gap: 4px;
}

.pw-hint i {
    font-size: 9px;
    transition: color var(--t);
}

/* État quand la condition est remplie */
.pw-hint .ok {
    color: var(--orange-lt); /* Vert clair */
}

.pw-hint .ok i {
    color: var(--orange-lt);
}


/* Succès */ 
.success-icon{width:80px;height:80px;border-radius:50%; background:rgba(16, 185, 129,.12);border:2px solid rgba(16, 185, 129,.3); display:flex;align-items:center;justify-content:center; font-size:36px;color:var(--orange);margin:0 auto 24px} 
</style>

</head>
<body>
<div class="page-wrap">

  <!-- ══ Panneau gauche ════════════════════════════════════════ -->
  <div class="lp">
    <div class="glow g1"></div><div class="glow g2"></div>
    <div class="brand">
      <div class="brand-icon"><i class="fa-solid fa-landmark-dome"></i></div>
      <span class="brand-name">Bank<span>Plus</span></span>
    </div>
    <div class="lp-center">
      <div class="lp-tag"><span></span> Ouverture de compte</div>
      <h2 class="lp-title">Rejoignez<br><span class="accent">50 000+</span><br>clients.</h2>
      <p class="lp-sub">Créez votre compte en quelques minutes et accédez à tous nos services financiers.</p>
      <div class="steps-list">
        <div class="step-item">
          <div class="step-num">1</div>
          <div>
            <div class="step-text">Informations personnelles</div>
            <div class="step-sub">Nom, contact, date de naissance</div>
          </div>
        </div>
        <div class="step-item">
          <div class="step-num">2</div>
          <div>
            <div class="step-text">Pièce d'identité & compte</div>
            <div class="step-sub">Vérification KYC & devise</div>
          </div>
        </div>
        <div class="step-item">
          <div class="step-num">3</div>
          <div>
            <div class="step-text">Sécurité</div>
            <div class="step-sub">Mot de passe & validation</div>
          </div>
        </div>
      </div>
    </div>
    <div class="lp-badges">
      <div class="lp-badge"><i class="fa-solid fa-shield-halved"></i> SSL sécurisé</div>
      <div class="lp-badge"><i class="fa-solid fa-lock"></i> RGPD conforme</div>
      <div class="lp-badge"><i class="fa-solid fa-certificate"></i> KYC vérifié</div>
    </div>
  </div>

  <!-- ══ Panneau droit ══════════════════════════════════════════ -->
  <div class="rp">
    <div class="form-box">

      <div class="mob-brand">
        <div class="brand-icon"><i class="fa-solid fa-landmark-dome"></i></div>
        <span class="brand-name">Bank<span style="color:var(--orange)">Plus</span></span>
      </div>

      <?php if ($succes): ?>
      <!-- ── Succès ──────────────────────────────────────── -->
      <div class="section-card success-card">
        <div class="success-icon"><i class="fa-solid fa-circle-check"></i></div>
        <h2 class="success-title">Compte créé !</h2>
        <p class="success-sub"><?= $succes ?></p>
        <a href="login.php" style="display:inline-flex;align-items:center;gap:8px;
          padding:14px 28px;background:linear-gradient(135deg,var(--orange-dk),var(--orange));
          color:var(--bg);border-radius:11px;font-family:'Syne',sans-serif;font-size:15px;font-weight:700">
          <i class="fa-solid fa-right-to-bracket"></i> Se connecter
        </a>
      </div>
      <?php else: ?>

      <!-- ── En-tête ────────────────────────────────────── -->
      <div style="margin-bottom:32px">
        <div style="font-size:11.5px;font-weight:600;letter-spacing:.12em;text-transform:uppercase;color:var(--orange);margin-bottom:8px">
          Créer un compte
        </div>
        <h2 style="font-family:'Syne',sans-serif;font-size:30px;font-weight:800;letter-spacing:-.02em;line-height:1.1;margin-bottom:8px">
          Ouvrez votre<br>espace BankPlus
        </h2>
        <p style="font-size:14px;color:var(--muted);font-weight:300">Remplissez le formulaire ci-dessous pour créer votre compte.</p>
      </div>

      <!-- Alertes -->
      <?php if ($erreur): ?>
      <div class="alert-bp alert-e">
        <i class="fa-solid fa-circle-exclamation"></i><span><?= $erreur ?></span>
      </div>
      <?php endif; ?>

      <form method="POST" action="inscription.php" id="regForm" novalidate>

        <!-- ── Section 1 : Identité ──────────────────────── -->
        <div class="section-card">
          <div class="section-title">
            <div class="section-icon"><i class="fa-solid fa-user"></i></div>
            <div>
              <h3>Identité</h3>
              <p>Vos informations personnelles</p>
            </div>
          </div>

          <div class="field-row two">
            <div class="field-group">
              <label class="fl" for="nom">Nom <span class="fl-req">*</span></label>
              <div class="fw">
                <input type="text" id="nom" name="nom" class="finput" placeholder="MARTIN"
                       value="<?= htmlspecialchars($fields['nom']??'') ?>" required>
                <i class="fa-solid fa-user fi"></i>
              </div>
            </div>
            <div class="field-group">
              <label class="fl" for="prenom">Prénom <span class="fl-req">*</span></label>
              <div class="fw">
                <input type="text" id="prenom" name="prenom" class="finput" placeholder="Alice"
                       value="<?= htmlspecialchars($fields['prenom']??'') ?>" required>
                <i class="fa-solid fa-user fi"></i>
              </div>
            </div>
          </div>

          <div class="field-row two">
            <div class="field-group">
              <label class="fl" for="email">Email <span class="fl-req">*</span></label>
              <div class="fw">
                <input type="email" id="email" name="email" class="finput" placeholder="alice@email.com"
                       value="<?= htmlspecialchars($fields['email']??'') ?>" required>
                <i class="fa-regular fa-envelope fi"></i>
              </div>
            </div>
            <div class="field-group">
              <label class="fl" for="telephone">Téléphone <span class="fl-req">*</span></label>
              <div class="fw">
                <input type="tel" id="telephone" name="telephone" class="finput" placeholder="+229 90 00 00 00"
                       value="<?= htmlspecialchars($fields['telephone']??'') ?>" required>
                <i class="fa-solid fa-phone fi"></i>
              </div>
            </div>
          </div>

          <div class="field-row two">
            <div class="field-group">
              <label class="fl">Sexe <span class="fl-req">*</span></label>
              <div class="radio-group">
                <div class="radio-opt">
                  <input type="radio" id="sexe_m" name="sexe" value="M" <?= ($fields['sexe']??'')==='M'?'checked':'' ?>>
                  <label for="sexe_m"><i class="fa-solid fa-mars"></i> Homme</label>
                </div>
                <div class="radio-opt">
                  <input type="radio" id="sexe_f" name="sexe" value="F" <?= ($fields['sexe']??'')==='F'?'checked':'' ?>>
                  <label for="sexe_f"><i class="fa-solid fa-venus"></i> Femme</label>
                </div>
                <div class="radio-opt">
                  <input type="radio" id="sexe_a" name="sexe" value="autre" <?= ($fields['sexe']??'')==='autre'?'checked':'' ?>>
                  <label for="sexe_a">Autre</label>
                </div>
              </div>
            </div>
            <div class="field-group">
              <label class="fl" for="date_naissance">Date de naissance <span class="fl-req">*</span></label>
              <div class="fw">
                <input type="date" id="date_naissance" name="date_naissance"
                       class="finput finput-no-icon" style="padding-left:14px"
                       value="<?= htmlspecialchars($fields['date_naissance']??'') ?>"
                       max="<?= date('Y-m-d', strtotime('-18 years')) ?>" required>
              </div>
            </div>
          </div>
        </div>

        <!-- ── Section 2 : Adresse ───────────────────────── -->
        <div class="section-card" style="animation-delay:.08s">
          <div class="section-title">
            <div class="section-icon"><i class="fa-solid fa-location-dot"></i></div>
            <div><h3>Adresse</h3><p>Votre localisation</p></div>
          </div>

          <div class="field-row two">
            <div class="field-group">
              <label class="fl" for="pays">Pays <span class="fl-req">*</span></label>
              <div class="fw">
                <select id="pays" name="pays" class="fselect" required>
                  <option value="">— Choisir —</option>
                  <?php foreach($pays_liste as $p): ?>
                  <option value="<?= htmlspecialchars($p) ?>" <?= ($fields['pays']??'')===$p?'selected':'' ?>>
                    <?= htmlspecialchars($p) ?>
                  </option>
                  <?php endforeach; ?>
                </select>
                <i class="fa-solid fa-globe fi"></i>
              </div>
            </div>
            <div class="field-group">
              <label class="fl" for="ville">Ville <span class="fl-req">*</span></label>
              <div class="fw">
                <input type="text" id="ville" name="ville" class="finput" placeholder="Cotonou"
                       value="<?= htmlspecialchars($fields['ville']??'') ?>" required>
                <i class="fa-solid fa-city fi"></i>
              </div>
            </div>
          </div>

          <div class="field-group" style="margin-bottom:0">
            <label class="fl" for="adresse">Adresse complète <span class="fl-req">*</span></label>
            <textarea id="adresse" name="adresse" class="ftextarea"
                      placeholder="12 Rue des Palmiers, Quartier Akpakpa…" required><?= htmlspecialchars($fields['adresse']??'') ?></textarea>
          </div>
        </div>

        <!-- ── Section 3 : Pièce & Compte ───────────────── -->
        <div class="section-card" style="animation-delay:.16s">
          <div class="section-title">
            <div class="section-icon"><i class="fa-solid fa-id-card"></i></div>
            <div><h3>Pièce d'identité & Compte</h3><p>Informations KYC et préférences</p></div>
          </div>

          <div class="field-row two">
            <div class="field-group">
              <label class="fl" for="type_piece">Type de pièce <span class="fl-req">*</span></label>
              <div class="fw">
                <select id="type_piece" name="type_piece" class="fselect" required>
                  <option value="">— Choisir —</option>
                  <?php foreach($pieces_liste as $k=>$v): ?>
                  <option value="<?= $k ?>" <?= ($fields['type_piece']??'')===$k?'selected':'' ?>><?= $v ?></option>
                  <?php endforeach; ?>
                </select>
                <i class="fa-solid fa-id-card fi"></i>
              </div>
            </div>
            <div class="field-group">
              <label class="fl" for="numero_piece">Numéro de pièce <span class="fl-req">*</span></label>
              <div class="fw">
                <input type="text" id="numero_piece" name="numero_piece" class="finput"
                       placeholder="BEN-CNI-001122" style="text-transform:uppercase"
                       value="<?= htmlspecialchars($fields['numero_piece']??'') ?>" required>
                <i class="fa-solid fa-hashtag fi"></i>
              </div>
            </div>
          </div>

          <div class="field-row two">
            <div class="field-group">
              <label class="fl" for="type_compte">Type de compte <span class="fl-req">*</span></label>
              <div class="fw">
                <select id="type_compte" name="type_compte" class="fselect" required>
                  <option value="">— Choisir —</option>
                  <option value="standard"   <?= ($fields['type_compte']??'')==='standard'?'selected':'' ?>>Standard</option>
                  <option value="premium"    <?= ($fields['type_compte']??'')==='premium'?'selected':'' ?>>Premium</option>
                  <option value="entreprise" <?= ($fields['type_compte']??'')==='entreprise'?'selected':'' ?>>Entreprise</option>
                </select>
                <i class="fa-solid fa-layer-group fi"></i>
              </div>
            </div>
            <div class="field-group">
              <label class="fl" for="devise">Devise principale <span class="fl-req">*</span></label>
              <div class="fw">
                <select id="devise" name="devise" class="fselect" required>
                  <option value="">— Choisir —</option>
                  <?php foreach($devisesDisp as $d): ?>
                  <option value="<?= $d['code'] ?>" <?= ($fields['devise']??'')===$d['code']?'selected':'' ?>>
                    <?= $d['code'] ?> — <?= htmlspecialchars($d['nom']) ?>
                  </option>
                  <?php endforeach; ?>
                </select>
                <i class="fa-solid fa-coins fi"></i>
              </div>
            </div>
          </div>
        </div>

        <!-- ── Section 4 : Sécurité ─────────────────────── -->
        <div class="section-card" style="animation-delay:.24s">
          <div class="section-title">
            <div class="section-icon"><i class="fa-solid fa-shield-halved"></i></div>
            <div><h3>Sécurité</h3><p>Créez un mot de passe robuste</p></div>
          </div>

          <div class="field-row two">
            <div class="field-group">
              <label class="fl" for="mdp">Mot de passe <span class="fl-req">*</span></label>
              <div class="fw">
                <input type="password" id="mdp" name="mot_de_passe" class="finput"
                       placeholder="••••••••••••" autocomplete="new-password" required>
                <i class="fa-solid fa-lock fi"></i>
                <button type="button" class="tpw" id="tpw1"><i class="fa-regular fa-eye" id="eye1"></i></button>
              </div>
              <div class="pw-strength"><div class="pw-strength-fill" id="pwBar"></div></div>
              <div class="pw-hint" id="pwHint">
                <span id="ph-len"><i class="fa-solid fa-circle" style="font-size:6px"></i> 8 car.</span>
                <span id="ph-maj"><i class="fa-solid fa-circle" style="font-size:6px"></i> Majuscule</span>
                <span id="ph-num"><i class="fa-solid fa-circle" style="font-size:6px"></i> Chiffre</span>
              </div>
            </div>
            <div class="field-group">
              <label class="fl" for="mdp2">Confirmer <span class="fl-req">*</span></label>
              <div class="fw">
                <input type="password" id="mdp2" name="mot_de_passe2" class="finput"
                       placeholder="••••••••••••" autocomplete="new-password" required>
                <i class="fa-solid fa-lock fi"></i>
                <button type="button" class="tpw" id="tpw2"><i class="fa-regular fa-eye" id="eye2"></i></button>
              </div>
              <div id="pwMatch" style="font-size:11.5px;margin-top:6px;display:none"></div>
            </div>
          </div>

          <label class="cgu-wrap" style="margin-top:8px">
            <input type="checkbox" name="cgu" id="cgu" required>
            <span class="cgu-box"></span>
            <span>J'accepte les <a href="cgu.php" target="_blank">conditions générales d'utilisation</a>
              et la <a href="confidentialite.php" target="_blank">politique de confidentialité</a>.</span>
          </label>
        </div>

        <button type="submit" class="btn-submit" id="subBtn" style="margin-bottom:8px">
          <span class="btxt"><i class="fa-solid fa-user-plus"></i>&nbsp; Créer mon compte</span>
          <div class="spin"></div>
        </button>

      </form>

      <div class="form-footer-link">Déjà un compte ? <a href="login.php">Se connecter</a></div>
      <div class="ff">© <?= date('Y') ?> BankPlus · <a href="#">Confidentialité</a> · <a href="#">CGU</a></div>

      <?php endif; ?>
    </div>
  </div>
</div>

<script src="https://cdnjs.cloudflare.com/ajax/libs/bootstrap/5.3.3/js/bootstrap.bundle.min.js"></script>
<script>
// Toggle password
function tpwToggle(btnId,inputId,iconId){
  document.getElementById(btnId).addEventListener('click',function(){
    const i=document.getElementById(inputId),ic=document.getElementById(iconId),v=i.type==='text';
    i.type=v?'password':'text';ic.className=v?'fa-regular fa-eye':'fa-regular fa-eye-slash';
  });
}
tpwToggle('tpw1','mdp','eye1');
tpwToggle('tpw2','mdp2','eye2');

// Force mot de passe
document.getElementById('mdp')?.addEventListener('input',function(){
  const v=this.value;
  const len=v.length>=8,maj=/[A-Z]/.test(v),num=/[0-9]/.test(v);
  const score=(len?1:0)+(maj?1:0)+(num?1:0)+(/[^A-Za-z0-9]/.test(v)?1:0);
  const bar=document.getElementById('pwBar');
  const colors=['#EF4444','#F97316','#EAB308','#22C55E'];
  bar.style.width=(score/4*100)+'%';
  bar.style.background=colors[score-1]||'transparent';
  const upd=(id,ok)=>{const el=document.getElementById(id);if(el){el.style.color=ok?'var(--green)':'var(--muted)'}};
  upd('ph-len',len);upd('ph-maj',maj);upd('ph-num',num);
  checkMatch();
});

function checkMatch(){
  const p1=document.getElementById('mdp')?.value;
  const p2=document.getElementById('mdp2')?.value;
  const el=document.getElementById('pwMatch');
  if(!el||!p2)return;
  el.style.display='block';
  if(p1===p2){el.textContent='✓ Les mots de passe correspondent';el.style.color='var(--green)'}
  else{el.textContent='✗ Les mots de passe ne correspondent pas';el.style.color='var(--red)'}
}
document.getElementById('mdp2')?.addEventListener('input',checkMatch);

// Submit spinner
document.getElementById('regForm')?.addEventListener('submit',function(){
  document.getElementById('subBtn').classList.add('loading');
  document.getElementById('subBtn').disabled=true;
});
</script>
</body>
</html>