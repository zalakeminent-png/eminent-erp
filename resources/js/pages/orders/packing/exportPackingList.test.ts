import { describe, it, expect } from 'vitest';
import { Customer, Order, PackingBox, Pallet } from './legacyTypes';
import {
  applyExportForm, buildExportItemRows, buildExportPackagingSummary, formatExportDate, formatTotalQuantity,
  packageKindLabel, resolveExportDetails, sameExportForm,
} from './exportPackingList';

const item = (id: string, productCode: string, description: string, quantity: number) => ({
  id, productCode, description, material: 'SS 304', quantity, unit: 'Pcs' as const, primerRequired: false,
});

const order = {
  id: 'o1', companyId: 'c1', orderNo: 'EO-009/26-27', orderDate: '2026-06-20', releasedBy: 'x', factoryId: 'f1',
  orderType: 'Export', status: 'Ready for Dispatch', invoiceNos: ['EEEXP/26-27/09'], lots: [],
  customerName: 'Centor Europe', poNo: 'POPL1-00037048',
  items: [
    item('i1', 'LKC-506-E-S', 'Swing Handle 130 Mm, Brushed', 300),
    item('i2', 'LKC-506-E-OL', 'Swing Handle 130 Mm, PVD Black', 300),
    item('i3', 'LKC-517-S', 'Escutcheon Plate 185 Mm, Brushed', 250),
  ],
} as unknown as Order;

let n = 0;
const box = (contents: [string, string, number, number, number][]): PackingBox => {
  n += 1;
  return {
    id: `b${n}`, boxNumber: n, length: 40, breadth: 30, height: 20, netWeight: 0, grossWeight: 0,
    contents: contents.map(([itemId, productCode, quantity, netWeight, grossWeight]) => ({
      itemId, productCode, description: order.items.find(i => i.id === itemId)!.description,
      quantity, unit: 'Pcs', isPrimer: false, netWeight, grossWeight,
    })),
  };
};

const makeBoxes = () => {
  n = 0;
  return [
    box([['i1', 'LKC-506-E-S', 100, 15.5, 18.3]]),
    box([['i1', 'LKC-506-E-S', 100, 15.5, 18.3]]),
    box([['i1', 'LKC-506-E-S', 100, 15.5, 18.25]]),
    box([['i3', 'LKC-517-S', 60, 10, 12]]),
    box([['i3', 'LKC-517-S', 60, 10, 12]]),
    box([['i3', 'LKC-517-S', 60, 10, 12]]),
    box([['i3', 'LKC-517-S', 70, 12.5, 15.55]]),
    box([['i2', 'LKC-506-E-OL', 300, 46.5, 54.85]]),
  ];
};

describe('export packing list rows', () => {
  it('groups packages by quantity per box and follows the order item sequence', () => {
    const boxes = makeBoxes();
    const pallets: Pallet[] = [{ id: 'p1', length: 78, breadth: 76, height: 58, emptyWeight: 0, boxIds: boxes.map(b => b.id), boxCount: 8 }];
    const rows = buildExportItemRows(order, boxes, pallets, true, { 'LKC-517-S': '83024110' }, 'Corrugated Box');

    expect(rows.map(r => r.productCode)).toEqual(['LKC-506-E-S', 'LKC-506-E-OL', 'LKC-517-S']);
    expect(rows[0]).toMatchObject({
      quantity: 300, marks: ['LKC-506-E-S', 'Pallet 01'],
      packageLines: ['100 Pcs. X 3 Corrugated Boxes'], packageTotal: 'Total 3 Boxes',
    });
    expect(rows[0].netWeight).toBeCloseTo(46.5);
    expect(rows[0].grossWeight).toBeCloseTo(54.85);
    expect(rows[1].packageLines).toEqual(['300 Pcs. X 1 Corrugated Box']);
    expect(rows[1].packageTotal).toBe('Total 1 Box');
    expect(rows[2]).toMatchObject({
      hsnCode: '83024110', quantity: 250,
      packageLines: ['60 Pcs. X 3 Corrugated Boxes', '70 Pcs. X 1 Corrugated Box'], packageTotal: 'Total 4 Boxes',
    });
    expect(formatTotalQuantity(rows)).toBe('850');
  });

  it('marks loose boxes by box number and flags shared boxes', () => {
    n = 0;
    const boxes = [
      box([['i1', 'LKC-506-E-S', 50, 7, 8], ['i2', 'LKC-506-E-OL', 50, 7, 8]]),
      box([['i1', 'LKC-506-E-S', 100, 15, 17]]),
    ];
    const rows = buildExportItemRows(order, boxes, [], false, {}, 'Carton');
    expect(rows[0].marks).toEqual(['LKC-506-E-S', 'Box No. 01-02']);
    expect(rows[0].packageLines).toEqual(['50 Pcs. X 1 Mixed Carton', '100 Pcs. X 1 Carton']);
    expect(rows[0].packageTotal).toBe('Total 2 Cartons');
  });

  it('summarises pallets including the pallet weight in the gross total', () => {
    const boxes = makeBoxes();
    const pallets: Pallet[] = [{ id: 'p1', length: 78, breadth: 76, height: 58, emptyWeight: 10, boxIds: boxes.map(b => b.id), boxCount: 8 }];
    const s = buildExportPackagingSummary(boxes, pallets, true);
    expect(s.pallets).toHaveLength(1);
    expect(s.pallets[0]).toMatchObject({ palletNo: '01', dimensions: '78 X 76 X 58', boxes: 8 });
    expect(s.totalNet).toBeCloseTo(135.5);
    expect(s.totalGross).toBeCloseTo(161.25 + 10);
    expect(buildExportPackagingSummary(boxes, pallets, false).boxGroups).toEqual([
      expect.objectContaining({ boxNos: '01-08', dimensions: '40 X 30 X 20', count: 8 }),
    ]);
  });

  it('formats labels and dates like the export documents', () => {
    expect(packageKindLabel('Corrugated Box', 2)).toBe('Corrugated Boxes');
    expect(packageKindLabel('Wooden Pallet', 1)).toBe('Wooden Pallet');
    expect(formatExportDate('2026-07-02')).toBe('02-Jul-2026');
    expect(formatExportDate('')).toBe('-');
  });
});

