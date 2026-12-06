<?php

class ImageAssetStorage
{
    private const MAX_BYTES = 5242880;
    private const MAX_PIXELS = 20000000;
    private const MAX_DIMENSION = 6000;

    public static function storeLogo(array $upload)
    {
        if (!isset($upload['error'], $upload['tmp_name'], $upload['size']) || is_array($upload['tmp_name'])) {
            throw new InvalidArgumentException('Invalid logo upload');
        }
        if ($upload['error'] !== UPLOAD_ERR_OK) {
            throw new InvalidArgumentException(self::uploadErrorMessage((int) $upload['error']));
        }
        if ((int) $upload['size'] < 1 || (int) $upload['size'] > self::MAX_BYTES) {
            throw new InvalidArgumentException('Logo must be no larger than 5 MB');
        }
        if (!is_uploaded_file($upload['tmp_name'])) {
            throw new InvalidArgumentException('Logo upload was not received as an uploaded file');
        }

        $info = getimagesize($upload['tmp_name']);
        if ($info === false || empty($info['mime'])) {
            throw new InvalidArgumentException('Uploaded file is not a valid image');
        }

        $allowedMimeTypes = ['image/jpeg', 'image/png', 'image/webp'];
        $finfo = new finfo(FILEINFO_MIME_TYPE);
        $mimeType = $finfo->file($upload['tmp_name']);
        if (!in_array($mimeType, $allowedMimeTypes, true) || $info['mime'] !== $mimeType) {
            throw new InvalidArgumentException('Logo must be a valid JPEG, PNG, or WebP image');
        }

        $width = (int) $info[0];
        $height = (int) $info[1];
        if ($width < 1 || $height < 1 || $width > self::MAX_DIMENSION || $height > self::MAX_DIMENSION || ($width * $height) > self::MAX_PIXELS) {
            throw new InvalidArgumentException('Logo image dimensions exceed the allowed limit');
        }

        $directory = dirname(APPROOT) . '/public/assets/uploads/logos';
        if (!is_dir($directory) && !mkdir($directory, 0755, true) && !is_dir($directory)) {
            throw new RuntimeException('Logo storage directory could not be created');
        }
        if (!is_writable($directory)) {
            throw new RuntimeException('Logo storage directory is not writable');
        }

        $imageProcessor = self::findImageProcessor();
        if ($imageProcessor === null) {
            throw new RuntimeException('Image sanitization is unavailable: install ImageMagick or enable PHP GD');
        }

        $filename = bin2hex(random_bytes(24)) . '.png';
        $destination = $directory . '/' . $filename;
        $temporaryOutput = tempnam($directory, '.logo-');
        if ($temporaryOutput === false) {
            throw new RuntimeException('Temporary logo file could not be created');
        }

        try {
            self::sanitizeWithImageMagick($imageProcessor, $upload['tmp_name'], $temporaryOutput);
            if (!is_file($temporaryOutput) || filesize($temporaryOutput) < 1) {
                throw new RuntimeException('Sanitized logo file is empty');
            }

            $outputInfo = getimagesize($temporaryOutput);
            if ($outputInfo === false || $outputInfo['mime'] !== 'image/png') {
                throw new RuntimeException('Sanitized logo is not a valid PNG');
            }
            if (!chmod($temporaryOutput, 0644) || !rename($temporaryOutput, $destination)) {
                throw new RuntimeException('Sanitized logo could not be saved');
            }
        } catch (Throwable $e) {
            if (is_file($temporaryOutput)) {
                unlink($temporaryOutput);
            }
            throw $e;
        }

        $baseUrl = rtrim(URLROOT, '/');
        return [
            'path' => $destination,
            'url' => $baseUrl . '/assets/uploads/logos/' . rawurlencode($filename)
        ];
    }

    private static function findImageProcessor()
    {
        foreach (['/usr/bin/magick', '/usr/local/bin/magick', '/sbin/magick', '/usr/bin/convert', '/usr/local/bin/convert', '/sbin/convert'] as $binary) {
            if (is_executable($binary)) {
                return $binary;
            }
        }
        return null;
    }

    private static function sanitizeWithImageMagick($binary, $source, $destination)
    {
        $command = [
            $binary,
            '-limit', 'memory', '128MiB',
            '-limit', 'map', '256MiB',
            $source,
            '-auto-orient',
            '-strip',
            '-thumbnail', '2048x2048>',
            '-define', 'png:exclude-chunks=all',
            'PNG32:' . $destination
        ];
        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w']
        ];
        $process = proc_open($command, $descriptors, $pipes, null, null, ['bypass_shell' => true]);
        if (!is_resource($process)) {
            throw new RuntimeException('Image sanitization process could not start');
        }

