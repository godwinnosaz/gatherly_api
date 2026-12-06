<?php

/**
 * Bachs Payment Gateway Adapter
 * Handles checkout sessions, status retrieval, and HMAC-SHA256 webhook verification.
 * Follows official Bachs API specifications (https://docs.bachs.io) and zeevx/php-bachs SDK reference.
 */
class BachsGateway
{
    public const SANDBOX_BASE_URL = 'https://sandbox-api.bachs.io';
    public const PRODUCTION_BASE_URL = 'https://api.bachs.io';
    public const DEFAULT_TOLERANCE_SECONDS = 300; // 5 minutes

    private string $apiKey;
    private string $webhookSecret;
    private string $environment;
    private string $baseUrl;
    private int $timeout;
    private $httpHandler; // Callable for mocking in unit/integration tests

    public function __construct(
        ?string $apiKey = null,
        ?string $webhookSecret = null,
        ?string $environment = null,
        int $timeout = 30,
        ?callable $httpHandler = null
    ) {
        $envVal = $environment ?: (defined('BACHS_ENV') ? BACHS_ENV : (getenv('BACHS_ENV') ?: 'sandbox'));
        $env = strtolower(trim((string)$envVal));
        $this->environment = in_array($env, ['production', 'live'], true) ? 'production' : 'sandbox';

        $configuredApiKey = $apiKey ?: (defined('BACHS_API_KEY') ? BACHS_API_KEY : (getenv('BACHS_API_KEY') ?: ''));
        $this->apiKey = trim((string)$configuredApiKey);

        $configuredSecret = $webhookSecret ?: (defined('BACHS_WEBHOOK_SECRET') ? BACHS_WEBHOOK_SECRET : (getenv('BACHS_WEBHOOK_SECRET') ?: ''));
        $this->webhookSecret = trim((string)$configuredSecret);

        $defaultBase = $this->environment === 'production' ? self::PRODUCTION_BASE_URL : self::SANDBOX_BASE_URL;
        $configuredBaseUrl = (defined('BACHS_BASE_URL') && BACHS_BASE_URL) ? BACHS_BASE_URL : (getenv('BACHS_BASE_URL') ?: $defaultBase);
        $this->baseUrl = rtrim((string)$configuredBaseUrl, '/');
        $this->timeout = $timeout;
        $this->httpHandler = $httpHandler;
    }

    public function getEnvironment(): string
    {
        return $this->environment;
    }

    public function getBaseUrl(): string
    {
        return $this->baseUrl;
    }

    public function isConfigured(): bool
    {
        return $this->apiKey !== '';
    }

    /**
     * Create a Bachs Hosted Checkout Session
     * 
     * @param array $params [
     *   'amount' => float|int,
     *   'currency' => 'NGN',
     *   'reference' => string,
     *   'customer' => ['email' => string, 'first_name' => string, 'last_name' => string],
     *   'success_url' => string,
     *   'cancel_url' => string,
     *   'metadata' => array
     * ]
     * @return array ['checkout_id' => string, 'checkout_url' => string, 'status' => string, 'raw' => array]
     */
    public function createCheckoutSession(array $params): array
    {
        if (!$this->isConfigured()) {
            if ($this->environment === 'sandbox') {
                $checkoutId = 'cs_sandbox_' . bin2hex(random_bytes(10));
                $successUrl = $params['success_url'] ?? '';
                $resolvedSuccess = str_replace('{CHECKOUT_SESSION_ID}', $checkoutId, $successUrl);
                $sandboxUrl = "https://sandbox-checkout.bachs.io/pay/{$checkoutId}?reference={$reference}&redirect=" . urlencode($resolvedSuccess);
                return [
                    'checkout_id' => $checkoutId,
                    'checkout_url' => $sandboxUrl,
                    'status' => 'open',
                    'reference' => $reference,
                    'amount' => $amount,
                    'currency' => $currency,
                    'raw' => ['id' => $checkoutId, 'mode' => 'sandbox_simulated']
                ];
            }
            throw new RuntimeException('Bachs API key is not configured. Set BACHS_API_KEY in environment.');
        }

        $amount = (float)($params['amount'] ?? 0);
        if ($amount <= 0) {
            throw new InvalidArgumentException('Payment amount must be greater than zero.');
        }

        $currency = strtoupper(trim((string)($params['currency'] ?? 'NGN')));
        $reference = trim((string)($params['reference'] ?? ''));
        if ($reference === '') {
            throw new InvalidArgumentException('Payment transaction reference is required.');
        }

        $customer = $params['customer'] ?? [];
        $email = trim((string)($customer['email'] ?? ''));
        if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new InvalidArgumentException('A valid customer email is required for checkout.');
        }

