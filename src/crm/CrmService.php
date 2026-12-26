<?php

declare(strict_types=1);

/**
 * CRM actions (Phase 1). Sending goes through the existing gateway
 * queue (enqueue_message) so pacing, anti-ban, retry and media temp
 * cleanup stay exactly as they are. CRM never talks to the WhatsApp engine.
 */
final class CrmService
{
    public function __construct(private PDO $pdo, private CrmRepository $repo)
    {
    }

    public static function make(PDO $pdo): self
    {
        return new self($pdo, new CrmRepository($pdo));
    }

    /**
     * Queue a reply in a conversation. Returns queue id.
     * $attachment is a save_uploaded_media() result or null.
     */
    public function sendReply(int $userId, int $conversationId, string $body, ?array $attachment = null, ?string $senderName = null): int
    {
        $conv = $this->repo->conversation($userId, $conversationId);
        if ($conv === null) {
            throw new InvalidArgumentException('Conversation not found.');
        }
        $body = trim($body);
        if ($body === '' && $attachment === null) {
            throw new InvalidArgumentException('Write a message or attach a file.');
        }
        $phone = (string) $conv['phone'];

        // History copy of CRM attachments first: the queued temp file
        // is deleted after send, so register a copy as tenant media
        // (30-day expiry, same as inbound) for inbox rendering.
        $mediaRef = null;
        if ($attachment !== null && !empty($attachment['path']) && is_file((string) $attachment['path'])) {
            try {
                $ext = strtolower(pathinfo((string) $attachment['path'], PATHINFO_EXTENSION));
                $historyPath = dirname((string) $attachment['path']) . DIRECTORY_SEPARATOR
                    . 'media_' . bin2hex(random_bytes(16)) . ($ext !== '' ? '.' . $ext : '');
                if (copy((string) $attachment['path'], $historyPath)) {
                    $history = $attachment;
                    $history['path'] = $historyPath;
                    $mediaRef = 'meta-media:' . meta_media_register($userId, $history, 'upload', $this->pdo);
                }
            } catch (Throwable) {
                $mediaRef = null; // history copy is best-effort
            }
        }

        $preview = $body !== '' ? $body : ('[' . (string) ($attachment['type'] ?? 'file') . ']');
        $cleanSender = ($senderName !== null && trim($senderName) !== '') ? mb_substr(trim($senderName), 0, 120) : 'CRM';
        // Chat row BEFORE enqueue so the queue payload carries
        // chat_message_id: the worker stamps wa_message_id and the
        // sent -> delivered -> read status (ticks) onto this row.
        $this->pdo->prepare(
            "INSERT INTO chat_messages
             (user_id, conversation_id, sender_type, sender_name, message_type, body, media_url, status)
             VALUES (?, ?, 'agent', ?, ?, ?, ?, 'queued')"
        )->execute([
            $userId,
            $conversationId,
            $cleanSender,
            $attachment !== null ? (string) ($attachment['type'] ?? 'document') : 'text',
            $preview,
            $mediaRef,
        ]);
        $chatMessageId = (int) $this->pdo->lastInsertId();

        $payload = ['source' => 'crm', 'conversation_id' => $conversationId, 'chat_message_id' => $chatMessageId];
        if ($attachment !== null) {
            $payload['attachment'] = [
                'path' => $attachment['path'],
                'name' => $attachment['name'],
                'type' => $attachment['type'],
                'mime' => $attachment['mime'],
                'is_temp' => true,
            ];
        }
        try {
            $queueId = enqueue_message($userId, null, $phone, $body, $payload);
        } catch (Throwable $e) {
            $this->pdo->prepare(
                "UPDATE chat_messages SET status = 'failed' WHERE id = ? AND user_id = ?"
            )->execute([$chatMessageId, $userId]);
            throw $e;
        }

        // Human replied from CRM: pause the bot for this conversation so
        // the personal assistant does not talk over the agent.
        $this->pdo->prepare(
            'UPDATE chat_conversations
             SET last_message = ?, last_message_at = NOW(), unread_count = 0, bot_paused = 1
             WHERE user_id = ? AND id = ?'
        )->execute([mb_substr($preview, 0, 200), $userId, $conversationId]);

        return $queueId;
    }
}
