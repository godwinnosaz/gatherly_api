<?php

class SmsProviderFactory implements SmsProviderFactoryInterface
{
    private $credentialCipher;
    private $transports;

    public function __construct(?SmsCredentialCipher $credentialCipher = null, array $transports = [])
    {
        $this->credentialCipher = $credentialCipher ?? new SmsCredentialCipher();
        $this->transports = $transports;
    }

    public function create(array $gateway): SmsProviderInterface
    {
        $provider = strtolower(trim((string) ($gateway['provider'] ?? '')));
        if ($provider !== 'httpsms') {
            throw new RuntimeException('The configured tenant SMS provider is not supported.');
        }
        if (empty($gateway['enabled'])) {
            throw new RuntimeException('The tenant SMS gateway is disabled. Enable it in SMS settings.');
        }

        $credential = $this->credentialCipher->decrypt(
            (string) ($gateway['credential_ciphertext'] ?? ''),
            (string) ($gateway['credential_iv'] ?? ''),
            (string) ($gateway['credential_tag'] ?? ''),
            (string) ($gateway['tenant_id'] ?? '')
        );
        return new HttpSmsProvider([
            'api_key' => $credential,
            'from' => (string) ($gateway['sender_identity'] ?? ''),
            'api_url' => (string) ($gateway['api_url'] ?? 'https://api.httpsms.com/v1/messages/send'),
        ], $this->transports['httpsms'] ?? null);
    }
}