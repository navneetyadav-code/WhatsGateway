<?php
declare(strict_types=1);
require_once __DIR__ . '/../src/lib/PersonalAssistantExclusions.php';

$cases = [
    ['+91 (98765) 43210', '919876543210'],
    ['0091 98765-43210', '919876543210'],
    ['919876543210', '919876543210'],
    ['+1 415 555 0123', '14155550123'],
    ['+0123456789', null],
    ['123', null],
    ['1234567890123456', null],
    ['919876543210@s.whatsapp.net', null],
    ['abc919876543210', null],
    ['+91-98765+43210', null],
    [['919876543210'], null],
    [null, null],
];
foreach ($cases as [$input, $expected]) {
    $actual = PersonalAssistantExclusions::normalizePhone($input);
    if ($actual !== $expected) {
        throw new RuntimeException('Unexpected normalization: ' . json_encode($input));
    }
}
echo "Personal assistant exclusion phone validation passed.\n";
