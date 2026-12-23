<?php
declare(strict_types=1);
/** Profile — reusable display-name + avatar handling. Avatar stored as a
 *  small sanitised JPEG data URI in users.avatar_data (persists on
 *  ephemeral-disk hosts like Render; original upload is never kept).
 *  All image validation/processing lives in ImageUpload so it works
 *  with GD, Imagick, or neither (browser-cropped JPEG + pure-PHP strip). */
final class Profile
{
    public const MAX_BYTES = ImageUpload::AVATAR_MAX_BYTES;
    public const SIZE = ImageUpload::AVATAR_SIZE;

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
        // Only ever render a strictly-validated JPEG data URI — a tampered
        // row (e.g. data:image/svg+xml) must never reach the page.
        return ImageUpload::isSafeAvatarDataUri($data) ? $data : '';
    }

    /** Validate + centre-crop square + resize. Returns JPEG data URI. */
    public static function processUpload(array $file): string
    {
        return ImageUpload::avatarFromUpload($file);
    }

    /** Browser-canvas processed 256px JPEG (no-GD servers). */
    public static function processClientData(string $data): string
    {
        return ImageUpload::avatarFromClientData($data);
    }
}
