<?php
/**
 * login.php — Authentification unifiée BankPlus v2.2
 *
 * Corrections :
 *  - Session admin enrichie : admin_nom, admin_prenom, admin_email, admin_role
 *  - Session user enrichie  : user_nom, user_prenom, user_email, type_compte
 *  - Support rôles granulaires (super_admin, admin, agent, auditeur)
 *  - Protection anti-brute-force
 *  - Compatibilité AJAX + formulaire classique
 */
declare(strict_types=1);

ini_set('session.cookie_httponly', '1');
ini_set('session.cookie_samesite', 'Strict');
ini_set('session.use_strict_mode', '1');
session_start();

// ── Redirection si déjà connecté ─────────────────────────────
if (!empty($_SESSION['auth']) && $_SESSION['auth'] === true) {
    $dest = ($_SESSION['role'] ?? '') === 'admin'
        ? 'admin/dashboard.php'
        : 'dashboard_user.php';
    header('Location: ' . $dest);
    exit;
}

const MAX_TENTATIVES   = 5;
const BLOCAGE_MINUTES  = 15;
const SESSION_LIFETIME = 3600;

$erreur = '';
$succes = '';
$role   = $_GET['role'] ?? 'utilisateur';

// ════════════════════════════════════════════════════════════
//  TRAITEMENT POST
// ════════════════════════════════════════════════════════════
if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    require_once __DIR__ . '/config/connect_db.php';

    // Support JSON (AJAX) + formulaire standard
    $body = [];
    $ct   = $_SERVER['CONTENT_TYPE'] ?? '';
    if (str_contains($ct, 'application/json')) {
        $body = json_decode(file_get_contents('php://input'), true) ?? [];
    }
    if (empty($body)) $body = $_POST;

    $email      = strtolower(trim($body['email']         ?? ''));
    $motDePasse = trim($body['mot_de_passe']              ?? '');
    $role       = trim($body['role']                      ?? 'utilisateur');

    $isAjax = !empty($_SERVER['HTTP_X_REQUESTED_WITH'])
           && strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest';

    // ── Helpers ───────────────────────────────────────────────
    function repondre(bool $ok, string $msg, array $data = [], int $code = 200): void {
        http_response_code($code);
        header('Content-Type: application/json; charset=UTF-8');
        echo json_encode(['success'=>$ok,'message'=>$msg,'data'=>$data], JSON_UNESCAPED_UNICODE);
        exit;
    }

    // ── Validation basique ────────────────────────────────────
    if (!$email || !$motDePasse) {
        $erreur = 'Email et mot de passe requis.';
    } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $erreur = 'Adresse email invalide.';
    } elseif (!in_array($role, ['utilisateur', 'admin'], true)) {
        $erreur = 'Rôle invalide.';
    }

    if ($erreur) {
        if ($isAjax) repondre(false, $erreur, [], 400);
        goto AFFICHAGE;
    }

    // ════════════════════════════════════════════════════════
    //  CONNEXION ADMIN
    // ════════════════════════════════════════════════════════
    if ($role === 'admin') {

        $stmt = $pdo->prepare(
            "SELECT * FROM administrateurs
             WHERE email = :e AND deleted_at IS NULL LIMIT 1"
        );
        $stmt->execute([':e' => $email]);
        $admin = $stmt->fetch();

        if (!$admin || !password_verify($motDePasse, $admin['mot_de_passe'])) {
            $erreur = 'Email ou mot de passe incorrect.';
            if ($isAjax) repondre(false, $erreur, [], 401);
            goto AFFICHAGE;
        }

        if ($admin['statut'] !== 'actif') {
            $erreur = match($admin['statut']) {
                'inactif'  => 'Ce compte administrateur est désactivé.',
                'suspendu' => 'Ce compte est temporairement suspendu.',
                default    => 'Accès refusé.',
            };
            if ($isAjax) repondre(false, $erreur, [], 403);
            goto AFFICHAGE;
        }

        // ── Session admin ─────────────────────────────────────
        session_regenerate_id(true);
        $_SESSION['__created_at']  = time();
        $_SESSION['auth']          = true;
        $_SESSION['role']          = 'admin';

        // Identité
        $_SESSION['admin_id']      = $admin['id'];
        $_SESSION['admin_nom']     = $admin['nom'];
        $_SESSION['admin_prenom']  = $admin['prenom'];
        $_SESSION['admin_email']   = $admin['email'];

        // Rôle granulaire (super_admin / admin / agent / auditeur)
        $_SESSION['admin_role']    = $admin['role'];
        $_SESSION['admin_role_id'] = $admin['role_id'] ?? null;

        // IP pour audit
        $_SESSION['ip'] = $_SERVER['REMOTE_ADDR'] ?? '';

        // Mettre à jour dernière connexion
        $pdo->prepare("UPDATE administrateurs SET derniere_connexion=NOW() WHERE id=?")
            ->execute([$admin['id']]);

        if ($isAjax) {
            repondre(true, 'Connexion réussie', ['redirect' => 'admin/dashboard.php']);
        }
        header('Location: admin/dashboard.php');
        exit;
    }

    // ════════════════════════════════════════════════════════
    //  CONNEXION UTILISATEUR
    // ════════════════════════════════════════════════════════
    $stmt = $pdo->prepare(
        "SELECT * FROM utilisateurs
         WHERE email = :e AND deleted_at IS NULL LIMIT 1"
    );
    $stmt->execute([':e' => $email]);
    $user = $stmt->fetch();

    if (!$user) {
        // Anti-timing : vérification fictive
        password_verify($motDePasse, '$2y$12$fakehashfakehashfakehashfakehashfakehashfakehashfakeha');
        $erreur = 'Email ou mot de passe incorrect.';
        if ($isAjax) repondre(false, $erreur, [], 401);
        goto AFFICHAGE;
    }

    // Vérifier si bloqué
    if (!empty($user['bloque_jusqu_au']) && strtotime($user['bloque_jusqu_au']) > time()) {
        $minutesRestantes = (int)ceil((strtotime($user['bloque_jusqu_au']) - time()) / 60);
        $erreur = "Compte temporairement bloqué. Réessayez dans $minutesRestantes minute(s).";
        if ($isAjax) repondre(false, $erreur, [], 429);
        goto AFFICHAGE;
    }

    if (!password_verify($motDePasse, $user['mot_de_passe'])) {
        // Incrémenter les tentatives
        $tentatives = (int)$user['tentatives_echouees'] + 1;
        if ($tentatives >= MAX_TENTATIVES) {
            $pdo->prepare(
                "UPDATE utilisateurs
                 SET tentatives_echouees=?, bloque_jusqu_au=DATE_ADD(NOW(), INTERVAL ? MINUTE)
                 WHERE id=?"
            )->execute([$tentatives, BLOCAGE_MINUTES, $user['id']]);
            $erreur = 'Trop de tentatives. Compte bloqué ' . BLOCAGE_MINUTES . ' minutes.';
        } else {
            $pdo->prepare(
                "UPDATE utilisateurs SET tentatives_echouees=? WHERE id=?"
            )->execute([$tentatives, $user['id']]);
            $restant = MAX_TENTATIVES - $tentatives;
            $erreur  = "Mot de passe incorrect. $restant tentative(s) restante(s).";
        }
        if ($isAjax) repondre(false, $erreur, [], 401);
        goto AFFICHAGE;
    }

    if (!in_array($user['statut'], ['actif'], true)) {
        $erreur = match($user['statut']) {
            'en_attente' => 'Votre compte est en attente de validation.',
            'suspendu'   => 'Votre compte est suspendu. Contactez le support.',
            'bloque'     => 'Votre compte est bloqué. Contactez le support.',
            default      => 'Accès refusé.',
        };
        if ($isAjax) repondre(false, $erreur, [], 403);
        goto AFFICHAGE;
    }

    // Wallet actif
    $sw = $pdo->prepare(
        "SELECT * FROM wallets
         WHERE user_id=:uid AND statut='actif' AND deleted_at IS NULL LIMIT 1"
    );
    $sw->execute([':uid' => $user['id']]);
    $wallet = $sw->fetch();

    // ── Session utilisateur ───────────────────────────────────
    session_regenerate_id(true);
    $_SESSION['__created_at'] = time();
    $_SESSION['auth']         = true;
    $_SESSION['role']         = 'utilisateur';

    // Identité
    $_SESSION['user_id']      = $user['id'];
    $_SESSION['user_nom']     = $user['nom'];
    $_SESSION['user_prenom']  = $user['prenom'];
    $_SESSION['user_email']   = $user['email'];
    $_SESSION['type_compte']  = $user['type_compte'];
    $_SESSION['wallet_id']    = $wallet['id']          ?? null;
    $_SESSION['ip']           = $_SERVER['REMOTE_ADDR'] ?? '';

    // Réinitialiser tentatives + mettre à jour dernière connexion
    $pdo->prepare(
        "UPDATE utilisateurs
         SET tentatives_echouees=0, bloque_jusqu_au=NULL,
             derniere_connexion=NOW()
         WHERE id=?"
    )->execute([$user['id']]);

    if ($isAjax) {
        repondre(true, 'Connexion réussie', ['redirect' => 'dashboard_user.php']);
    }
    header('Location: dashboard_user.php');
    exit;
}

