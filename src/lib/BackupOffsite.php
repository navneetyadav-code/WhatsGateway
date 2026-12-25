<?php

declare(strict_types=1);

/**
 * Offsite backup copy abstraction. Disabled ('none') unless configured;
 * a configured driver with missing credentials fails loudly in
 * BackupConfig::validate() before any backup starts.
 *
 * Drivers: none | local (directory copy) | s3 (SigV4 over cURL, works with
 * S3 and S3-compatible endpoints) | command (operator-supplied shell command
 * with {file} and {name} placeholders, e.g. an rclone/rsync invocation).
 */
final class BackupOffsite
{
    public function __construct(private array $config)
    {
    }

    public function driver(): string
    {
        return (string) $this->config['offsite_driver'];
    }

    public function isEnabled(): bool
    {
        return $this->driver() !== 'none';
    }

    /** Upload archive + manifest sidecar. Returns the remote names stored. */
    public function put(string $archivePath, string $manifestPath): array
    {
        if (!$this->isEnabled()) {
            return [];
        }
        $stored = [];
        foreach ([$archivePath, $manifestPath] as $path) {
            $name = basename($path);
            match ($this->driver()) {
                'local' => $this->putLocal($path, $name),
                's3' => $this->s3Request('PUT', $this->s3Key($name), $path),
                'command' => $this->putCommand($path, $name),
                default => throw new RuntimeException("Unknown offsite driver: {$this->driver()}"),
            };
            $stored[] = $name;
        }
        return $stored;
    }

    /** @return string[] backup archive names present offsite */
    public function listBackups(): array
    {
        return match ($this->driver()) {
            'none', 'command' => [],
            'local' => $this->listLocal(),
            's3' => $this->listS3(),
            default => [],
        };
    }

    public function delete(string $archiveName): void
    {
        $manifestName = $archiveName . '.manifest.json';
        match ($this->driver()) {
            'none', 'command' => null,
            'local' => $this->deleteLocal($archiveName, $manifestName),
            's3' => $this->deleteS3($archiveName, $manifestName),
            default => null,
        };
    }

    // ---- local driver ----------------------------------------------------

    private function localDir(): string
    {
        $dir = rtrim((string) $this->config['offsite_local_dir'], '/');
        if ($dir === '') {
            throw new RuntimeException('BACKUP_OFFSITE_LOCAL_DIR is not set.');
        }
        if (!is_dir($dir) && !mkdir($dir, 0700, true) && !is_dir($dir)) {
            throw new RuntimeException("Cannot create offsite directory: {$dir}");
        }
        @chmod($dir, 0700);
        return $dir;
    }

    private function putLocal(string $path, string $name): void
    {
        $target = $this->localDir() . '/' . $name;
        $partial = $target . '.partial';
        if (!copy($path, $partial)) {
            throw new RuntimeException("Offsite copy failed for {$name}.");
        }
        @chmod($partial, 0600);
        if (!rename($partial, $target)) {
            @unlink($partial);
            throw new RuntimeException("Offsite copy rename failed for {$name}.");
        }
    }

    private function listLocal(): array
    {
        $dir = (string) $this->config['offsite_local_dir'];
        if (!is_dir($dir)) {
            return [];
        }
        $names = [];
        foreach (scandir($dir) ?: [] as $entry) {
            if (BackupRetention::isBackupName($entry)) {
                $names[] = $entry;
            }
        }
        return $names;
    }

    private function deleteLocal(string $archiveName, string $manifestName): void
    {
        $dir = rtrim((string) $this->config['offsite_local_dir'], '/');
        foreach ([$archiveName, $manifestName] as $name) {
            if (BackupRetention::isBackupName($name) || str_ends_with($name, '.manifest.json')) {
                @unlink($dir . '/' . basename($name));
            }
        }
    }

    // ---- command driver --------------------------------------------------

