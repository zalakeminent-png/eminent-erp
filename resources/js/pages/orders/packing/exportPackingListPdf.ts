import jsPDF from 'jspdf';
import autoTable, { CellDef, CellHookData, RowInput, UserOptions } from 'jspdf-autotable';
import { Company, DispatchLot, Order, PackingBox, Pallet } from './legacyTypes';
import { makePdfTextSafe } from './pdfText';
import {
  ExportDetailsForm, buildExportItemRows, buildExportPackagingSummary, formatExportDate, formatTotalQuantity, uomLabel,
} from './exportPackingList';

export interface ExportPackingListPdfInput {
  order: Order;
  lot?: DispatchLot;
  company?: Company;
  boxes: PackingBox[];
  pallets: Pallet[];
  usePallets: boolean;
  details: ExportDetailsForm;
  /** Buyer's PO and tax details are commercial data, shown to admins only. */
  showCommercial: boolean;
}

type RGB = [number, number, number];
const NAVY: RGB = [31, 73, 125];
const HEAD_BG: RGB = [221, 230, 241];
const BORDER: RGB = [150, 160, 175];
const TEXT: RGB = [40, 40, 40];
const MARGIN = 14;

const orDash = (v?: string) => (v && v.trim() ? v.trim() : '-');
const kg = (n: number) => n.toFixed(2);

/**
 * Cells can ask for part of their text in bold: `boldLine: 'first'` (a label above its value) or
 * `boldLine: 'last'` (a closing total). `inline: [label, value]` draws "Label: value" on one line.
 * autoTable sizes the cell from its plain text; the text itself is drawn here.
 */
type RichCell = { boldLine?: 'first' | 'last'; inline?: [string, string] };
const rich = (cell: CellDef & RichCell): CellDef => cell;

/** Plain text of rich cells, moved aside so autoTable does not draw it. */
const richText = new WeakMap<object, string[]>();

const richHooks = {
  willDrawCell: (data: CellHookData) => {
    const raw = data.cell.raw as RichCell | undefined;
    if (raw && typeof raw === 'object' && (raw.boldLine || raw.inline)) {
      richText.set(data.cell, data.cell.text);
      data.cell.text = [''];
    }
  },
  didDrawCell: (data: CellHookData) => {
    const raw = data.cell.raw as RichCell | undefined;
    const lines = richText.get(data.cell);
    if (!raw || !lines) return;
    const doc = data.doc as jsPDF;
    const cell = data.cell;
    const fontSize = cell.styles.fontSize / doc.internal.scaleFactor;
    const lineHeight = fontSize * doc.getLineHeightFactor();
    const x = cell.x + cell.padding('left');
    let y = cell.y + cell.padding('top') + fontSize * (2 - 1.15);
    doc.setTextColor(...TEXT);
    if (raw.inline) {
      doc.setFont('helvetica', 'bold');
      const label = `${raw.inline[0]}:`;
      doc.text(label, x, y);
      const labelW = doc.getTextWidth(label) + 1.2;
      doc.setFont('helvetica', 'normal');
      doc.text(raw.inline[1], x + labelW, y);
      return;
    }
    lines.forEach((line, i) => {
      const bold = raw.boldLine === 'first' ? i === 0 : i === lines.length - 1;
      doc.setFont('helvetica', bold ? 'bold' : 'normal');
      doc.text(line, x, y);
      y += lineHeight;
    });
    doc.setFont('helvetica', 'normal');
  },
};

const field = (label: string, value?: string) => rich({ content: `${label}\n${orDash(value)}`, boldLine: 'first' });

const sectionHead = (title: string, colSpan: number): CellDef[] => [{
  content: title, colSpan,
  styles: { fillColor: NAVY, textColor: 255, fontStyle: 'bold', fontSize: 9.5, cellPadding: { top: 1.5, bottom: 1.5, left: 2.5, right: 2.5 } },
}];

