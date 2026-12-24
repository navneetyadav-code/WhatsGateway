<?php

declare(strict_types=1);

/**
 * Streaming chunked AES-256-GCM file encryption for backups.
 *
 * Format: header "WGBK1" + 16-byte HKDF salt, then frames of
 * [1B flags][4B big-endian ciphertext length][12B nonce][16B tag][ciphertext].
 * Plaintext is processed in 1 MiB chunks. Each chunk's AAD binds the header,
 * the chunk index and the final-chunk flag, so truncation, reordering and
 * tampering all fail authentication. The key is derived with HKDF-SHA256
 * from BACKUP_ENCRYPTION_KEY material, which must never be APP_KEY.
 */
final class BackupCipher
{
    public const MAGIC = 'WGBK1';
    public const CHUNK_SIZE = 1048576; // 1 MiB
    private const SALT_LEN = 16;
    private const NONCE_LEN = 12;
    private const TAG_LEN = 16;
    private const PLACEHOLDERS = [
        'change-this-worker-token-before-production',
        'generate-a-strong-secret-token-here',
        'generate-a-strong-secret-token-32-chars-long',
        'generate-a-strong-32-char-encryption-key-for-credentials-at-rest',
        'generate-a-separate-backup-encryption-key-32-chars-minimum',
        'change-me',
        'placeholder',
    ];

    /**
     * Validate backup key material. Returns an error string or null when usable.
     * In production a missing/short/placeholder key, or reuse of APP_KEY, is refused.
     */
    public static function validateKeyMaterial(?string $key, string $appEnv, ?string $appKey = null): ?string
    {
        $key = trim((string) $key);
        if ($key === '') {
            return $appEnv === 'production'
                ? 'BACKUP_ENCRYPTION_KEY is not set; refusing to create an unencrypted backup in production.'
                : null;
        }
        if (strlen($key) < 32) {
            return 'BACKUP_ENCRYPTION_KEY must be at least 32 characters.';
        }
        if (in_array($key, self::PLACEHOLDERS, true)) {
            return 'BACKUP_ENCRYPTION_KEY is still a placeholder value.';
        }
        if ($appKey !== null && trim($appKey) !== '' && hash_equals(trim($appKey), $key)) {
            return 'BACKUP_ENCRYPTION_KEY must differ from APP_KEY; store them separately.';
        }
        return null;
    }

    private static function deriveKey(string $keyMaterial, string $salt): string
    {
        return hash_hkdf('sha256', $keyMaterial, 32, 'whatsgateway-backup-v1', $salt);
    }

    private static function writeAll($handle, string $data): void
    {
        $offset = 0;
        $length = strlen($data);
        while ($offset < $length) {
            $written = fwrite($handle, substr($data, $offset));
            if ($written === false || $written === 0) {
                throw new RuntimeException('Failed writing backup file (disk full or I/O error).');
            }
            $offset += $written;
        }
    }

    private static function readExact($handle, int $length): string
    {
        $data = '';
        while (strlen($data) < $length) {
            $chunk = fread($handle, $length - strlen($data));
            if ($chunk === false) {
                throw new RuntimeException('Failed reading backup file.');
            }
            if ($chunk === '') {
                break;
            }
            $data .= $chunk;
        }
        return $data;
    }