        fclose($pipes[0]);
        stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        $diagnostic = stream_get_contents($pipes[2]);
        fclose($pipes[2]);
        $exitCode = proc_close($process);
        if ($exitCode !== 0) {
            error_log('Logo image sanitization failed with ImageMagick exit code ' . $exitCode . ': ' . substr((string) $diagnostic, 0, 500));
            throw new RuntimeException('Logo image could not be sanitized');
        }
    }

    private static function uploadErrorMessage($errorCode)
    {
        $messages = [
            UPLOAD_ERR_INI_SIZE => 'Logo exceeds the server upload size limit',
            UPLOAD_ERR_FORM_SIZE => 'Logo exceeds the form upload size limit',
            UPLOAD_ERR_PARTIAL => 'Logo upload was incomplete',
            UPLOAD_ERR_NO_FILE => 'No logo file was uploaded',
            UPLOAD_ERR_NO_TMP_DIR => 'Server upload temporary directory is unavailable',
            UPLOAD_ERR_CANT_WRITE => 'Server could not receive the logo file',
            UPLOAD_ERR_EXTENSION => 'Server rejected the logo upload'
        ];
        return $messages[$errorCode] ?? 'Logo upload failed';
    }

    public static function storeEventFlyer(array $upload)
    {
        if (!isset($upload['error'], $upload['tmp_name'], $upload['size']) || is_array($upload['tmp_name'])) {
            throw new InvalidArgumentException('Invalid event flyer upload');
        }
        if ($upload['error'] !== UPLOAD_ERR_OK) {
            throw new InvalidArgumentException(self::uploadErrorMessage((int) $upload['error']));
        }
        if ((int) $upload['size'] < 1 || (int) $upload['size'] > self::MAX_BYTES) {
            throw new InvalidArgumentException('Event flyer must be no larger than 5 MB');
        }
        if (!is_uploaded_file($upload['tmp_name'])) {
            throw new InvalidArgumentException('Event flyer upload was not received as an uploaded file');
        }

        $info = getimagesize($upload['tmp_name']);
        if ($info === false || empty($info['mime'])) {
            throw new InvalidArgumentException('Uploaded file is not a valid image');
        }
        $allowedMimeTypes = [
            'image/jpeg' => 'jpg',
            'image/png' => 'png',
            'image/webp' => 'webp',
        ];
        $finfo = new finfo(FILEINFO_MIME_TYPE);
        $mimeType = $finfo->file($upload['tmp_name']);
        if (!isset($allowedMimeTypes[$mimeType]) || $info['mime'] !== $mimeType) {
            throw new InvalidArgumentException('Event flyer must be a valid JPEG, PNG, or WebP image');
        }

        $width = (int) $info[0];
        $height = (int) $info[1];
        if ($width < 1 || $height < 1 || $width > self::MAX_DIMENSION || $height > self::MAX_DIMENSION || ($width * $height) > self::MAX_PIXELS) {
            throw new InvalidArgumentException('Event flyer dimensions exceed the allowed limit');
        }

        $directory = dirname(APPROOT) . '/public/assets/uploads/events';
        if (!is_dir($directory) && !mkdir($directory, 0755, true) && !is_dir($directory)) {
            throw new RuntimeException('Event flyer storage directory could not be created');
        }
        if (!is_writable($directory)) {
            throw new RuntimeException('Event flyer storage directory is not writable');
        }

        $filename = bin2hex(random_bytes(24)) . '.' . $allowedMimeTypes[$mimeType];
        $destination = $directory . '/' . $filename;
        $processor = self::findImageProcessor();

        if ($processor !== null) {
            $temporaryOutput = tempnam($directory, '.event-');
            if ($temporaryOutput === false) {
                throw new RuntimeException('Temporary event flyer file could not be created');
            }
            try {
                self::sanitizeWithImageMagick($processor, $upload['tmp_name'], $temporaryOutput);
                $outputInfo = is_file($temporaryOutput) ? getimagesize($temporaryOutput) : false;
                if ($outputInfo === false || $outputInfo['mime'] !== 'image/png' || filesize($temporaryOutput) < 1) {
                    throw new RuntimeException('Sanitized event flyer is invalid');
                }
                $filename = bin2hex(random_bytes(24)) . '.png';
                $destination = $directory . '/' . $filename;
                if (!chmod($temporaryOutput, 0644) || !rename($temporaryOutput, $destination)) {
                    throw new RuntimeException('Sanitized event flyer could not be saved');
                }
            } catch (Throwable $e) {
                if (is_file($temporaryOutput)) unlink($temporaryOutput);
                throw $e;
            }
        } else {
            // Raster-only MIME validation, strict size/dimension limits and an opaque filename
            // allow local XAMPP installations without GD/ImageMagick to accept flyers.
            if (!move_uploaded_file($upload['tmp_name'], $destination)) {
                throw new RuntimeException('Event flyer could not be saved');
            }
            if (!chmod($destination, 0644)) {
                unlink($destination);
                throw new RuntimeException('Event flyer permissions could not be set');
            }
        }

        return [
            'path' => $destination,
            'url' => rtrim(URLROOT, '/') . '/assets/uploads/events/' . rawurlencode($filename)
        ];
    }
}
