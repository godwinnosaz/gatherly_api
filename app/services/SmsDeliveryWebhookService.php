<?php

class SmsDeliveryWebhookService
{
    private $model;
    private $cipher;

    public function __construct(User $model, ?SmsCredentialCipher $cipher = null)
    {
        $this->model = $model;
        $this->cipher = $cipher;
    }

    public static function normalizeStatus(?string $rawStatus): string
    {
        if ($rawStatus === null) {
            return 'unknown';
        }
        $s = strtolower(trim($rawStatus));
        if (strpos($s, 'message.') === 0) {
            $s = substr($s, 8);
        } elseif (strpos($s, 'sms.') === 0) {
            $s = substr($s, 4);
        }

        switch ($s) {
            case 'delivered':
            case 'received':
            case 'successful':
            case 'success':
                return 'delivered';

            case 'sent':
            case 'dispatched':
            case 'transmitted':
                return 'sent';

            case 'queued':
            case 'pending':
            case 'sending':
            case 'enroute':
            case 'accepted':
                return 'queued';

            case 'failed':
            case 'undelivered':
            case 'undeliverable':
            case 'expired':
            case 'error':
                return 'failed';

            case 'rejected':
            case 'blocked':
            case 'blacklisted':
                return 'rejected';

            default:
                return 'unknown';
        }
    }

    public function verifyWebhookAuthentication(object $gateway, array $headers, string $rawBody, array $queryParams = []): bool
    {
        $candidateSecrets = [];

        // 1. Gateway explicit webhook secret
        if (!empty($gateway->webhook_secret)) {
            $candidateSecrets[] = (string) $gateway->webhook_secret;
        }

        // 2. Decrypted credential API key
        if ($this->cipher !== null && !empty($gateway->credential_ciphertext) && !empty($gateway->credential_iv) && !empty($gateway->credential_tag)) {
            try {
                $plaintext = $this->cipher->decrypt(
                    (string) $gateway->credential_ciphertext,
                    (string) $gateway->credential_iv,
                    (string) $gateway->credential_tag,
                    (string) $gateway->tenant_id
                );
                $cred = json_decode($plaintext, true);
                if (is_array($cred)) {
                    if (!empty($cred['api_key'])) {
                        $candidateSecrets[] = (string) $cred['api_key'];
                    }
                    if (!empty($cred['webhook_secret'])) {
                        $candidateSecrets[] = (string) $cred['webhook_secret'];
                    }
                    if (!empty($cred['token'])) {
                        $candidateSecrets[] = (string) $cred['token'];
                    }
                }
            } catch (Throwable $e) {
                // Cipher decryption failure
            }
        }

        // 3. Environment level webhook secret fallback
        $envSecret = getenv('SMS_WEBHOOK_SECRET') ?: ($_ENV['SMS_WEBHOOK_SECRET'] ?? null);
        if (!empty($envSecret)) {
            $candidateSecrets[] = (string) $envSecret;
        }

        if (empty($candidateSecrets)) {
            return false;
        }

        // Normalize header keys to lowercase
        $normalizedHeaders = [];
        foreach ($headers as $k => $v) {
            $normalizedHeaders[strtolower(trim((string) $k))] = is_array($v) ? (string) ($v[0] ?? '') : (string) $v;
        }

        // Check HMAC signatures
        $signatureHeader = $normalizedHeaders['x-httpsms-signature'] 
            ?? $normalizedHeaders['x-signature-sha256'] 
            ?? $normalizedHeaders['x-hub-signature-256'] 
            ?? $normalizedHeaders['x-signature'] 
            ?? null;

        if ($signatureHeader !== null) {
            $providedSig = trim($signatureHeader);
            if (strpos($providedSig, 'sha256=') === 0) {
                $providedSig = substr($providedSig, 7);
            }
            foreach ($candidateSecrets as $sec) {
                $computed = hash_hmac('sha256', $rawBody, $sec);
                if (hash_equals($computed, $providedSig)) {
                    return true;
                }
            }
        }

        // Check direct secret/token headers
        $tokenHeader = $normalizedHeaders['x-webhook-secret'] 
            ?? $normalizedHeaders['x-api-key'] 
            ?? null;

        if ($tokenHeader === null && !empty($normalizedHeaders['authorization'])) {
            $auth = trim($normalizedHeaders['authorization']);
            if (stripos($auth, 'bearer ') === 0) {
                $tokenHeader = substr($auth, 7);
            } else {
                $tokenHeader = $auth;
            }
        }

        if ($tokenHeader !== null) {
            $providedToken = trim($tokenHeader);
            foreach ($candidateSecrets as $sec) {
                if (hash_equals($sec, $providedToken)) {
                    return true;
                }
            }
        }

        // Check query parameters
        $queryToken = $queryParams['secret'] ?? $queryParams['token'] ?? null;
        if ($queryToken !== null) {
            $providedToken = trim((string) $queryToken);
            foreach ($candidateSecrets as $sec) {
                if (hash_equals($sec, $providedToken)) {
                    return true;
                }
            }
        }

        return false;
    }

