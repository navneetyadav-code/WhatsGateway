<?php

declare(strict_types=1);

function upload_limit_assert(bool $condition, string $message): void
{
    if (!$condition) {
        fwrite(STDERR, "FAIL: {$message}\n");
        exit(1);
    }
}

$root = dirname(__DIR__);
$iniPath = $root . '/docker/php-uploads.ini';
upload_limit_assert(file_exists($iniPath), 'docker/php-uploads.ini must exist');

$ini = parse_ini_file($iniPath);
upload_limit_assert(is_array($ini), 'docker/php-uploads.ini must parse');
upload_limit_assert(
    ($ini['upload_max_filesize'] ?? null) === '15M',
    'upload_max_filesize must be 15M'
);
upload_limit_assert(
    ($ini['post_max_size'] ?? null) === '16M',
    'post_max_size must be 16M so a 15MB file plus form overhead fits'
);

$dockerfile = (string) file_get_contents($root . '/Dockerfile');
upload_limit_assert(
    str_contains($dockerfile, 'COPY docker/php-uploads.ini $PHP_INI_DIR/conf.d/php-uploads.ini'),
    'Dockerfile must install php-uploads.ini into PHP conf.d'
);

echo "Upload limit config tests passed.\n";
