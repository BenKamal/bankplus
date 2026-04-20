<?php

/**
 * connect_db.php
 * Connexion à la base de données BankPlus via PDO
 *
 * Utilisation dans les autres fichiers :
 *   require_once __DIR__ . '/connect_db.php';
 *   // $pdo est alors disponible
 */

// ─── Paramètres de connexion ────────────────────────────────
define('DB_HOST',    'localhost');
define('DB_PORT',    '3306');
define('DB_NAME',    'bankplus');
define('DB_USER',    'root');         // ← à adapter
define('DB_PASS',    '');             // ← à adapter
define('DB_CHARSET', 'utf8mb4');

// ─── Options PDO ────────────────────────────────────────────
$options = [
    PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,   // Lève des exceptions en cas d'erreur
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,         // Retourne des tableaux associatifs
    PDO::ATTR_EMULATE_PREPARES   => false,                    // Requêtes préparées natives
    PDO::MYSQL_ATTR_INIT_COMMAND => "SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci",
];

// ─── DSN ────────────────────────────────────────────────────
$dsn = sprintf(
    'mysql:host=%s;port=%s;dbname=%s;charset=%s',
    DB_HOST, DB_PORT, DB_NAME, DB_CHARSET
);

// ─── Instanciation ──────────────────────────────────────────
try {
    $pdo = new PDO($dsn, DB_USER, DB_PASS, $options);
} catch (PDOException $e) {
    // En production : logguer l'erreur sans l'afficher
    error_log('[BankPlus] Connexion DB échouée : ' . $e->getMessage());
    http_response_code(503);
    die(json_encode([
        'success' => false,
        'message' => 'Service temporairement indisponible. Veuillez réessayer plus tard.',
    ]));
}
?>