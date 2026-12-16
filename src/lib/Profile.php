<?php
declare(strict_types=1);
/** Profile — reusable display-name + avatar handling. Avatar stored as a
 *  small re-encoded JPEG data URI in users.avatar_data (persists on
 *  ephemeral-disk hosts like Render; original upload is never kept). */
final class Profile
{
    public const MAX_BYTES = 2097152; // 2 MB
    public const SIZE = 256;

    public static function ensureColumn(?PDO $pdo = null): void
    {
        static $done = false;
        if ($done) return;
        $done = true;
        try {
            $pdo = $pdo ?: Database::pdo();
            $check = $pdo->prepare("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'users' AND COLUMN_NAME = 'avatar_data'");
            $check->execute();
            if ((int) $check->fetchColumn() === 0) {
                $pdo->exec("ALTER TABLE `users` ADD COLUMN `avatar_data` MEDIUMTEXT NULL");
            }
        } catch (Throwable) {
        }
    }

    public static function avatarDataUri(?array $user): string
    {
        $data = trim((string) ($user['avatar_data'] ?? ''));
        return str_starts_with($data, 'data:image/') ? $data : '';
    }

    /** Validate + centre-crop square + resize. Returns JPEG data URI. */
    public static function processUpload(array $file): string
    {
        if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            throw new RuntimeException('Photo upload failed. Please try again.');
        }
        if ((int) ($file['size'] ?? 0) > self::MAX_BYTES) {
            throw new RuntimeException('Photo is too large (2 MB max).');
        }
        $tmp = (string) ($file['tmp_name'] ?? '');
        $info = $tmp !== '' ? @getimagesize($tmp) : false;
        $allowed = [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_WEBP, IMAGETYPE_GIF];
        if ($info === false || !in_array($info[2], $allowed, true)) {
            throw new RuntimeException('Please upload a JPG, PNG, WebP or GIF image.');
        }
        if (!function_exists('imagecreatetruecolor')) {
            throw new RuntimeException('Image processing is not available on this server (GD missing).');
        }
        $src = match ($info[2]) {
            IMAGETYPE_JPEG => @imagecreatefromjpeg($tmp),
            IMAGETYPE_PNG => @imagecreatefrompng($tmp),
            IMAGETYPE_WEBP => function_exists('imagecreatefromwebp') ? @imagecreatefromwebp($tmp) : false,
            IMAGETYPE_GIF => @imagecreatefromgif($tmp),
            default => false,
        };
        if ($src === false) {
            throw new RuntimeException('Could not read that image. Try a different photo.');
        }
        $w = imagesx($src); $h = imagesy($src); $side = min($w, $h);
        $dst = imagecreatetruecolor(self::SIZE, self::SIZE);
        $white = imagecolorallocate($dst, 255, 255, 255);
        imagefill($dst, 0, 0, $white);
        imagecopyresampled($dst, $src, 0, 0, intdiv($w - $side, 2), intdiv($h - $side, 2), self::SIZE, self::SIZE, $side, $side);
        ob_start(); imagejpeg($dst, null, 82); $jpeg = (string) ob_get_clean();
        imagedestroy($src); imagedestroy($dst);
        return 'data:image/jpeg;base64,' . base64_encode($jpeg);
    }
}