const baseTable: UserOptions = {
  theme: 'grid' as const,
  margin: { left: MARGIN, right: MARGIN },
  styles: { fontSize: 8, textColor: TEXT, lineColor: BORDER, lineWidth: 0.2, cellPadding: { top: 1.3, bottom: 1.3, left: 2, right: 2 }, valign: 'top' as const },
  headStyles: { fillColor: HEAD_BG, textColor: TEXT, fontStyle: 'bold' as const, lineColor: BORDER, lineWidth: 0.2 },
  ...richHooks,
};

const nextY = (doc: jsPDF, gap = 2.5): number =>
  (doc as jsPDF & { lastAutoTable: { finalY: number } }).lastAutoTable.finalY + gap;

/** Two-column grid of label/value cells under a navy section bar. */
const fieldGrid = (doc: jsPDF, startY: number, title: string, rows: RowInput[]) => {
  const half = (doc.internal.pageSize.getWidth() - MARGIN * 2) / 2;
  autoTable(doc, {
    ...baseTable,
    startY,
    head: [sectionHead(title, 2)],
    body: rows,
    columnStyles: { 0: { cellWidth: half }, 1: { cellWidth: half } },
    rowPageBreak: 'avoid',
  });
  return nextY(doc);
};

export const buildExportPackingListPdf = (input: ExportPackingListPdfInput): jsPDF => {
  const { order, lot, company, boxes, pallets, usePallets, details, showCommercial } = input;
  const doc = makePdfTextSafe(new jsPDF('p', 'mm', 'a4'));
  const pageWidth = doc.internal.pageSize.getWidth();
  const pageHeight = doc.internal.pageSize.getHeight();
  const contentW = pageWidth - MARGIN * 2;

  doc.setTextColor(0, 0, 0);
  doc.setFont('helvetica', 'bold'); doc.setFontSize(17);
  doc.text('Packing List', pageWidth / 2, 16, { align: 'center' });

  // Exporter / invoice header box
  const headerTop = 20;
  const leftW = contentW * 0.68;
  const pad = 3;
  const leftTextW = leftW - pad * 2;
  let y = headerTop + pad + 4;
  doc.setFontSize(12.5);
  doc.text(company?.name || 'Company Name', MARGIN + pad, y);
  y += 4.4;
  doc.setFont('helvetica', 'normal'); doc.setFontSize(8); doc.setTextColor(...TEXT);
  const exporterLines: string[] = [];
  if (company?.address) exporterLines.push(...(doc.splitTextToSize(company.address, leftTextW) as string[]));
  const contact = [company?.phone ? `Tel: ${company.phone}` : '', company?.gstNo ? `GSTIN: ${company.gstNo}` : '']
    .filter(Boolean).join('   |   ');
  if (contact) exporterLines.push(contact);
  if (details.exportLicenseNo.trim()) exporterLines.push(`Export Lic. No.: ${details.exportLicenseNo.trim()}`);
  exporterLines.forEach(line => { doc.text(line, MARGIN + pad, y); y += 3.5; });

  const rightX = MARGIN + leftW + pad;
  let ry = headerTop + pad + 2.5;
  const inline = (label: string, value: string) => {
    doc.setFont('helvetica', 'bold'); doc.text(`${label}: `, rightX, ry);
    const w = doc.getTextWidth(`${label}: `);
    doc.setFont('helvetica', 'normal');
    const lines = doc.splitTextToSize(value, contentW - leftW - pad * 2 - w) as string[];
    doc.text(lines, rightX + w, ry);
    ry += 3.6 * lines.length;
  };
  inline('Invoice No.', orDash(details.invoiceNo));
  inline('Invoice Date', formatExportDate(details.invoiceDate));
  if (lot) inline('Lot No.', String(lot.lotNumber));

  const headerBottom = Math.max(y, ry) + pad - 1.5;
  doc.setDrawColor(...NAVY); doc.setLineWidth(0.35);
  doc.rect(MARGIN, headerTop, contentW, headerBottom - headerTop);
  doc.line(MARGIN + leftW, headerTop, MARGIN + leftW, headerBottom);

  // Party & document details
  const partyRows: CellDef[][] = [[field('Consignee', details.consignee), field('Buyer / Notify Party', details.buyer)]];
  if (showCommercial) {
    partyRows.push([field("Buyer's PO No.", order.poNo), field("Buyer's PO Date", order.poDate ? formatExportDate(order.poDate) : '')]);
    partyRows.push([field('Buyer Tax Details', details.buyerTaxDetails), field('Country Of Origin', details.countryOfOrigin)]);
  } else {
    partyRows.push([{ ...field('Country Of Origin', details.countryOfOrigin), colSpan: 2 }]);
  }
  y = fieldGrid(doc, headerBottom + 3, 'Party & Document Details', partyRows);

  y = fieldGrid(doc, y, 'Shipment Details', [
    [field('Country Of Final Destination', details.countryOfFinalDestination), field('Port Of Loading', details.portOfLoading)],
    [field('Port Of Discharge', details.portOfDischarge), field('Pre-Carriage By', details.preCarriageBy)],
    [field('Place Of Receipt By Pre-Carrier', details.placeOfReceipt), field('Vessel / Flight No.', details.vesselFlightNo)],
    [field('Final Destination', details.finalDestination), field('Delivery Terms', details.deliveryTerms)],
  ]);

  // Packing / product details
  const rows = buildExportItemRows(order, boxes, pallets, usePallets, details.hsnCodes, details.packageKind);
  const totalNet = rows.reduce((s, r) => s + r.netWeight, 0);
  const totalGross = rows.reduce((s, r) => s + r.grossWeight, 0);
  const num = { halign: 'right' as const };
  autoTable(doc, {
    ...baseTable,
    startY: y,
    head: [
      sectionHead('Packing / Product Details', 9),
      ['Sr.\nNo.', 'Marks & Numbers\nOn Packages', 'No. & Kind Of Packages', 'HSN Code', 'Item Description', 'Qty', 'UOM', 'Net Wt.\n(Kg)', 'Gross Wt.\n(Kg)'],
    ],
    body: rows.length ? rows.map((r, i) => [
      { content: String(i + 1), styles: { halign: 'center' } },
      r.marks.join('\n'),
      rich({ content: [...r.packageLines, r.packageTotal].join('\n'), boldLine: 'last' }),
      { content: orDash(r.hsnCode), styles: { halign: 'center' } },
      r.description || r.productCode,
      { content: String(r.quantity), styles: num },
      { content: uomLabel(r.unit), styles: { halign: 'center' } },
      { content: kg(r.netWeight), styles: num },
      { content: kg(r.grossWeight), styles: num },
    ]) : [[{ content: 'No boxes have been packed yet.', colSpan: 9, styles: { halign: 'center', fontStyle: 'italic' } }]],
    foot: [[
      { content: 'Total', colSpan: 5 },
      { content: formatTotalQuantity(rows), styles: num },
      '',
      { content: kg(totalNet), styles: num },
      { content: kg(totalGross), styles: num },
    ]],
    footStyles: { fillColor: [244, 246, 250], textColor: TEXT, fontStyle: 'bold', lineColor: BORDER, lineWidth: 0.2 },
    showFoot: 'lastPage',
    styles: { ...baseTable.styles, cellPadding: { top: 1.3, bottom: 1.3, left: 1.6, right: 1.6 } },
    columnStyles: {
      0: { cellWidth: 9 }, 1: { cellWidth: 24 }, 2: { cellWidth: 35 }, 3: { cellWidth: 18 },
      5: { cellWidth: 11 }, 6: { cellWidth: 11 }, 7: { cellWidth: 14 }, 8: { cellWidth: 14 },
    },
    rowPageBreak: 'avoid',
  });
  y = nextY(doc);

  // Pallet / packaging summary
  const summary = buildExportPackagingSummary(boxes, pallets, usePallets);
  const center = { halign: 'center' as const };
  if (summary.pallets.length) {
    autoTable(doc, {
      ...baseTable,
      startY: y,
      head: [sectionHead('Pallet / Packaging Summary', 5),
        ['Pallet No.', 'Dimensions L X B X H (Cm)', 'Net Wt. Per Pallet (Kg)', 'Gross Wt. Per Pallet (Kg)', 'No. Of Boxes Per Pallet']],
      body: summary.pallets.map(p => [p.palletNo, p.dimensions, kg(p.net), kg(p.gross), String(p.boxes)]),
      bodyStyles: center,
      rowPageBreak: 'avoid',
    });
  } else {
    autoTable(doc, {
      ...baseTable,
      startY: y,
      head: [sectionHead('Packaging Summary', 5),
        ['Box No.', 'Dimensions L X B X H (Cm)', 'No. Of Boxes', 'Net Wt. (Kg)', 'Gross Wt. (Kg)']],
      body: summary.boxGroups.map(g => [g.boxNos, g.dimensions, String(g.count), kg(g.net), kg(g.gross)]),
      bodyStyles: center,
      rowPageBreak: 'avoid',
    });
  }
  y = nextY(doc, 2);

  const totals: [string, string][] = [
    ...(summary.pallets.length ? [['Total Pallets', String(summary.totalPallets).padStart(2, '0')] as [string, string]] : []),
    ['Total Boxes', String(summary.totalBoxes)],
    ['Total Net Weight', `${kg(summary.totalNet)} Kg`],
    ['Total Gross Weight', `${kg(summary.totalGross)} Kg`],
  ];
  autoTable(doc, {
    ...baseTable,
    startY: y,
    body: [totals.map(([label, value]) => rich({ content: `${label}: ${value}`, inline: [label, value] }))],
    bodyStyles: { fillColor: [250, 251, 253] },
    rowPageBreak: 'avoid',
  });
  y = nextY(doc);

  // Declaration and signature
  const declaration = [
    'Declaration',
    'We Declare That This Packing List Shows The Actual Weights And Packaging Details Of The Goods Described Above And That The Particulars Are True And Correct.',
    ...(details.jurisdiction.trim() ? ['', `Subject To ${details.jurisdiction.trim()} Jurisdiction.`] : []),
  ].join('\n');
  autoTable(doc, {
    ...baseTable,
    startY: y,
    body: [[
      rich({ content: declaration, boldLine: 'first' }),
      { content: '', styles: { minCellHeight: 20 } },
    ]],
    columnStyles: { 0: { cellWidth: contentW * 0.62 } },
    rowPageBreak: 'avoid',
    didDrawCell: data => {
      richHooks.didDrawCell(data);
      if (data.section !== 'body' || data.column.index !== 1) return;
      const right = data.cell.x + data.cell.width - 2.5;
      doc.setFont('helvetica', 'bold'); doc.setFontSize(8.5); doc.setTextColor(...TEXT);
      doc.text(`For, ${company?.name || 'Company Name'}`, right, data.cell.y + 5, { align: 'right' });
      doc.setFont('helvetica', 'normal'); doc.setFontSize(8);
      doc.text('Authorized Signatory', right, data.cell.y + data.cell.height - 3, { align: 'right' });
    },
  });

  const pages = doc.getNumberOfPages();
  for (let i = 1; i <= pages; i++) {
    doc.setPage(i);
    doc.setFont('helvetica', 'normal'); doc.setFontSize(8); doc.setTextColor(90, 90, 90);
    doc.text(`Page ${i}/${pages}`, pageWidth / 2, pageHeight - 8, { align: 'center' });
  }
  return doc;
};

export const exportPackingListFileName = (order: Order, lot?: DispatchLot) =>
  `PackingList_${order.orderNo.replace(/\//g, '-')}${lot ? `_Lot${lot.lotNumber}` : ''}.pdf`;
