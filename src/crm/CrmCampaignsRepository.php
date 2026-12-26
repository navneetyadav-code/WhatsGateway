<?php

declare(strict_types=1);

/**
 * CRM Campaigns repository (Phase 3 step 2, migration 065).
 *
 * Safety contract (anti-ban first):
 *  - Audience resolution only ever includes contacts with opt_in = 1
 *    who are not in recipient_suppressions. Opted-out / suppressed
 *    contacts are counted as skipped, never queued.
 *  - Opt-in is re-checked again at dispatch time, so a contact who
 *    opts out after the audience snapshot still receives nothing.
 *  - Sending goes through the existing gateway queue
 *    (enqueue_message) so worker pacing (2.5s), retry and delivery
 *    tracking stay exactly as they are. No parallel sender.
 *  - Dispatch is idempotent: a recipient row is claimed atomically
 *    (pending -> queued) before enqueue, and the queue idempotency
 *    key is derived from campaign + recipient + attempt, so re-running
 *    dispatch (or crashing mid-batch) can never double-send.
 *  - Conservative rate limit: at most rate_per_minute recipients are
 *    enqueued per rolling minute (default 10, hard cap 20; the worker
 *    itself paces at ~24/min).
 *
 * Roles: owner/supervisor manage and send; agent is view-only;
 * unknown/empty role fails closed everywhere.
 * Every query is tenant-scoped by user_id, prepared statements only.
 * Compatible with MySQL/MariaDB and SQLite (offline tests).
 */
final class CrmCampaignsRepository
{
    public const STATUSES = ['draft', 'scheduled', 'sending', 'paused', 'completed', 'cancelled'];
    public const AUDIENCE_TYPES = ['all_opted_in', 'tag', 'selected'];
    public const RECIPIENT_STATUSES = ['pending', 'queued', 'sent', 'failed', 'skipped_optout', 'skipped_duplicate', 'cancelled'];
    public const DEFAULT_RATE_PER_MINUTE = 10;
    public const MAX_RATE_PER_MINUTE = 20;
    public const MAX_AUDIENCE = 5000;
    public const MAX_ATTEMPTS = 3;

    /** Allowed status transitions; anything else is rejected. */
    private const TRANSITIONS = [
        'draft' => ['scheduled', 'sending', 'cancelled'],
        'scheduled' => ['sending', 'cancelled'],
        'sending' => ['paused', 'completed', 'cancelled'],
        'paused' => ['sending', 'cancelled'],
        'completed' => [],
        'cancelled' => [],
    ];

    /** @var null|callable(int,string,string,array,string):int */
    private $enqueueFn;

    /**
     * @param null|callable $enqueueFn Injectable queue enqueue for tests:
     *        fn(int $tenantUserId, string $phone, string $body,
     *           array $payload, string $idempotencyKey): int queue id.
     *        Defaults to the real enqueue_message().
     */
    public function __construct(private PDO $pdo, ?callable $enqueueFn = null)
    {
        $this->enqueueFn = $enqueueFn;
    }

    // ---- roles / normalizers -------------------------------------------

    public static function normalizeRole(string $role): ?string
    {
        $role = strtolower(trim($role));
        return in_array($role, ['owner', 'supervisor', 'agent'], true) ? $role : null;
    }

    public static function canView(string $role): bool
    {
        return self::normalizeRole($role) !== null;
    }

    public static function canManage(string $role): bool
    {
        return in_array(self::normalizeRole($role), ['owner', 'supervisor'], true);
    }

    public static function normalizeAudienceType(string $type): ?string
    {
        $type = strtolower(trim($type));
        return in_array($type, self::AUDIENCE_TYPES, true) ? $type : null;
    }

    public static function clampRate(int $rate): int
    {
        if ($rate <= 0) {
            return self::DEFAULT_RATE_PER_MINUTE;
        }
        return min(self::MAX_RATE_PER_MINUTE, $rate);
    }

    /** Dedupe key: last 10 digits (matches existing contact matching). */
    public static function phoneKey(string $phone): string
    {
        $digits = preg_replace('/\D/', '', $phone) ?? '';
        return strlen($digits) > 10 ? substr($digits, -10) : $digits;
    }

