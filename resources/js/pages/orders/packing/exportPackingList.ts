import { Customer, DispatchLot, ExportPackingDetails, Order, PackingBox, Pallet } from './legacyTypes';
import { computeBoxWeights, formatBoxNumberRanges } from './packingHelpers';

/** What the export packing list dialog edits: the shared details plus the invoice of this order or lot. */
export type ExportDetailsForm = Omit<ExportPackingDetails, 'lotInvoices'>;

const SHIPPER_FIELDS = [
  'exportLicenseNo', 'countryOfOrigin', 'portOfLoading', 'preCarriageBy',
  'placeOfReceipt', 'deliveryTerms', 'packageKind', 'jurisdiction',
] as const;

const byNewest = (a: Order, b: Order) =>
  (b.updatedAt || b.orderDate || '').localeCompare(a.updatedAt || a.orderDate || '');

/** Earlier export orders of the same company that already have saved export details, newest first. */
const exportHistory = (order: Order, orders: Order[]) =>
  orders
    .filter(o => o.id !== order.id && o.orderType === 'Export' && o.exportDetails && o.companyId === order.companyId)
    .sort(byNewest);

const defaultBuyer = (order: Order, customer?: Customer) => [
  order.customerDisplayName || order.customerName,
  customer?.address,
  customer?.contactPerson ? `Attn: ${customer.contactPerson}` : '',
  customer?.phone ? `Tel: ${customer.phone}` : '',
  customer?.email ? `Email: ${customer.email}` : '',
].filter(Boolean).join('\n');

const defaultInvoice = (order: Order, lot?: DispatchLot) => ({
  invoiceNo: (lot ? lot.invoiceNo : order.invoiceNos?.[0]) || '',
  invoiceDate: '',
});

/** Product codes that appear on the packing list of this order / lot. */
export const exportProductCodes = (order: Order, lot?: DispatchLot): string[] => {
  const items = lot
    ? lot.items.map(li => order.items.find(i => i.id === li.itemId)).filter(Boolean)
    : order.items;
  const codes: string[] = [];
  items.forEach(oi => {
    codes.push(oi!.productCode);
    if (oi!.primerRequired && (oi!.primerQty ?? 0) > 0) codes.push(`PRIMER-${oi!.productCode}`);
  });
  return [...new Set(codes)];
};

/**
 * The export details to show for this order (or lot): what is saved on the order, or — before
 * anything is saved — defaults from the customer and from the company's previous export orders.
 * HSN codes not yet saved for a product are taken from earlier export orders.
 */
export const resolveExportDetails = (
  order: Order, customers: Customer[], orders: Order[], lot?: DispatchLot,
): ExportDetailsForm => {
  const history = exportHistory(order, orders);
  const historyHsn: Record<string, string> = {};
  [...history].reverse().forEach(o => Object.assign(historyHsn, o.exportDetails!.hsnCodes || {}));

  const saved = order.exportDetails;
  let base: ExportDetailsForm;
  if (saved) {
    const { lotInvoices: _ignored, ...rest } = saved;
    base = { ...rest, hsnCodes: { ...(saved.hsnCodes || {}) } };
  } else {
    const customer = customers.find(c => c.name === order.customerName);
    const last = history[0]?.exportDetails;
    const country = customer?.country || '';
    base = {
      invoiceNo: '', invoiceDate: '',
      exportLicenseNo: '',
      consignee: 'To Order',
      buyer: defaultBuyer(order, customer),
      buyerTaxDetails: customer?.vatNo ? `VAT No.: ${customer.vatNo}` : '',
      countryOfOrigin: 'India',
      countryOfFinalDestination: country,
      portOfLoading: '', portOfDischarge: '', preCarriageBy: '', placeOfReceipt: '', vesselFlightNo: '',
      finalDestination: [customer?.city, country].filter(Boolean).join(', '),
      deliveryTerms: '',
      packageKind: 'Corrugated Box',
      jurisdiction: '',
      hsnCodes: {},
    };
    if (last) SHIPPER_FIELDS.forEach(f => { if (last[f]) base[f] = last[f]; });
  }

  const invoice = lot ? saved?.lotInvoices?.[lot.id] : saved;
  const fallback = defaultInvoice(order, lot);
  base.invoiceNo = invoice?.invoiceNo || fallback.invoiceNo;
  base.invoiceDate = invoice?.invoiceDate || '';

  const hsnCodes: Record<string, string> = {};
  exportProductCodes(order, lot).forEach(code => { hsnCodes[code] = base.hsnCodes[code] || historyHsn[code] || ''; });
  base.hsnCodes = hsnCodes;
  return base;
};

type TextKey = Exclude<keyof ExportDetailsForm, 'hsnCodes'>;
const textKeys = (form: ExportDetailsForm) => (Object.keys(form) as (keyof ExportDetailsForm)[])
  .filter((k): k is TextKey => k !== 'hsnCodes');

