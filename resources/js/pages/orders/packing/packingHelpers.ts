import { Order, DispatchLot, PackingList, PackingItem, PackingBox } from './legacyTypes';

export interface PendingRow {
  itemId: string;          // OrderItem.id or `primer:<orderItemId>`
  productCode: string;
  description: string;
  unit: string;
  isPrimer: boolean;
  totalQty: number;
}

export const buildPendingRows = (order: Order, lot?: DispatchLot): PendingRow[] => {
  const rows: PendingRow[] = [];
  const src = lot
    ? lot.items
        .map(li => ({ orderItem: order.items.find(i => i.id === li.itemId), qty: li.quantity }))
        .filter(x => x.orderItem)
    : order.items.map(oi => ({ orderItem: oi, qty: oi.quantity }));

  src.forEach(({ orderItem, qty }) => {
    const oi = orderItem!;
    rows.push({
      itemId: oi.id,
      productCode: oi.productCode,
      description: oi.description,
      unit: oi.unit,
      isPrimer: false,
      totalQty: qty,
    });
    if (oi.primerRequired && (oi.primerQty ?? 0) > 0) {
      rows.push({
        itemId: `primer:${oi.id}`,
        productCode: `PRIMER-${oi.productCode}`,
        description: `Primer for ${oi.productCode}`,
        unit: 'Ltr',
        isPrimer: true,
        totalQty: oi.primerQty ?? 0,
      });
    }
  });
  return rows;
};

export const sumPackedForItem = (boxes: PackingBox[], itemId: string): number =>
  boxes.reduce(
    (s, b) =>
      s +
      b.contents
        .filter(c => c.itemId === itemId)
        .reduce((a, c) => a + (Number(c.quantity) || 0), 0),
    0,
  );

export const derivePackingItems = (boxes: PackingBox[]): PackingItem[] => {
  const map = new Map<string, PackingItem>();
  boxes.forEach(b => {
    b.contents.forEach(c => {
      if (c.isPrimer) return;
      const existing = map.get(c.itemId);
      if (existing) {
        existing.numberOfBoxes += 1;
      } else {
        map.set(c.itemId, {
          itemId: c.itemId,
          productCode: c.productCode,
          numberOfBoxes: 1,
          piecesPerBox: c.quantity,
          boxLength: b.length,
          boxBreadth: b.breadth,
          boxHeight: b.height,
          netWeightPerBox: b.netWeight,
          grossWeightPerBox: b.grossWeight,
        });
      }
    });
  });
  return Array.from(map.values());
};

export const legacyItemsToBoxes = (items: PackingItem[], order?: Order): PackingBox[] => {
  const boxes: PackingBox[] = [];
  let n = 1;
  items.forEach(it => {
    const oi = order?.items.find(i => i.id === it.itemId);
    for (let i = 0; i < (it.numberOfBoxes || 0); i++) {
      boxes.push({
        id: `bx_${Date.now()}_${n}_${Math.random().toString(36).slice(2, 5)}`,
        boxNumber: n++,
        length: it.boxLength,
        breadth: it.boxBreadth,
        height: it.boxHeight,
        netWeight: it.netWeightPerBox,
        grossWeight: it.grossWeightPerBox,
        contents: [
          {
            itemId: it.itemId,
            productCode: it.productCode,
            description: oi?.description || '',
            quantity: it.piecesPerBox,
            unit: oi?.unit || '',
            isPrimer: false,
            netWeight: it.netWeightPerBox,
            grossWeight: it.grossWeightPerBox,
          },
        ],
      });
    }
  });
  return boxes;
};


export const resolveBoxes = (pl: PackingList | undefined, order?: Order): PackingBox[] => {
  if (!pl) return [];
  if (pl.boxes && pl.boxes.length > 0) return pl.boxes;
  return legacyItemsToBoxes(pl.items || [], order);
};

