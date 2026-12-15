/**
 * WhatsApp Output Formatter & Rendering Layer
 *
 * Converts raw LLM output (Standard Markdown, LaTeX math, links, tables, etc.)
 * into clean, properly rendered WhatsApp-compatible text.
 */

const SUPERSCRIPTS = {
  '0': '⁰', '1': '¹', '2': '²', '3': '³', '4': '⁴',
  '5': '⁵', '6': '⁶', '7': '⁷', '8': '⁸', '9': '⁹',
  '+': '⁺', '-': '⁻', '=': '⁼', '(': '⁽', ')': '⁾',
  'n': 'ⁿ', 'i': 'ⁱ'
};

const SUBSCRIPTS = {
  '0': '₀', '1': '₁', '2': '₂', '3': '₃', '4': '₄',
  '5': '₅', '6': '₆', '7': '₇', '8': '₈', '9': '₉',
  '+': '₊', '-': '₋', '=': '₌', '(': '₍', ')': '₎',
  'a': 'ₐ', 'e': 'ₑ', 'o': 'ₒ', 'x': 'ₓ', 'h': 'ₕ',
  'k': 'ₖ', 'l': 'ₗ', 'm': 'ₘ', 'n': 'ₙ', 'p': 'ₚ',
  's': 'ₛ', 't': 'ₜ'
};

const LATEX_SYMBOLS = [
  [/\\Rightarrow|\\implies/g, '⇒'],
  [/\\Leftarrow/g, '⇐'],
  [/\\Leftrightarrow|\\iff/g, '⇔'],
  [/\\rightarrow|\\to(?![a-zA-Z])/g, '→'],
  [/\\leftarrow/g, '←'],
  [/\\leftrightarrow/g, '↔'],
  [/\\times/g, '×'],
  [/\\cdot/g, '·'],
  [/\\div/g, '÷'],
  [/\\pm/g, '±'],
  [/\\mp/g, '∓'],
  [/\\approx/g, '≈'],
  [/\\neq|\\ne(?![a-zA-Z])/g, '≠'],
  [/\\leq|\\le(?![a-zA-Z])/g, '≤'],
  [/\\geq|\\ge(?![a-zA-Z])/g, '≥'],
  [/\\equiv/g, '≡'],
  [/\\infty/g, '∞'],
  [/\^\\circ|\\degree/g, '°'],
  [/\\pi(?![a-zA-Z])/g, 'π'],
  [/\\theta(?![a-zA-Z])/g, 'θ'],
  [/\\alpha(?![a-zA-Z])/g, 'α'],
  [/\\beta(?![a-zA-Z])/g, 'β'],
  [/\\gamma(?![a-zA-Z])/g, 'γ'],
  [/\\delta(?![a-zA-Z])/g, 'δ'],
  [/\\Delta(?![a-zA-Z])/g, 'Δ'],
  [/\\sigma(?![a-zA-Z])/g, 'σ'],
  [/\\Sigma(?![a-zA-Z])/g, 'Σ'],
  [/\\lambda(?![a-zA-Z])/g, 'λ'],
  [/\\mu(?![a-zA-Z])/g, 'μ'],
  [/\\omega(?![a-zA-Z])/g, 'ω'],
  [/\\Omega(?![a-zA-Z])/g, 'Ω'],
  [/\\sum(?![a-zA-Z])/g, '∑'],
  [/\\prod(?![a-zA-Z])/g, '∏'],
  [/\\int(?![a-zA-Z])/g, '∫'],
  [/\\partial(?![a-zA-Z])/g, '∂'],
  [/\\in(?![a-zA-Z])/g, '∈'],
  [/\\notin(?![a-zA-Z])/g, '∉'],
  [/\\subset(?![a-zA-Z])/g, '⊂'],
  [/\\cup(?![a-zA-Z])/g, '∪'],
  [/\\cap(?![a-zA-Z])/g, '∩'],
  [/\\forall(?![a-zA-Z])/g, '∀'],
  [/\\exists(?![a-zA-Z])/g, '∃'],
  [/\\therefore(?![a-zA-Z])/g, '∴'],
  [/\\because(?![a-zA-Z])/g, '∵'],
  [/\\angle(?![a-zA-Z])/g, '∠'],
  [/\\perp(?![a-zA-Z])/g, '⊥'],
  [/\\parallel(?![a-zA-Z])/g, '∥'],
  [/\\ldots|\\cdots|\\dots/g, '...']
];