    public static function tableExists(PDO $pdo): bool
    {
        static $cache = [];
        $key = spl_object_id($pdo);
        if (array_key_exists($key, $cache)) {
            return $cache[$key];
        }
        try {
            $driver = (string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
            if ($driver === 'sqlite') {
                $stmt = $pdo->query("SELECT COUNT(*) FROM sqlite_master WHERE type = 'table' AND name = 'crm_campaigns'");
                return $cache[$key] = ((int) $stmt->fetchColumn()) > 0;
            }
            $stmt = $pdo->prepare(
                'SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?'
            );
            $stmt->execute(['crm_campaigns']);
            return $cache[$key] = ((int) $stmt->fetchColumn()) > 0;
        } catch (Throwable) {
            return false;
        }
    }

    private function tableExistsNamed(string $table): bool
    {
        try {
            $driver = (string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
            if ($driver === 'sqlite') {
                $stmt = $this->pdo->prepare("SELECT COUNT(*) FROM sqlite_master WHERE type = 'table' AND name = ?");
                $stmt->execute([$table]);
                return ((int) $stmt->fetchColumn()) > 0;
            }
            $stmt = $this->pdo->prepare(
                'SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?'
            );
            $stmt->execute([$table]);
            return ((int) $stmt->fetchColumn()) > 0;
        } catch (Throwable) {
            return false;
        }
    }

    private function assertView(string $role): void
    {
        if (!self::canView($role)) {
            throw new InvalidArgumentException('You do not have access to campaigns.');
        }
    }

    private function assertManage(string $role): void
    {
        if (!self::canManage($role)) {
            throw new InvalidArgumentException('Only owners and supervisors can manage campaigns.');
        }
    }

    private function assertReady(): void
    {
        if (!self::tableExists($this->pdo)) {
            throw new InvalidArgumentException('Campaigns are not available yet. Run database migration 065.');
        }
    }

    // ---- audience resolution --------------------------------------------

    /**
     * Resolve an audience without writing anything (preview + snapshot
     * share this). Only opt_in = 1, non-suppressed contacts are
     * included; everyone else in the candidate set is counted skipped.
     *
     * @param array<int,int> $selectedContactIds for audience 'selected'
     * @return array{recipients:array<int,array>,eligible:int,skipped_optout:int,skipped_duplicate:int,candidates:int}
     */
    public function resolveAudience(int $tenantUserId, string $role, string $audienceType, ?int $tagId = null, array $selectedContactIds = []): array
    {
        $this->assertView($role);
        $type = self::normalizeAudienceType($audienceType);
        if ($type === null) {
            throw new InvalidArgumentException('Choose a valid audience.');
        }
        if ($type === 'tag') {
            if ($tagId === null || $tagId <= 0 || !$this->tagBelongsToTenant($tenantUserId, $tagId)) {
                throw new InvalidArgumentException('Choose a valid tag for this campaign.');
            }
        }
        if ($type === 'selected') {
            $selectedContactIds = array_values(array_unique(array_filter(array_map('intval', $selectedContactIds), static fn (int $i): bool => $i > 0)));
            if ($selectedContactIds === []) {
                throw new InvalidArgumentException('Select at least one contact.');
            }
            $selectedContactIds = array_slice($selectedContactIds, 0, self::MAX_AUDIENCE);
        }

        $candidates = $this->candidateContacts($tenantUserId, $type, $tagId, $selectedContactIds);
        $suppressed = $this->suppressedPhoneKeys($tenantUserId);

        $recipients = [];
        $seen = [];
        $skippedOptout = 0;
        $skippedDuplicate = 0;
        foreach ($candidates as $contact) {
            $key = self::phoneKey((string) ($contact['normalized_phone'] ?: $contact['phone']));
            if ($key === '' || strlen($key) < 7) {
                $skippedOptout++;
                continue;
            }
            if (isset($seen[$key])) {
                $skippedDuplicate++;
                continue;
            }
            $seen[$key] = true;
            if ((int) $contact['opt_in'] !== 1 || isset($suppressed[$key])) {
                $skippedOptout++;
                continue;
            }
            $recipients[] = [
                'contact_id' => (int) $contact['id'],
                'phone' => (string) $contact['phone'],
                'normalized_phone' => $key,
                'contact_name' => (string) ($contact['name'] ?? ''),
            ];
            if (count($recipients) >= self::MAX_AUDIENCE) {
                break;
            }
        }

        return [
            'recipients' => $recipients,
            'eligible' => count($recipients),
            'skipped_optout' => $skippedOptout,
            'skipped_duplicate' => $skippedDuplicate,
            'candidates' => count($candidates),
        ];
    }

    /** @return array<int,array> candidate contact rows (before opt-in filter) */
    private function candidateContacts(int $tenantUserId, string $type, ?int $tagId, array $selectedContactIds): array
    {
        $limit = self::MAX_AUDIENCE + 1000;
        if ($type === 'selected') {
            $placeholders = implode(',', array_fill(0, count($selectedContactIds), '?'));
            $stmt = $this->pdo->prepare(
                "SELECT id, name, phone, normalized_phone, opt_in FROM contacts
                 WHERE user_id = ? AND id IN ({$placeholders}) ORDER BY id ASC LIMIT {$limit}"
            );
            $stmt->execute(array_merge([$tenantUserId], $selectedContactIds));
            return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
        }
        if ($type === 'tag') {
            // Tag membership is stored by phone (crm_contact_tags), so
            // match in PHP on the same last-10-digits key used elsewhere.
            $stmt = $this->pdo->prepare(
                'SELECT phone FROM crm_contact_tags WHERE user_id = ? AND tag_id = ?'
            );
            $stmt->execute([$tenantUserId, $tagId]);
            $tagKeys = [];
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
                $tagKeys[self::phoneKey((string) $row['phone'])] = true;
            }
            if ($tagKeys === []) {
                return [];
            }
            $stmt = $this->pdo->prepare(
                "SELECT id, name, phone, normalized_phone, opt_in FROM contacts
                 WHERE user_id = ? ORDER BY id ASC LIMIT {$limit}"
            );
            $stmt->execute([$tenantUserId]);
            $out = [];
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $contact) {
                if (isset($tagKeys[self::phoneKey((string) ($contact['normalized_phone'] ?: $contact['phone']))])) {
                    $out[] = $contact;
                }
            }
            return $out;
        }
        // all_opted_in: candidates are every contact so the preview can
        // honestly show how many were skipped for opt-out.
        $stmt = $this->pdo->prepare(
            "SELECT id, name, phone, normalized_phone, opt_in FROM contacts
             WHERE user_id = ? ORDER BY id ASC LIMIT {$limit}"
        );
        $stmt->execute([$tenantUserId]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }

    /** @return array<string,true> suppressed phone keys for the tenant */
    private function suppressedPhoneKeys(int $tenantUserId): array
    {
        if (!$this->tableExistsNamed('recipient_suppressions')) {
            return [];
        }
        try {
            $stmt = $this->pdo->prepare(
                'SELECT phone, normalized_phone FROM recipient_suppressions WHERE user_id = ?'
            );
            $stmt->execute([$tenantUserId]);
            $out = [];
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
                $out[self::phoneKey((string) ($row['normalized_phone'] ?: $row['phone']))] = true;
            }
            return $out;
        } catch (Throwable) {
            return [];
        }
    }

