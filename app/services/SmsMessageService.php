<?php

class SmsMessageService
{
    private $model;
    private $providerFactory;

    public function __construct(User $model, SmsProviderFactoryInterface $providerFactory)
    {
        $this->model = $model;
        $this->providerFactory = $providerFactory;
    }

    public static function personalize(string $template, array $member, string $churchName = ''): string
    {
        $values = [
            'first_name' => (string) ($member['first_name'] ?? ''),
            'last_name' => (string) ($member['last_name'] ?? ''),
            'full_name' => trim((string) ($member['first_name'] ?? '') . ' ' . (string) ($member['last_name'] ?? '')),
            'phone' => (string) ($member['phone'] ?? ''),
            'church_name' => $churchName,
        ];

        return preg_replace_callback('/\{([a-z][a-z0-9_]*)\}/i', static function ($matches) use ($values) {
            if (!array_key_exists(strtolower($matches[1]), $values)) {
                throw new InvalidArgumentException('Unsupported message variable: {' . $matches[1] . '}');
            }
            return $values[strtolower($matches[1])];
        }, $template);
    }

    public function send(array $recipients, string $template, string $tenantId, string $userId, ?string $branchId, string $requestId, array $gateway, string $churchName): array
    {
        $provider = $this->providerFactory->create($gateway);
        $results = [];
        $rateLimited = false;

        foreach ($recipients as $recipient) {
            $member = (array) $recipient;
            $personalized = self::personalize($template, $member, $churchName);

            $smsMessageId = $this->model->createSmsMessage([
                'request_id' => $requestId,
                'tenant_id' => $tenantId,
                'branch_id' => $branchId,
                'member_id' => (string) ($member['member_id'] ?? ''),
                'user_id' => $userId,
                'recipient' => trim((string) ($member['phone'] ?? '')),
                'message_body' => $personalized,
            ]);

            if (!is_string($smsMessageId) || $smsMessageId === '') {
                $results[] = $this->result($member, null, 'failed', null, 'history_error', 'Could not record this recipient message.');
                continue;
            }

            if ($rateLimited) {
                $providerResult = [
                    'accepted' => false,
                    'status' => 'failed',
                    'provider_message_id' => null,
                    'error_code' => 'rate_limited',
                    'error_message' => 'Not submitted because httpSMS rate-limited an earlier recipient.',
                    'retryable' => true,
                ];
            } else {
                $providerResult = $provider->send(
                    trim((string) ($member['phone'] ?? '')),
                    $personalized,
                    ['request_id' => $smsMessageId]
                );
            }

            $this->model->updateSmsMessageStatus($smsMessageId, $tenantId, $providerResult);
            if (($providerResult['error_code'] ?? '') === 'rate_limited') {
                $rateLimited = true;
            }
            $results[] = $this->result(
                $member,
                $smsMessageId,
                $providerResult['status'] ?? 'failed',
                $providerResult['provider_message_id'] ?? null,
                $providerResult['error_code'] ?? null,
                $providerResult['error_message'] ?? null
            );
        }

        $queued = count(array_filter($results, static fn($result) => $result['status'] === 'queued'));
        return [
            'request_id' => $requestId,
            'queued' => $queued,
            'failed' => count($results) - $queued,
            'results' => $results,
        ];
    }

    private function result(array $member, ?string $messageId, string $status, ?string $providerMessageId, ?string $errorCode, ?string $errorMessage): array
    {
        return [
            'sms_message_id' => $messageId,
            'member_id' => (string) ($member['member_id'] ?? ''),
            'member_name' => trim((string) ($member['first_name'] ?? '') . ' ' . (string) ($member['last_name'] ?? '')),
            'status' => $status,
            'provider_message_id' => $providerMessageId,
            'error_code' => $errorCode,
            'error_message' => $errorMessage,
        ];
    }
}