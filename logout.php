<?php

/**
 * logout.php
 * Déconnexion sécurisée — BankPlus
 *
 * Méthodes acceptées : GET ou POST
 *
 * Comportement :
 *   - Détruit complètement la session serveur
 *   - Efface le cookie de session côté client
 *   - Répond en JSON  →  si la requête porte l'en-tête Accept: application/json
 *   - Redirige vers login.php  →  pour toute autre requête (navigateur classique)
 */

declare(strict_types=1);

// ─── Options de session sécurisées ─────────────────────────
ini_set('session.cookie_httponly', '1');
ini_set('session.cookie_samesite', 'Strict');
// ini_set('session.cookie_secure', '1'); // Décommenter en HTTPS
ini_set('session.use_strict_mode', '1');

session_start();

// ─── Journalisation (optionnel) ─────────────────────────────
// On note qui se déconnecte avant de tout effacer.
$userDeconnecte = null;
if (isset($_SESSION['auth']) && $_SESSION['auth'] === true) {
    $userDeconnecte = [
        'role'   => $_SESSION['role']   ?? 'inconnu',
        'id'     => $_SESSION['role'] === 'admin'
                        ? ($_SESSION['admin_id']  ?? null)
                        : ($_SESSION['user_id']   ?? null),
        'email'  => $_SESSION['role'] === 'admin'
                        ? ($_SESSION['admin_email'] ?? null)
                        : ($_SESSION['user_email']  ?? null),
        'ip'     => $_SESSION['ip'] ?? ($_SERVER['REMOTE_ADDR'] ?? ''),
    ];
    error_log(sprintf(
        '[BankPlus] Déconnexion — rôle:%s id:%s email:%s ip:%s',
        $userDeconnecte['role'],
        $userDeconnecte['id']    ?? '-',
        $userDeconnecte['email'] ?? '-',
        $userDeconnecte['ip']
    ));
}

// ─── Destruction complète de la session ─────────────────────

// 1. Vider toutes les variables de session
$_SESSION = [];

// 2. Supprimer le cookie de session côté client
if (ini_get('session.use_cookies')) {
    $params = session_get_cookie_params();
    setcookie(
        session_name(),
        '',
        [
            'expires'  => time() - 42000,
            'path'     => $params['path'],
            'domain'   => $params['domain'],
            'secure'   => $params['secure'],
            'httponly' => true,
            'samesite' => 'Strict',
        ]
    );
}

// 3. Détruire la session côté serveur
session_destroy();

// ─── Réponse ────────────────────────────────────────────────
$acceptJson = isset($_SERVER['HTTP_ACCEPT'])
              && str_contains($_SERVER['HTTP_ACCEPT'], 'application/json');

$viaXhr = isset($_SERVER['HTTP_X_REQUESTED_WITH'])
          && strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest';

if ($acceptJson || $viaXhr) {
    // Réponse JSON pour les appels API / AJAX
    header('Content-Type: application/json; charset=UTF-8');
    http_response_code(200);
    echo json_encode([
        'success' => true,
        'message' => 'Déconnexion réussie.',
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

// Redirection pour une navigation classique (formulaire, lien)
header('Location: login.php');
exit;
?>