export const newBox = (n: number): PackingBox => ({
  id: `bx_${Date.now()}_${Math.random().toString(36).slice(2, 6)}`,
  boxNumber: n,
  length: 0,
  breadth: 0,
  height: 0,
  netWeight: 0,
  grossWeight: 0,
  contents: [],
});

/** Sum item-wise net/gross weights for a box. Falls back to box-level weights for legacy data. */
export const computeBoxWeights = (b: PackingBox): { net: number; gross: number } => {
  const hasItemLevel = (b.contents || []).some(c => (c.netWeight ?? 0) > 0 || (c.grossWeight ?? 0) > 0);
  if (hasItemLevel) {
    return {
      net: (b.contents || []).reduce((s, c) => s + (Number(c.netWeight) || 0), 0),
      gross: (b.contents || []).reduce((s, c) => s + (Number(c.grossWeight) || 0), 0),
    };
  }
  return { net: Number(b.netWeight) || 0, gross: Number(b.grossWeight) || 0 };
};

/** Validate a single box independently. Returns null if complete. */
export const validateSingleBox = (b: PackingBox): string | null => {
  const label = `Box ${String(b.boxNumber || '?').padStart(2, '0')}`;
  if (!b.boxNumber || b.boxNumber <= 0) return `Please Enter Box Number.`;
  if (!b.length || b.length <= 0) return `Please Enter Box Length (${label}).`;
  if (!b.breadth || b.breadth <= 0) return `Please Enter Box Breadth (${label}).`;
  if (!b.height || b.height <= 0) return `Please Enter Box Height (${label}).`;
  if (!b.contents || b.contents.length === 0) return `Please Add At Least One Product In ${label}.`;
  for (const c of b.contents) {
    const who = `${c.productCode || 'item'} In ${label}`;
    if (!c.itemId) return `Please Select Product In ${label}.`;
    if (!c.productCode) return `Product Code Missing In ${label}.`;
    if (!c.description) return `Item Description Missing In ${label}.`;
    if (!c.unit) return `Unit Missing In ${label}.`;
    if (!c.quantity || c.quantity <= 0) return `Please Enter Quantity Packed For ${who}.`;
    if (!c.netWeight || c.netWeight <= 0) return `Please Enter Net Weight For ${who}.`;
    if (!c.grossWeight || c.grossWeight <= 0) return `Please Enter Gross Weight For ${who}.`;
    if (c.grossWeight < c.netWeight) return `Gross Weight Cannot Be Less Than Net Weight For ${who}.`;
  }
  return null;
};


export const validateBoxes = (boxes: PackingBox[]): string | null => {
  if (!boxes || boxes.length === 0) return 'Please Add At Least One Box Before Saving.';
  for (let i = 0; i < boxes.length; i++) {
    if (boxes[i].boxNumber !== i + 1) {
      return `Box Numbers Must Start From 01 And Be Sequential.`;
    }
    const err = validateSingleBox(boxes[i]);
    if (err) return err;
  }
  return null;
};

/** Renumber boxes sequentially from 1. */
export const renumberBoxes = (boxes: PackingBox[]): PackingBox[] =>
  boxes.map((b, i) => ({ ...b, boxNumber: i + 1 }));

/** Ensure no box is assigned to more than one pallet. */
export const validatePalletBoxAssignments = (
  pallets: { boxIds: string[] }[],
  boxes: PackingBox[],
): string | null => {
  const seen = new Map<string, number>();
  for (let pIdx = 0; pIdx < pallets.length; pIdx++) {
    for (const id of pallets[pIdx].boxIds) {
      if (seen.has(id)) {
        const b = boxes.find(x => x.id === id);
        const boxNo = b ? String(b.boxNumber).padStart(2, '0') : '?';
        return `Box No. ${boxNo} Is Already Assigned To Pallet ${seen.get(id)! + 1}. Please Remove It From Pallet ${seen.get(id)! + 1} Before Assigning It To Another Pallet.`;
      }
      seen.set(id, pIdx);
    }
  }
  return null;
};

/* ------------- Smart SKU packing suggestions ------------- */

