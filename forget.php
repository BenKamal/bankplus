<?php
/**
 * forget.php — Réinitialisation du mot de passe BankPlus
 *
 * Étape 1 (GET / POST email) : Saisie de l'adresse email
 * Étape 2 (GET ?token=xxx)   : Saisie du nouveau mot de passe
 * Étape 3                    : Confirmation
 *
 * En production, remplacez l'affichage du lien par un vrai envoi d'email (PHPMailer, etc.)
 */
declare(strict_types=1);
ini_set('session.cookie_httponly','1');
ini_set('session.cookie_samesite','Strict');
session_start();

if (isset($_SESSION['auth']) && $_SESSION['auth'] === true) {
    header('Location: '.($_SESSION['role']==='admin'?'admin/dashboard.php':'dashboard_user.php')); exit;
}

$erreur  = '';
$succes  = '';
$etape   = 1; // 1 = saisie email | 2 = saisie nouveau MDP | 3 = succès

// ════════════════════════════════════════════════════════════
//  ÉTAPE 2 : Vérification du token (GET ?token=xxx)
// ════════════════════════════════════════════════════════════
$tokenGet = $_GET['token'] ?? '';
if ($tokenGet && $_SERVER['REQUEST_METHOD'] !== 'POST') {
    require_once __DIR__ . '/config/connect_db.php';
    $chk = $pdo->prepare(
        "SELECT id,nom,prenom,email FROM utilisateurs
         WHERE token_email=:t AND deleted_at IS NULL LIMIT 1"
    );
    $chk->execute([':t' => $tokenGet]);
    $userToken = $chk->fetch();
    if (!$userToken) {
        $erreur = 'Lien invalide ou expiré. Veuillez refaire la demande.';
    } else {
        $etape = 2;
    }
}

// ════════════════════════════════════════════════════════════
//  TRAITEMENT POST
// ════════════════════════════════════════════════════════════
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_once __DIR__ . '/config/connect_db.php';

    // ── Étape 1 : envoi du lien ──────────────────────────
    if (isset($_POST['email'])) {
        $email = strtolower(trim($_POST['email'] ?? ''));
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $erreur = 'Adresse email invalide.';
        } else {
            $stmt = $pdo->prepare(
                "SELECT id,nom,prenom,email FROM utilisateurs
                 WHERE email=:e AND statut='actif' AND deleted_at IS NULL LIMIT 1"
            );
            $stmt->execute([':e' => $email]);
            $user = $stmt->fetch();

            if ($user) {
                $token   = bin2hex(random_bytes(32)); // 64 chars hex
                $expires = date('Y-m-d H:i:s', strtotime('+1 hour'));

                $pdo->prepare("UPDATE utilisateurs SET token_email=:t WHERE id=:id")
                    ->execute([':t'=>$token, ':id'=>$user['id']]);

                $lien = 'https://' . ($_SERVER['HTTP_HOST'] ?? 'bankplus.com') . '/forget.php?token=' . $token;

                // ── TODO : remplacer par PHPMailer / Mailgun / etc. ──
                // mail($email, 'Réinitialisation BankPlus', "Lien : $lien");
                // ────────────────────────────────────────────────────

                // En dev : afficher le lien directement (À RETIRER en prod)
                $succes = "Lien de réinitialisation envoyé à <strong>$email</strong>.<br>
                           <small style='color:rgba(255,255,255,.35)'>
                           [DEV] <a href='?token=$token' style='color:var(--orange)'>Cliquer ici pour tester</a>
                           </small>";
            } else {
                // Même message pour éviter l'énumération d'emails
                $succes = "Si cet email correspond à un compte actif, vous recevrez un lien de réinitialisation.";
            }
        }
    }

    // ── Étape 2 : nouveau mot de passe ───────────────────
    elseif (isset($_POST['token_post'], $_POST['mot_de_passe'])) {
        $token = trim($_POST['token_post']);
        $mdp   = $_POST['mot_de_passe']  ?? '';
        $mdp2  = $_POST['mot_de_passe2'] ?? '';

        $chk = $pdo->prepare(
            "SELECT id,nom,prenom FROM utilisateurs
             WHERE token_email=:t AND deleted_at IS NULL LIMIT 1"
        );
        $chk->execute([':t' => $token]);
        $userT = $chk->fetch();

        if (!$userT) {
            $erreur = 'Lien invalide ou expiré.';
            $etape  = 1;
        } elseif (strlen($mdp) < 8) {
            $erreur = 'Le mot de passe doit contenir au moins 8 caractères.';
            $etape  = 2;
            $tokenGet = $token;
        } elseif (!preg_match('/[A-Z]/',$mdp) || !preg_match('/[0-9]/',$mdp)) {
            $erreur = 'Le mot de passe doit contenir au moins une majuscule et un chiffre.';
            $etape  = 2;
            $tokenGet = $token;
        } elseif ($mdp !== $mdp2) {
            $erreur = 'Les mots de passe ne correspondent pas.';
            $etape  = 2;
            $tokenGet = $token;
        } else {
            $hash = password_hash($mdp, PASSWORD_BCRYPT, ['cost' => 12]);
            $pdo->prepare(
                "UPDATE utilisateurs SET mot_de_passe=:m, token_email=NULL,
                 tentatives_echouees=0, bloque_jusqu_au=NULL WHERE id=:id"
            )->execute([':m'=>$hash, ':id'=>$userT['id']]);

            $etape  = 3;
            $succes = 'Mot de passe mis à jour avec succès ! Vous pouvez maintenant vous connecter.';
        }
    }
}
?>
<!DOCTYPE html>
<html lang="fr">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width,initial-scale=1.0">
<title>BankPlus — Mot de passe oublié</title>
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
    --teal:#06B6D4; /* Cyan assorti */
    --green:#34D399;--red:#F87171; 
    --white:#FFFFFF;--muted:rgba(255,255,255,.42);--muted2:rgba(255,255,255,.2); 
    --border:rgba(255,255,255,.07);--border2:rgba(16, 185, 129, .25); 
    --rs:11px;--t:.26s cubic-bezier(.4,0,.2,1); 
} 