describe('export details', () => {
  const customers: Customer[] = [{
    id: 'cu1', name: 'Centor Europe', address: 'Warszewice 1A, 95-010 Stryków', city: 'Stryków', country: 'Poland',
    contactPerson: 'Mr. Tomasz Krzewina', phone: '+48 537 232 654', vatNo: '7010400466', type: 'Export',
  }];

  it('defaults from the customer and the company\'s previous export order', () => {
    const previous = {
      ...order, id: 'o0', orderNo: 'EO-008', updatedAt: '2026-06-01',
      exportDetails: {
        ...resolveExportDetails(order, customers, []),
        exportLicenseNo: 'AAGCE6376E', portOfLoading: 'ICD Khodiyar, India', deliveryTerms: 'D.D.U.',
        portOfDischarge: 'Gdynia Port, Poland', hsnCodes: { 'LKC-506-E-S': '83024110' },
      },
    } as Order;
    const d = resolveExportDetails(order, customers, [previous]);
    expect(d.invoiceNo).toBe('EEEXP/26-27/09');
    expect(d.consignee).toBe('To Order');
    expect(d.buyer).toContain('Attn: Mr. Tomasz Krzewina');
    expect(d.buyerTaxDetails).toBe('VAT No.: 7010400466');
    expect(d.finalDestination).toBe('Stryków, Poland');
    expect(d.exportLicenseNo).toBe('AAGCE6376E');
    expect(d.portOfLoading).toBe('ICD Khodiyar, India');
    // Buyer-specific fields are not carried over from another order.
    expect(d.portOfDischarge).toBe('');
    expect(d.hsnCodes).toEqual({ 'LKC-506-E-S': '83024110', 'LKC-506-E-OL': '', 'LKC-517-S': '' });
  });

  it('keeps a lot\'s invoice apart from the order invoice', () => {
    const lot = { id: 'l1', lotNumber: 1, items: [{ itemId: 'i1', quantity: 300 }], status: 'Pending', invoiceNo: 'LOT-INV-1' };
    const withLot = { ...order, lots: [lot] } as Order;
    const form = resolveExportDetails(withLot, customers, [], lot);
    expect(form.invoiceNo).toBe('LOT-INV-1');
    expect(Object.keys(form.hsnCodes)).toEqual(['LKC-506-E-S']);

    const saved = applyExportForm(undefined, { ...form, invoiceDate: '2026-07-02', hsnCodes: { 'LKC-506-E-S': ' 83024110 ' } }, lot);
    expect(saved.lotInvoices).toEqual({ l1: { invoiceNo: 'LOT-INV-1', invoiceDate: '2026-07-02' } });
    expect(saved.invoiceNo).toBe('');

    const after = { ...withLot, exportDetails: saved } as Order;
    expect(resolveExportDetails(after, customers, [], lot).invoiceDate).toBe('2026-07-02');
    expect(resolveExportDetails(after, customers, []).invoiceNo).toBe('EEEXP/26-27/09');
    expect(resolveExportDetails(after, customers, []).hsnCodes['LKC-506-E-S']).toBe('83024110');
  });

  it('ignores surrounding spaces when checking for unsaved changes', () => {
    const d = resolveExportDetails(order, customers, []);
    expect(sameExportForm(d, { ...d, consignee: ' To Order ' })).toBe(true);
    expect(sameExportForm(d, { ...d, hsnCodes: { ...d.hsnCodes, 'LKC-517-S': '83024110' } })).toBe(false);
  });
});

describe('pdf generation', () => {
    it('builds the domestic and export packing list PDFs without errors', async () => {
        const { buildPackingListPdf } = await import('./packingListPdf');
        const { buildExportPackingListPdf } = await import('./exportPackingListPdf');
        const boxes: PackingBox[] = [{ id: 'b1', boxNumber: 1, length: 20, breadth: 20, height: 20, netWeight: 0, grossWeight: 0,
            contents: [{ itemId: 'i1', productCode: 'LKC-506-E-S', description: 'Swing Handle 130 Mm — Brushed', quantity: 300, unit: 'Pcs', isPrimer: false, netWeight: 12, grossWeight: 13 }] }];
        const domestic = buildPackingListPdf({ order: order as Order, boxes, pallets: [], usePallets: false, showCommercial: true,
            billShip: { billTo: 'Centor Europe\nPoland', projectSiteName: 'Site', shipTo: '' } });
        expect(domestic.getNumberOfPages()).toBe(1);
        const exp = buildExportPackingListPdf({ order: order as Order, boxes, pallets: [], usePallets: false, showCommercial: true,
            details: resolveExportDetails(order as Order, [], []) });
        expect(exp.getNumberOfPages()).toBeGreaterThanOrEqual(1);
    });
});