const trimForm = (form: ExportDetailsForm): ExportDetailsForm => {
  const out = { ...form, hsnCodes: {} as Record<string, string> };
  textKeys(form).forEach(k => { out[k] = (form[k] || '').trim(); });
  Object.entries(form.hsnCodes).forEach(([code, hsn]) => { out.hsnCodes[code] = hsn.trim(); });
  return out;
};

export const sameExportForm = (a: ExportDetailsForm, b: ExportDetailsForm) => {
  const ta = trimForm(a), tb = trimForm(b);
  const keys = new Set([...textKeys(ta), ...textKeys(tb)]);
  for (const k of keys) if (ta[k] !== tb[k]) return false;
  const codes = new Set([...Object.keys(ta.hsnCodes), ...Object.keys(tb.hsnCodes)]);
  for (const c of codes) if ((ta.hsnCodes[c] || '') !== (tb.hsnCodes[c] || '')) return false;
  return true;
};

/** The order's exportDetails after saving the dialog form. A lot's invoice is kept apart from the order's. */
export const applyExportForm = (
  current: ExportPackingDetails | undefined, form: ExportDetailsForm, lot?: DispatchLot,
): ExportPackingDetails => {
  const { invoiceNo, invoiceDate, ...shared } = trimForm(form);
  const hsnCodes = { ...(current?.hsnCodes || {}), ...shared.hsnCodes };
  if (!lot) return { ...shared, hsnCodes, invoiceNo, invoiceDate, lotInvoices: current?.lotInvoices };
  return {
    ...shared, hsnCodes,
    invoiceNo: current?.invoiceNo || '',
    invoiceDate: current?.invoiceDate || '',
    lotInvoices: { ...(current?.lotInvoices || {}), [lot.id]: { invoiceNo, invoiceDate } },
  };
};

/* ------------- Rows for the PDF ------------- */

/** "Pcs" -> "Pcs.", as on the export documents. */
export const uomLabel = (unit: string) => (['Pcs', 'Nos'].includes(unit) ? `${unit}.` : unit || '-');

const pluralWord = (word: string) => {
  if (/(s|x|z|ch|sh)$/i.test(word)) return `${word}es`;
  if (/[^aeiou]y$/i.test(word)) return `${word.slice(0, -1)}ies`;
  return `${word}s`;
};

/** "Corrugated Box" -> "Corrugated Boxes" when count is not 1. */
export const packageKindLabel = (kind: string, count: number) => {
  const k = kind.trim() || 'Box';
  if (count === 1) return k;
  const words = k.split(' ');
  words[words.length - 1] = pluralWord(words[words.length - 1]);
  return words.join(' ');
};

const pad2 = (n: number) => String(n).padStart(2, '0');

export interface ExportItemRow {
  productCode: string;
  description: string;
  unit: string;
  hsnCode: string;
  quantity: number;
  netWeight: number;
  grossWeight: number;
  marks: string[];
  /** "100 Pcs. X 3 Corrugated Boxes" lines. */
  packageLines: string[];
  /** "Total 3 Boxes" */
  packageTotal: string;
}

/** Item-wise weight of one box content; legacy boxes without item weights fall back to the box weight. */
const contentWeights = (box: PackingBox, index: number) => {
  const c = box.contents[index];
  const hasItemLevel = box.contents.some(x => (x.netWeight ?? 0) > 0 || (x.grossWeight ?? 0) > 0);
  if (hasItemLevel) return { net: Number(c.netWeight) || 0, gross: Number(c.grossWeight) || 0 };
  if (box.contents.length === 1) return computeBoxWeights(box);
  return { net: 0, gross: 0 };
};

/** One row per product: packed quantity, packages, marks and weights summed over all boxes. */
export const buildExportItemRows = (
  order: Order, boxes: PackingBox[], pallets: Pallet[], usePallets: boolean,
  hsnCodes: Record<string, string>, packageKind: string,
): ExportItemRow[] => {
  interface Acc {
    row: ExportItemRow;
    groups: Map<string, { qty: number; mixed: boolean; count: number }>;
    boxIds: Set<string>;
  }
  const map = new Map<string, Acc>();
  boxes.forEach(b => {
    b.contents.forEach((c, i) => {
      let acc = map.get(c.itemId);
      if (!acc) {
        acc = {
          row: {
            productCode: c.productCode, description: c.description, unit: c.unit,
            hsnCode: hsnCodes[c.productCode] || '', quantity: 0, netWeight: 0, grossWeight: 0,
            marks: [], packageLines: [], packageTotal: '',
          },
          groups: new Map(), boxIds: new Set(),
        };
        map.set(c.itemId, acc);
      }
      const qty = Number(c.quantity) || 0;
      const w = contentWeights(b, i);
      acc.row.quantity += qty;
      acc.row.netWeight += w.net;
      acc.row.grossWeight += w.gross;
      acc.boxIds.add(b.id);
      const mixed = b.contents.length > 1;
      const key = `${qty}|${mixed}`;
      const g = acc.groups.get(key) || { qty, mixed, count: 0 };
      g.count += 1;
      acc.groups.set(key, g);
    });
  });

  const lastWord = (packageKind.trim() || 'Box').split(' ').pop()!;
  const itemIndex = (itemId: string) => {
    const baseId = itemId.replace(/^primer:/, '');
    const idx = order.items.findIndex(i => i.id === baseId);
    return (idx === -1 ? order.items.length : idx) * 2 + (itemId.startsWith('primer:') ? 1 : 0);
  };

  return [...map.entries()]
    .sort(([a], [b]) => itemIndex(a) - itemIndex(b))
    .map(([, { row, groups, boxIds }]) => {
      const unit = uomLabel(row.unit);
      row.packageLines = [...groups.values()].map(g =>
        `${g.qty} ${unit} X ${g.count} ${g.mixed ? 'Mixed ' : ''}${packageKindLabel(packageKind, g.count)}`);
      row.packageTotal = `Total ${boxIds.size} ${packageKindLabel(lastWord, boxIds.size)}`;

      const itemBoxes = boxes.filter(b => boxIds.has(b.id));
      const palletNos: number[] = [];
      const loose: number[] = [];
      itemBoxes.forEach(b => {
        const p = usePallets ? pallets.findIndex(pl => pl.boxIds.includes(b.id)) : -1;
        if (p === -1) loose.push(b.boxNumber);
        else if (!palletNos.includes(p + 1)) palletNos.push(p + 1);
      });
      row.marks = [row.productCode];
      if (palletNos.length) row.marks.push(`Pallet ${palletNos.sort((a, b) => a - b).map(pad2).join(', ')}`);
      if (loose.length) row.marks.push(`Box No. ${formatBoxNumberRanges(loose)}`);
      return row;
    });
};