    /** Encrypt $inPath to $outPath (written as-is; caller handles .partial/rename). */
    public static function encryptFile(string $inPath, string $outPath, string $keyMaterial): void
    {
        $in = fopen($inPath, 'rb');
        if ($in === false) {
            throw new RuntimeException("Cannot open {$inPath} for reading.");
        }
        $out = fopen($outPath, 'wb');
        if ($out === false) {
            fclose($in);
            throw new RuntimeException("Cannot open {$outPath} for writing.");
        }
        try {
            $salt = random_bytes(self::SALT_LEN);
            $header = self::MAGIC . $salt;
            $key = self::deriveKey($keyMaterial, $salt);
            self::writeAll($out, $header);

            // One-chunk lookahead so the final chunk can be flagged in its AAD.
            $current = self::readExact($in, self::CHUNK_SIZE);
            $index = 0;
            while (true) {
                $next = feof($in) ? '' : self::readExact($in, self::CHUNK_SIZE);
                $isFinal = ($next === '');
                $nonce = random_bytes(self::NONCE_LEN);
                $tag = '';
                $aad = $header . pack('J', $index) . ($isFinal ? "\x01" : "\x00");
                $ciphertext = openssl_encrypt(
                    $current,
                    'aes-256-gcm',
                    $key,
                    OPENSSL_RAW_DATA,
                    $nonce,
                    $tag,
                    $aad,
                    self::TAG_LEN
                );
                if ($ciphertext === false) {
                    throw new RuntimeException('Backup encryption failed.');
                }
                self::writeAll(
                    $out,
                    ($isFinal ? "\x01" : "\x00") . pack('N', strlen($ciphertext)) . $nonce . $tag . $ciphertext
                );
                if ($isFinal) {
                    break;
                }
                $current = $next;
                $index++;
            }
            if (!fflush($out)) {
                throw new RuntimeException('Failed flushing backup file.');
            }
        } finally {
            fclose($in);
            fclose($out);
        }
    }

    /** Decrypt $inPath to $outPath. Throws on tamper, truncation, reorder or wrong key. */
    public static function decryptFile(string $inPath, string $outPath, string $keyMaterial): void
    {
        $in = fopen($inPath, 'rb');
        if ($in === false) {
            throw new RuntimeException("Cannot open {$inPath} for reading.");
        }
        $out = fopen($outPath, 'wb');
        if ($out === false) {
            fclose($in);
            throw new RuntimeException("Cannot open {$outPath} for writing.");
        }
        try {
            $header = self::readExact($in, strlen(self::MAGIC) + self::SALT_LEN);
            if (strlen($header) !== strlen(self::MAGIC) + self::SALT_LEN
                || !str_starts_with($header, self::MAGIC)) {
                throw new RuntimeException('Not a WhatsGateway encrypted backup (bad header).');
            }
            $key = self::deriveKey($keyMaterial, substr($header, strlen(self::MAGIC)));
            $index = 0;
            $sawFinal = false;
            while (true) {
                $frameHead = self::readExact($in, 5);
                if ($frameHead === '') {
                    break;
                }
                if (strlen($frameHead) !== 5) {
                    throw new RuntimeException('Encrypted backup is truncated (frame header).');
                }
                $isFinal = $frameHead[0] === "\x01";
                if (!$isFinal && $frameHead[0] !== "\x00") {
                    throw new RuntimeException('Encrypted backup is corrupt (frame flags).');
                }
                $length = unpack('N', substr($frameHead, 1, 4))[1];
                if ($length > self::CHUNK_SIZE) {
                    throw new RuntimeException('Encrypted backup is corrupt (chunk too large).');
                }
                $nonceTag = self::readExact($in, self::NONCE_LEN + self::TAG_LEN);
                $ciphertext = self::readExact($in, $length);
                if (strlen($nonceTag) !== self::NONCE_LEN + self::TAG_LEN
                    || strlen($ciphertext) !== $length) {
                    throw new RuntimeException('Encrypted backup is truncated (chunk body).');
                }
                $aad = $header . pack('J', $index) . ($isFinal ? "\x01" : "\x00");
                $plaintext = openssl_decrypt(
                    $ciphertext,
                    'aes-256-gcm',
                    $key,
                    OPENSSL_RAW_DATA,
                    substr($nonceTag, 0, self::NONCE_LEN),
                    substr($nonceTag, self::NONCE_LEN),
                    $aad
                );
                if ($plaintext === false) {
                    throw new RuntimeException(
                        'Backup decryption failed: wrong BACKUP_ENCRYPTION_KEY or corrupt/tampered file.'
                    );
                }
                self::writeAll($out, $plaintext);
                $index++;
                if ($isFinal) {
                    $sawFinal = true;
                    if (self::readExact($in, 1) !== '') {
                        throw new RuntimeException('Encrypted backup has trailing data after final chunk.');
                    }
                    break;
                }
            }
            if (!$sawFinal) {
                throw new RuntimeException('Encrypted backup is truncated (no final chunk).');
            }
            if (!fflush($out)) {
                throw new RuntimeException('Failed flushing decrypted backup.');
            }
        } finally {
            fclose($in);
            fclose($out);
        }
    }
}
