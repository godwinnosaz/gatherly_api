<?php

class Webhooks extends Controller
{
    private $webhookService;

    public function __construct()
    {
        parent::__construct();
        require_once APPROOT . '/services/SmsCredentialCipher.php';
        require_once APPROOT . '/services/SmsDeliveryWebhookService.php';

        $cipherKey = getenv('SMS_CIPHER_KEY') ?: ($_ENV['SMS_CIPHER_KEY'] ?? 'gatherly-sms-cipher-key-32chars!!');
        $cipher = null;
        try {
            $cipher = new SmsCredentialCipher($cipherKey);
        } catch (Throwable $e) {
            // Cipher fallback
        }

        $this->webhookService = new SmsDeliveryWebhookService($this->userModel, $cipher);
    }

    /**
     * POST /api/webhooks/bachs
     * Dedicated public callback endpoint for Bachs payment webhook notifications.
     * Authenticated and verified via HMAC-SHA256 signature and timestamp tolerance.
     */
    public function bachs()
    {
        require_once APPROOT . '/services/BillingService.php';
        $billingService = new BillingService(null, $this->userModel);

        $rawBody = file_get_contents('php://input') ?: '';
        $headers = function_exists('getallheaders') ? getallheaders() : [];
        if (empty($headers)) {
            foreach ($_SERVER as $key => $value) {
                if (strpos($key, 'HTTP_') === 0) {
                    $header = strtolower(str_replace('_', '-', substr($key, 5)));
                    $headers[$header] = $value;
                }
            }
        }

        $result = $billingService->processBachsWebhook($headers, $rawBody);
        $statusCode = (int) ($result['status_code'] ?? 200);
        http_response_code($statusCode);
        header('Content-Type: application/json');
        echo json_encode($result);
        exit;
    }

    /**
     * POST /api/webhooks/vpay
     * Dedicated public callback endpoint for legacy VPay webhook notifications.
     */
    public function vpay()
    {
        require_once APPROOT . '/services/BillingService.php';
        $billingService = new BillingService(null, $this->userModel);

        $rawBody = file_get_contents('php://input') ?: '';
        $headers = function_exists('getallheaders') ? getallheaders() : [];
        if (empty($headers)) {
            foreach ($_SERVER as $key => $value) {
                if (strpos($key, 'HTTP_') === 0) {
                    $header = strtolower(str_replace('_', '-', substr($key, 5)));
                    $headers[$header] = $value;
                }
            }
        }

        $result = $billingService->processVPayWebhook($headers, $rawBody);
        $statusCode = (int) ($result['status_code'] ?? 200);
        http_response_code($statusCode);
        header('Content-Type: application/json');
        echo json_encode($result);
        exit;
    }

    public function sms($tenantId = null)
    {
        $this->processWebhook($tenantId);
    }

    public function delivery($tenantId = null)
    {
        $this->processWebhook($tenantId);
    }

    public function index($tenantId = null)
    {
        $this->processWebhook($tenantId);
    }

    private function processWebhook($tenantIdHint = null)
    {
        $httpMethod = $_SERVER['REQUEST_METHOD'] ?? 'GET';
        $rawBody = file_get_contents('php://input') ?: '';
        $headers = function_exists('getallheaders') ? getallheaders() : [];
        if (empty($headers)) {
            foreach ($_SERVER as $key => $value) {
                if (strpos($key, 'HTTP_') === 0) {
                    $header = strtolower(str_replace('_', '-', substr($key, 5)));
                    $headers[$header] = $value;
                }
            }
        }
        $queryParams = $_GET ?? [];

        $result = $this->webhookService->handleWebhook(
            $httpMethod,
            $headers,
            $rawBody,
            $tenantIdHint,
            $queryParams
        );

        $statusCode = (int) ($result['status_code'] ?? 200);
        http_response_code($statusCode);
        header('Content-Type: application/json');
        echo json_encode($result);
        exit;
    }
}