html,body{min-height:100%;font-family:'DM Sans',sans-serif;background:var(--bg);color:var(--white)} 

.page-wrap{min-height:100vh;display:flex;align-items:center;justify-content:center; padding:40px 16px;position:relative;overflow:hidden} 
.page-wrap::before{content:'';position:absolute;inset:0; background-image:radial-gradient(circle,rgba(16, 185, 129,.04) 1px,transparent 1px); background-size:36px 36px;pointer-events:none} 

.glow{position:absolute;border-radius:50%;filter:blur(100px);pointer-events:none} 
.g1{width:500px;height:500px;background:rgba(16, 185, 129,.07);top:-150px;left:-100px;animation:d1 10s ease-in-out infinite alternate} 
.g2{width:300px;height:300px;background:rgba(6, 182, 212, .06);bottom:0;right:-80px;animation:d2 13s ease-in-out infinite alternate} 

@keyframes d1{to{transform:translate(40px,60px) scale(1.1)}} 
@keyframes d2{to{transform:translate(-30px,-50px) scale(1.12)}} 

.container-sm{width:100%;max-width:500px;position:relative;z-index:2} 

/* Brand */ 
.brand{display:flex;align-items:center;justify-content:center;gap:12px;margin-bottom:36px} 
.brand-icon{width:48px;height:48px;border-radius:13px; background:linear-gradient(135deg,var(--orange),var(--orange-lt)); display:flex;align-items:center;justify-content:center;font-size:22px;color:var(--bg); box-shadow:0 4px 24px rgba(16, 185, 129, .4)} 
.brand-name{font-family:'Syne',sans-serif;font-size:26px;font-weight:700} 
.brand-name span{color:var(--orange)} 

/* Steps pills */ 
.steps-pills{display:flex;align-items:center;justify-content:center;gap:0;margin-bottom:32px} 
.sp{display:flex;align-items:center;gap:6px;font-size:12px;font-weight:600; padding:7px 14px;border-radius:100px;border:1px solid var(--border); color:var(--muted);background:rgba(255,255,255,.03);transition:all var(--t)} 
.sp.active{background:var(--orange-gl);border-color:var(--border2);color:var(--orange-lt)} 
.sp.done {background:rgba(52,211,153,.08);border-color:rgba(52,211,153,.2);color:var(--green)} 
.sp-line{width:28px;height:1px;background:var(--border)} 
.sp-line.done{background:rgba(52,211,153,.3)} 

/* Card */ 
.card-f{background:var(--bg2);border:1px solid var(--border);border-radius:22px; padding:42px 40px;position:relative;overflow:hidden; animation:fadeUp .5s ease both} 
.card-f::before{content:'';position:absolute;top:0;left:0;right:0;height:2px; border-radius:22px 22px 0 0;background:linear-gradient(90deg,var(--orange),transparent);opacity:.45} 

@keyframes fadeUp{from{opacity:0;transform:translateY(20px)}to{opacity:1;transform:translateY(0)}} 
@media(max-width:480px){.card-f{padding:32px 24px;border-radius:18px}} 

