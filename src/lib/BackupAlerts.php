<?php

declare(strict_types=1);

/**
 * Backup failure/success alerting: optional email via the existing mailer
 * (send_smtp_email) and optional HTTPS webhook guarded by the same SSRF
 * checks as outbound webhooks. Alerting failures never mask the original
 * backup result; they are logged instead. Payloads contain no secrets.
 */
final class BackupAlerts
{
    public static function buildPayload(string $event, string $message, array $context = []): array
    {
        return [
            'event' => $event, // backup_failed | backup_succeeded | backup_warning
            'service' => 'whatsgateway',
            'message' => $message,
            'timestamp' => gmdate('c'),
            'context' => array_intersect_key($context, array_flip([
                'archive', 'size_bytes', 'tables', 'rows', 'duration_sec', 'offsite_driver', 'dry_run',
            ])),
        ];
    }

    /**
     * @param null|callable(string,string,string):bool $mailer defaults to send_smtp_email when available
     * @param null|callable(string,array):bool $poster defaults to SSRF-guarded cURL POST
     * @return array{email:?bool,webhook:?bool}
     */
    public static function notify(
        array $config,
        string $event,
        string $message,
        array $context = [],
        ?callable $mailer = null,
        ?callable $poster = null
    ): array {
        $payload = self::buildPayload($event, $message, $context);
        $result = ['email' => null, 'webhook' => null];

        $email = trim((string) ($config['alert_email'] ?? ''));
        if ($email !== '') {
            $send = $mailer ?? (function_exists('send_smtp_email')
                ? static fn (string $to, string $subject, string $body): bool => send_smtp_email($to, $subject, $body)
                : null);
            if ($send === null) {
                log_json('warn', 'backup_alert_no_mailer');
                $result['email'] = false;
            } else {
                try {
                    $result['email'] = (bool) $send(
                        $email,
                        '[WhatsGateway] ' . str_replace('_', ' ', $event),
                        $message . "\n\n" . json_encode($payload, JSON_PRETTY_PRINT)
                    );
                } catch (Throwable $e) {
                    log_json('error', 'backup_alert_email_failed', ['error_class' => get_class($e)]);
                    $result['email'] = false;
                }
            }
        }

        $webhook = trim((string) ($config['alert_webhook_url'] ?? ''));
        if ($webhook !== '') {
            $post = $poster ?? static fn (string $url, array $data): bool => self::postWebhook($url, $data);
            try {
                $result['webhook'] = (bool) $post($webhook, $payload);
            } catch (Throwable $e) {
                log_json('error', 'backup_alert_webhook_failed', ['error_class' => get_class($e)]);
                $result['webhook'] = false;
            }
        }
        return $result;
    }

    private static function postWebhook(string $url, array $payload): bool
    {
        if (function_exists('assert_safe_outbound_url')) {
            assert_safe_outbound_url($url, true); // HTTPS + no private/reserved IPs
        } elseif (!str_starts_with(strtolower($url), 'https://')) {
            throw new RuntimeException('Backup alert webhook must use https://.');
        }
        $curl = curl_init($url);
        if ($curl === false) {
            return false;
        }
        curl_setopt_array($curl, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => json_encode($payload),
            CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => 15,
        ]);
        curl_exec($curl);
        $status = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        curl_close($curl);
        return $status >= 200 && $status < 300;
    }
}
