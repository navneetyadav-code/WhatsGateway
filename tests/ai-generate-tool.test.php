<?php

declare(strict_types=1);

// Offline unit test for the ai-generate-tool curl parsing path. Bare
// assert() is compiled out when zend.assertions=-1 (production php.ini),
// so every check here is explicit and fails the process.
require_once __DIR__ . '/../src/bootstrap.php';
require_once __DIR__ . '/../src/lib/CurlImporter.php';

$failures = 0;
function ai_generate_tool_check(bool $condition, string $message): void
{
    global $failures;
    if ($condition) {
        echo "  ok: {$message}\n";
    } else {
        $failures++;
        fwrite(STDERR, "FAIL: {$message}\n");
    }
}

$rawCurl = 'curl -X POST "https://example.invalid/api/messages.php" \\'
    . "\n  -H \"Content-Type: application/json\" \\"
    . "\n  -d '{\"messaging_product\":\"whatsapp\",\"recipient_type\":\"individual\","
    . "\"to\":\"15550001111\",\"type\":\"text\","
    . "\"text\":{\"preview_url\":false,\"body\":\"Hello via Meta Cloud API format!\"}}'";

$parsed = CurlImporter::parse($rawCurl);

ai_generate_tool_check(($parsed['execution_config']['body_template']['to'] ?? null) === '{to}', 'to templated');
ai_generate_tool_check(
    ($parsed['execution_config']['body_template']['text']['body'] ?? null) === '{body}',
    'body templated'
);
ai_generate_tool_check(
    ($parsed['execution_config']['body_template']['messaging_product'] ?? null) === 'whatsapp',
    'messaging_product literal'
);
ai_generate_tool_check(
    ($parsed['execution_config']['body_template']['text']['preview_url'] ?? null) === false,
    'preview_url literal false'
);
$paramNames = array_column($parsed['parameters'] ?? [], 'name');
ai_generate_tool_check(in_array('to', $paramNames, true), 'parameter to declared');
ai_generate_tool_check(in_array('body', $paramNames, true), 'parameter body declared');
ai_generate_tool_check(!in_array('phone_number', $paramNames, true), 'no phone_number parameter invented');
ai_generate_tool_check(!in_array('message_content', $paramNames, true), 'no message_content parameter invented');

if ($failures > 0) {
    fwrite(STDERR, "ai-generate-tool: {$failures} failure(s)\n");
    exit(1);
}
echo "ai-generate-tool: all assertions passed\n";