function toScript(text, map, fallbackPrefix) {
  const chars = [...text];
  if (chars.every((c) => map[c] !== undefined)) {
    return chars.map((c) => map[c]).join('');
  }
  return text.length === 1 ? `${fallbackPrefix}${text}` : `${fallbackPrefix}(${text})`;
}

/**
 * Convert a LaTeX math expression into readable Unicode plain text.
 */
function convertLatexMath(expr) {
  let out = expr.trim();

  // Spacing commands -> single space
  out = out.replace(/\\[;,:\s!]|\\q?quad(?![a-zA-Z])/g, ' ');

  // Text wrappers: \text{...}, \mathrm{...}, \mathbf{...}, etc.
  out = out.replace(/\\(?:text|mathrm|mathbf|mathit|textbf|textit)\{([^{}]*)\}/g, '$1');

  // Fractions: \frac{a}{b} -> a/b or (a)/(b)
  for (let i = 0; i < 3; i++) {
    out = out.replace(/\\d?frac\{([^{}]+)\}\{([^{}]+)\}/g, (_, num, den) => {
      const n = num.trim();
      const d = den.trim();
      const nWrap = /[+\-\s]/.test(n) ? `(${n})` : n;
      const dWrap = /[+\-\s]/.test(d) ? `(${d})` : d;
      return `${nWrap}/${dWrap}`;
    });
  }

  // Square roots: \sqrt{x} -> √x or √(x)
  out = out.replace(/\\sqrt\{([^{}]+)\}/g, (_, inner) => {
    const t = inner.trim();
    return /^[a-zA-Z0-9]$/.test(t) ? `√${t}` : `√(${t})`;
  });

  // Replace LaTeX symbols
  for (const [pattern, replacement] of LATEX_SYMBOLS) {
    out = out.replace(pattern, replacement);
  }

  // Remove \left and \right delimiters
  out = out.replace(/\\(?:left|right)(?=[()[\]{}|.])/g, '');
  out = out.replace(/\\\{/g, '{').replace(/\\\}/g, '}');

  // Superscripts & subscripts (braced then single-char)
  out = out.replace(/\^\{([^{}]+)\}/g, (_, inner) => toScript(inner.trim(), SUPERSCRIPTS, '^'));
  out = out.replace(/\^([0-9ni+\-=])/g, (_, ch) => SUPERSCRIPTS[ch] || `^${ch}`);

  out = out.replace(/_\{([^{}]+)\}/g, (_, inner) => toScript(inner.trim(), SUBSCRIPTS, '_'));
  out = out.replace(/_([0-9aehklmnopstx+\-=])/g, (_, ch) => SUBSCRIPTS[ch] || `_${ch}`);

  // Clean up remaining braces around simple tokens & collapse spaces
  out = out.replace(/\{([^{}]+)\}/g, '$1');
  out = out.replace(/\s{2,}/g, ' ').trim();

  return out;
}

/**
 * Convert Markdown pipe tables into clean WhatsApp-readable lines.
 */