AFFICHAGE:
?>
<!DOCTYPE html>
<html lang="fr">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width,initial-scale=1.0">
<title>BankPlus — Connexion</title>
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/bootstrap/5.3.3/css/bootstrap.min.css">
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.2/css/all.min.css">
<link href="https://fonts.googleapis.com/css2?family=Syne:wght@400;500;600;700;800&family=DM+Sans:ital,wght@0,300;0,400;0,500;0,600;1,300&display=swap" rel="stylesheet">
<style> 
*,*::before,*::after{box-sizing:border-box;margin:0;padding:0} 

:root{ 
    /* Palette corrigée : Vert Émeraude & Cyan Ardoise */
    --bg: #0D0F14; 
    --bg2: #13161E; 
    --bg3: #1A1E29; 
    --orange: #10B981; /* Nouveau Vert Principal */
    --orange-lt:#34D399; 
    --orange-dk:#059669; 
    --teal: #06B6D4; /* Couleur complémentaire Cyan */
    --white: #FFFFFF; 
    --off: #F1F0EC; 
    --muted: rgba(255,255,255,.42); 
    --muted2: rgba(255,255,255,.22); 
    --border: rgba(255,255,255,.07); 
    --border-o: rgba(16, 185, 129, .25); 
    --rs: 12px; 
    --t: .28s cubic-bezier(.4,0,.2,1); 
} 

