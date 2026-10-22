import type jsPDF from 'jspdf';

/**
 * jsPDF's built-in fonts (Helvetica, Times, Courier) only cover Latin-1.
 * A single character outside that range (e.g. ″, —, “) makes jsPDF write the
 * whole line as 16-bit text, which renders with wide gaps between letters.
 */
const REPLACEMENTS: Record<string, string> = {
  '″': '"', // ″ double prime
  '′': "'", // ′ prime
  '“': '"', // “
  '”': '"', // ”
  '„': '"', // „
  '‘': "'", // ‘
  '’': "'", // ’
  '‚': "'", // ‚
  '—': '-', // — em dash
  '–': '-', // – en dash
  '−': '-', // − minus sign
  '…': '...', // …
  '•': '*', // •
  '™': 'TM', // ™
  '₹': 'Rs.', // ₹
  '≤': '<=', // ≤
  '≥': '>=', // ≥
  ' ': ' ', // non-breaking space
  '​': '', // zero-width space
};

export function pdfSafeText(input: string): string {
  let out = '';
  for (const ch of input) {
    if (ch in REPLACEMENTS) out += REPLACEMENTS[ch];
    // Anything else outside Latin-1 cannot be drawn by the built-in fonts.
    else if ((ch.codePointAt(0) ?? 0) <= 0xff) out += ch;
  }
  return out;
}

const sanitize = (value: unknown): unknown => {
  if (typeof value === 'string') return pdfSafeText(value);
  if (Array.isArray(value)) return value.map(sanitize);
  return value;
};

/** Sanitise every string drawn or wrapped by this document, including jspdf-autotable cells. */
export function makePdfTextSafe(doc: jsPDF): jsPDF {
  const originalText = doc.text.bind(doc);
  const originalSplit = doc.splitTextToSize.bind(doc);
  const target = doc as unknown as Record<string, (...args: unknown[]) => unknown>;
  const callText = originalText as unknown as (...args: unknown[]) => unknown;
  const callSplit = originalSplit as unknown as (...args: unknown[]) => unknown;
  target.text = (text, ...rest) => callText(sanitize(text), ...rest);
  target.splitTextToSize = (text, ...rest) => callSplit(sanitize(text), ...rest);
  return doc;
}