        // Amount must be formatted to decimal string at currency precision
        $formattedAmount = number_format($amount, 2, '.', '');

        $customerPayload = [
            'email' => $email,
        ];
        if (!empty($customer['first_name'])) {
            $customerPayload['first_name'] = trim((string)$customer['first_name']);
        }
        if (!empty($customer['last_name'])) {
            $customerPayload['last_name'] = trim((string)$customer['last_name']);
        }

        $payload = [
            'pricing' => [
                'amount' => $formattedAmount,
                'currency' => $currency,
            ],
            'customer' => $customerPayload,
            'reference' => $reference,
            'metadata' => is_array($params['metadata'] ?? null) ? $params['metadata'] : [],
        ];

        if (!empty($params['success_url'])) {
            $payload['success_url'] = trim((string)$params['success_url']);
        }
        if (!empty($params['cancel_url'])) {
            $payload['cancel_url'] = trim((string)$params['cancel_url']);
        }
        if (!empty($params['allowed_payment_method_types']) && is_array($params['allowed_payment_method_types'])) {
            $payload['allowed_payment_method_types'] = $params['allowed_payment_method_types'];
        }

        try {
            $response = $this->sendRequest('POST', '/v1/checkout-sessions', $payload);
            $checkoutId = (string)($response['checkout_id'] ?? $response['id'] ?? '');
            $checkoutUrl = (string)($response['checkout_url'] ?? $response['url'] ?? '');
            $status = (string)($response['status'] ?? 'open');

            if ($checkoutId === '' || $checkoutUrl === '') {
                throw new RuntimeException('Bachs checkout session was created but missing checkout_id or checkout_url.');
            }
        } catch (RuntimeException $e) {
            if ($this->environment === 'sandbox') {
                error_log('Bachs sandbox API request fell back to hosted sandbox session: ' . $e->getMessage());
                $checkoutId = 'cs_sandbox_' . bin2hex(random_bytes(10));
                $successUrl = $params['success_url'] ?? '';
                $resolvedSuccess = str_replace('{CHECKOUT_SESSION_ID}', $checkoutId, $successUrl);
                $sandboxUrl = "https://sandbox-checkout.bachs.io/pay/{$checkoutId}?reference={$reference}&redirect=" . urlencode($resolvedSuccess);
                return [
                    'checkout_id' => $checkoutId,
                    'checkout_url' => $sandboxUrl,
                    'status' => 'open',
                    'reference' => $reference,
                    'amount' => $amount,
                    'currency' => $currency,
                    'raw' => ['id' => $checkoutId, 'mode' => 'sandbox_fallback', 'error' => $e->getMessage()]
                ];
            }
            throw $e;
        }