    private function tagBelongsToTenant(int $tenantUserId, int $tagId): bool
    {
        if (!$this->tableExistsNamed('crm_tags')) {
            return false;
        }
        $stmt = $this->pdo->prepare('SELECT 1 FROM crm_tags WHERE user_id = ? AND id = ? LIMIT 1');
        $stmt->execute([$tenantUserId, $tagId]);
        return (bool) $stmt->fetchColumn();
    }

    /** Tags for the create form. @return array<int,array{id:int,name:string}> */
    public function tagOptions(int $tenantUserId, string $role): array
    {
        $this->assertView($role);
        if (!$this->tableExistsNamed('crm_tags')) {
            return [];
        }
        $stmt = $this->pdo->prepare('SELECT id, name FROM crm_tags WHERE user_id = ? ORDER BY name ASC LIMIT 200');
        $stmt->execute([$tenantUserId]);
        return array_map(
            static fn (array $r): array => ['id' => (int) $r['id'], 'name' => (string) $r['name']],
            $stmt->fetchAll(PDO::FETCH_ASSOC) ?: []
        );
    }

    /** Opted-in contacts for the 'selected' picker (capped). */
    public function selectableContacts(int $tenantUserId, string $role, int $limit = 200): array
    {
        $this->assertView($role);
        $limit = max(1, min(500, $limit));
        $stmt = $this->pdo->prepare(
            "SELECT id, name, phone FROM contacts WHERE user_id = ? AND opt_in = 1 ORDER BY name ASC, id ASC LIMIT {$limit}"
        );
        $stmt->execute([$tenantUserId]);
        return array_map(
            static fn (array $r): array => ['id' => (int) $r['id'], 'name' => (string) $r['name'], 'phone' => (string) $r['phone']],
            $stmt->fetchAll(PDO::FETCH_ASSOC) ?: []
        );
    }

    // ---- CRUD ------------------------------------------------------------

    /**
     * @param array{name?:string,message_body?:string,audience_type?:string,tag_id?:?int,contact_ids?:array,scheduled_at?:?string,rate_per_minute?:int} $data
     */
    public function createCampaign(int $tenantUserId, int $actorUserId, string $role, array $data, ?DateTimeImmutable $now = null): array
    {
        $this->assertManage($role);
        $this->assertReady();
        $v = $this->validateCampaignData($tenantUserId, $data, $now);
        $status = $v['scheduled_at'] !== null ? 'scheduled' : 'draft';
        $this->pdo->prepare(
            'INSERT INTO crm_campaigns
             (user_id, name, message_body, status, audience_type, tag_id, audience_contact_ids, scheduled_at, rate_per_minute, created_by)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        )->execute([
            $tenantUserId, $v['name'], $v['message_body'], $status, $v['audience_type'],
            $v['tag_id'], $v['audience_contact_ids'], $v['scheduled_at'], $v['rate_per_minute'],
            $actorUserId > 0 ? $actorUserId : $tenantUserId,
        ]);
        return $this->getCampaign($tenantUserId, (int) $this->pdo->lastInsertId(), $role)
            ?? throw new RuntimeException('Campaign was created but could not be loaded.');
    }