html,body{height:100%;font-family:'DM Sans',sans-serif;background:var(--bg);color:var(--white);overflow-x:hidden} 

/* ── Layout split ───────────────────────────────────────── */ 
.wrap{min-height:100vh;display:grid;grid-template-columns:55% 45%} 
@media(max-width:991px){.wrap{grid-template-columns:1fr}.lp{display:none!important}} 

/* ── Panneau gauche ─────────────────────────────────────── */ 
.lp{position:relative;display:flex;flex-direction:column;justify-content:space-between; padding:60px 56px;background:var(--bg2);overflow:hidden} 
.lp::before{content:'';position:absolute;inset:0; background-image:radial-gradient(circle,rgba(16, 185, 129,.06) 1px,transparent 1px); background-size:32px 32px;pointer-events:none} 
.lp::after{content:'';position:absolute;bottom:0;left:0;right:0;height:180px; background:linear-gradient(to top,var(--bg2),transparent);pointer-events:none;z-index:1} 

/* Glows animés */ 
.glow{position:absolute;border-radius:50%;filter:blur(90px);pointer-events:none} 
.g1{width:500px;height:500px;background:rgba(16, 185, 129,.1);top:-120px;left:-150px; animation:d1 10s ease-in-out infinite alternate} 
.g2{width:320px;height:320px;background:rgba(6, 182, 212, .07);bottom:80px;right:-80px; animation:d2 13s ease-in-out infinite alternate} 
.g3{width:200px;height:200px;background:rgba(16, 185, 129,.05);top:40%;left:40%; animation:d1 7s ease-in-out infinite alternate-reverse} 

@keyframes d1{to{transform:translate(50px,70px) scale(1.1)}} 
@keyframes d2{to{transform:translate(-40px,-60px) scale(1.15)}} 

/* Brand */ 
.brand{display:flex;align-items:center;gap:14px;position:relative;z-index:2} 
.brand-icon{width:46px;height:46px;border-radius:13px; background:linear-gradient(135deg,var(--orange),var(--orange-lt)); display:flex;align-items:center;justify-content:center;font-size:20px;color:var(--bg); box-shadow:0 4px 24px rgba(16, 185, 129,.4)} 
.brand-name{font-family:'Syne',sans-serif;font-size:26px;font-weight:700;letter-spacing:-.01em} 
.brand-name span{color:var(--orange)} 