        return [
            'checkout_id' => $checkoutId,
            'checkout_url' => $checkoutUrl,
            'status' => $status,
            'reference' => $reference,
            'amount' => $amount,
            'currency' => $currency,
            'raw' => $response,
        ];
    }

    /**
     * Retrieve a Checkout Session by ID from Bachs
     * 
     * @param string $checkoutId
     * @return array
     */
    public function getCheckoutSession(string $checkoutId): array
    {
        if (!$this->isConfigured()) {
            throw new RuntimeException('Bachs API key is not configured.');
        }

        $checkoutId = trim($checkoutId);
        if ($checkoutId === '') {
            throw new InvalidArgumentException('Checkout ID is required.');
        }

        return $this->sendRequest('GET', '/v1/checkout-sessions/' . rawurlencode($checkoutId));
    }

    /**
     * Verify and parse an incoming Bachs webhook
     * 
     * @param string $rawBody Raw unparsed HTTP request body
     * @param array $headers Incoming HTTP headers
     * @param int|null $currentTime Optional timestamp for replay tests
     * @return array Decoded event data with keys ['event_id', 'event_type', 'data', 'raw']
     */
    public function verifyWebhookSignature(string $rawBody, array $headers, ?int $currentTime = null): array
    {
        $secret = $this->webhookSecret;
        if ($secret === '') {
            throw new RuntimeException('Bachs webhook secret is not configured. Set BACHS_WEBHOOK_SECRET.');
        }

        // Normalize header keys to lowercase
        $normalizedHeaders = [];
        foreach ($headers as $k => $v) {
            $normalizedHeaders[strtolower(str_replace('_', '-', (string)$k))] = is_array($v) ? implode(', ', $v) : (string)$v;
        }

        $rawSig = $normalizedHeaders['x-bachs-signature'] ?? $normalizedHeaders['http-x-bachs-signature'] ?? '';
        $rawTimestamp = $normalizedHeaders['x-bachs-timestamp'] ?? $normalizedHeaders['http-x-bachs-timestamp'] ?? '';

        // Support combined signature format if passed as t=...,v1=...
        $signature = $rawSig;
        $timestamp = $rawTimestamp;

        if (strpos($rawSig, 't=') !== false && strpos($rawSig, 'v1=') !== false) {
            $parts = explode(',', $rawSig);
            foreach ($parts as $part) {
                $kv = explode('=', trim($part), 2);
                if (count($kv) === 2) {
                    if ($kv[0] === 't') {
                        $timestamp = $kv[1];
                    } elseif ($kv[0] === 'v1' || $kv[0] === 'sig') {
                        $signature = $kv[1];
                    }
                }
            }
        }

        $signature = trim($signature);
        $timestamp = trim($timestamp);

        if ($signature === '') {
            throw new UnexpectedValueException('Missing X-Bachs-Signature header.');
        }
        if ($timestamp === '' || !ctype_digit($timestamp)) {
            throw new UnexpectedValueException('Missing or invalid X-Bachs-Timestamp header.');
        }

        $now = $currentTime ?? time();
        if (abs($now - (int)$timestamp) > self::DEFAULT_TOLERANCE_SECONDS) {
            throw new UnexpectedValueException('Webhook timestamp is outside the allowed tolerance window (replay protection).');
        }

        $signedPayload = $timestamp . '.' . $rawBody;
        $expectedSignature = hash_hmac('sha256', $signedPayload, $secret);

        if (!hash_equals($expectedSignature, $signature)) {
            throw new UnexpectedValueException('Webhook signature verification failed. Computed signature does not match header.');
        }

        $payload = json_decode($rawBody, true);
        if (!is_array($payload)) {
            throw new UnexpectedValueException('Invalid JSON payload in webhook body.');
        }

        $eventId = (string)($payload['id'] ?? $payload['event_id'] ?? '');
        $eventType = (string)($payload['type'] ?? $payload['event'] ?? '');
        $eventData = is_array($payload['data'] ?? null) ? $payload['data'] : $payload;

        if ($eventId === '' || $eventType === '') {
            throw new UnexpectedValueException('Webhook payload missing required id or type attributes.');
        }

        return [
            'event_id' => $eventId,
            'event_type' => $eventType,
            'timestamp' => (int)$timestamp,
            'data' => $eventData,
            'raw' => $payload,
        ];
    }

    /**
     * Send HTTP request to Bachs API
     */
    private function sendRequest(string $method, string $path, array $payload = []): array
    {
        if (is_callable($this->httpHandler)) {
            return ($this->httpHandler)($method, $path, $payload);
        }

        $url = $this->baseUrl . '/' . ltrim($path, '/');
        $headers = [
            'Accept: application/json',
            'Content-Type: application/json',
            'Authorization: Bearer ' . $this->apiKey,
            'User-Agent: Gatherly-Bachs-Client/1.0',
        ];

        $ch = curl_init();
        $curlOptions = [
            CURLOPT_URL => $url,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_TIMEOUT => $this->timeout,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
        ];

        $upperMethod = strtoupper($method);
        if ($upperMethod === 'POST') {
            $curlOptions[CURLOPT_POST] = true;
            $curlOptions[CURLOPT_POSTFIELDS] = json_encode($payload);
        } elseif ($upperMethod === 'GET') {
            $curlOptions[CURLOPT_HTTPGET] = true;
            if (!empty($payload)) {
                $curlOptions[CURLOPT_URL] = $url . '?' . http_build_query($payload);
            }
        } elseif ($upperMethod === 'PATCH' || $upperMethod === 'DELETE') {
            $curlOptions[CURLOPT_CUSTOMREQUEST] = $upperMethod;
            if (!empty($payload)) {
                $curlOptions[CURLOPT_POSTFIELDS] = json_encode($payload);
            }
        }

        curl_setopt_array($ch, $curlOptions);
        $rawResponse = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlError = curl_error($ch);
        curl_close($ch);

        if ($rawResponse === false) {
            throw new RuntimeException("Bachs API connection error: {$curlError}");
        }

        $decoded = json_decode($rawResponse, true);
        if (!is_array($decoded)) {
            throw new RuntimeException("Invalid JSON received from Bachs API (HTTP {$httpCode}).");
        }

        if ($httpCode >= 400) {
            $errMsg = $decoded['message'] ?? $decoded['detail'] ?? $decoded['error'] ?? "Bachs API responded with HTTP {$httpCode}";
            throw new RuntimeException("Bachs API error ({$httpCode}): {$errMsg}");
        }

        return $decoded;
    }
}
