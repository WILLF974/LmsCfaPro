<?php
// ============================================================
// LMS CFA Pro - Configuration générale
// ============================================================

// Environnement
define('ENV', getenv('APP_ENV') ?: 'production');
define('DEBUG', ENV === 'development');

// URL de base — détection automatique ou override via variable d'environnement
if (getenv('APP_URL')) {
    define('BASE_URL', rtrim(getenv('APP_URL'), '/'));
} elseif (ENV === 'production') {
    $proto = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
    define('BASE_URL', $proto . '://' . ($_SERVER['HTTP_HOST'] ?? 'localhost'));
} else {
    define('BASE_URL', 'http://localhost:8080');
}

// Chemins physiques
define('ROOT_PATH',    dirname(__DIR__));
define('CONFIG_PATH',  ROOT_PATH . '/config');
define('INCLUDES_PATH', ROOT_PATH . '/includes');
define('UPLOADS_PATH', ROOT_PATH . '/uploads');
define('ASSETS_PATH',  ROOT_PATH . '/assets');

// URL des uploads
define('UPLOADS_URL',  BASE_URL . '/uploads');
define('ASSETS_URL',   BASE_URL . '/assets');

// Sécurité
define('CSRF_TOKEN_NAME', 'lms_csrf_token');
define('SESSION_NAME', 'LMSCFAPRO_SESSION');
define('SESSION_LIFETIME', 7200); // 2 heures
define('SECRET_KEY', getenv('APP_SECRET') ?: 'lmscfapro_prod_k3y_2026_s3cur3_@fr!');

// Upload
define('MAX_UPLOAD_SIZE', 50 * 1024 * 1024); // 50 Mo
define('ALLOWED_IMAGE_TYPES', ['image/jpeg', 'image/png', 'image/gif', 'image/webp']);
define('ALLOWED_DOC_TYPES', [
    'application/pdf',
    'application/msword',
    'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
    'application/vnd.ms-excel',
    'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
    'application/vnd.ms-powerpoint',
    'application/vnd.openxmlformats-officedocument.presentationml.presentation',
    'video/mp4', 'video/webm', 'video/ogg',
    'application/zip',
]);

// Pagination
define('ITEMS_PER_PAGE', 20);

// Gamification
define('XP_PER_LEVEL', 100);
define('XP_LESSON_COMPLETE', 10);
define('XP_QUIZ_PASS', 50);
define('XP_MODULE_COMPLETE', 100);
define('XP_FORMATION_COMPLETE', 500);

// Erreurs PHP
if (DEBUG) {
    ini_set('display_errors', 1);
    error_reporting(E_ALL);
} else {
    ini_set('display_errors', 0);
    error_reporting(0);
}

// Filet de sécurité global : toute exception non catchée est loguée et renvoie une page d'erreur
// plutôt qu'une page blanche silencieuse.
set_exception_handler(function(Throwable $e) {
    error_log('[LMS] Uncaught exception: ' . $e->getMessage() . ' in ' . $e->getFile() . ':' . $e->getLine());
    if (!headers_sent()) {
        http_response_code(500);
        echo '<!DOCTYPE html><html lang="fr"><head><meta charset="UTF-8"><title>Erreur serveur</title>'
           . '<style>body{font-family:sans-serif;background:#0f172a;color:#e2e8f0;display:flex;align-items:center;justify-content:center;min-height:100vh;margin:0}'
           . '.box{background:#1e293b;border:1px solid #334155;border-radius:12px;padding:40px;max-width:480px;text-align:center}'
           . 'h1{color:#f87171;margin-bottom:8px}p{color:#94a3b8;margin-bottom:24px}'
           . 'a{display:inline-block;background:#6366f1;color:#fff;padding:10px 24px;border-radius:8px;text-decoration:none}'
           . '</style></head><body><div class="box">'
           . '<h1>Une erreur est survenue</h1>'
           . '<p>La page n\'a pas pu se charger. Veuillez réessayer ou contacter l\'administrateur.</p>'
           . '<a href="javascript:history.back()">← Retour</a>'
           . '</div></body></html>';
    }
    exit;
});
register_shutdown_function(function() {
    $e = error_get_last();
    if ($e && in_array($e['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR], true)) {
        error_log('[LMS] Fatal error: ' . $e['message'] . ' in ' . $e['file'] . ':' . $e['line']);
        if (!headers_sent()) {
            http_response_code(500);
            echo '<!DOCTYPE html><html lang="fr"><head><meta charset="UTF-8"><title>Erreur serveur</title>'
               . '<style>body{font-family:sans-serif;background:#0f172a;color:#e2e8f0;display:flex;align-items:center;justify-content:center;min-height:100vh;margin:0}'
               . '.box{background:#1e293b;border:1px solid #334155;border-radius:12px;padding:40px;max-width:480px;text-align:center}'
               . 'h1{color:#f87171;margin-bottom:8px}p{color:#94a3b8;margin-bottom:24px}'
               . 'a{display:inline-block;background:#6366f1;color:#fff;padding:10px 24px;border-radius:8px;text-decoration:none}'
               . '</style></head><body><div class="box">'
               . '<h1>Une erreur est survenue</h1>'
               . '<p>La page n\'a pas pu se charger. Veuillez réessayer ou contacter l\'administrateur.</p>'
               . '<a href="javascript:history.back()">← Retour</a>'
               . '</div></body></html>';
        }
        exit;
    }
});

// Timezone (défaut bootstrap ; écrasé par le réglage admin après chargement de la DB)
date_default_timezone_set('Europe/Paris');

// Charset
mb_internal_encoding('UTF-8');

// Autoload des includes
require_once ROOT_PATH . '/config/database.php';
require_once ROOT_PATH . '/includes/functions.php';
require_once ROOT_PATH . '/includes/auth.php';

// Démarrage session sécurisée
if (session_status() === PHP_SESSION_NONE) {
    session_name(SESSION_NAME);
    session_set_cookie_params([
        'lifetime' => SESSION_LIFETIME,
        'path'     => '/',
        'secure'   => (ENV === 'production'),
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    session_start();
}

// Timezone depuis les paramètres admin (écrase le défaut Paris)
$_tz = getSetting('timezone', 'Indian/Reunion');
if ($_tz) {
    date_default_timezone_set($_tz);
    // Aligner la session MySQL sur le même fuseau (le serveur Hostinger tourne en Europe/Paris)
    try {
        $_tzOffset = (new DateTimeImmutable())->format('P'); // ex : '+04:00'
        getDB()->exec("SET time_zone = '" . $_tzOffset . "'");
    } catch (\Exception $_e) { /* non-fatal — n'empêche pas le démarrage */ }
    unset($_tzOffset, $_e);
}
unset($_tz);

// Regénérer le token CSRF si absent
if (empty($_SESSION[CSRF_TOKEN_NAME])) {
    $_SESSION[CSRF_TOKEN_NAME] = bin2hex(random_bytes(32));
}
