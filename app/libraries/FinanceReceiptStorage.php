<?php

class FinanceReceiptStorage
{
    private const MAX_BYTES = 10485760;
    private const ALLOWED_MIME_TYPES = [
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
        'image/webp' => 'webp',
        'application/pdf' => 'pdf',
    ];

    public static function store(array $upload, string $tenantId): array
    {
        if (!isset($upload['error'], $upload['tmp_name'], $upload['size']) || is_array($upload['tmp_name'])) {
            throw new InvalidArgumentException('Invalid receipt upload');
        }
        if ((int) $upload['error'] !== UPLOAD_ERR_OK) {
            throw new InvalidArgumentException(self::uploadErrorMessage((int) $upload['error']));
        }
        if ((int) $upload['size'] < 1 || (int) $upload['size'] > self::MAX_BYTES) {
            throw new InvalidArgumentException('Receipt must be no larger than 10 MB');
        }
        if (!is_uploaded_file($upload['tmp_name'])) {
            throw new InvalidArgumentException('Receipt upload was not received as an uploaded file');
        }

        $fileInfo = new finfo(FILEINFO_MIME_TYPE);
        $mimeType = $fileInfo->file($upload['tmp_name']);
        if (!isset(self::ALLOWED_MIME_TYPES[$mimeType])) {
            throw new InvalidArgumentException('Receipt must be a JPEG, PNG, WebP image, or PDF');
        }

        if (strpos($mimeType, 'image/') === 0) {
            $imageInfo = getimagesize($upload['tmp_name']);
            if ($imageInfo === false || ($imageInfo['mime'] ?? '') !== $mimeType) {
                throw new InvalidArgumentException('Uploaded receipt image is invalid');
            }
        } else {
            $handle = fopen($upload['tmp_name'], 'rb');
            $signature = $handle ? fread($handle, 5) : '';
            if (is_resource($handle)) {
                fclose($handle);
            }
            if ($signature !== '%PDF-') {
                throw new InvalidArgumentException('Uploaded receipt is not a valid PDF');
            }
        }

        $tenantDirectory = self::tenantDirectory($tenantId);
        if (!is_dir($tenantDirectory) && !mkdir($tenantDirectory, 0700, true) && !is_dir($tenantDirectory)) {
            throw new RuntimeException('Receipt storage directory could not be created');
        }
        if (!is_writable($tenantDirectory)) {
            throw new RuntimeException('Receipt storage directory is not writable');
        }

        $filename = bin2hex(random_bytes(24)) . '.' . self::ALLOWED_MIME_TYPES[$mimeType];
        $destination = $tenantDirectory . DIRECTORY_SEPARATOR . $filename;
        if (!move_uploaded_file($upload['tmp_name'], $destination)) {
            throw new RuntimeException('Receipt could not be saved');
        }
        chmod($destination, 0600);

        return ['filename' => $filename, 'mime_type' => $mimeType];
    }

    public static function pathFor(string $tenantId, string $filename): string
    {
        if (!preg_match('/^[a-f0-9]{48}\.(jpg|png|webp|pdf)$/', $filename)) {
            throw new InvalidArgumentException('Invalid receipt identifier');
        }
        return self::tenantDirectory($tenantId) . DIRECTORY_SEPARATOR . $filename;
    }

    public static function delete(string $tenantId, string $filename): void
    {
        $path = self::pathFor($tenantId, $filename);
        if (is_file($path)) {
            unlink($path);
        }
    }

    private static function tenantDirectory(string $tenantId): string
    {
        return APPROOT . '/storage/finance-receipts/' . hash('sha256', $tenantId);
    }

    private static function uploadErrorMessage(int $errorCode): string
    {
        $messages = [
            UPLOAD_ERR_INI_SIZE => 'Receipt exceeds the server upload size limit',
            UPLOAD_ERR_FORM_SIZE => 'Receipt exceeds the form upload size limit',
            UPLOAD_ERR_PARTIAL => 'Receipt upload was incomplete',
            UPLOAD_ERR_NO_FILE => 'No receipt was uploaded',
            UPLOAD_ERR_NO_TMP_DIR => 'Server upload temporary directory is unavailable',
            UPLOAD_ERR_CANT_WRITE => 'Server could not receive the receipt file',
            UPLOAD_ERR_EXTENSION => 'Server rejected the receipt file',
        ];
        return $messages[$errorCode] ?? 'Receipt upload failed';
    }
}