    /**
     * Operator-only driver: the command template comes solely from the
     * server operator's BACKUP_OFFSITE_COMMAND env value, never from
     * tenant/user input. {file} and {name} are the only substitutions
     * and both are escapeshellarg()-quoted; any other placeholder is
     * rejected so a typo cannot silently become shell syntax.
     */
    private function putCommand(string $path, string $name): void
    {
        $template = trim((string) $this->config['offsite_command']);
        if ($template === '') {
            throw new RuntimeException('BACKUP_OFFSITE_COMMAND is not set.');
        }
        if (preg_match_all('/\{([^{}]+)\}/', $template, $matches)) {
            foreach ($matches[1] as $placeholder) {
                if (!in_array($placeholder, ['file', 'name'], true)) {
                    throw new RuntimeException("BACKUP_OFFSITE_COMMAND has unknown placeholder {{$placeholder}}; only {file} and {name} are allowed.");
                }
            }
        }
        if (!str_contains($template, '{file}')) {
            throw new RuntimeException('BACKUP_OFFSITE_COMMAND must contain the {file} placeholder.');
        }
        $command = str_replace(
            ['{file}', '{name}'],
            [escapeshellarg($path), escapeshellarg($name)],
            $template
        );
        $output = [];
        $exitCode = 0;
        exec($command . ' 2>&1', $output, $exitCode);
        if ($exitCode !== 0) {
            throw new RuntimeException(
                "Offsite command failed for {$name} (exit {$exitCode}): " . implode(' ', array_slice($output, -3))
            );
        }
    }

    // ---- S3 driver (SigV4) ----------------------------------------------

    private function s3Key(string $name): string
    {
        $prefix = trim((string) $this->config['s3_prefix'], '/');
        return ($prefix === '' ? '' : $prefix . '/') . $name;
    }

    private function s3HostAndBase(): array
    {
        $endpoint = trim((string) $this->config['s3_endpoint']);
        $bucket = (string) $this->config['s3_bucket'];
        if ($endpoint !== '') {
            $parts = parse_url($endpoint);
            return [$parts['host'], rtrim($endpoint, '/') . '/' . $bucket];
        }
        $host = $bucket . '.s3.' . $this->config['s3_region'] . '.amazonaws.com';
        return [$host, 'https://' . $host];
    }

    /**
     * AWS Signature Version 4 signing. Pure function, unit-tested against
     * the published AWS test vector.
     *
     * @param array<string,string> $headers lower-case header name => value (must include host, x-amz-date, x-amz-content-sha256)
     * @return array{authorization:string,canonical_request:string}
     */
    public static function signV4(
        string $method,
        string $canonicalUri,
        string $canonicalQuery,
        array $headers,
        string $payloadHash,
        string $region,
        string $service,
        string $accessKey,
        string $secretKey,
        string $amzDate
    ): array {
        ksort($headers);
        $canonicalHeaders = '';
        foreach ($headers as $name => $value) {
            $canonicalHeaders .= $name . ':' . trim($value) . "\n";
        }
        $signedHeaders = implode(';', array_keys($headers));
        $canonicalRequest = implode("\n", [
            strtoupper($method),
            $canonicalUri,
            $canonicalQuery,
            $canonicalHeaders,
            $signedHeaders,
            $payloadHash,
        ]);
        $date = substr($amzDate, 0, 8);
        $scope = "{$date}/{$region}/{$service}/aws4_request";
        $stringToSign = implode("\n", [
            'AWS4-HMAC-SHA256',
            $amzDate,
            $scope,
            hash('sha256', $canonicalRequest),
        ]);
        $kDate = hash_hmac('sha256', $date, 'AWS4' . $secretKey, true);
        $kRegion = hash_hmac('sha256', $region, $kDate, true);
        $kService = hash_hmac('sha256', $service, $kRegion, true);
        $kSigning = hash_hmac('sha256', 'aws4_request', $kService, true);
        $signature = hash_hmac('sha256', $stringToSign, $kSigning);
        return [
            'authorization' => "AWS4-HMAC-SHA256 Credential={$accessKey}/{$scope}, "
                . "SignedHeaders={$signedHeaders}, Signature={$signature}",
            'canonical_request' => $canonicalRequest,
        ];
    }

