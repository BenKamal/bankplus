<?php

/**
 * login.php
 * Authentification des utilisateurs et des administrateurs — BankPlus
 *
 * Méthode attendue : POST
 * Corps JSON       : { "email": "...", "mot_de_passe": "...", "role": "utilisateur|admin" }
 *
 * Réponse JSON :
 *   { "success": true,  "message": "...", "data": { ...infos profil... } }
 *   { "success": false, "message": "..." }
 */

declare(strict_types=1);

// ─── En-têtes ───────────────────────────────────────────────
header('Content-Type: application/json; charset=UTF-8');
header('X-Content-Type-Options: nosniff');

// ─── Session sécurisée ──────────────────────────────────────
ini_set('session.cookie_httponly', '1');
ini_set('session.cookie_samesite', 'Strict');
// ini_set('session.cookie_secure', '1'); // Décommenter en HTTPS
ini_set('session.use_strict_mode', '1');
session_start();

// ─── Connexion BD ───────────────────────────────────────────
require_once __DIR__ . '/connect_db.php';

// ─── Constantes de sécurité ─────────────────────────────────
const MAX_TENTATIVES   = 5;       // Tentatives avant blocage
const BLOCAGE_MINUTES  = 15;      // Durée du blocage en minutes
const SESSION_LIFETIME = 3600;    // Durée de session : 1 heure (secondes)

// ─── Méthode HTTP ───────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['success' => false, 'message' => 'Méthode non autorisée.']);
    exit;
}

// ─── Lecture du corps JSON ──────────────────────────────────
$body = json_decode(file_get_contents('php://input'), true);

// Fallback formulaire HTML classique
if (empty($body)) {
    $body = $_POST;
}

$email       = trim($body['email']       ?? '');
$motDePasse  = trim($body['mot_de_passe'] ?? '');
$role        = trim($body['role']         ?? 'utilisateur'); // 'utilisateur' ou 'admin'

// ─── Validation basique ─────────────────────────────────────
if (empty($email) || empty($motDePasse)) {
    http_response_code(400);
    echo json_encode(['success' => false, 'message' => 'Email et mot de passe requis.']);
    exit;
}

if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
    http_response_code(400);
    echo json_encode(['success' => false, 'message' => 'Adresse email invalide.']);
    exit;
}

if (!in_array($role, ['utilisateur', 'admin'], true)) {
    http_response_code(400);
    echo json_encode(['success' => false, 'message' => 'Rôle invalide.']);
    exit;
}

// ─── Fonctions helpers ──────────────────────────────────────

/**
 * Renvoie une réponse JSON et termine le script.
 */