    public function handleWebhook(
        string $httpMethod,
        array $headers,
        string $rawBody,
        ?string $tenantIdHint = null,
        array $queryParams = []
    ): array {
        if (strtoupper($httpMethod) !== 'POST') {
            return [
                'status_code' => 405,
                'status' => false,
                'message' => 'Method Not Allowed. Webhook expects POST.',
            ];
        }

        $payload = json_decode($rawBody, true);
        if (!is_array($payload)) {
            return [
                'status_code' => 400,
                'status' => false,
                'message' => 'Malformed payload: request body must be valid JSON.',
            ];
        }

        // Extract provider message ID
        $providerMessageId = $payload['data']['id'] 
            ?? $payload['data']['message_id'] 
            ?? $payload['message_id'] 
            ?? null;

        if ($providerMessageId === null && empty($payload['type'])) {
            $providerMessageId = $payload['id'] ?? null;
        }

        if ($providerMessageId === null || trim((string) $providerMessageId) === '') {
            return [
                'status_code' => 422,
                'status' => false,
                'message' => 'Missing required field: provider message ID is required.',
            ];
        }

        $providerMessageId = trim((string) $providerMessageId);

        // Locate SMS message record
        $smsMessage = $this->model->getSmsMessageByProviderMessageId($providerMessageId);
        if (!$smsMessage) {
            return [
                'status_code' => 404,
                'status' => false,
                'message' => 'Message not found.',
            ];
        }

        // Enforce tenant hint if provided
        if ($tenantIdHint !== null && $smsMessage->tenant_id !== $tenantIdHint) {
            return [
                'status_code' => 404,
                'status' => false,
                'message' => 'Message not found.',
            ];
        }

        // Verify gateway authenticity
        $gateway = $this->model->getTenantSmsGateway($smsMessage->tenant_id);
        if (!$gateway || empty($gateway->enabled)) {
            return [
                'status_code' => 401,
                'status' => false,
                'message' => 'Unauthorized: tenant gateway unavailable.',
            ];
        }

        if (!$this->verifyWebhookAuthentication($gateway, $headers, $rawBody, $queryParams)) {
            return [
                'status_code' => 401,
                'status' => false,
                'message' => 'Unauthorized: invalid webhook signature or secret.',
            ];
        }

        // Extract status and event details
        $rawStatus = $payload['data']['status'] ?? $payload['status'] ?? $payload['type'] ?? null;
        $normalizedStatus = self::normalizeStatus($rawStatus);

        $timestamp = $payload['data']['timestamp'] 
            ?? $payload['timestamp'] 
            ?? $payload['created_at'] 
            ?? date('Y-m-d H:i:s');
        $failureReason = $payload['data']['failure_reason'] 
            ?? $payload['failure_reason'] 
            ?? $payload['data']['error'] 
            ?? $payload['error'] 
            ?? null;
        if (is_array($failureReason)) {
            $failureReason = json_encode($failureReason);
        }

        $eventId = (string) ($payload['id'] ?? $payload['event_id'] ?? hash('sha256', "{$providerMessageId}:{$normalizedStatus}:{$timestamp}"));

        // Idempotency check
        $existingEvent = $this->model->getSmsDeliveryEvent($eventId);
        if ($existingEvent) {
            return [
                'status_code' => 200,
                'status' => true,
                'message' => 'Event already processed',
                'duplicate' => true,
                'sms_message_id' => $smsMessage->sms_message_id,
            ];
        }

        $currentStatus = (string) $smsMessage->status;

        // State transition validation: cannot move backwards from delivered to sent/queued
        if ($currentStatus === 'delivered' && in_array($normalizedStatus, ['sent', 'queued'], true)) {
            $this->model->recordSmsDeliveryEvent([
                'event_id' => $eventId,
                'tenant_id' => $smsMessage->tenant_id,
                'sms_message_id' => $smsMessage->sms_message_id,
                'provider' => $smsMessage->provider ?? 'httpsms',
                'provider_message_id' => $providerMessageId,
                'event_type' => $payload['type'] ?? 'delivery_receipt',
                'normalized_status' => $normalizedStatus,
                'raw_payload' => $payload,
            ]);

            return [
                'status_code' => 200,
                'status' => true,
                'message' => 'Ignored: message already marked delivered',
                'current_status' => 'delivered',
                'sms_message_id' => $smsMessage->sms_message_id,
            ];
        }

        // Cannot move backwards from failed to sent/queued
        if ($currentStatus === 'failed' && in_array($normalizedStatus, ['sent', 'queued'], true)) {
            $this->model->recordSmsDeliveryEvent([
                'event_id' => $eventId,
                'tenant_id' => $smsMessage->tenant_id,
                'sms_message_id' => $smsMessage->sms_message_id,
                'provider' => $smsMessage->provider ?? 'httpsms',
                'provider_message_id' => $providerMessageId,
                'event_type' => $payload['type'] ?? 'delivery_receipt',
                'normalized_status' => $normalizedStatus,
                'raw_payload' => $payload,
            ]);

            return [
                'status_code' => 200,
                'status' => true,
                'message' => 'Ignored: message already failed',
                'current_status' => 'failed',
                'sms_message_id' => $smsMessage->sms_message_id,
            ];
        }

        // Record delivery event
        $this->model->recordSmsDeliveryEvent([
            'event_id' => $eventId,
            'tenant_id' => $smsMessage->tenant_id,
            'sms_message_id' => $smsMessage->sms_message_id,
            'provider' => $smsMessage->provider ?? 'httpsms',
            'provider_message_id' => $providerMessageId,
            'event_type' => $payload['type'] ?? 'delivery_receipt',
            'normalized_status' => $normalizedStatus,
            'raw_payload' => $payload,
        ]);

        // Update sms_messages and follow_up_executions
        if ($normalizedStatus === 'delivered') {
            $this->model->updateSmsMessageDeliveryStatus($smsMessage->sms_message_id, $smsMessage->tenant_id, 'delivered', $timestamp);
            $this->model->updateExecutionDeliveryStatus($smsMessage->sms_message_id, $smsMessage->tenant_id, 'delivered', $timestamp);
        } elseif (in_array($normalizedStatus, ['failed', 'rejected'], true)) {
            $this->model->updateSmsMessageDeliveryStatus($smsMessage->sms_message_id, $smsMessage->tenant_id, 'failed', $timestamp, $failureReason);
            $this->model->updateExecutionDeliveryStatus($smsMessage->sms_message_id, $smsMessage->tenant_id, 'failed', $timestamp, $failureReason);
        } elseif ($normalizedStatus === 'sent') {
            $this->model->updateSmsMessageDeliveryStatus($smsMessage->sms_message_id, $smsMessage->tenant_id, 'sent', $timestamp);
        }

        return [
            'status_code' => 200,
            'status' => true,
            'message' => 'Delivery status updated',
            'normalized_status' => $normalizedStatus,
            'sms_message_id' => $smsMessage->sms_message_id,
        ];
    }
}