/** Total quantity: a plain number for one unit, "300 Pcs. + 2 Ltr" for mixed units. */
export const formatTotalQuantity = (rows: ExportItemRow[]) => {
  const byUnit = new Map<string, number>();
  rows.forEach(r => byUnit.set(r.unit, (byUnit.get(r.unit) || 0) + r.quantity));
  if (byUnit.size <= 1) return String([...byUnit.values()][0] ?? 0);
  return [...byUnit.entries()].map(([u, q]) => `${q} ${uomLabel(u)}`).join(' + ');
};

export interface ExportPalletRow { palletNo: string; dimensions: string; net: number; gross: number; boxes: number }
export interface ExportBoxGroupRow { boxNos: string; dimensions: string; count: number; net: number; gross: number }

export interface ExportPackagingSummary {
  pallets: ExportPalletRow[];
  /** Used when the shipment is not palletised: boxes grouped by dimensions. */
  boxGroups: ExportBoxGroupRow[];
  totalPallets: number;
  totalBoxes: number;
  totalNet: number;
  totalGross: number;
}

export const buildExportPackagingSummary = (
  boxes: PackingBox[], pallets: Pallet[], usePallets: boolean,
): ExportPackagingSummary => {
  const weights = new Map(boxes.map(b => [b.id, computeBoxWeights(b)]));
  const activePallets = usePallets ? pallets : [];
  const palletRows = activePallets.map((p, i) => {
    const inPallet = boxes.filter(b => p.boxIds.includes(b.id));
    const net = inPallet.reduce((s, b) => s + weights.get(b.id)!.net, 0);
    const gross = inPallet.reduce((s, b) => s + weights.get(b.id)!.gross, 0) + (Number(p.emptyWeight) || 0);
    return { palletNo: pad2(i + 1), dimensions: `${p.length} X ${p.breadth} X ${p.height}`, net, gross, boxes: inPallet.length };
  });

  const groups = new Map<string, { nums: number[]; net: number; gross: number }>();
  boxes.forEach(b => {
    const dims = `${b.length} X ${b.breadth} X ${b.height}`;
    const g = groups.get(dims) || { nums: [], net: 0, gross: 0 };
    g.nums.push(b.boxNumber);
    g.net += weights.get(b.id)!.net;
    g.gross += weights.get(b.id)!.gross;
    groups.set(dims, g);
  });

  const totalNet = boxes.reduce((s, b) => s + weights.get(b.id)!.net, 0);
  const palletTare = activePallets.reduce((s, p) => s + (Number(p.emptyWeight) || 0), 0);
  return {
    pallets: palletRows,
    boxGroups: [...groups.entries()].map(([dimensions, g]) => ({
      boxNos: formatBoxNumberRanges(g.nums), dimensions, count: g.nums.length, net: g.net, gross: g.gross,
    })),
    totalPallets: activePallets.length,
    totalBoxes: boxes.length,
    totalNet,
    totalGross: boxes.reduce((s, b) => s + weights.get(b.id)!.gross, 0) + palletTare,
  };
};

const MONTHS_SHORT = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];

/** "2026-07-02" -> "02-Jul-2026", as on the export documents. */
export const formatExportDate = (value?: string) => {
  const m = /^(\d{4})-(\d{2})-(\d{2})/.exec(value || '');
  if (!m || Number(m[2]) < 1 || Number(m[2]) > 12) return '-';
  return `${m[3]}-${MONTHS_SHORT[Number(m[2]) - 1]}-${m[1]}`;
};