function repondre(bool $succes, string $message, array $data = [], int $code = 200): void
{
    http_response_code($code);
    echo json_encode([
        'success' => $succes,
        'message' => $message,
        'data'    => $data,
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

/**
 * Régénère l'ID de session pour prévenir la fixation de session.
 */
function regenererSession(): void
{
    session_regenerate_id(true);
    $_SESSION['__created_at'] = time();
}

/**
 * Vérifie si la session a expiré, et la détruit si besoin.
 */
function verifierExpirationSession(): void
{
    if (isset($_SESSION['__created_at'])
        && (time() - $_SESSION['__created_at']) > SESSION_LIFETIME
    ) {
        session_unset();
        session_destroy();
        session_start();
    }
}

verifierExpirationSession();

// ────────────────────────────────────────────────────────────
//  AUTHENTIFICATION ADMINISTRATEUR
// ────────────────────────────────────────────────────────────
if ($role === 'admin') {

    $stmt = $pdo->prepare(
        "SELECT id, nom, prenom, email, mot_de_passe, role, statut
         FROM administrateurs
         WHERE email = :email
         LIMIT 1"
    );
    $stmt->execute([':email' => $email]);
    $admin = $stmt->fetch();

    // Hachage fictif pour éviter les attaques timing même si l'email est inconnu
    if (!$admin) {
        password_verify($motDePasse, '$2y$12$invalide_hash_bidon_pour_timing');
        repondre(false, 'Identifiants incorrects.', [], 401);
    }

    if ($admin['statut'] !== 'actif') {
        repondre(false, 'Ce compte administrateur est désactivé.', [], 403);
    }

    if (!password_verify($motDePasse, $admin['mot_de_passe'])) {
        repondre(false, 'Identifiants incorrects.', [], 401);
    }

    // Mettre à jour le hash si l'algorithme a évolué
    if (password_needs_rehash($admin['mot_de_passe'], PASSWORD_BCRYPT, ['cost' => 12])) {
        $nouveauHash = password_hash($motDePasse, PASSWORD_BCRYPT, ['cost' => 12]);
        $pdo->prepare("UPDATE administrateurs SET mot_de_passe = ? WHERE id = ?")
            ->execute([$nouveauHash, $admin['id']]);
    }

    // Créer la session administrateur
    regenererSession();
    $_SESSION['auth']         = true;
    $_SESSION['role']         = 'admin';
    $_SESSION['admin_id']     = $admin['id'];
    $_SESSION['admin_nom']    = $admin['nom'];
    $_SESSION['admin_prenom'] = $admin['prenom'];
    $_SESSION['admin_email']  = $admin['email'];
    $_SESSION['admin_role']   = $admin['role'];
    $_SESSION['ip']           = $_SERVER['REMOTE_ADDR'] ?? '';

    repondre(true, 'Connexion administrateur réussie.', [
        'id'     => $admin['id'],
        'nom'    => $admin['nom'],
        'prenom' => $admin['prenom'],
        'email'  => $admin['email'],
        'role'   => $admin['role'],
    ]);
}

// ────────────────────────────────────────────────────────────
//  AUTHENTIFICATION UTILISATEUR
// ────────────────────────────────────────────────────────────

$stmt = $pdo->prepare(
    "SELECT id, nom, prenom, email, telephone, sexe, pays, ville,
            type_compte, devise, mot_de_passe, statut,
            tentatives_echouees, bloque_jusqu_au, email_verifie, kyc_verifie
     FROM utilisateurs
     WHERE email = :email
     LIMIT 1"
);
$stmt->execute([':email' => $email]);
$user = $stmt->fetch();

// Email introuvable — hachage fictif anti-timing
if (!$user) {
    password_verify($motDePasse, '$2y$12$invalide_hash_bidon_pour_timing');
    repondre(false, 'Identifiants incorrects.', [], 401);
}

// ── Vérification du blocage temporaire ──────────────────────
if ($user['bloque_jusqu_au'] !== null) {
    $blocageExpire = strtotime($user['bloque_jusqu_au']);
    if ($blocageExpire > time()) {
        $restant = ceil(($blocageExpire - time()) / 60);
        repondre(false,
            "Compte temporairement bloqué. Réessayez dans {$restant} minute(s).",
            [], 429
        );
    }
    // Blocage expiré : réinitialiser les compteurs
    $pdo->prepare(
        "UPDATE utilisateurs
         SET tentatives_echouees = 0, bloque_jusqu_au = NULL
         WHERE id = ?"
    )->execute([$user['id']]);
    $user['tentatives_echouees'] = 0;
}

// ── Vérification du mot de passe ────────────────────────────
if (!password_verify($motDePasse, $user['mot_de_passe'])) {

    $tentatives = (int)$user['tentatives_echouees'] + 1;

    if ($tentatives >= MAX_TENTATIVES) {
        // Bloquer le compte pendant BLOCAGE_MINUTES minutes
        $blocageJusquaA = date('Y-m-d H:i:s', strtotime('+' . BLOCAGE_MINUTES . ' minutes'));
        $pdo->prepare(
            "UPDATE utilisateurs
             SET tentatives_echouees = ?, bloque_jusqu_au = ?
             WHERE id = ?"
        )->execute([$tentatives, $blocageJusquaA, $user['id']]);

        repondre(false,
            "Trop de tentatives. Compte bloqué pendant " . BLOCAGE_MINUTES . " minutes.",
            [], 429
        );
    }

    // Incrémenter le compteur de tentatives
    $pdo->prepare(
        "UPDATE utilisateurs SET tentatives_echouees = ? WHERE id = ?"
    )->execute([$tentatives, $user['id']]);

    $restantes = MAX_TENTATIVES - $tentatives;
    repondre(false,
        "Identifiants incorrects. Il vous reste {$restantes} tentative(s).",
        [], 401
    );
}

// ── Mot de passe correct : vérifications du compte ──────────

if ($user['statut'] === 'en_attente') {
    repondre(false, 'Votre compte est en attente de validation. Vérifiez votre email.', [], 403);
}
if ($user['statut'] === 'suspendu') {
    repondre(false, 'Votre compte a été suspendu. Contactez le support.', [], 403);
}
if ($user['statut'] === 'bloque') {
    repondre(false, 'Votre compte est bloqué. Contactez le support.', [], 403);
}

// ── Réinitialiser les tentatives, enregistrer la connexion ──
$pdo->prepare(
    "UPDATE utilisateurs
     SET tentatives_echouees = 0,
         bloque_jusqu_au     = NULL,
         derniere_connexion  = NOW()
     WHERE id = ?"
)->execute([$user['id']]);

// ── Mettre à jour le hash si nécessaire ─────────────────────
if (password_needs_rehash($user['mot_de_passe'], PASSWORD_BCRYPT, ['cost' => 12])) {
    $nouveauHash = password_hash($motDePasse, PASSWORD_BCRYPT, ['cost' => 12]);
    $pdo->prepare("UPDATE utilisateurs SET mot_de_passe = ? WHERE id = ?")
        ->execute([$nouveauHash, $user['id']]);
}

// ── Récupérer le wallet principal ────────────────────────────
$stmtW = $pdo->prepare(
    "SELECT id, numero_compte, devise, solde,
            (solde - solde_bloque) AS solde_disponible, statut
     FROM wallets
     WHERE user_id = :uid AND statut = 'actif'
     LIMIT 1"
);
$stmtW->execute([':uid' => $user['id']]);
$wallet = $stmtW->fetch();

// ── Créer la session utilisateur ────────────────────────────
regenererSession();
$_SESSION['auth']         = true;
$_SESSION['role']         = 'utilisateur';
$_SESSION['user_id']      = $user['id'];
$_SESSION['user_nom']     = $user['nom'];
$_SESSION['user_prenom']  = $user['prenom'];
$_SESSION['user_email']   = $user['email'];
$_SESSION['type_compte']  = $user['type_compte'];
$_SESSION['devise']       = $user['devise'];
$_SESSION['wallet_id']    = $wallet['id']            ?? null;
$_SESSION['ip']           = $_SERVER['REMOTE_ADDR']  ?? '';

repondre(true, 'Connexion réussie.', [
    'id'           => $user['id'],
    'nom'          => $user['nom'],
    'prenom'       => $user['prenom'],
    'email'        => $user['email'],
    'telephone'    => $user['telephone'],
    'pays'         => $user['pays'],
    'ville'        => $user['ville'],
    'type_compte'  => $user['type_compte'],
    'devise'       => $user['devise'],
    'kyc_verifie'  => (bool)$user['kyc_verifie'],
    'wallet'       => $wallet ?: null,
]);
?>