    /** Draft/scheduled campaigns can be edited; anything else cannot. */
    public function updateCampaign(int $tenantUserId, int $campaignId, string $role, array $data, ?DateTimeImmutable $now = null): ?array
    {
        $this->assertManage($role);
        $this->assertReady();
        $existing = $this->findCampaign($tenantUserId, $campaignId);
        if ($existing === null) {
            return null;
        }
        if (!in_array((string) $existing['status'], ['draft', 'scheduled'], true)) {
            throw new InvalidArgumentException('Only draft or scheduled campaigns can be edited.');
        }
        $merged = array_merge([
            'name' => $existing['name'],
            'message_body' => $existing['message_body'],
            'audience_type' => $existing['audience_type'],
            'tag_id' => $existing['tag_id'],
            'contact_ids' => json_decode((string) ($existing['audience_contact_ids'] ?? '[]'), true) ?: [],
            'scheduled_at' => $existing['scheduled_at'],
            'rate_per_minute' => $existing['rate_per_minute'],
        ], $data);
        $v = $this->validateCampaignData($tenantUserId, $merged, $now);
        $status = $v['scheduled_at'] !== null ? 'scheduled' : 'draft';
        $this->pdo->prepare(
            'UPDATE crm_campaigns SET name = ?, message_body = ?, status = ?, audience_type = ?, tag_id = ?,
             audience_contact_ids = ?, scheduled_at = ?, rate_per_minute = ?
             WHERE user_id = ? AND id = ?'
        )->execute([
            $v['name'], $v['message_body'], $status, $v['audience_type'], $v['tag_id'],
            $v['audience_contact_ids'], $v['scheduled_at'], $v['rate_per_minute'],
            $tenantUserId, $campaignId,
        ]);
        return $this->getCampaign($tenantUserId, $campaignId, $role);
    }

    /** Only draft/cancelled/completed campaigns can be deleted. */
    public function deleteCampaign(int $tenantUserId, int $campaignId, string $role): bool
    {
        $this->assertManage($role);
        $this->assertReady();
        $existing = $this->findCampaign($tenantUserId, $campaignId);
        if ($existing === null) {
            return false;
        }
        if (!in_array((string) $existing['status'], ['draft', 'cancelled', 'completed'], true)) {
            throw new InvalidArgumentException('Cancel the campaign before deleting it.');
        }
        $stmt = $this->pdo->prepare('DELETE FROM crm_campaigns WHERE user_id = ? AND id = ?');
        $stmt->execute([$tenantUserId, $campaignId]);
        return $stmt->rowCount() > 0;
    }

    public function getCampaign(int $tenantUserId, int $campaignId, string $role): ?array
    {
        $this->assertView($role);
        if (!self::tableExists($this->pdo)) {
            return null;
        }
        $this->syncQueueStatuses($tenantUserId, $campaignId);
        $row = $this->findCampaign($tenantUserId, $campaignId);
        if ($row === null) {
            return null;
        }
        $row['stats'] = $this->recipientStats($campaignId);
        return $this->presentCampaign($row);
    }

