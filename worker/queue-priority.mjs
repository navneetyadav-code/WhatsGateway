/**
 * Central message_queue priority constants.
 * Bot replies, tool sends, reminders, and direct admin sends always jump ahead
 * of bulk campaign/chatbot traffic (priority 5).
 */
export const BOT_SUPERIOR_PRIORITY = 100;
export const CAMPAIGN_NORMAL_PRIORITY = 5;
