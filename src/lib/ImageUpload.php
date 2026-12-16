<?php
declare(strict_types=1);

/**
 * ImageUpload — reusable, security-first image validation + avatar processing.
 *
 * Works with or without GD/Imagick on the server:
 *   1. GD available      -> decode, centre-crop, resize, re-encode JPEG.
 *   2. Imagick available -> same, via Imagick (auto-orient + strip).
 *   3. Neither (e.g. some Render images) -> the browser canvas sends an
 *      already cropped 256px JPEG; the server strictly validates it and
 *      strips every JPEG APPn/COM segment (EXIF, comments, embedded
 *      payloads) with a pure-PHP segment parser. No original file, user
 *      filename, SVG or metadata is ever stored.
 *
 * Security rules enforced here for every image path:
 *  - real content sniffing (getimagesize + finfo must agree), never the
 *    client-supplied name/type/extension;
 *  - whitelist only: JPEG, PNG, WebP, GIF (SVG is always rejected — XSS);
 *  - byte-size, dimension and pixel-count limits (decompression bombs);
 *  - re-encode or segment-strip so EXIF/polyglot payloads cannot survive;
 *  - generic error messages (no server internals leaked).
 */
final class ImageUpload
{
    public const AVATAR_SIZE = 256;
    public const AVATAR_MAX_BYTES = 2097152;   // 2 MB original upload
    public const CLIENT_MAX_BYTES = 262144;    // 256 KB browser-processed JPEG
    public const MAX_DIMENSION = 8192;
    public const MAX_PIXELS = 24000000;        // ~24 MP decode ceiling

    private const ALLOWED = [
        IMAGETYPE_JPEG => 'image/jpeg',
        IMAGETYPE_PNG  => 'image/png',
        IMAGETYPE_WEBP => 'image/webp',
        IMAGETYPE_GIF  => 'image/gif',
    ];

    /**
     * Validate raw image bytes by content. Returns
     * ['type'=>IMAGETYPE_*, 'mime'=>string, 'width'=>int, 'height'=>int].
     */
    public static function validateBytes(string $binary, int $maxBytes): array
    {
        $size = strlen($binary);
        if ($size === 0 || $size > $maxBytes) {
            throw new RuntimeException($maxBytes >= 1048576 ? 'Photo is too large (' . intdiv($maxBytes, 1048576) . ' MB max).' : 'Photo is too large.');
        }
        $info = @getimagesizefromstring($binary);
        if ($info === false || !isset(self::ALLOWED[$info[2]])) {
            throw new RuntimeException('Please upload a JPG, PNG, WebP or GIF image.');
        }
        $width = (int) $info[0];
        $height = (int) $info[1];
        if ($width < 1 || $height < 1
            || $width > self::MAX_DIMENSION || $height > self::MAX_DIMENSION
            || $width * $height > self::MAX_PIXELS) {
            throw new RuntimeException('That image is too large. Please use a smaller photo.');
        }
        // Second opinion: finfo magic bytes must agree with the header parse.
        if (class_exists('finfo')) {
            $mime = (new finfo(FILEINFO_MIME_TYPE))->buffer($binary);
            if ($mime !== self::ALLOWED[$info[2]]) {
                throw new RuntimeException('Please upload a JPG, PNG, WebP or GIF image.');
            }
        }
        return ['type' => $info[2], 'mime' => self::ALLOWED[$info[2]], 'width' => $width, 'height' => $height];
    }

