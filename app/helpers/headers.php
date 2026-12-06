<?php

// Resolve Allowed CORS Origins
$allowedOrigins = [
    "http://localhost:5173",
    "http://localhost:5174",
    "http://localhost:3000",
    "https://gatherly.com.ng",
    "https://apiv.gatherly.com.ng"
];

$origin = $_SERVER['HTTP_ORIGIN'] ?? null;
if ($origin !== null) {
    $normalizedOrigin = rtrim(strtolower($origin), '/');
    $isAllowed = false;

    foreach ($allowedOrigins as $allowed) {
        if (rtrim(strtolower($allowed), '/') === $normalizedOrigin) {
            $isAllowed = true;
            break;
        }
    }

    // Allow localhost/127.0.0.1 origins in local/development mode
    if (!$isAllowed && (defined('APP_ENV') && APP_ENV === 'local')) {
        if (preg_match('/^https?:\/\/(localhost|127\.0\.0\.1)(:[0-9]+)?$/i', $origin)) {
            $isAllowed = true;
        }
    }

    if ($isAllowed) {
        header("Access-Control-Allow-Origin: {$origin}");
        header("Access-Control-Allow-Credentials: true");
    }
}

// Request ID Correlation & Observability
$incomingRequestId = $_SERVER['HTTP_X_REQUEST_ID'] ?? null;
if (!empty($incomingRequestId) && preg_match('/^[a-zA-Z0-9_\-\.]{8,128}$/', $incomingRequestId)) {
    $requestId = $incomingRequestId;
} else {
    $requestId = 'req_' . bin2hex(random_bytes(8));
}
$_SERVER['HTTP_X_REQUEST_ID'] = $requestId;
header("X-Request-ID: {$requestId}");

// Allow specific methods & headers
header("Access-Control-Allow-Methods: GET, POST, OPTIONS, PUT, DELETE");
header("Access-Control-Allow-Headers: Content-Type, Authorization, X-Requested-With, X-Branch-Id, X-Request-ID");
header("Access-Control-Expose-Headers: Content-Length, X-JSON, X-Request-ID");
header("Access-Control-Max-Age: 86400");
header("Vary: Origin");

// Security Headers
header("X-Content-Type-Options: nosniff");
header("X-Frame-Options: DENY");
header("Referrer-Policy: strict-origin-when-cross-origin");
header("Permissions-Policy: camera=(), microphone=(), geolocation=()");
if (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') {
    header("Strict-Transport-Security: max-age=31536000; includeSubDomains");
}

// Handle preflight OPTIONS requests
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'OPTIONS') {
    header("HTTP/1.1 204 No Content");
    exit();
}

include_once('jwt_helper.php');

function getData()
{
    $raw = file_get_contents('php://input');
    $data = json_decode($raw, true);

    if (json_last_error() === JSON_ERROR_NONE && is_array($data)) {
        return $data;
    } else {
        return $_POST ?? [];
    }
}