.card-icon-wrap{width:64px;height:64px;border-radius:18px; background:var(--orange-gl2);border:1px solid rgba(16, 185, 129, .18); display:flex;align-items:center;justify-content:center; font-size:28px;color:var(--orange);margin:0 auto 24px} 
.card-eyebrow{font-size:11px;font-weight:700;letter-spacing:.14em;text-transform:uppercase; color:var(--orange);text-align:center;margin-bottom:8px} 
.card-title{font-family:'Syne',sans-serif;font-size:26px;font-weight:800; letter-spacing:-.02em;text-align:center;margin-bottom:8px} 
.card-desc{font-size:14px;color:var(--muted);text-align:center;line-height:1.65; font-weight:300;margin-bottom:30px} 

/* Fields */ 
.field-group{margin-bottom:18px} 
.fl{font-size:11px;font-weight:700;letter-spacing:.09em;text-transform:uppercase; color:var(--muted2);margin-bottom:7px;display:block} 
.fw{position:relative} 
.fi{position:absolute;left:14px;top:50%;transform:translateY(-50%); color:rgba(255,255,255,.2);font-size:14px;pointer-events:none;transition:color var(--t);z-index:2} 
.fw:focus-within .fi{color:var(--orange)} 

.finput{width:100%;background:rgba(255,255,255,.04);border:1px solid rgba(255,255,255,.09); border-radius:var(--rs);color:var(--white);font-family:'DM Sans',sans-serif; font-size:14px;padding:13px 14px 13px 44px;outline:none;transition:all var(--t);-webkit-appearance:none;position:relative} 
.finput:focus{border-color:var(--orange);background:rgba(16, 185, 129, .05); box-shadow:0 0 0 3px rgba(16, 185, 129, .1)} 

.tpw{position:absolute;right:12px;top:50%;transform:translateY(-50%); background:none;border:none;color:rgba(255,255,255,.22);cursor:pointer;font-size:14px;transition:color var(--t);z-index:2} 
.tpw:hover{color:var(--orange)} 

/* Indicateur force */ 
.pw-strength{height:4px;border-radius:2px;background:rgba(255,255,255,.07);margin-top:8px;overflow:hidden} 
.pw-fill{height:100%;width:0;border-radius:2px;transition:all var(--t);background:var(--orange)} 
.pw-hint{display:flex;gap:8px;flex-wrap:wrap;font-size:11px;color:var(--muted);margin-top:5px} 
.pw-hint span.ok{color:var(--orange-lt)} 