    /** Read + validate a $_FILES entry. Returns raw bytes. */
    public static function readUploadedFile(array $file, int $maxBytes): string
    {
        if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            throw new RuntimeException('Photo upload failed. Please try again.');
        }
        $tmp = (string) ($file['tmp_name'] ?? '');
        // In a web SAPI the temp file must be a genuine HTTP upload; the CLI
        // allowance exists only so the test suite can use fixture files.
        $genuine = $tmp !== '' && (is_uploaded_file($tmp)
            || (PHP_SAPI === 'cli' && is_file($tmp)));
        if (!$genuine) {
            throw new RuntimeException('Photo upload failed. Please try again.');
        }
        $actual = filesize($tmp);
        if ($actual === false || $actual === 0 || $actual > $maxBytes) {
            throw new RuntimeException('Photo is too large (' . max(1, intdiv($maxBytes, 1048576)) . ' MB max).');
        }
        $binary = file_get_contents($tmp);
        if ($binary === false) {
            throw new RuntimeException('Photo upload failed. Please try again.');
        }
        return $binary;
    }

    /**
     * Full avatar pipeline from a $_FILES entry -> JPEG data URI.
     * Falls back gracefully when the server has no image extension: a
     * small square JPEG (what the browser canvas produces) is sanitised
     * in pure PHP; anything else gets a clear, generic message.
     */
    public static function avatarFromUpload(array $file): string
    {
        $binary = self::readUploadedFile($file, self::AVATAR_MAX_BYTES);
        return self::avatarFromBytes($binary);
    }

    /**
     * Avatar pipeline from the browser-processed payload
     * ("data:image/jpeg;base64,..." from canvas.toBlob). The client work
     * is never trusted: format, size, dimensions and JPEG structure are
     * all re-validated and metadata segments stripped server-side.
     */
    public static function avatarFromClientData(string $data): string
    {
        $data = trim($data);
        if (!preg_match('#^data:image/jpeg;base64,([A-Za-z0-9+/]+={0,2})$#', $data, $m)) {
            throw new RuntimeException('Photo upload failed. Please try again.');
        }
        $binary = base64_decode($m[1], true);
        if ($binary === false) {
            throw new RuntimeException('Photo upload failed. Please try again.');
        }
        $meta = self::validateBytes($binary, self::CLIENT_MAX_BYTES);
        if ($meta['type'] !== IMAGETYPE_JPEG
            || $meta['width'] !== $meta['height']
            || $meta['width'] < 64 || $meta['width'] > 512) {
            throw new RuntimeException('Photo upload failed. Please try again.');
        }
        // Prefer a full server re-encode when possible; otherwise strip.
        $jpeg = self::reencodeAvatar($binary, $meta) ?? self::stripJpegMetadata($binary);
        return 'data:image/jpeg;base64,' . base64_encode($jpeg);
    }

    public static function avatarFromBytes(string $binary): string
    {
        $meta = self::validateBytes($binary, self::AVATAR_MAX_BYTES);
        $jpeg = self::reencodeAvatar($binary, $meta);
        if ($jpeg === null) {
            // No GD/Imagick: only an already-small square JPEG can be made
            // safe without decoding. The settings page produces exactly
            // that in the browser, so normal uploads still succeed.
            if ($meta['type'] === IMAGETYPE_JPEG
                && $meta['width'] === $meta['height']
                && $meta['width'] <= 512
                && strlen($binary) <= self::CLIENT_MAX_BYTES) {
                $jpeg = self::stripJpegMetadata($binary);
            } else {
                throw new RuntimeException('Could not process that photo here. Please try again from the settings page.');
            }
        }
        return 'data:image/jpeg;base64,' . base64_encode($jpeg);
    }

    /** GD -> Imagick re-encode. Null when neither extension exists. */
    private static function reencodeAvatar(string $binary, array $meta): ?string
    {
        if (function_exists('imagecreatefromstring') && function_exists('imagecreatetruecolor')) {
            return self::reencodeWithGd($binary, $meta);
        }
        if (class_exists('Imagick')) {
            return self::reencodeWithImagick($binary);
        }
        return null;
    }

    private static function reencodeWithGd(string $binary, array $meta): string
    {
        $src = @imagecreatefromstring($binary);
        if ($src === false) {
            throw new RuntimeException('Could not read that image. Try a different photo.');
        }
        // Honour EXIF orientation before it is stripped by re-encoding.
        if ($meta['type'] === IMAGETYPE_JPEG && function_exists('exif_read_data')) {
            $tmp = tempnam(sys_get_temp_dir(), 'wg_img_');
            if ($tmp !== false) {
                file_put_contents($tmp, $binary);
                $exif = @exif_read_data($tmp);
                unlink($tmp);
                $angle = match ((int) ($exif['Orientation'] ?? 1)) {
                    3 => 180, 6 => -90, 8 => 90, default => 0,
                };
                if ($angle !== 0) {
                    $rotated = imagerotate($src, $angle, 0);
                    if ($rotated !== false) {
                        imagedestroy($src);
                        $src = $rotated;
                    }
                }
            }
        }
        $w = imagesx($src);
        $h = imagesy($src);
        $side = min($w, $h);
        $dst = imagecreatetruecolor(self::AVATAR_SIZE, self::AVATAR_SIZE);
        $white = imagecolorallocate($dst, 255, 255, 255);
        imagefill($dst, 0, 0, $white);
        imagecopyresampled(
            $dst, $src, 0, 0,
            intdiv($w - $side, 2), intdiv($h - $side, 2),
            self::AVATAR_SIZE, self::AVATAR_SIZE, $side, $side
        );
        ob_start();
        imagejpeg($dst, null, 82);
        $jpeg = (string) ob_get_clean();
        imagedestroy($src);
        imagedestroy($dst);
        if ($jpeg === '') {
            throw new RuntimeException('Could not process that photo. Try a different one.');
        }
        return $jpeg;
    }

    private static function reencodeWithImagick(string $binary): string
    {
        try {
            $img = new Imagick();
            $img->readImageBlob($binary);
            $img->autoOrient();
            $img->stripImage(); // EXIF / profiles / comments
            $img->cropThumbnailImage(self::AVATAR_SIZE, self::AVATAR_SIZE);
            $img->setImageFormat('jpeg');
            $img->setImageCompressionQuality(82);
            $jpeg = $img->getImageBlob();
            $img->clear();
        } catch (Throwable) {
            throw new RuntimeException('Could not read that image. Try a different photo.');
        }
        if ($jpeg === '') {
            throw new RuntimeException('Could not process that photo. Try a different one.');
        }
        return $jpeg;
    }

    /**
     * Pure-PHP JPEG sanitiser: rebuilds the file keeping only structural
     * segments (quantisation, Huffman, frame, scan). Every APPn segment
     * (EXIF/GPS, XMP, ICC, JFIF extensions) and comment is dropped, and
     * any trailing bytes after EOI (polyglot payloads) are rejected.
     */
    public static function stripJpegMetadata(string $binary): string
    {
        $len = strlen($binary);
        if ($len < 4 || $binary[0] !== "\xFF" || $binary[1] !== "\xD8") {
            throw new RuntimeException('Could not read that image. Try a different photo.');
        }
        $out = "\xFF\xD8";
        $pos = 2;
        $sawFrame = false;
        while ($pos < $len) {
            if ($binary[$pos] !== "\xFF") {
                throw new RuntimeException('Could not read that image. Try a different photo.');
            }
            // Skip padding 0xFF bytes before the marker code.
            while ($pos < $len && $binary[$pos] === "\xFF") {
                $pos++;
            }
            if ($pos >= $len) {
                break;
            }
            $marker = ord($binary[$pos]);
            $pos++;
            if ($marker === 0xD9) { // EOI — must be the very end.
                if ($pos !== $len || !$sawFrame) {
                    throw new RuntimeException('Could not read that image. Try a different photo.');
                }
                return $out . "\xFF\xD9";
            }
            if ($marker === 0x01 || ($marker >= 0xD0 && $marker <= 0xD7)) {
                continue; // standalone markers carry no payload
            }
            if ($pos + 2 > $len) {
                throw new RuntimeException('Could not read that image. Try a different photo.');
            }
            $segLen = (ord($binary[$pos]) << 8) | ord($binary[$pos + 1]);
            if ($segLen < 2 || $pos + $segLen > $len) {
                throw new RuntimeException('Could not read that image. Try a different photo.');
            }
            $segment = substr($binary, $pos, $segLen);
            if ($marker === 0xDA) { // SOS: header + entropy-coded scan to EOI
                if (!$sawFrame) {
                    throw new RuntimeException('Could not read that image. Try a different photo.');
                }
                $scan = substr($binary, $pos + $segLen);
                if (!str_ends_with($scan, "\xFF\xD9")) {
                    throw new RuntimeException('Could not read that image. Try a different photo.');
                }
                return $out . "\xFF\xDA" . $segment . $scan;
            }
            $isAppOrComment = ($marker >= 0xE0 && $marker <= 0xEF) || $marker === 0xFE;
            if (!$isAppOrComment) {
                if ($marker >= 0xC0 && $marker <= 0xCF && $marker !== 0xC4 && $marker !== 0xC8 && $marker !== 0xCC) {
                    $sawFrame = true; // SOF0..SOF15 (not DHT/JPG/DAC)
                }
                $out .= "\xFF" . chr($marker) . $segment;
            }
            $pos += $segLen;
        }
        throw new RuntimeException('Could not read that image. Try a different photo.');
    }

    /** Strict check before a stored avatar is ever rendered. */
    public static function isSafeAvatarDataUri(string $data): bool
    {
        if (strlen($data) > 400000) {
            return false;
        }
        if (!preg_match('#^data:image/jpeg;base64,([A-Za-z0-9+/]+={0,2})$#', $data, $m)) {
            return false;
        }
        $binary = base64_decode($m[1], true);
        if ($binary === false) {
            return false;
        }
        try {
            $meta = self::validateBytes($binary, self::CLIENT_MAX_BYTES * 2);
        } catch (RuntimeException) {
            return false;
        }
        return $meta['type'] === IMAGETYPE_JPEG
            && $meta['width'] <= 512 && $meta['height'] <= 512;
    }
}