const SUGGESTION_STORAGE_KEY = 'eo_packing_suggestions';
const SUGGESTION_THRESHOLD = 5;

interface Pattern {
  length: number; breadth: number; height: number;
  netWeight: number; grossWeight: number;
  count: number;
}
type SuggestionStore = Record<string, Pattern[]>;

const readStore = (): SuggestionStore => {
  if (typeof window === 'undefined') return {};
  try {
    const raw = window.localStorage.getItem(SUGGESTION_STORAGE_KEY);
    return raw ? JSON.parse(raw) : {};
  } catch { return {}; }
};
const writeStore = (s: SuggestionStore) => {
  if (typeof window === 'undefined') return;
  try { window.localStorage.setItem(SUGGESTION_STORAGE_KEY, JSON.stringify(s)); } catch { /* noop */ }
};

const patternKey = (p: Pick<Pattern, 'length' | 'breadth' | 'height' | 'netWeight' | 'grossWeight'>) =>
  `${p.length}|${p.breadth}|${p.height}|${p.netWeight}|${p.grossWeight}`;

/** Record packing patterns for single-product boxes to build a per-SKU suggestion history. */
export const recordPackingPatterns = (boxes: PackingBox[]): void => {
  const store = readStore();
  boxes.forEach(b => {
    if (!b.contents || b.contents.length !== 1) return; // only clean single-product boxes
    const c = b.contents[0];
    if (!c.productCode || c.isPrimer) return;
    const net = Number(c.netWeight ?? b.netWeight) || 0;
    const gross = Number(c.grossWeight ?? b.grossWeight) || 0;
    if (!b.length || !b.breadth || !b.height || !net || !gross) return;
    const pat: Pattern = {
      length: b.length, breadth: b.breadth, height: b.height,
      netWeight: net, grossWeight: gross, count: 1,
    };
    const list = store[c.productCode] || [];
    const key = patternKey(pat);
    const existing = list.find(x => patternKey(x) === key);
    if (existing) existing.count += 1;
    else list.push(pat);
    store[c.productCode] = list;
  });

  writeStore(store);
};

/** Return the most-used pattern for a SKU if it exceeds the frequency threshold. */
export const getSuggestionForSku = (productCode: string): Pattern | null => {
  if (!productCode) return null;
  const list = readStore()[productCode] || [];
  const top = [...list].sort((a, b) => b.count - a.count)[0];
  return top && top.count > SUGGESTION_THRESHOLD ? top : null;
};

/** Sum of pieces in a box, grouped by unit. Returns display like "400 Nos" or "300 Nos + 2 Bottles". */
export const computePcsPerBox = (box: PackingBox): { display: string; byUnit: Record<string, number> } => {
  const byUnit: Record<string, number> = {};
  (box.contents || []).forEach(c => {
    const u = (c.unit || '').trim() || '-';
    byUnit[u] = (byUnit[u] || 0) + (Number(c.quantity) || 0);
  });
  const parts = Object.entries(byUnit).map(([u, q]) => `${q} ${u}`);
  return { display: parts.length ? parts.join(' + ') : '-', byUnit };
};

/** Compact list of box numbers → "01-05, 08, 10-12". Pads to 2 digits. */
export const formatBoxNumberRanges = (nums: number[]): string => {
  const sorted = [...new Set(nums)].filter(n => Number.isFinite(n)).sort((a, b) => a - b);
  if (sorted.length === 0) return '-';
  const pad = (n: number) => String(n).padStart(2, '0');
  const parts: string[] = [];
  let start = sorted[0], prev = sorted[0];
  for (let i = 1; i < sorted.length; i++) {
    const n = sorted[i];
    if (n === prev + 1) { prev = n; continue; }
    parts.push(start === prev ? pad(start) : `${pad(start)}-${pad(prev)}`);
    start = prev = n;
  }
  parts.push(start === prev ? pad(start) : `${pad(start)}-${pad(prev)}`);
  return parts.join(', ');
};
