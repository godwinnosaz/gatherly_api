<?php

class ResponseHelper
{
    /**
     * Send a formatted JSON response
     *
     * @param bool $status
     * @param string $message
     * @param mixed $data
     * @param int $statusCode
     * @return void
     */
    public static function send($status, $message, $data = null, $statusCode = 200, $extra = [])
    {
        if (ob_get_level() > 0) {
            ob_clean();
        }
        http_response_code($statusCode);
        
        $response = [
            'status' => $status,
            'message' => $message
        ];

        if ($data !== null) {
            $response['data'] = $data;
        }

        if (!empty($extra)) {
            $response = array_merge($response, $extra);
        }

        $requestId = $_SERVER['HTTP_X_REQUEST_ID'] ?? null;
        if ($requestId !== null) {
            header("X-Request-ID: {$requestId}");
            $response['request_id'] = $requestId;
        }

        header('Content-Type: application/json');
        echo json_encode($response);
        exit;
    }

    /**
     * Send a success response
     *
     * @param string $message
     * @param mixed $data
     * @param int $statusCode
     * @return void
     */
    public static function success($message = 'Success', $data = null, $statusCode = 200, $extra = [])
    {
        self::send(true, $message, $data, $statusCode, $extra);
    }

    /**
     * Send an error response
     *
     * @param string $message
     * @param int $statusCode
     * @param mixed $data
     * @return void
     */
    public static function error($message = 'Error', $statusCode = 400, $data = null)
    {
        self::send(false, $message, $data, $statusCode);
    }
}