/* Alertes */ 
.alert-bp{border-radius:var(--rs);padding:13px 15px;font-size:13px;font-weight:500; display:flex;align-items:flex-start;gap:10px;margin-bottom:22px; border:1px solid transparent;animation:fadeUp .3s ease both} 
.alert-e{background:rgba(248,113,113,.1);border-color:rgba(248,113,113,.25);color:#FCA5A5} 
.alert-s{background:rgba(16, 185, 129, .09);border-color:rgba(16, 185, 129, .2);color:#86EFAC} 

/* Boutons */ 
.btn-main{width:100%;background:linear-gradient(135deg,var(--orange-dk),var(--orange),var(--orange-lt)); color:var(--bg);border:none;border-radius:var(--rs); font-family:'Syne',sans-serif;font-size:14.5px;font-weight:700;letter-spacing:.03em; padding:14px;cursor:pointer;transition:all var(--t); display:flex;align-items:center;justify-content:center;gap:10px} 
.btn-main:hover{transform:translateY(-1px);box-shadow:0 8px 28px rgba(16, 185, 129, .4)} 

.btn-ghost{width:100%;background:rgba(255,255,255,.04);border:1px solid var(--border); color:var(--muted);border-radius:var(--rs);font-family:'DM Sans',sans-serif; font-size:14px;font-weight:500;padding:13px;cursor:pointer;transition:all var(--t); display:flex;align-items:center;justify-content:center;gap:8px;margin-top:12px} 
.btn-ghost:hover{background:rgba(255,255,255,.08);color:var(--white)} 

.footer-link a{color:var(--orange);font-weight:600;text-decoration:none} 

/* Succès */ 
.success-ico{width:80px;height:80px;border-radius:50%; background:rgba(16, 185, 129, .1);border:2px solid rgba(16, 185, 129, .25); display:flex;align-items:center;justify-content:center; font-size:36px;color:var(--orange);margin:0 auto 22px;animation:pop .5s ease} 

/* Info box */ 
.info-box{background:rgba(6, 182, 212, .07);border:1px solid rgba(6, 182, 212, .18); border-radius:var(--rs);padding:14px 16px;margin-bottom:22px; display:flex;align-items:flex-start;gap:11px} 
.info-box i{color:var(--teal);flex-shrink:0;margin-top:2px} 
</style>

</head>
<body>
<div class="page-wrap">
  <div class="glow g1"></div><div class="glow g2"></div>

  <div class="container-sm">

    <!-- Brand -->
    <div class="brand">
      <div class="brand-icon"><i class="fa-solid fa-landmark-dome"></i></div>
      <span class="brand-name">Bank<span>Plus</span></span>
    </div>

    <!-- Steps pills -->
    <div class="steps-pills">
      <div class="sp <?= $etape>=1?($etape>1?'done':'active'):'' ?>">
        <?php if($etape>1): ?><i class="fa-solid fa-check"></i><?php else: ?><i class="fa-regular fa-envelope"></i><?php endif; ?>
        Email
      </div>
      <div class="sp-line <?= $etape>1?'done':'' ?>"></div>
      <div class="sp <?= $etape===2?'active':($etape>2?'done':'') ?>">
        <?php if($etape>2): ?><i class="fa-solid fa-check"></i><?php else: ?><i class="fa-solid fa-lock"></i><?php endif; ?>
        Nouveau MDP
      </div>
      <div class="sp-line <?= $etape>2?'done':'' ?>"></div>
      <div class="sp <?= $etape===3?'done':'' ?>">
        <i class="fa-solid fa-circle-check"></i> Confirmé
      </div>
    </div>

    <div class="card-f">

      <?php if ($etape === 3): ?>
      <!-- ══ ÉTAPE 3 : Succès ════════════════════════════ -->
      <div class="success-wrap">
        <div class="success-ico"><i class="fa-solid fa-check"></i></div>
        <div class="success-title">Mot de passe<br>mis à jour !</div>
        <p class="success-sub">Votre mot de passe a été changé avec succès.<br>Vous pouvez maintenant vous connecter avec vos nouveaux identifiants.</p>
        <a href="login.php" class="btn-main" style="text-decoration:none">
          <i class="fa-solid fa-right-to-bracket"></i> Se connecter
        </a>
      </div>

      <?php elseif ($etape === 2): ?>
      <!-- ══ ÉTAPE 2 : Nouveau mot de passe ═════════════ -->
      <div class="card-icon-wrap"><i class="fa-solid fa-lock-open"></i></div>
      <div class="card-eyebrow">Étape 2 / 2</div>
      <h2 class="card-title">Nouveau mot de passe</h2>
      <p class="card-desc">Choisissez un mot de passe robuste pour sécuriser votre compte.</p>

      <?php if ($erreur): ?>
      <div class="alert-bp alert-e"><i class="fa-solid fa-circle-exclamation"></i><span><?= htmlspecialchars($erreur) ?></span></div>
      <?php endif; ?>

      <form method="POST" action="forget.php" id="f2" novalidate>
        <input type="hidden" name="token_post" value="<?= htmlspecialchars($tokenGet) ?>">

        <div class="field-group">
          <label class="fl" for="mdp">Nouveau mot de passe</label>
          <div class="fw">
            <input type="password" id="mdp" name="mot_de_passe" class="finput"
                   placeholder="••••••••••••" autocomplete="new-password" required>
            <i class="fa-solid fa-lock fi"></i>
            <button type="button" class="tpw" id="tpw1"><i class="fa-regular fa-eye" id="eye1"></i></button>
          </div>
          <div class="pw-strength"><div class="pw-fill" id="pwBar"></div></div>
          <div class="pw-hint">
            <span id="ph-len"><i class="fa-circle" style="font-size:6px" class="fa-solid"></i> 8 car.</span>
            <span id="ph-maj"><i class="fa-circle" style="font-size:6px" class="fa-solid"></i> Majuscule</span>
            <span id="ph-num"><i class="fa-circle" style="font-size:6px" class="fa-solid"></i> Chiffre</span>
          </div>
        </div>

        <div class="field-group">
          <label class="fl" for="mdp2">Confirmer le mot de passe</label>
          <div class="fw">
            <input type="password" id="mdp2" name="mot_de_passe2" class="finput"
                   placeholder="••••••••••••" autocomplete="new-password" required>
            <i class="fa-solid fa-lock fi"></i>
            <button type="button" class="tpw" id="tpw2"><i class="fa-regular fa-eye" id="eye2"></i></button>
          </div>
          <div id="pwMatch" style="font-size:11.5px;margin-top:6px;display:none"></div>
        </div>

        <button type="submit" class="btn-main" id="subBtn">
          <span class="btxt"><i class="fa-solid fa-shield-halved"></i>&nbsp; Enregistrer</span>
          <div class="spin"></div>
        </button>
      </form>

      <?php else: ?>
      <!-- ══ ÉTAPE 1 : Saisie email ══════════════════════ -->
      <div class="card-icon-wrap"><i class="fa-solid fa-key"></i></div>
      <div class="card-eyebrow">Récupération</div>
      <h2 class="card-title">Mot de passe oublié ?</h2>
      <p class="card-desc">Saisissez l'adresse email associée à votre compte. Nous vous enverrons un lien pour réinitialiser votre mot de passe.</p>

      <?php if ($erreur): ?>
      <div class="alert-bp alert-e"><i class="fa-solid fa-circle-exclamation"></i><span><?= htmlspecialchars($erreur) ?></span></div>
      <?php endif; ?>

      <?php if ($succes): ?>
      <div class="alert-bp alert-s"><i class="fa-solid fa-circle-check"></i><span><?= $succes ?></span></div>
      <?php endif; ?>

      <div class="info-box">
        <i class="fa-solid fa-circle-info"></i>
        <p>Le lien de réinitialisation est valable <strong>1 heure</strong>. Vérifiez aussi vos spams si vous ne recevez pas l'email.</p>
      </div>

      <?php if (!$succes): ?>
      <form method="POST" action="forget.php" id="f1" novalidate>
        <div class="field-group">
          <label class="fl" for="email">Adresse email</label>
          <div class="fw">
            <input type="email" id="email" name="email" class="finput"
                   placeholder="votre@email.com" autocomplete="email"
                   value="<?= htmlspecialchars($_POST['email'] ?? '') ?>" required>
            <i class="fa-regular fa-envelope fi"></i>
          </div>
        </div>
        <button type="submit" class="btn-main" id="subBtn">
          <span class="btxt"><i class="fa-solid fa-paper-plane"></i>&nbsp; Envoyer le lien</span>
          <div class="spin"></div>
        </button>
      </form>
      <?php endif; ?>

      <div class="divider">ou</div>

      <?php endif; ?>

      <a href="login.php" class="btn-ghost">
        <i class="fa-solid fa-arrow-left"></i> Retour à la connexion
      </a>

    </div><!-- /.card-f -->

    <div class="footer-link">
      Pas de compte ? <a href="inscription.php">Créer un compte</a>
    </div>

  </div><!-- /.container-sm -->
</div>

<script src="https://cdnjs.cloudflare.com/ajax/libs/bootstrap/5.3.3/js/bootstrap.bundle.min.js"></script>
<script>
function tpwToggle(btnId,inputId,iconId){
  document.getElementById(btnId)?.addEventListener('click',function(){
    const i=document.getElementById(inputId),ic=document.getElementById(iconId),v=i.type==='text';
    i.type=v?'password':'text';ic.className=v?'fa-regular fa-eye':'fa-regular fa-eye-slash';
  });
}
tpwToggle('tpw1','mdp','eye1');
tpwToggle('tpw2','mdp2','eye2');

document.getElementById('mdp')?.addEventListener('input',function(){
  const v=this.value,len=v.length>=8,maj=/[A-Z]/.test(v),num=/[0-9]/.test(v),sp=/[^A-Za-z0-9]/.test(v);
  const score=(len?1:0)+(maj?1:0)+(num?1:0)+(sp?1:0);
  const bar=document.getElementById('pwBar');
  if(bar){bar.style.width=(score/4*100)+'%';bar.style.background=['#EF4444','#F97316','#EAB308','#22C55E'][score-1]||'transparent'}
  const upd=(id,ok)=>{const el=document.getElementById(id);if(el)el.classList.toggle('ok',ok)};
  upd('ph-len',len);upd('ph-maj',maj);upd('ph-num',num);
  checkMatch();
});

function checkMatch(){
  const p1=document.getElementById('mdp')?.value,p2=document.getElementById('mdp2')?.value;
  const el=document.getElementById('pwMatch');if(!el||!p2)return;
  el.style.display='block';
  if(p1===p2){el.textContent='✓ Correspondent';el.style.color='var(--green)'}
  else{el.textContent='✗ Ne correspondent pas';el.style.color='var(--red)'}
}
document.getElementById('mdp2')?.addEventListener('input',checkMatch);

// Spinner au submit
['f1','f2'].forEach(id=>{
  document.getElementById(id)?.addEventListener('submit',function(e){
    const em=document.getElementById('email');
    if(em&&!em.value.trim()){e.preventDefault();return}
    document.getElementById('subBtn')?.classList.add('loading');
    document.getElementById('subBtn')?.setAttribute('disabled','');
  });
});
</script>
</body>
</html>