    private function s3Request(string $method, string $key, ?string $uploadPath = null, array $query = []): string
    {
        [$host, $base] = $this->s3HostAndBase();
        $encodedKey = implode('/', array_map('rawurlencode', explode('/', $key)));
        $uri = '/' . $encodedKey;
        // Path-style endpoints include the bucket in the signed URI path.
        if (trim((string) $this->config['s3_endpoint']) !== '') {
            $uri = '/' . $this->config['s3_bucket'] . $uri;
        }
        ksort($query);
        $queryPairs = [];
        foreach ($query as $k => $v) {
            $queryPairs[] = rawurlencode((string) $k) . '=' . rawurlencode((string) $v);
        }
        $canonicalQuery = implode('&', $queryPairs);
        $url = $base . '/' . $encodedKey . ($canonicalQuery === '' ? '' : '?' . $canonicalQuery);

        $payloadHash = $uploadPath !== null
            ? (string) hash_file('sha256', $uploadPath)
            : hash('sha256', '');
        $amzDate = gmdate('Ymd\THis\Z');
        $headers = [
            'host' => $host,
            'x-amz-content-sha256' => $payloadHash,
            'x-amz-date' => $amzDate,
        ];
        $signed = self::signV4(
            $method,
            $uri,
            $canonicalQuery,
            $headers,
            $payloadHash,
            (string) $this->config['s3_region'],
            's3',
            (string) $this->config['s3_access_key'],
            (string) $this->config['s3_secret_key'],
            $amzDate
        );

        $curl = curl_init($url);
        if ($curl === false) {
            throw new RuntimeException('Cannot initialize cURL for S3 offsite backup.');
        }
        $handle = null;
        $options = [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 15,
            CURLOPT_TIMEOUT => 1800,
            CURLOPT_HTTPHEADER => [
                'Authorization: ' . $signed['authorization'],
                'x-amz-content-sha256: ' . $payloadHash,
                'x-amz-date: ' . $amzDate,
            ],
        ];
        if ($uploadPath !== null) {
            $handle = fopen($uploadPath, 'rb');
            if ($handle === false) {
                throw new RuntimeException("Cannot open {$uploadPath} for S3 upload.");
            }
            $options[CURLOPT_UPLOAD] = true;
            $options[CURLOPT_INFILE] = $handle;
            $options[CURLOPT_INFILESIZE] = filesize($uploadPath);
        }
        curl_setopt_array($curl, $options);
        $body = curl_exec($curl);
        $status = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        $error = curl_error($curl);
        curl_close($curl);
        if ($handle !== null) {
            fclose($handle);
        }
        if ($body === false || $status < 200 || $status >= 300) {
            throw new RuntimeException(
                "S3 offsite {$method} {$key} failed (HTTP {$status})" . ($error !== '' ? ": {$error}" : '.')
            );
        }
        return (string) $body;
    }

    private function listS3(): array
    {
        $prefix = trim((string) $this->config['s3_prefix'], '/');
        $xml = $this->s3Request('GET', '', null, [
            'list-type' => '2',
            'prefix' => ($prefix === '' ? '' : $prefix . '/'),
        ]);
        preg_match_all('#<Key>([^<]+)</Key>#', $xml, $matches);
        $names = [];
        foreach ($matches[1] as $key) {
            $base = basename(html_entity_decode($key, ENT_XML1, 'UTF-8'));
            if (BackupRetention::isBackupName($base)) {
                $names[] = $base;
            }
        }
        return $names;
    }

    private function deleteS3(string $archiveName, string $manifestName): void
    {
        $this->s3Request('DELETE', $this->s3Key($archiveName));
        $this->s3Request('DELETE', $this->s3Key($manifestName));
    }
}
