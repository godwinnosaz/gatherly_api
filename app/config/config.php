<?php

$localConfig = __DIR__ . '/local.php';
if (file_exists($localConfig)) {
    require_once $localConfig;
}

// Authoritative application timezone
date_default_timezone_set('Africa/Lagos');

$env = function ($key, $default = null) {
    $value = getenv($key);
    if ($value !== false && $value !== '') {
        return $value;
    }
    if (isset($_ENV[$key]) && $_ENV[$key] !== '') {
        return $_ENV[$key];
    }
    if (isset($_SERVER[$key]) && $_SERVER[$key] !== '') {
        return $_SERVER[$key];
    }
    return $default;
};

$appEnv = $env('APP_ENV', 'production');
$isLocal = $appEnv === 'local';

define('APP_ENV', $appEnv);
define('FRONTEND_URL', $env('FRONTEND_URL', $isLocal ? 'http://localhost:3000' : ''));
define('INVITE_EXPIRY_DAYS', (int) $env('INVITE_EXPIRY_DAYS', 14));
define('DB_HOST', $env('DB_HOST', $isLocal ? 'localhost' : ''));
define('DB_USER', $env('DB_USER', $isLocal ? 'root' : ''));
define('DB_PASS', $env('DB_PASS', $isLocal ? '' : ''));
define('DB_NAME', $env('DB_NAME', $isLocal ? 'gatherly_db' : ''));
$configuredJwtSecret = $env('JWT_SECRET', null);
if ($configuredJwtSecret === null && $appEnv === 'local') {
    $configuredJwtSecret = 'gatherly_local_dev_secret';
}
if ($appEnv !== 'local' && ($configuredJwtSecret === 'PASTE_A_LONG_RANDOM_JWT_SECRET_HERE' || strlen((string) $configuredJwtSecret) < 32)) {
    $configuredJwtSecret = '';
}
define('JWT_SECRET', $configuredJwtSecret ?: '');

// Application Paths
define('APPROOT', dirname(dirname(__FILE__)));
define('URLROOT', $env('URLROOT', $isLocal ? 'http://127.0.0.1/gatherly_api/public' : 'https://apiv.gatherly.com.ng'));

// Site Configuration
define('SITENAME', 'Gatherly');

// API Keys and Secrets
define('PID', $env('PID', 'gatherly_pid'));
define('S3KEY', $env('S3KEY', ''));
define('S3SECRET', $env('S3SECRET', ''));
define('S3BUCKET', $env('S3BUCKET', ''));
define('SMS_CREDENTIAL_ENCRYPTION_KEY', $env('SMS_CREDENTIAL_ENCRYPTION_KEY', ''));

// External Service URLs (Placeholders)
define('FCM_PROJECT_URL', '');
define('FCM_SEND_URL', '');
define('CORAL_PAY_URL_TESTDEV', '');
define('CORAL_PAY_URL_FASTCHANNEL', '');
define('CORAL_PAY_URL_GWAPI', '');
define('SAFEHAVEN_URL_OAUTH', '');
define('SAFEHAVEN_AUD', '');
define('FMBCLIENTID', '');
define('SHPPRIVATE', '');
define('APIKEY2', '');
define('CARDAPIKEY', '');
define('AUTHTOKEN', '');
define('NOWPAYMENTS_AUTH_URL', '');
define('NPMAIL', '');
define('NPPASS', '');
define('HYDROGEN_PAY_URL_VIRTUAL_ACCOUNT', '');
define('HYDROGEN_PAY_URL_VIRTUAL_ACCOUNT_QA', '');

// VPay integration removed. Bachs payment gateway is strictly enforced.

// Bachs Payment Gateway Configuration (Keep Secret Key and Webhook Secret on Backend Only)
define("BACHS_API_KEY", $env("BACHS_API_KEY", ""));
define("BACHS_WEBHOOK_SECRET", $env("BACHS_WEBHOOK_SECRET", ""));
define("BACHS_ENV", strtolower((string) $env("BACHS_ENV", "sandbox")));
define("BACHS_BASE_URL", $env("BACHS_BASE_URL", (BACHS_ENV === "production" ? "https://api.bachs.io" : "https://sandbox-api.bachs.io")));
define("PAYMENT_GATEWAY_DEFAULT", "bachs");

// Subscription & Billing Configuration
define('SUBSCRIPTION_TRIAL_DAYS', (int) $env('SUBSCRIPTION_TRIAL_DAYS', 30));
define('ANNUAL_DISCOUNT_PERCENT', (float) $env('ANNUAL_DISCOUNT_PERCENT', 12.0));

// Mail Configuration
define('SMTP_HOST', $env('SMTP_HOST', $env('MAIL_HOST', '')));
define('SMTP_PORT', (int) $env('SMTP_PORT', $env('MAIL_PORT', 587)));
define('SMTP_USER', $env('SMTP_USER', $env('MAIL_USERNAME', '')));
define('SMTP_PASS', $env('SMTP_PASS') ?: $env('MAIL_PASSWORD', ''));
define('SMTP_FROM_EMAIL', $env('SMTP_FROM_EMAIL', $env('MAIL_FROM_EMAIL', SMTP_USER)));
define('SMTP_FROM_NAME', $env('SMTP_FROM_NAME', $env('MAIL_FROM_NAME', 'Gatherly')));

define('MAIL_HOST', SMTP_HOST);
define('MAIL_USERNAME', SMTP_USER);
define('MAIL_PASSWORD', SMTP_PASS);
define('MAIL_PORT', SMTP_PORT);
define('MAIL_FROM_EMAIL', SMTP_FROM_EMAIL);
define('MAIL_FROM_NAME', SMTP_FROM_NAME);

// Global variables (FCM)
$GLOBALS['fcmServiceAccount'] = [];

// One-time Platform Owner bootstrap verifier. Configure only in the hosting environment.
// local.php may already define constants in older host configurations; avoid a duplicate-constant fatal.
if (!defined('PLATFORM_OWNER_SETUP_KEY_SHA256')) {
    define('PLATFORM_OWNER_SETUP_KEY_SHA256', (string) $env('PLATFORM_OWNER_SETUP_KEY_SHA256', ''));
}
?>