/* Texte principal */ 
.lp-center{position:relative;z-index:2} 
.lp-tag{display:inline-flex;align-items:center;gap:8px;font-size:12px;font-weight:500; letter-spacing:.1em;text-transform:uppercase;color:var(--orange); background:rgba(16, 185, 129,.1);border:1px solid rgba(16, 185, 129,.2); border-radius:100px;padding:6px 14px;margin-bottom:28px} 
.lp-tag span{width:6px;height:6px;border-radius:50%;background:var(--orange); animation:pulse 2s ease-in-out infinite} 

@keyframes pulse{0%,100%{opacity:1;transform:scale(1)}50%{opacity:.5;transform:scale(.8)}} 

.lp-title{font-family:'Syne',sans-serif;font-size:clamp(36px,3.6vw,54px); font-weight:800;line-height:1.1;letter-spacing:-.03em;margin-bottom:20px} 
.lp-title .accent{color:var(--orange);font-style:italic} 
.lp-title .muted-line{color:var(--muted)} 
.lp-sub{font-size:15px;color:var(--muted);line-height:1.75;max-width:420px;margin-bottom:48px;font-weight:300} 

/* Stats */ 
.stats{display:grid;grid-template-columns:1fr 1fr;gap:12px} 
.stat-c{background:rgba(255,255,255,.03);border:1px solid var(--border); border-radius:var(--rs);padding:18px 16px;position:relative;overflow:hidden;cursor:default} 
.stat-c::before{content:'';position:absolute;top:0;left:0;right:0;height:2px; background:linear-gradient(90deg,var(--orange),transparent);opacity:0;transition:opacity var(--t)} 
.stat-c:hover::before{opacity:1} 
.stat-v{font-family:'Syne',sans-serif;font-size:28px;font-weight:700; color:var(--orange-lt);letter-spacing:-.02em} 
.stat-l{font-size:11px;font-weight:500;color:var(--muted2);text-transform:uppercase; letter-spacing:.09em;margin-top:3px} 

/* Badges */ 
.badges{display:flex;gap:10px;flex-wrap:wrap;position:relative;z-index:2} 
.badge-p{display:inline-flex;align-items:center;gap:7px;font-size:12px;font-weight:500; color:var(--muted);background:rgba(255,255,255,.04);border:1px solid var(--border); border-radius:100px;padding:7px 14px;transition:all var(--t)} 
.badge-p:hover{border-color:var(--border-o);color:var(--orange)} 
.badge-p i{color:var(--orange);font-size:10px} 

/* ── Panneau droit ──────────────────────────────────────── */ 
.rp{display:flex;flex-direction:column;justify-content:center;align-items:center; padding:48px 24px;background:var(--bg);position:relative;overflow:hidden} 
.rp::before{content:'';position:absolute;width:600px;height:600px; background:radial-gradient(circle,rgba(16, 185, 129,.04) 0%,transparent 70%); top:50%;left:50%;transform:translate(-50%,-50%);pointer-events:none} 
.mob-brand{display:none;align-items:center;gap:12px;margin-bottom:36px} 
@media(max-width:991px){.mob-brand{display:flex}}

/* Card formulaire */ 
.card-f{width:100%;max-width:440px;background:var(--bg2);border:1px solid var(--border); border-radius:22px;padding:44px 40px;position:relative;z-index:2; animation:fadeUp .5s ease both} 
@media(max-width:575px){.card-f{padding:30px 22px;border-radius:18px}} 
.card-f::before{content:'';position:absolute;top:0;left:0;right:0;height:1px; background:linear-gradient(90deg,transparent,var(--orange),transparent);opacity:.35} 
@keyframes fadeUp{from{opacity:0;transform:translateY(20px)}to{opacity:1;transform:translateY(0)}} 

/* En-tête form */ 
.f-eyebrow{font-size:11px;font-weight:600;letter-spacing:.14em;text-transform:uppercase; color:var(--orange);margin-bottom:10px} 
.f-title{font-family:'Syne',sans-serif;font-size:28px;font-weight:700; letter-spacing:-.02em;line-height:1.15;margin-bottom:7px} 
.f-desc{font-size:13.5px;color:var(--muted);line-height:1.65;margin-bottom:28px;font-weight:300} 