function convertMarkdownTables(text) {
  const lines = text.split('\n');
  const result = [];
  let i = 0;

  while (i < lines.length) {
    const line = lines[i];
    const nextLine = lines[i + 1] || '';

    // Detect table header + separator row (e.g. | Col1 | Col2 | \n | --- | --- |)
    if (
      /^\s*\|.+\|\s*$/.test(line) &&
      /^\s*\|[\s:|-]+\|\s*$/.test(nextLine) &&
      nextLine.includes('-')
    ) {
      const parseRow = (row) =>
        row
          .trim()
          .replace(/^\|/, '')
          .replace(/\|$/, '')
          .split('|')
          .map((c) => c.trim());

      const headers = parseRow(line);
      i += 2; // Skip header and separator

      while (i < lines.length && /^\s*\|.+\|\s*$/.test(lines[i])) {
        const cells = parseRow(lines[i]);
        const pairs = cells
          .map((cell, idx) => {
            const header = headers[idx];
            if (!cell) return null;
            return header ? `*${header}:* ${cell}` : cell;
          })
          .filter(Boolean);

        if (pairs.length > 0) {
          result.push(`• ${pairs.join(' | ')}`);
        }
        i++;
      }
      continue;
    }

    result.push(line);
    i++;
  }

  return result.join('\n');
}

/**
 * Balance or clean unmatched WhatsApp bold '*' markers on a single line
 * so an unclosed '*' doesn't break formatting for the rest of the line.
 */
function sanitizeUnbalancedAsterisks(line) {
  // Ignore lines without '*'
  if (!line.includes('*')) return line;

  // Fix common LLM glitch: "• *Statement: ..." missing closing '*' right after ':'
  // when another stray '*' later on the line would otherwise pair with it.
  let out = line.replace(
    /^(\s*(?:•|◦|-|\d+\.)\s+)\*([^*\n:]{1,40}:)(?!\*)(?=\s)/,
    '$1*$2*'
  );

  // Match '*' that act as formatting delimiters (not standalone math like '3 * 4')
  const indices = [];
  for (let i = 0; i < out.length; i++) {
    if (out[i] !== '*') continue;
    const prev = i > 0 ? out[i - 1] : ' ';
    const next = i < out.length - 1 ? out[i + 1] : ' ';
    if (prev === ' ' && next === ' ') continue; // standalone multiplication '*'
    indices.push(i);
  }

  if (indices.length % 2 === 0) return out;

  // Odd number of formatting '*' on this line: remove the last stray unmatched '*'
  const lastIdx = indices[indices.length - 1];
  return out.slice(0, lastIdx) + out.slice(lastIdx + 1);
}

/**
 * Format raw AI text for clean WhatsApp rendering.
 *
 * @param {string} rawText
 * @returns {string}
 */
