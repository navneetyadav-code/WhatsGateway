<?php

declare(strict_types=1);

// Offline unit test: CurlImporter::parse must turn a Meta-format curl
// command into a tool definition with templated recipient/body params.
require_once __DIR__ . '/../src/lib/CurlImporter.php';

$failures = 0;
function curl_importer_check(bool $condition, string $message): void
{
    global $failures;
    if ($condition) {
        echo "  ok: {$message}\n";
    } else {
        $failures++;
        fwrite(STDERR, "FAIL: {$message}\n");
    }
}

$curl = 'curl -X POST "https://example.invalid/api/messages.php" \\'
    . "\n  -H \"Content-Type: application/json\" \\"
    . "\n  -d '{\"messaging_product\":\"whatsapp\",\"recipient_type\":\"individual\","
    . "\"to\":\"15550001111\",\"type\":\"text\","
    . "\"text\":{\"preview_url\":false,\"body\":\"Hello via Meta Cloud API format!\"}}'";

$result = CurlImporter::parse($curl);

curl_importer_check(is_array($result), 'parse returns an array');
curl_importer_check(($result['tool_slug'] ?? null) === 'messages', 'tool_slug derived from endpoint');
curl_importer_check(($result['category'] ?? null) === 'rest_api', 'category is rest_api');
curl_importer_check(($result['execution_config']['method'] ?? null) === 'POST', 'method is POST');
curl_importer_check(
    ($result['execution_config']['url'] ?? null) === 'https://example.invalid/api/messages.php',
    'url preserved'
);
curl_importer_check(
    ($result['execution_config']['headers']['Content-Type'] ?? null) === 'application/json',
    'content-type header preserved'
);
$body = $result['execution_config']['body_template'] ?? [];
curl_importer_check(($body['to'] ?? null) === '{to}', 'recipient templated as {to}');
curl_importer_check(($body['text']['body'] ?? null) === '{body}', 'message text templated as {body}');
curl_importer_check(($body['messaging_product'] ?? null) === 'whatsapp', 'messaging_product kept literal');
curl_importer_check(($body['text']['preview_url'] ?? null) === false, 'preview_url kept literal false');
$paramNames = array_column($result['parameters'] ?? [], 'name');
curl_importer_check(in_array('to', $paramNames, true), 'parameter "to" declared');
curl_importer_check(in_array('body', $paramNames, true), 'parameter "body" declared');
foreach ($result['parameters'] ?? [] as $param) {
    curl_importer_check(($param['required'] ?? false) === true, "parameter {$param['name']} is required");
}

if ($failures > 0) {
    fwrite(STDERR, "curl-importer: {$failures} failure(s)\n");
    exit(1);
}
echo "curl-importer: all assertions passed\n";