/* Sélecteur rôle */ 
.role-sw{display:flex;background:rgba(255,255,255,.03);border:1px solid var(--border); border-radius:11px;padding:3px;margin-bottom:26px;gap:3px} 
.role-btn{flex:1;border:none;background:transparent;color:var(--muted); font-family:'DM Sans',sans-serif;font-size:13px;font-weight:500; padding:9px 12px;border-radius:8px;cursor:pointer;transition:all var(--t); display:flex;align-items:center;justify-content:center;gap:7px} 
.role-btn:hover{color:var(--white)} 
.role-btn.active{background:var(--orange);color:var(--bg); box-shadow:0 3px 14px rgba(16, 185, 129, .35);font-weight:600} 

/* Champs */ 
.fg{margin-bottom:16px} 
.fl{font-size:11px;font-weight:600;letter-spacing:.07em;text-transform:uppercase; color:var(--muted2);margin-bottom:7px;display:block} 
.fw{position:relative} 
.fi-ico{position:absolute;left:14px;top:50%;transform:translateY(-50%); color:rgba(255,255,255,.2);font-size:14px;pointer-events:none;transition:color var(--t)} 
.fw:focus-within .fi-ico{color:var(--orange)} 
.finput{width:100%;background:rgba(255,255,255,.04);border:1px solid rgba(255,255,255,.09); border-radius:var(--rs);color:var(--white);font-family:'DM Sans',sans-serif; font-size:14px;padding:13px 14px 13px 43px;outline:none;transition:all var(--t)} 
.finput::placeholder{color:rgba(255,255,255,.18)} 
.finput:focus{border-color:var(--orange);background:rgba(16, 185, 129,.06); box-shadow:0 0 0 3px rgba(16, 185, 129,.1)} 
.tpw{position:absolute;right:13px;top:50%;transform:translateY(-50%); background:none;border:none;color:rgba(255,255,255,.22);cursor:pointer; font-size:14px;padding:4px;transition:color var(--t)} 
.tpw:hover{color:var(--orange)} 

/* Options */ 
.opts{display:flex;align-items:center;justify-content:space-between;margin-bottom:22px;flex-wrap:wrap;gap:10px} 
.rem{display:flex;align-items:center;gap:9px;cursor:pointer; font-size:13px;color:var(--muted);user-select:none} 
.rem input[type=checkbox]{display:none} 
.chk{width:17px;height:17px;border:1.5px solid rgba(255,255,255,.18); border-radius:5px;display:flex;align-items:center;justify-content:center;transition:all var(--t);flex-shrink:0} 
.rem input:checked~.chk{background:var(--orange);border-color:var(--orange)} 
.rem input:checked~.chk::after{content:'\f00c';font-family:'Font Awesome 6 Free'; font-weight:900;font-size:9px;color:var(--bg)} 
.fl-link{font-size:12.5px;color:var(--orange);text-decoration:none;font-weight:500;transition:opacity var(--t)} 
.fl-link:hover{opacity:.75} 

/* Bouton connexion */ 
.btn-lg{width:100%;background:linear-gradient(135deg,var(--orange-dk),var(--orange),var(--orange-lt)); background-size:200% 200%;color:var(--bg);border:none;border-radius:var(--rs); font-family:'Syne',sans-serif;font-size:14.5px;font-weight:700;letter-spacing:.03em; padding:14px 24px;cursor:pointer;transition:all var(--t); display:flex;align-items:center;justify-content:center;gap:10px;position:relative;overflow:hidden} 
.btn-lg:hover{transform:translateY(-1px);box-shadow:0 8px 30px rgba(16, 185, 129,.45)} 
.btn-lg:active{transform:translateY(0)} 
.spin-ico{display:none;width:17px;height:17px;border:2px solid rgba(13,15,20,.3); border-top-color:var(--bg);border-radius:50%;animation:spin .55s linear infinite} 
.btn-lg.loading .btxt{display:none} .btn-lg.loading .spin-ico{display:block} 
@keyframes spin{to{transform:rotate(360deg)}} 

