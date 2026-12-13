import { sendMailTool } from './send-mail.mjs';
import { memoryTool } from './memory.mjs';
import { sendWhatsappTool } from './send-whatsapp.mjs';

export const SYSTEM_TOOLS = [
  sendMailTool,
  memoryTool,
  sendWhatsappTool
];

export async function loadAvailableSystemTools(ctx = {}) {
  const available = [];
  for (const tool of SYSTEM_TOOLS) {
    if (typeof tool.isAvailable === 'function') {
      const ok = await tool.isAvailable(ctx);
      if (!ok) continue;
    }
    available.push(tool);
  }
  return available;
}
