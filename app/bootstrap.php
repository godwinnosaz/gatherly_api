<?php

try {
    if (ob_get_level() === 0) {
        ob_start();
    }

    $sanitizeError = function ($exception) {
        return [
            'status' => false,
            'message' => 'An internal server error occurred. Please try again later.'
        ];
    };

    // Custom exception handler to display errors as JSON
    set_exception_handler(function ($exception) use ($sanitizeError) {
        if (ob_get_level() > 0) {
            ob_clean();
        }
        header('Content-Type: application/json');
        http_response_code(500); // Internal Server Error
        echo json_encode($sanitizeError($exception));
        exit; // Stop further script execution
    });

    // Load Headers
    require_once 'helpers/headers.php';
    require_once 'helpers/ResponseHelper.php';

    set_error_handler(function ($severity, $message, $file, $line) {
        if (!(error_reporting() & $severity)) {
            return false;
        }
        error_log("PHP warning/error [{$severity}] {$message} in {$file}:{$line}");
        throw new ErrorException($message, 0, $severity, $file, $line);
    });

    register_shutdown_function(function () {
        $error = error_get_last();
        if (!$error || !in_array($error['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR], true)) {
            return;
        }
        error_log("Fatal PHP error [{$error['type']}] {$error['message']} in {$error['file']}:{$error['line']}");
        if (ob_get_level() > 0) {
            ob_clean();
        }
        header('Content-Type: application/json');
        http_response_code(500);
        echo json_encode([
            'status' => 'error',
            'message' => 'An internal server error occurred. Please try again later.'
        ]);
    });

    // Load Config
    require_once 'config/config.php';

    // Load Helper Files
    require_once 'helpers/Mobile/src/vendor/autoload.php';
    require_once 'helpers/Mobile/src/autoload.php';
    require_once 'helpers/vendor/autoload.php';
    require_once 'helpers/url_helper.php';
    require_once 'helpers/phpMailer/PHPMailerAutoload.php';


    // Autoload Core Libraries, Services, and Models
    spl_autoload_register(function ($className) {
        $appRoot = defined('APPROOT') ? APPROOT : dirname(__FILE__);
        $candidates = [
            $appRoot . '/libraries/' . $className . '.php',
            $appRoot . '/services/' . $className . '.php',
            $appRoot . '/models/' . $className . '.php',
            __DIR__ . '/libraries/' . $className . '.php',
            __DIR__ . '/services/' . $className . '.php',
            __DIR__ . '/models/' . $className . '.php',
            'libraries/' . $className . '.php',
            'services/' . $className . '.php',
            'models/' . $className . '.php',
        ];

        foreach ($candidates as $file) {
            if (file_exists($file)) {
                require_once $file;
                return;
            }
        }
    });
} catch (Throwable $th) {
    if (ob_get_level() > 0) {
        ob_clean();
    }
    header('Content-Type: application/json');
    http_response_code(500); // Internal Server Error
    echo json_encode($sanitizeError($th));
    exit;
}

 