/* Alertes */ 
.al{border-radius:var(--rs);padding:12px 15px;font-size:13px;font-weight:500; display:flex;align-items:flex-start;gap:10px;margin-bottom:20px; border:1px solid transparent;animation:fadeUp .35s ease both} 
.al-e{background:rgba(239,68,68,.1);border-color:rgba(239,68,68,.25);color:#FCA5A5} 
.al-s{background:rgba(16, 185, 129,.09);border-color:rgba(16, 185, 129,.2);color:#86EFAC} 
.al i{flex-shrink:0;margin-top:1px} 

/* Séparateur */ 
.sep{display:flex;align-items:center;gap:12px;margin:22px 0; color:rgba(255,255,255,.13);font-size:11px;letter-spacing:.07em;text-transform:uppercase} 
.sep::before,.sep::after{content:'';flex:1;height:1px;background:rgba(255,255,255,.06)} 

/* Liens */ 
.reg-link{text-align:center;font-size:13px;color:var(--muted);margin-top:18px} 
.reg-link a{color:var(--orange);font-weight:600;text-decoration:none} 
.reg-link a:hover{opacity:.8} 
.ff{text-align:center;font-size:11px;color:rgba(255,255,255,.16);margin-top:22px;line-height:1.9} 
.ff a{color:rgba(255,255,255,.28);text-decoration:none} 
.ff a:hover{color:var(--orange)} 

/* Stagger */ 
.ai{opacity:0;transform:translateY(14px);animation:fadeUp .46s ease forwards} 
.ai:nth-child(1){animation-delay:.04s}.ai:nth-child(2){animation-delay:.10s} .ai:nth-child(3){animation-delay:.17s}.ai:nth-child(4){animation-delay:.24s} .ai:nth-child(5){animation-delay:.31s}.ai:nth-child(6){animation-delay:.38s} .ai:nth-child(7){animation-delay:.45s}.ai:nth-child(8){animation-delay:.52s} 
</style>

</head>
<body>
<div class="wrap">

  <!-- Panneau gauche -->
  <div class="lp">
    <div class="glow g1"></div>
    <div class="glow g2"></div>
    <div class="glow g3"></div>

    <div class="brand">
      <div class="brand-icon"><i class="fa-solid fa-landmark-dome"></i></div>
      <span class="brand-name">Bank<span>Plus</span></span>
    </div>

    <div class="lp-center">
      <div class="lp-tag"><span></span> Plateforme certifiée</div>
      <h1 class="lp-title">
        Vos finances,<br>
        <span class="accent">simplifiées</span><br>
        <span class="muted-line">&amp; sécurisées.</span>
      </h1>
      <p class="lp-sub">
        Effectuez des virements, suivez vos transactions et gérez
        plusieurs devises depuis un tableau de bord unifié.
      </p>
      <div class="stats">
        <div class="stat-c"><div class="stat-v">50K+</div><div class="stat-l">Clients actifs</div></div>
        <div class="stat-c"><div class="stat-v">99.9%</div><div class="stat-l">Disponibilité</div></div>
        <div class="stat-c"><div class="stat-v">15+</div><div class="stat-l">Devises</div></div>
        <div class="stat-c"><div class="stat-v">256-bit</div><div class="stat-l">Chiffrement</div></div>
      </div>
    </div>

    <div class="badges">
      <div class="badge-p"><i class="fa-solid fa-shield-halved"></i> SSL sécurisé</div>
      <div class="badge-p"><i class="fa-solid fa-lock"></i> RGPD conforme</div>
      <div class="badge-p"><i class="fa-solid fa-certificate"></i> Certifié BCEAO</div>
    </div>
  </div>

  <!-- Panneau droit -->
  <div class="rp">

    <div class="mob-brand">
      <div class="brand-icon"><i class="fa-solid fa-landmark-dome"></i></div>
      <span class="brand-name">Bank<span style="color:var(--orange)">Plus</span></span>
    </div>

    <div class="card-f">

      <div class="ai">
        <div class="f-eyebrow">Accès sécurisé</div>
        <h2 class="f-title">Connexion à<br>votre espace</h2>
        <p class="f-desc">Identifiez-vous pour accéder à votre tableau de bord.</p>
      </div>

      <!-- Sélecteur rôle -->
      <div class="role-sw ai">
        <button type="button" class="role-btn <?= $role === 'utilisateur' ? 'active' : '' ?>"
                id="btnU" onclick="setRole('utilisateur')">
          <i class="fa-regular fa-circle-user"></i> Utilisateur
        </button>
        <button type="button" class="role-btn <?= $role === 'admin' ? 'active' : '' ?>"
                id="btnA" onclick="setRole('admin')">
          <i class="fa-solid fa-user-shield"></i> Administrateur
        </button>
      </div>

      <!-- Alertes -->
      <?php if ($erreur): ?>
      <div class="al al-e ai">
        <i class="fa-solid fa-circle-exclamation"></i>
        <span><?= htmlspecialchars($erreur) ?></span>
      </div>
      <?php endif; ?>
      <?php if ($succes): ?>
      <div class="al al-s ai">
        <i class="fa-solid fa-circle-check"></i>
        <span><?= htmlspecialchars($succes) ?></span>
      </div>
      <?php endif; ?>

      <!-- Formulaire -->
      <form method="POST" action="login.php" id="lf" novalidate>
        <input type="hidden" name="role" id="roleIn" value="<?= htmlspecialchars($role) ?>">

        <div class="fg ai">
          <label class="fl" for="email">Adresse email</label>
          <div class="fw">
            <i class="fa-regular fa-envelope fi-ico"></i>
            <input type="email" id="email" name="email" class="finput"
                   placeholder="exemple@bankplus.com" autocomplete="email"
                   value="<?= htmlspecialchars($_POST['email'] ?? $_GET['email'] ?? '') ?>"
                   required>
          </div>
        </div>

        <div class="fg ai">
          <label class="fl" for="mdp">Mot de passe</label>
          <div class="fw">
            <i class="fa-solid fa-lock fi-ico"></i>
            <input type="password" id="mdp" name="mot_de_passe" class="finput"
                   placeholder="••••••••••••" autocomplete="current-password" required>
            <button type="button" class="tpw" id="tpwBtn" aria-label="Afficher le mot de passe">
              <i class="fa-regular fa-eye" id="eyeIco"></i>
            </button>
          </div>
        </div>

        <div class="opts ai">
          <label class="rem">
            <input type="checkbox" name="se_souvenir">
            <span class="chk"></span>
            <span>Se souvenir de moi</span>
          </label>
          <a href="forget.php" class="fl-link">Mot de passe oublié ?</a>
        </div>

        <button type="submit" class="btn-lg ai" id="subBtn">
          <span class="btxt"><i class="fa-solid fa-right-to-bracket"></i>&nbsp; Se connecter</span>
          <div class="spin-ico"></div>
        </button>
      </form>

      <div class="sep ai">ou</div>
      <div class="reg-link ai">
        Pas encore de compte ? <a href="inscription.php">Ouvrir un compte</a>
      </div>
      <div class="ff">
        © <?= date('Y') ?> BankPlus. Tous droits réservés.<br>
        <a href="#">Confidentialité</a> · <a href="#">Conditions</a> · <a href="#">Support</a>
      </div>
    </div>
  </div>
</div>

<script>
// Sélecteur de rôle
function setRole(r) {
  document.getElementById('roleIn').value = r;
  document.getElementById('btnU').classList.toggle('active', r==='utilisateur');
  document.getElementById('btnA').classList.toggle('active', r==='admin');
}

// Toggle mot de passe
document.getElementById('tpwBtn').addEventListener('click', function(){
  const inp = document.getElementById('mdp');
  const ico = document.getElementById('eyeIco');
  const show = inp.type === 'text';
  inp.type = show ? 'password' : 'text';
  ico.className = show ? 'fa-regular fa-eye' : 'fa-regular fa-eye-slash';
});

// Validation + spinner
document.getElementById('lf').addEventListener('submit', function(e) {
  const em = document.getElementById('email').value.trim();
  const pw = document.getElementById('mdp').value.trim();
  if (!em || !pw) {
    e.preventDefault();
    showAlert('Veuillez remplir tous les champs.');
    return;
  }
  if (!/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(em)) {
    e.preventDefault();
    showAlert('Adresse email invalide.');
    return;
  }
  const btn = document.getElementById('subBtn');
  btn.classList.add('loading');
  btn.disabled = true;
});

function showAlert(msg) {
  document.querySelectorAll('.al-dyn').forEach(el => el.remove());
  const d = document.createElement('div');
  d.className = 'al al-e al-dyn';
  d.innerHTML = '<i class="fa-solid fa-circle-exclamation"></i><span>' + msg + '</span>';
  document.getElementById('lf').insertAdjacentElement('beforebegin', d);
  setTimeout(() => d.remove(), 5000);
}
</script>
</body>
</html>