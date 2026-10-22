import jsPDF from 'jspdf';
import autoTable, { type RowInput } from 'jspdf-autotable';
import type { Company, DispatchLot, Order, PackingBox, Pallet } from './legacyTypes';
import { makePdfTextSafe } from './pdfText';
import { formatDate, formatDateTime, formatGeneratedOn, orNA } from './dateFormat';
import { PDF_LOGO_HEIGHT_MM, PDF_LOGO_WIDTH_MM, drawCompanyLogo } from './pdfLogo';
import { billShipPdfLines, type BillShipDetails } from './billShipTo';
import { computeBoxWeights, formatBoxNumberRanges } from './packingHelpers';

export interface PackingListPdfInput {
    order: Order;
    lot?: DispatchLot;
    company?: Company;
    boxes: PackingBox[];
    pallets: Pallet[];
    usePallets: boolean;
    billShip: BillShipDetails;
    /** PO / PI / quotation and Bill To / Ship To are office information. */
    showCommercial: boolean;
    lastEditedAt?: string;
}

/** Domestic packing list (whole order or one lot), as OrderFlow printed it. */
export function buildPackingListPdf({ order, lot, company, boxes, pallets, usePallets, billShip, showCommercial, lastEditedAt }: PackingListPdfInput): jsPDF {
    const doc = makePdfTextSafe(new jsPDF('p', 'mm', 'a4'));
    const pageWidth = doc.internal.pageSize.getWidth();
    const marginX = 14;

    const headerTop = 12;
    const logo = drawCompanyLogo(doc, company?.logoUrl, marginX, headerTop, PDF_LOGO_WIDTH_MM, PDF_LOGO_HEIGHT_MM);
    const textStartX = logo.drawn ? marginX + PDF_LOGO_WIDTH_MM + 6 : marginX;
    const logoBottom = logo.drawn ? logo.bottom : headerTop;
    const textMaxWidth = pageWidth - textStartX - marginX;
    let headerY = headerTop + 5;
    doc.setFontSize(13); doc.setFont('helvetica', 'bold'); doc.setTextColor(0, 0, 0);
    doc.text(company?.name || 'Company Name', textStartX, headerY);
    headerY += 5;
    doc.setFontSize(8); doc.setFont('helvetica', 'normal'); doc.setTextColor(60, 60, 60);
    if (company?.address) {
        const lines = doc.splitTextToSize(company.address, textMaxWidth) as string[];
        doc.text(lines, textStartX, headerY); headerY += lines.length * 3.8;
    }
    const contactLine = [
        company?.gstNo ? `GSTIN: ${company.gstNo}` : null,
        company?.email ? `Email: ${company.email}` : null,
        company?.phone ? `Tel: ${company.phone}` : null,
    ].filter(Boolean).join('   |   ');
    if (contactLine) {
        const lines = doc.splitTextToSize(contactLine, textMaxWidth) as string[];
        headerY += 1.2; doc.text(lines, textStartX, headerY); headerY += lines.length * 3.8;
    }
    doc.setTextColor(0, 0, 0);

    const dividerY = Math.max(headerY + 3, logoBottom + 4);
    doc.setDrawColor(51, 102, 204); doc.setLineWidth(0.6);
    doc.line(marginX, dividerY, pageWidth - marginX, dividerY);

    let y = dividerY + 7;
    doc.setFontSize(13); doc.setFont('helvetica', 'bold');
    doc.text(lot ? `PACKING LIST  —  Lot ${lot.lotNumber}` : 'PACKING LIST', pageWidth / 2, y, { align: 'center' });
    y += 7;

    doc.setFontSize(9); doc.setFont('helvetica', 'normal');
    const leftX = marginX, rightX = pageWidth / 2 + 2, labelGap = 38;
    const lotRow: [string, string, string, string][] = lot ? [['Lot Number', String(lot.lotNumber), 'Actual Dispatch', formatDate(lot.actualDispatchDate)]] : [];
    const rows: [string, string, string, string][] = showCommercial ? [
        ['Order No', order.orderNo, 'Order Date', formatDate(order.orderDate)],
        ['Customer PO No', orNA(order.poNo), 'Customer PO Date', formatDate(order.poDate)],
        ['PI No', orNA(order.piNo), 'PI Date', formatDate(order.piDate)],
        ['Quotation No', orNA(order.quotationNo), 'Quotation Date', formatDate(order.quotationDate)],
        ...lotRow,
    ] : [
        ['Order No', order.orderNo, 'Order Date', formatDate(order.orderDate)],
        ...lotRow,
    ];
    rows.forEach(([lL, lV, rL, rV]) => {
        doc.setFont('helvetica', 'bold'); doc.text(`${lL}:`, leftX, y);
        doc.setFont('helvetica', 'normal'); doc.text(String(lV), leftX + labelGap, y);
        doc.setFont('helvetica', 'bold'); doc.text(`${rL}:`, rightX, y);
        doc.setFont('helvetica', 'normal'); doc.text(String(rV), rightX + labelGap, y);
        y += 5;
    });
    y += 3;

    const lastY = () => (doc as unknown as { lastAutoTable?: { finalY: number } }).lastAutoTable?.finalY ?? y;

    if (showCommercial) {
        const { billLines, shipLines } = billShipPdfLines(billShip);
        autoTable(doc, {
            startY: y,
            head: [['Bill To', 'Ship To']],
            body: [[billLines.join('\n'), shipLines.join('\n')]],
            styles: { fontSize: 8, cellPadding: 3, valign: 'top' },
            headStyles: { fillColor: [51, 102, 204], textColor: 255, fontStyle: 'bold' },
            columnStyles: { 0: { cellWidth: (pageWidth - marginX * 2) / 2 }, 1: { cellWidth: (pageWidth - marginX * 2) / 2 } },
            margin: { left: marginX, right: marginX },
        });
        y = lastY() + 5;
    }

    doc.setFontSize(11); doc.setFont('helvetica', 'bold');
    doc.text('Packing Details', marginX, y); y += 2;

    const boxWeights = boxes.map(computeBoxWeights);
    const totalNet = boxWeights.reduce((s, w) => s + w.net, 0);
    const totalGross = boxWeights.reduce((s, w) => s + w.gross, 0);

    const body: RowInput[] = [];
    boxes.forEach((b, bi) => {
        const contents = b.contents.length > 0 ? b.contents : [null];
        contents.forEach((c, ci) => {
            const row: RowInput = [];
            if (ci === 0) {
                row.push({ content: String(b.boxNumber).padStart(2, '0'), rowSpan: contents.length + (contents.length > 1 ? 1 : 0), styles: { valign: 'middle', halign: 'center', fontStyle: 'bold' } });
            }
            if (c) {
                row.push(`${c.productCode}${c.isPrimer ? ' [Primer]' : ''} — ${c.description}`, String(Number(c.quantity) || 0), c.unit || '-',
                    (Number(c.netWeight) || 0).toFixed(2), (Number(c.grossWeight) || 0).toFixed(2));
            } else {
                row.push('-', '-', '-', '-', '-');
            }
            body.push(row);
        });
        if (b.contents.length > 1) {
            const bw = boxWeights[bi];
            const sub = { fontStyle: 'italic' as const, halign: 'right' as const, fillColor: [248, 248, 248] as [number, number, number] };
            body.push([
                { content: `Subtotal Box ${String(b.boxNumber).padStart(2, '0')}`, colSpan: 3, styles: sub },
                { content: bw.net.toFixed(2), styles: sub },
                { content: bw.gross.toFixed(2), styles: sub },
            ]);
        }
    });

    autoTable(doc, {
        startY: y,
        head: [['Box No.', 'Product Code & Description', 'Qty', 'Unit', 'Net Wt (kg)', 'Gross Wt (kg)']],
        body,
        foot: [[{ content: `TOTAL: ${boxes.length} Box(es)`, colSpan: 4, styles: { halign: 'right' } }, totalNet.toFixed(2), totalGross.toFixed(2)]],
        styles: { fontSize: 8, cellPadding: 2.5, valign: 'middle' },
        headStyles: { fillColor: [51, 102, 204], textColor: 255, fontStyle: 'bold' },
        footStyles: { fillColor: [240, 240, 240], textColor: [0, 0, 0], fontStyle: 'bold' },
        columnStyles: { 0: { cellWidth: 16, halign: 'center' }, 2: { halign: 'right', cellWidth: 16 }, 3: { halign: 'center', cellWidth: 14 }, 4: { halign: 'right', cellWidth: 22 }, 5: { halign: 'right', cellWidth: 24 } },
        margin: { left: marginX, right: marginX },
    });

    if (usePallets && pallets.length > 0) {
        y = lastY() + 6;
        const totals = pallets.map((p) => {
            const inPallet = boxes.filter((b) => p.boxIds.includes(b.id)).map(computeBoxWeights);
            return { boxes: inPallet.length, net: inPallet.reduce((s, w) => s + w.net, 0), gross: inPallet.reduce((s, w) => s + w.gross, 0) + (Number(p.emptyWeight) || 0) };
        });
        doc.setFontSize(11); doc.setFont('helvetica', 'bold');
        doc.text('Pallet Details', marginX, y); y += 2;
        autoTable(doc, {
            startY: y,
            head: [['Pallet No.', 'Pallet Dimensions L×B×H (cm)', 'Box Number Details', 'Total Net Wt (kg)', 'Total Gross Wt (kg)']],
            body: pallets.map((p, idx) => [
                `Pallet ${String(idx + 1).padStart(2, '0')}`, `${p.length}×${p.breadth}×${p.height}`,
                `Box No. ${formatBoxNumberRanges(boxes.filter((b) => p.boxIds.includes(b.id)).map((b) => b.boxNumber))}`,
                totals[idx].net.toFixed(2), totals[idx].gross.toFixed(2),
            ]),
            foot: [['TOTAL', '', `${totals.reduce((s, t) => s + t.boxes, 0)} Box(es)`, totals.reduce((s, t) => s + t.net, 0).toFixed(2), totals.reduce((s, t) => s + t.gross, 0).toFixed(2)]],
            styles: { fontSize: 8, cellPadding: 2.5 },
            headStyles: { fillColor: [51, 102, 204], textColor: 255, fontStyle: 'bold' },
            footStyles: { fillColor: [240, 240, 240], textColor: [0, 0, 0], fontStyle: 'bold' },
            columnStyles: { 3: { halign: 'right' }, 4: { halign: 'right' } },
            margin: { left: marginX, right: marginX },
        });
    }

    const finalY = lastY();
    doc.setFontSize(8); doc.setFont('helvetica', 'italic');
    doc.text(`Last Edited On: ${lastEditedAt ? formatDateTime(lastEditedAt) : 'N.A.'}`, marginX, finalY + 6);
    doc.text(formatGeneratedOn(new Date()), marginX, finalY + 11);
    return doc;
}

export const packingListFileName = (order: Order, lot?: DispatchLot) =>
    `PackingList_${order.orderNo.replace(/\//g, '-')}${lot ? `_Lot${lot.lotNumber}` : ''}.pdf`;
