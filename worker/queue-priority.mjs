/**
 * Central message_queue priority constants.
 * Bot replies, tool sends, reminders, and direct admin sends always jump ahead
 * of bulk queued traffic (priority 5).
 */
export const BOT_SUPERIOR_PRIORITY = 100;
export const NORMAL_QUEUE_PRIORITY = 5;
