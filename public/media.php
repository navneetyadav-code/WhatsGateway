<?php

declare(strict_types=1);

/**
 * WhatsGateway — Protected Media Delivery Service
 *
 * SEC-MEDIA: Authenticated & Signed Media Streaming.
 * Direct public HTTP downloads to the uploads directory are forbidden.
 * This script ensures only authorized recipients, API key owners,
 * dashboard users, or cryptographically signed URLs can access stored media.
 */

require_once dirname(__DIR__) . '/src/bootstrap.php';

$filename = basename((string) ($_GET['file'] ?? ''));
if ($filename === '' || !preg_match('/^[a-zA-Z0-9_\.-]+$/', $filename)) {
    http_response_code(400);
    header('Content-Type: application/json');
    echo json_encode(['ok' => false, 'error' => 'Invalid media filename.']);
    exit;
}

$uploadDir = get_media_upload_dir();
$filePath = realpath($uploadDir . $filename);

if ($filePath === false || !str_starts_with($filePath, realpath($uploadDir)) || !is_file($filePath)) {
    http_response_code(404);
    header('Content-Type: application/json');
    echo json_encode(['ok' => false, 'error' => 'Media file not found.']);
    exit;
}

// 1. Check Signed URL Signature
$isAuthorized = false;
$authorizedUserId = null;

if (!empty($_GET['sig']) && !empty($_GET['expires']) && isset($_GET['u'])) {
    $expires = (int) $_GET['expires'];
    $uid = (int) $_GET['u'];
    $sig = (string) $_GET['sig'];

    if (verify_media_signature($filename, $uid, $expires, $sig)) {
        $isAuthorized = true;
        $authorizedUserId = $uid;
    }
}

function user_owns_media_file(int $userId, string $filename): bool
{
    // DB-03: Query indexed media_assets first (indexed by user_id, storage_key, and file_path)
    // to prevent full-table JSON scans on message_queue for every media view.
    $likePattern = '%' . str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $filename);
    $pdo = Database::pdo();
    $assetCheck = $pdo->prepare("SELECT 1 FROM media_assets WHERE user_id = ? AND (storage_key = ? OR file_path LIKE ? ESCAPE '!') LIMIT 1");
    $assetCheck->execute([$userId, $filename, $likePattern]);
    if ($assetCheck->fetchColumn()) {
        return true;
    }

    // Fallback for legacy messages sent before media_assets tracking existed
    $ownerCheck = $pdo->prepare(
        "SELECT 1 FROM message_queue 
         WHERE user_id = ? 
           AND (
             JSON_UNQUOTE(JSON_EXTRACT(payload, '$.attachment.path')) LIKE ? ESCAPE '!'
             OR JSON_UNQUOTE(JSON_EXTRACT(payload, '$.attachment.name')) = ?
           )
         LIMIT 1"
    );
    $ownerCheck->execute([$userId, $likePattern, $filename]);
    return (bool) $ownerCheck->fetchColumn();
}

// 2. Check Active Dashboard Session
if (!$isAuthorized) {
    $sessionUser = current_user();
    if ($sessionUser) {
        $authorizedUserId = (int) $sessionUser['id'];
        $isAuthorized = user_owns_media_file($authorizedUserId, $filename);
    }
}

// 3. Check REST API Key Credentials
if (!$isAuthorized) {
    $apiUser = authenticate_api_request();
    if ($apiUser) {
        $authorizedUserId = (int) $apiUser['user_id'];
        $isAuthorized = user_owns_media_file($authorizedUserId, $filename);
    }
}

if (!$isAuthorized) {
    http_response_code(403);
    header('Content-Type: application/json');
    echo json_encode(['ok' => false, 'error' => 'Access denied: You do not have permission to view this media file.']);
    exit;
}

// F-SEC-04: never serve stored content by its finfo MIME alone — an HTML/SVG
// document stored under an image extension would be served as active content
// in the app origin. The served type comes from the stored extension's
// allowlisted MIME; any mismatch is served as an opaque download, and the
// response is always sandboxed.
$allowedMap = get_allowed_media_types();
$fileSize = filesize($filePath);
$ext = strtolower(pathinfo($filePath, PATHINFO_EXTENSION));
$expectedMime = $allowedMap[$ext]['mime'] ?? null;

$finfo = finfo_open(FILEINFO_MIME_TYPE);
$realMime = finfo_file($finfo, $filePath) ?: 'application/octet-stream';
finfo_close($finfo);

if ($expectedMime === null || $realMime !== $expectedMime) {
    // Unknown extension, or content/extension mismatch (e.g. HTML stored as
    // .jpg): serve as an opaque download, never as inline content.
    $mimeType = 'application/octet-stream';
    $disposition = 'attachment';
} else {
    $mimeType = $expectedMime;
    // Use inline for images/audio/video/pdf, attachment for raw documents
    $inlineExtensions = ['jpg', 'jpeg', 'png', 'gif', 'webp', 'pdf', 'mp3', 'ogg', 'wav', 'mp4'];
    $disposition = in_array($ext, $inlineExtensions, true) ? 'inline' : 'attachment';
}

// Hardening headers against MIME confusion and XSS
header('Content-Type: ' . $mimeType);
header('Content-Length: ' . (string) $fileSize);
header('X-Content-Type-Options: nosniff');
header('Content-Security-Policy: sandbox');
header('Cache-Control: private, no-transform, max-age=7200');

header('Content-Disposition: ' . $disposition . '; filename="' . rawurlencode($filename) . '"');

readfile($filePath);
exit;
