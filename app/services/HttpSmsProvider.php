<?php

class HttpSmsProvider implements SmsProviderInterface
{
    private $configuration;
    private $transport;

    public function __construct(array $configuration, ?callable $transport = null)
    {
        $this->configuration = $configuration;
        $this->transport = $transport;
    }

    public function send(string $to, string $message, array $options = []): array
    {
        if (!preg_match('/^\+[1-9][0-9]{7,14}$/', $to)) {
            return $this->failure('invalid_phone', 'Recipient phone must be in E.164 format.');
        }
        if (trim($message) === '' || strlen($message) > 1600) {
            return $this->failure('invalid_message', 'Personalized message must contain 1 to 1600 characters.');
        }

        $apiKey = trim((string) ($this->configuration['api_key'] ?? ''));
        $from = trim((string) ($this->configuration['from'] ?? ''));
        $endpoint = trim((string) ($this->configuration['api_url'] ?? ''));
        if ($apiKey === '' || $from === '' || $endpoint === '') {
            return $this->failure('provider_unavailable', 'httpSMS is not configured.');
        }
        $endpointHost = strtolower((string) parse_url($endpoint, PHP_URL_HOST));
        if (strtolower((string) parse_url($endpoint, PHP_URL_SCHEME)) !== 'https' || $endpointHost !== 'api.httpsms.com') {
            return $this->failure('provider_unavailable', 'The configured httpSMS endpoint must use the official HTTPS API host.');
        }
        if (!preg_match('/^\+[1-9][0-9]{7,14}$/', $from)) {
            return $this->failure('provider_unavailable', 'Configured httpSMS sender phone must be in E.164 format.');
        }

        $payload = json_encode([
            'from' => $from,
            'to' => $to,
            'content' => $message,
            'request_id' => $options['request_id'] ?? null,
        ], JSON_UNESCAPED_SLASHES);
        if ($payload === false) {
            return $this->failure('provider_error', 'Could not encode the SMS request.');
        }

        if ($this->transport !== null) {
            $response = call_user_func($this->transport, $endpoint, [
                'x-api-key' => $apiKey,
                'Content-Type' => 'application/json',
                'Accept' => 'application/json',
            ], $payload, 20);
        } else {
            if (!function_exists('curl_init')) {
                return $this->failure('provider_unavailable', 'The server HTTP transport is unavailable.');
            }
            $curl = curl_init($endpoint);
            curl_setopt_array($curl, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_POST => true,
                CURLOPT_POSTFIELDS => $payload,
                CURLOPT_HTTPHEADER => [
                    'x-api-key: ' . $apiKey,
                    'Content-Type: application/json',
                    'Accept: application/json',
                ],
                CURLOPT_CONNECTTIMEOUT => 5,
                CURLOPT_TIMEOUT => 20,
            ]);
            $body = curl_exec($curl);
            $transportError = curl_errno($curl) ? 'httpSMS request could not be completed.' : '';
            $statusCode = (int) curl_getinfo($curl, CURLINFO_HTTP_CODE);
            curl_close($curl);
            $response = ['status' => $statusCode, 'body' => is_string($body) ? $body : '', 'error' => $transportError];
        }

        if (!empty($response['error'])) {
            return $this->failure('provider_unavailable', (string) $response['error']);
        }

        $statusCode = (int) ($response['status'] ?? 0);
        $body = (string) ($response['body'] ?? '');
        $decoded = json_decode($body, true);
        if (in_array($statusCode, [200, 202], true)) {
            $messageId = $decoded['data']['id'] ?? $decoded['data']['payload']['id'] ?? $decoded['id'] ?? null;
            return [
                'accepted' => true,
                'status' => 'queued',
                'provider_message_id' => is_scalar($messageId) ? (string) $messageId : null,
                'error_code' => null,
                'error_message' => null,
                'retryable' => false,
            ];
        }

        $errorMessage = is_array($decoded) && isset($decoded['message']) && is_string($decoded['message'])
            ? substr($decoded['message'], 0, 500)
            : 'httpSMS rejected the message (HTTP ' . $statusCode . ').';
        $errorMessage = str_replace($apiKey, '[redacted]', $errorMessage);
        $errorCode = $statusCode === 429 ? 'rate_limited' : ($statusCode === 401 || $statusCode === 403 ? 'provider_auth' : 'provider_rejected');
        return $this->failure($errorCode, $errorMessage, $statusCode === 429);
    }

    private function failure(string $code, string $message, bool $retryable = false): array
    {
        return [
            'accepted' => false,
            'status' => 'failed',
            'provider_message_id' => null,
            'error_code' => $code,
            'error_message' => $message,
            'retryable' => $retryable,
        ];
    }
}