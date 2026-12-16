<?php
declare(strict_types=1);

function img_assert(bool $cond, string $msg): void
{
    if (!$cond) {
        fwrite(STDERR, "FAIL: {$msg}\n");
        exit(1);
    }
}

require_once dirname(__DIR__) . '/src/bootstrap.php';

echo "Running image upload tests (no-GD fallback + security)...\n";

// 1x1 PNG and a real JPEG fixture generated without GD assumptions:
// use a tiny valid JPEG (1x1) embedded as base64.
$png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNkYAAAAAYAAjCB0C8AAAAASUVORK5CYII=');
$jpeg1x1 = base64_decode('/9j/4AAQSkZJRgABAQEASABIAAD/2wBDAP//////////////////////////////////////////////////////////////////////////////////////2wBDAf//////////////////////////////////////////////////////////////////////////////////////wAARCAABAAEDASIAAhEBAxEB/8QAFAABAAAAAAAAAAAAAAAAAAAACf/EABQQAQAAAAAAAAAAAAAAAAAAAAD/xAAUAQEAAAAAAAAAAAAAAAAAAAAA/8QAFBEBAAAAAAAAAAAAAAAAAAAAAP/aAAwDAQACEQMRAD8AvwH/2Q==');

// 1. Content validation accepts real images, rejects disguised payloads.
$meta = ImageUpload::validateBytes($png, 2097152);
img_assert($meta['mime'] === 'image/png', 'PNG detected by content');
foreach ([
    "<?php echo 'x'; ?>" => 'php payload',
    '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>' => 'svg xss',
    '<html><script>alert(1)</script></html>' => 'html payload',
    '' => 'empty',
] as $payload => $label) {
    $rejected = false;
    try {
        ImageUpload::validateBytes($payload, 2097152);
    } catch (RuntimeException) {
        $rejected = true;
    }
    img_assert($rejected, "rejects {$label}");
}

// 2. Pure-PHP JPEG stripper removes APP1/EXIF + comments, keeps image.
$app1 = "\xFF\xE1" . pack('n', 18) . "Exif\x00\x00GPSDATA123"; // 16-byte payload
$com = "\xFF\xFE" . pack('n', 9) . '<?php x';                     // 7-byte payload
$dirty = substr($jpeg1x1, 0, 2) . $app1 . $com . substr($jpeg1x1, 2);
$clean = ImageUpload::stripJpegMetadata($dirty);
img_assert(!str_contains($clean, 'Exif') && !str_contains($clean, 'GPSDATA'), 'EXIF stripped');
img_assert(!str_contains($clean, '<?php'), 'comment payload stripped');
img_assert(ImageUpload::validateBytes($clean, 2097152)['mime'] === 'image/jpeg', 'stripped JPEG still valid');

// 3. Polyglot trailing data after EOI is rejected.
$rejected = false;
try {
    ImageUpload::stripJpegMetadata($jpeg1x1 . '<?php echo 1;');
} catch (RuntimeException) {
    $rejected = true;
}
img_assert($rejected, 'trailing polyglot rejected');

// 4. Client-data path: strict JPEG data URI only.
$rejected = false;
try {
    ImageUpload::avatarFromClientData('data:image/svg+xml;base64,' . base64_encode('<svg onload=alert(1)>'));
} catch (RuntimeException) {
    $rejected = true;
}
img_assert($rejected, 'svg data uri rejected');
$rejected = false;
try {
    ImageUpload::avatarFromClientData('data:image/jpeg;base64,!!!not-base64!!!');
} catch (RuntimeException) {
    $rejected = true;
}
img_assert($rejected, 'invalid base64 rejected');

// 5. Stored-avatar render guard.
img_assert(!ImageUpload::isSafeAvatarDataUri('data:image/svg+xml;base64,PHN2Zz4='), 'svg avatar never rendered');
img_assert(!ImageUpload::isSafeAvatarDataUri('javascript:alert(1)'), 'javascript uri never rendered');
img_assert(!ImageUpload::isSafeAvatarDataUri(''), 'empty avatar not rendered');

// 6. Oversized / dimension limits.
$rejected = false;
try {
    ImageUpload::validateBytes($png, 10);
} catch (RuntimeException) {
    $rejected = true;
}
img_assert($rejected, 'byte limit enforced');

// 7. Media upload: extension/content mismatch rejected (php in .jpg, html in .png).
foreach (["<?php phpinfo(); ?>" => 'photo.jpg', '<html>x</html>' => 'photo.png'] as $payload => $name) {
    $tmp = tempnam(sys_get_temp_dir(), 'wg_test_');
    file_put_contents($tmp, $payload);
    $rejected = false;
    try {
        save_uploaded_media(['name' => $name, 'type' => 'image/jpeg', 'tmp_name' => $tmp, 'error' => UPLOAD_ERR_OK, 'size' => strlen($payload)]);
    } catch (RuntimeException) {
        $rejected = true;
    } finally {
        if (file_exists($tmp)) unlink($tmp);
    }
    img_assert($rejected, "mismatched upload {$name} rejected");
}

// 8. Base64 media: filename can no longer launder a bad payload.
$rejected = false;
try {
    save_base64_media(base64_encode("<?php phpinfo(); ?>"), 'photo.jpg', 'image');
} catch (Throwable) {
    $rejected = true;
}
img_assert($rejected, 'base64 php payload with jpg name rejected');

// 9. Client JPEG success path (needs a 256px fixture; generate if GD here).
if (function_exists('imagecreatetruecolor')) {
    $im = imagecreatetruecolor(256, 256);
    ob_start(); imagejpeg($im, null, 82); $jpg = (string) ob_get_clean();
    imagedestroy($im);
    $uri = ImageUpload::avatarFromClientData('data:image/jpeg;base64,' . base64_encode($jpg));
    img_assert(str_starts_with($uri, 'data:image/jpeg;base64,'), 'client avatar accepted');
    img_assert(ImageUpload::isSafeAvatarDataUri($uri), 'client avatar render-safe');
    $uri2 = Profile::processClientData('data:image/jpeg;base64,' . base64_encode($jpg));
    img_assert($uri2 !== '', 'Profile client wrapper works');
}

echo "All image upload tests passed successfully!\n";
