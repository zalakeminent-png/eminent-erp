// Global date/time formatting for the Order Management System.
// Date  : 30-June-2026
// Time  : HH:MM:SS AM/PM (12-hour)
// Zone  : Indian Standard Time (Asia/Kolkata)

const MONTHS = [
  'January', 'February', 'March', 'April', 'May', 'June',
  'July', 'August', 'September', 'October', 'November', 'December',
];

const IST_TZ = 'Asia/Kolkata';

const toIstParts = (d: Date) => {
  const parts = new Intl.DateTimeFormat('en-GB', {
    timeZone: IST_TZ,
    year: 'numeric', month: '2-digit', day: '2-digit',
    hour: '2-digit', minute: '2-digit', second: '2-digit',
    hour12: false,
  }).formatToParts(d).reduce<Record<string, string>>((acc, p) => {
    if (p.type !== 'literal') acc[p.type] = p.value;
    return acc;
  }, {});
  return {
    year: Number(parts.year),
    month: Number(parts.month),
    day: Number(parts.day),
    hour: Number(parts.hour) % 24,
    minute: Number(parts.minute),
    second: Number(parts.second),
  };
};

const parseInput = (input: string | Date | null | undefined): Date | null => {
  if (!input) return null;
  if (input instanceof Date) return isNaN(input.getTime()) ? null : input;
  const s = String(input).trim();
  if (!s) return null;
  // Plain YYYY-MM-DD → treat as IST calendar date (avoid TZ shift).
  if (/^\d{4}-\d{2}-\d{2}$/.test(s)) {
    const [y, m, d] = s.split('-').map(Number);
    return new Date(Date.UTC(y, m - 1, d, 0, 0, 0));
  }
  const d = new Date(s);
  return isNaN(d.getTime()) ? null : d;
};

/** Format as `30-June-2026`. Returns `N.A.` for empty/invalid. */
export const formatDate = (input: string | Date | null | undefined): string => {
  const d = parseInput(input);
  if (!d) return 'N.A.';
  // For pure date strings, format from UTC parts (no TZ shift).
  if (typeof input === 'string' && /^\d{4}-\d{2}-\d{2}$/.test(input.trim())) {
    return `${String(d.getUTCDate()).padStart(2, '0')}-${MONTHS[d.getUTCMonth()]}-${d.getUTCFullYear()}`;
  }
  const p = toIstParts(d);
  return `${String(p.day).padStart(2, '0')}-${MONTHS[p.month - 1]}-${p.year}`;
};

/** Format as `04:45:12 PM` (IST). */
export const formatTime = (input: string | Date | null | undefined): string => {
  const d = parseInput(input);
  if (!d) return 'N.A.';
  const p = toIstParts(d);
  const ampm = p.hour >= 12 ? 'PM' : 'AM';
  const h12 = p.hour % 12 === 0 ? 12 : p.hour % 12;
  return `${String(h12).padStart(2, '0')}:${String(p.minute).padStart(2, '0')}:${String(p.second).padStart(2, '0')} ${ampm}`;
};

/** Format as `30-June-2026, 04:45:12 PM IST`. */
export const formatDateTime = (input: string | Date | null | undefined): string => {
  const d = parseInput(input);
  if (!d) return 'N.A.';
  return `${formatDate(d)}, ${formatTime(d)} IST`;
};

/** `Generated On: 30-June-2026, 04:45:12 PM IST` */
export const formatGeneratedOn = (input: string | Date | null | undefined = new Date()): string =>
  `Generated On: ${formatDateTime(input)}`;

/** Fallback helper — returns the formatted value or `N.A.` if missing. */
export const orNA = (value: string | null | undefined): string =>
  value && String(value).trim() ? String(value) : 'N.A.';