export function formatForWhatsApp(rawText) {
  if (typeof rawText !== 'string') return '';
  if (!rawText.trim()) return '';

  // 1. Normalize line endings & non-breaking/narrow spaces
  let text = rawText
    .replace(/\r\n?/g, '\n')
    .replace(/[\u00A0\u202F\u2007]/g, ' ');

  // 2. Strip any leaked internal reasoning tags
  text = text.replace(/<(?:thinking|thought)>[\s\S]*?<\/(?:thinking|thought)>/gi, '').trim();

  // 3. Protect fenced code blocks (```...```) and inline code (`...`)
  const codeBlocks = [];
  text = text.replace(/```(?:[a-zA-Z0-9_+-]+)?\n?([\s\S]*?)```/g, (_, code) => {
    const token = `\x00WA_CODEBLOCK_${codeBlocks.length}\x00`;
    codeBlocks.push('```\n' + code.replace(/\n+$/, '') + '\n```');
    return token;
  });

  const inlineCodes = [];
  text = text.replace(/`([^`\n]+)`/g, (match) => {
    const token = `\x00WA_INLINECODE_${inlineCodes.length}\x00`;
    inlineCodes.push(match);
    return token;
  });

  // 4. Convert LaTeX block math (\[...\] and $$...$$)
  text = text.replace(/\\\[([\s\S]*?)\\\]/g, (_, expr) => `\n${convertLatexMath(expr)}\n`);
  text = text.replace(/\$\$([\s\S]*?)\$\$/g, (_, expr) => `\n${convertLatexMath(expr)}\n`);

  // 5. Convert LaTeX inline math (\(...\) and $...$ when it looks like math, not currency)
  text = text.replace(/\\\(([\s\S]*?)\\\)/g, (_, expr) => convertLatexMath(expr));
  text = text.replace(/(?<!\\)\$([^$\n]+?)\$/g, (full, expr) => {
    // Skip currency like $100, $19.99, $50k
    if (/^\s*\d[\d,.]*(?:\s*[kmbKMB])?\s*$/.test(expr)) {
      return full;
    }
    if (/[\\^_=+\-*/<>]|\b(?:sin|cos|tan|log|ln|sqrt)\b/.test(expr)) {
      return convertLatexMath(expr);
    }
    return full;
  });

  // 6. Convert Markdown tables to clean bulleted rows
  text = convertMarkdownTables(text);

  // 7. Convert Markdown headings (# Heading) -> *Heading*
  text = text.replace(/^\s{0,3}#{1,6}\s+(.+?)\s*#*$/gm, (_, heading) => {
    const clean = heading.replace(/\*\*|__/g, '').replace(/^\*(.+)\*$/, '$1').trim();
    return `*${clean}*`;
  });

  // 7b. Plain numeric multiplication (2*3, 3 *4) -> × so the '*' is not
  // mistaken for a bold delimiter and deleted/rendered as bold by WhatsApp.
  // Digit-before + digit/'('-after only: *bold*, **bold**, *5 stars*, 2**3 untouched.
  text = text.replace(/(\d(?:[.,]\d+)?)(\s*)\*(\s*)(?=\d|\()/g, '$1$2\u00d7$3');

  // 8. Convert Markdown bold (**text** / __text__) -> *text*
  //    and strikethrough (~~text~~) -> ~text~
  text = text.replace(/\*\*([^*\n]+?)\*\*/g, '*$1*');
  text = text.replace(/__([^_\n]+?)__/g, '*$1*');
  text = text.replace(/~~([^~\n]+?)~~/g, '~$1~');

  // Collapse accidental triple+ asterisks like ***text*** -> *text*
  text = text.replace(/\*{3,}([^*\n]+?)\*{3,}/g, '*$1*');

  // 9. Convert Markdown images & links: ![alt](url) and [label](url)
  text = text.replace(/!\[([^\]]*)\]\(([^)\s]+)\)/g, (_, alt, url) => (alt ? `${alt}: ${url}` : url));
  text = text.replace(/\[([^\]]+)\]\(([^)\s]+)\)/g, (_, label, url) => {
    const cleanLabel = label.trim();
    return cleanLabel === url ? url : `${cleanLabel} (${url})`;
  });

  // 10. Convert horizontal rules (---, ***, ___)
  text = text.replace(/^\s*(?:[-*_]\s*){3,}$/gm, '──────────');

  // 11. Normalize bullet lists (- item or * item) to WhatsApp-friendly bullets
  text = text.replace(/^([ ]{2,})[-*]\s+/gm, '  ◦ ');
  text = text.replace(/^[-*]\s+/gm, '• ');

  // 12. Fix unmatched '*' per line so broken LLM bolding doesn't leak
  text = text
    .split('\n')
    .map((line) => sanitizeUnbalancedAsterisks(line.replace(/[ \t]+$/g, '')))
    .join('\n');

  // 13. Restore inline code and code blocks
  text = text.replace(/\x00WA_INLINECODE_(\d+)\x00/g, (_, idx) => inlineCodes[Number(idx)] ?? '');
  text = text.replace(/\x00WA_CODEBLOCK_(\d+)\x00/g, (_, idx) => codeBlocks[Number(idx)] ?? '');

  // 14. Collapse 3+ consecutive newlines into 2 newlines and trim
  text = text.replace(/\n{3,}/g, '\n\n').trim();

  return text;
}
