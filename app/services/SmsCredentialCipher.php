<?php

class SmsCredentialCipher
{
    private $key;

    public function __construct(?string $encodedKey = null)
    {
        $encodedKey = $encodedKey ?? (defined('SMS_CREDENTIAL_ENCRYPTION_KEY') ? (string) SMS_CREDENTIAL_ENCRYPTION_KEY : '');
        $key = base64_decode($encodedKey, true);
        if ($key === false || strlen($key) !== 32) {
            throw new RuntimeException('SMS_CREDENTIAL_ENCRYPTION_KEY must be base64-encoded 32-byte key material.');
        }
        $this->key = $key;
    }

    public function encrypt(string $plaintext, string $tenantId): array
    {
        if (trim($tenantId) === '') {
            throw new InvalidArgumentException('A tenant ID is required to encrypt an SMS credential.');
        }
        $iv = random_bytes(12);
        $tag = '';
        $ciphertext = openssl_encrypt($plaintext, 'aes-256-gcm', $this->key, OPENSSL_RAW_DATA, $iv, $tag, $tenantId);
        if ($ciphertext === false) {
            throw new RuntimeException('Could not encrypt the SMS provider credential.');
        }
        return [
            'ciphertext' => base64_encode($ciphertext),
            'iv' => base64_encode($iv),
            'tag' => base64_encode($tag),
        ];
    }

    public function decrypt(string $ciphertext, string $iv, string $tag, string $tenantId): string
    {
        if (trim($tenantId) === '') {
            throw new InvalidArgumentException('A tenant ID is required to decrypt an SMS credential.');
        }
        $plaintext = openssl_decrypt(
            base64_decode($ciphertext, true),
            'aes-256-gcm',
            $this->key,
            OPENSSL_RAW_DATA,
            base64_decode($iv, true),
            base64_decode($tag, true),
            $tenantId
        );
        if ($plaintext === false) {
            throw new RuntimeException('The tenant SMS gateway credential could not be decrypted. Verify SMS_CREDENTIAL_ENCRYPTION_KEY.');
        }
        return $plaintext;
    }
}