    /** @return array<int,array> newest first, with recipient stats */
    public function listCampaigns(int $tenantUserId, string $role, int $limit = 50): array
    {
        $this->assertView($role);
        if (!self::tableExists($this->pdo)) {
            return [];
        }
        $this->syncQueueStatuses($tenantUserId, null);
        $limit = max(1, min(200, $limit));
        $stmt = $this->pdo->prepare(
            "SELECT * FROM crm_campaigns WHERE user_id = ? ORDER BY id DESC LIMIT {$limit}"
        );
        $stmt->execute([$tenantUserId]);
        $out = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
            $row['stats'] = $this->recipientStats((int) $row['id']);
            $out[] = $this->presentCampaign($row);
        }
        return $out;
    }

    private function findCampaign(int $tenantUserId, int $campaignId): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM crm_campaigns WHERE user_id = ? AND id = ? LIMIT 1');
        $stmt->execute([$tenantUserId, $campaignId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    private function presentCampaign(array $row): array
    {
        $row['id'] = (int) $row['id'];
        $row['user_id'] = (int) $row['user_id'];
        $row['tag_id'] = isset($row['tag_id']) && $row['tag_id'] !== null ? (int) $row['tag_id'] : null;
        $row['rate_per_minute'] = (int) $row['rate_per_minute'];
        $row['total_recipients'] = (int) $row['total_recipients'];
        $row['skipped_optout_count'] = (int) $row['skipped_optout_count'];
        $row['skipped_duplicate_count'] = (int) $row['skipped_duplicate_count'];
        $row['contact_ids'] = json_decode((string) ($row['audience_contact_ids'] ?? '[]'), true) ?: [];
        unset($row['audience_contact_ids']);
        return $row;
    }

    private function validateCampaignData(int $tenantUserId, array $data, ?DateTimeImmutable $now): array
    {
        $name = trim((string) ($data['name'] ?? ''));
        if ($name === '' || mb_strlen($name) > 120) {
            throw new InvalidArgumentException('Give the campaign a name (up to 120 characters).');
        }
        $body = trim((string) ($data['message_body'] ?? ''));
        if ($body === '' || mb_strlen($body) > 4096) {
            throw new InvalidArgumentException('Write a message (up to 4096 characters). Use {name} and {phone} for personalisation.');
        }
        $audienceType = self::normalizeAudienceType((string) ($data['audience_type'] ?? 'all_opted_in'));
        if ($audienceType === null) {
            throw new InvalidArgumentException('Choose a valid audience.');
        }
        $tagId = isset($data['tag_id']) && (int) $data['tag_id'] > 0 ? (int) $data['tag_id'] : null;
        if ($audienceType === 'tag') {
            if ($tagId === null || !$this->tagBelongsToTenant($tenantUserId, $tagId)) {
                throw new InvalidArgumentException('Choose a valid tag for this campaign.');
            }
        } else {
            $tagId = null;
        }
        $contactIds = [];
        if ($audienceType === 'selected') {
            $raw = is_array($data['contact_ids'] ?? null) ? $data['contact_ids'] : [];
            $contactIds = array_values(array_unique(array_filter(array_map('intval', $raw), static fn (int $i): bool => $i > 0)));
            if ($contactIds === []) {
                throw new InvalidArgumentException('Select at least one contact.');
            }
            $contactIds = array_slice($contactIds, 0, self::MAX_AUDIENCE);
        }
        $scheduledAt = null;
        $rawSchedule = trim((string) ($data['scheduled_at'] ?? ''));
        if ($rawSchedule !== '') {
            $parsed = DateTimeImmutable::createFromFormat('Y-m-d\TH:i', $rawSchedule)
                ?: DateTimeImmutable::createFromFormat('Y-m-d H:i:s', $rawSchedule)
                ?: DateTimeImmutable::createFromFormat('Y-m-d H:i', $rawSchedule);
            if ($parsed === false) {
                throw new InvalidArgumentException('Choose a valid schedule date and time.');
            }
            $now ??= new DateTimeImmutable();
            if ($parsed <= $now) {
                throw new InvalidArgumentException('Schedule time must be in the future. Leave it empty to send manually.');
            }
            $scheduledAt = $parsed->format('Y-m-d H:i:s');
        }
        return [
            'name' => $name,
            'message_body' => $body,
            'audience_type' => $audienceType,
            'tag_id' => $tagId,
            'audience_contact_ids' => $contactIds === [] ? null : json_encode($contactIds),
            'scheduled_at' => $scheduledAt,
            'rate_per_minute' => self::clampRate((int) ($data['rate_per_minute'] ?? self::DEFAULT_RATE_PER_MINUTE)),
        ];
    }

    // ---- state machine ----------------------------------------------------

    private function transition(int $tenantUserId, int $campaignId, string $to): array
    {
        $campaign = $this->findCampaign($tenantUserId, $campaignId);
        if ($campaign === null) {
            throw new InvalidArgumentException('Campaign not found.');
        }
        $from = (string) $campaign['status'];
        if (!in_array($to, self::TRANSITIONS[$from] ?? [], true)) {
            throw new InvalidArgumentException("A {$from} campaign cannot move to {$to}.");
        }
        return $campaign;
    }

    /**
     * Start (or resume) sending. First start snapshots the audience
     * into crm_campaign_recipients; resume keeps the existing snapshot.
     * Then dispatches the first rate-limited batch.
     */
    public function startCampaign(int $tenantUserId, int $campaignId, string $role, ?DateTimeImmutable $now = null): array
    {
        $this->assertManage($role);
        $this->assertReady();
        $now ??= new DateTimeImmutable();
        $campaign = $this->transition($tenantUserId, $campaignId, 'sending');

        $stmt = $this->pdo->prepare('SELECT COUNT(*) FROM crm_campaign_recipients WHERE campaign_id = ?');
        $stmt->execute([$campaignId]);
        if ((int) $stmt->fetchColumn() === 0) {
            $audience = $this->resolveAudience(
                $tenantUserId,
                $role,
                (string) $campaign['audience_type'],
                isset($campaign['tag_id']) && $campaign['tag_id'] !== null ? (int) $campaign['tag_id'] : null,
                json_decode((string) ($campaign['audience_contact_ids'] ?? '[]'), true) ?: []
            );
            if ($audience['eligible'] === 0) {
                throw new InvalidArgumentException('No opted-in contacts match this audience, so there is nobody to send to.');
            }
            $insert = $this->pdo->prepare(
                'INSERT INTO crm_campaign_recipients
                 (campaign_id, user_id, contact_id, phone, normalized_phone, contact_name, status)
                 VALUES (?, ?, ?, ?, ?, ?, ?)'
            );
            $this->pdo->beginTransaction();
            try {
                foreach ($audience['recipients'] as $recipient) {
                    $insert->execute([
                        $campaignId, $tenantUserId, $recipient['contact_id'], $recipient['phone'],
                        $recipient['normalized_phone'], $recipient['contact_name'], 'pending',
                    ]);
                }
                $this->pdo->prepare(
                    'UPDATE crm_campaigns SET total_recipients = ?, skipped_optout_count = ?, skipped_duplicate_count = ?
                     WHERE user_id = ? AND id = ?'
                )->execute([
                    $audience['eligible'], $audience['skipped_optout'], $audience['skipped_duplicate'],
                    $tenantUserId, $campaignId,
                ]);
                $this->pdo->commit();
            } catch (Throwable $e) {
                $this->pdo->rollBack();
                throw $e;
            }
        }

        $this->pdo->prepare(
            "UPDATE crm_campaigns SET status = 'sending', started_at = COALESCE(started_at, ?)
             WHERE user_id = ? AND id = ?"
        )->execute([$now->format('Y-m-d H:i:s'), $tenantUserId, $campaignId]);

        $dispatch = $this->dispatchBatch($tenantUserId, $campaignId, null, $now);
        $fresh = $this->getCampaign($tenantUserId, $campaignId, $role);
        $fresh['dispatch'] = $dispatch;
        return $fresh;
    }

    /**
     * Pause: stops new dispatch and cancels this campaign's still-queued
     * queue rows, returning those recipients to pending so resume
     * re-enqueues them (with a fresh attempt/idempotency key).
     * Messages already sent cannot be recalled.
     */
    public function pauseCampaign(int $tenantUserId, int $campaignId, string $role): array
    {
        $this->assertManage($role);
        $this->assertReady();
        $this->transition($tenantUserId, $campaignId, 'paused');
        $this->cancelQueuedQueueRows($tenantUserId, $campaignId);
        $this->pdo->prepare(
            "UPDATE crm_campaign_recipients SET status = 'pending', queue_id = NULL, queued_at = NULL
             WHERE campaign_id = ? AND status = 'queued'"
        )->execute([$campaignId]);
        $this->pdo->prepare(
            "UPDATE crm_campaigns SET status = 'paused' WHERE user_id = ? AND id = ?"
        )->execute([$tenantUserId, $campaignId]);
        return $this->getCampaign($tenantUserId, $campaignId, $role);
    }

    /** Cancel: pending/queued recipients are cancelled, queued queue rows cancelled. */
    public function cancelCampaign(int $tenantUserId, int $campaignId, string $role): array
    {
        $this->assertManage($role);
        $this->assertReady();
        $this->transition($tenantUserId, $campaignId, 'cancelled');
        $this->cancelQueuedQueueRows($tenantUserId, $campaignId);
        $this->pdo->prepare(
            "UPDATE crm_campaign_recipients SET status = 'cancelled'
             WHERE campaign_id = ? AND status IN ('pending', 'queued')"
        )->execute([$campaignId]);
        $this->pdo->prepare(
            "UPDATE crm_campaigns SET status = 'cancelled', completed_at = COALESCE(completed_at, CURRENT_TIMESTAMP)
             WHERE user_id = ? AND id = ?"
        )->execute([$tenantUserId, $campaignId]);
        return $this->getCampaign($tenantUserId, $campaignId, $role);
    }

    private function cancelQueuedQueueRows(int $tenantUserId, int $campaignId): void
    {
        if (!$this->tableExistsNamed('message_queue')) {
            return;
        }
        try {
            $this->pdo->prepare(
                "UPDATE message_queue SET status = 'cancelled', error_message = 'Campaign paused or cancelled'
                 WHERE user_id = ? AND status = 'queued' AND id IN (
                     SELECT queue_id FROM crm_campaign_recipients
                     WHERE campaign_id = ? AND status = 'queued' AND queue_id IS NOT NULL
                 )"
            )->execute([$tenantUserId, $campaignId]);
        } catch (Throwable) {
            // Queue table shape differs pre-migration; recipient state
            // still moves, and the worker re-checks queue status.
        }
    }

    // ---- dispatch ----------------------------------------------------------

    /**
     * Enqueue the next rate-limited batch for a sending campaign.
     * Safe to call repeatedly / concurrently: recipients are claimed
     * atomically and enqueue uses a stable idempotency key.
     *
     * @return array{enqueued:int,skipped_optout:int,failed:int,remaining:int,rate_limited:bool,completed:bool}
     */
    public function dispatchBatch(int $tenantUserId, int $campaignId, ?int $limit = null, ?DateTimeImmutable $now = null): array
    {
        $this->assertReady();
        $now ??= new DateTimeImmutable();
        $campaign = $this->findCampaign($tenantUserId, $campaignId);
        if ($campaign === null) {
            throw new InvalidArgumentException('Campaign not found.');
        }
        $result = ['enqueued' => 0, 'skipped_optout' => 0, 'failed' => 0, 'remaining' => 0, 'rate_limited' => false, 'completed' => false];
        if ((string) $campaign['status'] !== 'sending') {
            $result['remaining'] = $this->pendingCount($campaignId);
            return $result;
        }

        // Rolling-minute rate limit across this campaign's enqueues.
        $rate = self::clampRate((int) $campaign['rate_per_minute']);
        $windowStart = $now->modify('-60 seconds')->format('Y-m-d H:i:s');
        $stmt = $this->pdo->prepare(
            "SELECT COUNT(*) FROM crm_campaign_recipients
             WHERE campaign_id = ? AND queued_at IS NOT NULL AND queued_at > ?"
        );
        $stmt->execute([$campaignId, $windowStart]);
        $alreadyQueued = (int) $stmt->fetchColumn();
        $budget = $rate - $alreadyQueued;
        if ($limit !== null) {
            $budget = min($budget, max(0, $limit));
        }
        if ($budget <= 0) {
            $result['rate_limited'] = true;
            $result['remaining'] = $this->pendingCount($campaignId);
            return $result;
        }

        // Claim candidates: fresh pending rows, plus queued rows whose
        // queue_id was never recorded (crash between claim and mark) —
        // re-enqueueing those replays the same idempotency key.
        $stmt = $this->pdo->prepare(
            "SELECT * FROM crm_campaign_recipients
             WHERE campaign_id = ? AND (status = 'pending' OR (status = 'queued' AND queue_id IS NULL))
             ORDER BY id ASC LIMIT " . (int) $budget
        );
        $stmt->execute([$campaignId]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];

        $suppressed = $this->suppressedPhoneKeys($tenantUserId);
        foreach ($rows as $row) {
            $recipientId = (int) $row['id'];
            $attempt = (int) $row['attempts'];

            // Re-check opt-in at dispatch time.
            if (!$this->contactStillOptedIn($tenantUserId, $row) || isset($suppressed[(string) $row['normalized_phone']])) {
                $this->pdo->prepare(
                    "UPDATE crm_campaign_recipients SET status = 'skipped_optout', error_message = 'Contact opted out before dispatch'
                     WHERE id = ? AND status IN ('pending', 'queued')"
                )->execute([$recipientId]);
                $result['skipped_optout']++;
                continue;
            }

            // Atomic claim. Fresh rows bump attempts (new idempotency
            // key); crash-recovery rows keep their attempt so the
            // enqueue replays instead of duplicating.
            if ((string) $row['status'] === 'pending') {
                $attempt++;
                $claim = $this->pdo->prepare(
                    "UPDATE crm_campaign_recipients SET status = 'queued', attempts = ?, queued_at = ?, error_message = NULL
                     WHERE id = ? AND status = 'pending'"
                );
                $claim->execute([$attempt, $now->format('Y-m-d H:i:s'), $recipientId]);
                if ($claim->rowCount() === 0) {
                    continue; // another dispatcher claimed it
                }
            }

            $body = strtr((string) $campaign['message_body'], [
                '{name}' => (string) ($row['contact_name'] ?? ''),
                '{phone}' => (string) $row['phone'],
            ]);
            $payload = [
                'source' => 'crm_campaign',
                'campaign_id' => $campaignId,
                'campaign_recipient_id' => $recipientId,
                'humanize' => true,
            ];
            $idempotencyKey = "crm-campaign-{$campaignId}-{$recipientId}-{$attempt}";
            try {
                $queueId = $this->enqueue($tenantUserId, (string) $row['phone'], $body, $payload, $idempotencyKey);
            } catch (Throwable $e) {
                if ($attempt >= self::MAX_ATTEMPTS) {
                    $this->pdo->prepare(
                        "UPDATE crm_campaign_recipients SET status = 'failed', error_message = ?
                         WHERE id = ? AND status = 'queued'"
                    )->execute([mb_substr($e->getMessage(), 0, 500), $recipientId]);
                    $result['failed']++;
                } else {
                    $this->pdo->prepare(
                        "UPDATE crm_campaign_recipients SET status = 'pending', queued_at = NULL, error_message = ?
                         WHERE id = ? AND status = 'queued'"
                    )->execute([mb_substr($e->getMessage(), 0, 500), $recipientId]);
                }
                continue;
            }
            $this->pdo->prepare(
                'UPDATE crm_campaign_recipients SET queue_id = ? WHERE id = ?'
            )->execute([$queueId, $recipientId]);
            $result['enqueued']++;
        }

        $result['remaining'] = $this->pendingCount($campaignId);
        if ($result['remaining'] === 0) {
            $this->syncQueueStatuses($tenantUserId, $campaignId);
            $stats = $this->recipientStats($campaignId);
            if (($stats['pending'] + $stats['queued']) === 0) {
                $this->pdo->prepare(
                    "UPDATE crm_campaigns SET status = 'completed', completed_at = ?
                     WHERE user_id = ? AND id = ? AND status = 'sending'"
                )->execute([$now->format('Y-m-d H:i:s'), $tenantUserId, $campaignId]);
                $result['completed'] = true;
            }
        }
        return $result;
    }

    /**
     * Drive every due scheduled campaign and every sending campaign
     * for a tenant. Called by the UI poll endpoint; a server cron can
     * call the same method for unattended schedules.
     *
     * @return array{started:int,dispatched:int}
     */
    public function dispatchDueCampaigns(int $tenantUserId, string $role, ?DateTimeImmutable $now = null): array
    {
        $this->assertManage($role);
        $this->assertReady();
        $now ??= new DateTimeImmutable();
        $started = 0;
        $dispatched = 0;

        $stmt = $this->pdo->prepare(
            "SELECT id FROM crm_campaigns
             WHERE user_id = ? AND status = 'scheduled' AND scheduled_at IS NOT NULL AND scheduled_at <= ?
             ORDER BY scheduled_at ASC LIMIT 20"
        );
        $stmt->execute([$tenantUserId, $now->format('Y-m-d H:i:s')]);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
            try {
                $this->startCampaign($tenantUserId, (int) $row['id'], $role, $now);
                $started++;
            } catch (InvalidArgumentException) {
                // e.g. audience became empty; leave scheduled, surface in UI.
            }
        }

        $stmt = $this->pdo->prepare(
            "SELECT id FROM crm_campaigns WHERE user_id = ? AND status = 'sending' ORDER BY id ASC LIMIT 20"
        );
        $stmt->execute([$tenantUserId]);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
            $r = $this->dispatchBatch($tenantUserId, (int) $row['id'], null, $now);
            $dispatched += $r['enqueued'];
        }
        return ['started' => $started, 'dispatched' => $dispatched];
    }

    private function contactStillOptedIn(int $tenantUserId, array $recipient): bool
    {
        $contactId = isset($recipient['contact_id']) && $recipient['contact_id'] !== null ? (int) $recipient['contact_id'] : 0;
        if ($contactId > 0) {
            $stmt = $this->pdo->prepare('SELECT opt_in FROM contacts WHERE user_id = ? AND id = ? LIMIT 1');
            $stmt->execute([$tenantUserId, $contactId]);
            $optIn = $stmt->fetchColumn();
            return $optIn !== false && (int) $optIn === 1;
        }
        $stmt = $this->pdo->prepare(
            'SELECT opt_in FROM contacts WHERE user_id = ? AND (phone = ? OR normalized_phone = ?) LIMIT 1'
        );
        $stmt->execute([$tenantUserId, (string) $recipient['phone'], (string) $recipient['normalized_phone']]);
        $optIn = $stmt->fetchColumn();
        return $optIn !== false && (int) $optIn === 1;
    }

    private function enqueue(int $tenantUserId, string $phone, string $body, array $payload, string $idempotencyKey): int
    {
        if ($this->enqueueFn !== null) {
            return (int) ($this->enqueueFn)($tenantUserId, $phone, $body, $payload, $idempotencyKey);
        }
        if (!function_exists('enqueue_message')) {
            throw new RuntimeException('Message queue is not available.');
        }
        // Worker orders by priority DESC (higher first); direct
        // replies use 5, so campaigns enqueue at 3 and never starve
        // one-to-one conversations.
        return enqueue_message($tenantUserId, null, $phone, $body, $payload, 3, $idempotencyKey);
    }

    private function pendingCount(int $campaignId): int
    {
        $stmt = $this->pdo->prepare(
            "SELECT COUNT(*) FROM crm_campaign_recipients WHERE campaign_id = ? AND status = 'pending'"
        );
        $stmt->execute([$campaignId]);
        return (int) $stmt->fetchColumn();
    }

    /** @return array<string,int> counts per recipient status + total */
    public function recipientStats(int $campaignId): array
    {
        $stats = array_fill_keys(self::RECIPIENT_STATUSES, 0);
        $stats['total'] = 0;
        if (!self::tableExists($this->pdo)) {
            return $stats;
        }
        $stmt = $this->pdo->prepare(
            'SELECT status, COUNT(*) AS total FROM crm_campaign_recipients WHERE campaign_id = ? GROUP BY status'
        );
        $stmt->execute([$campaignId]);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
            $stats[(string) $row['status']] = (int) $row['total'];
            $stats['total'] += (int) $row['total'];
        }
        return $stats;
    }

    /**
     * Reflect message_queue outcomes onto recipients: sent/delivered/
     * read -> sent, failed/dead_letter -> failed, cancelled -> cancelled.
     * A sending campaign with nothing pending/queued completes.
     */
    public function syncQueueStatuses(int $tenantUserId, ?int $campaignId): void
    {
        if (!self::tableExists($this->pdo) || !$this->tableExistsNamed('message_queue')) {
            return;
        }
        try {
            $scope = $campaignId !== null ? ' AND r.campaign_id = ?' : '';
            $params = $campaignId !== null ? [$tenantUserId, $campaignId] : [$tenantUserId];
            $stmt = $this->pdo->prepare(
                "SELECT r.id AS recipient_id, r.campaign_id, q.status AS queue_status
                 FROM crm_campaign_recipients r
                 JOIN message_queue q ON q.id = r.queue_id AND q.user_id = r.user_id
                 WHERE r.user_id = ? AND r.status = 'queued'{$scope}
                 LIMIT 1000"
            );
            $stmt->execute($params);
            $map = [
                'sent' => 'sent', 'delivered' => 'sent', 'read' => 'sent',
                'failed' => 'failed', 'dead_letter' => 'failed',
                'cancelled' => 'cancelled',
            ];
            $touchedCampaigns = [];
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
                $to = $map[(string) $row['queue_status']] ?? null;
                if ($to === null) {
                    continue;
                }
                if ($to === 'sent') {
                    $this->pdo->prepare(
                        "UPDATE crm_campaign_recipients SET status = 'sent', sent_at = COALESCE(sent_at, CURRENT_TIMESTAMP)
                         WHERE id = ? AND status = 'queued'"
                    )->execute([(int) $row['recipient_id']]);
                } else {
                    $this->pdo->prepare(
                        'UPDATE crm_campaign_recipients SET status = ? WHERE id = ? AND status = ?'
                    )->execute([$to, (int) $row['recipient_id'], 'queued']);
                }
                $touchedCampaigns[(int) $row['campaign_id']] = true;
            }
            foreach (array_keys($touchedCampaigns) as $cid) {
                $stats = $this->recipientStats($cid);
                if ($stats['total'] > 0 && ($stats['pending'] + $stats['queued']) === 0) {
                    $this->pdo->prepare(
                        "UPDATE crm_campaigns SET status = 'completed', completed_at = COALESCE(completed_at, CURRENT_TIMESTAMP)
                         WHERE user_id = ? AND id = ? AND status = 'sending'"
                    )->execute([$tenantUserId, $cid]);
                }
            }
        } catch (Throwable) {
            // Queue table not migrated yet; stats stay at queued.
        }
    }
}
