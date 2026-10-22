import { Customer, Order } from './legacyTypes';

/** Bill To / Ship To details printed on order documents such as the packing list. */
export interface BillShipDetails {
  billTo: string;
  projectSiteName: string;
  shipTo: string;
}

/** Bill To block built from the customer record, used until the order has its own saved Bill To. */
export const defaultBillTo = (order: Order, customer?: Customer): string => [
  order.customerDisplayName || order.customerName || 'N.A.',
  customer?.address || 'N.A.',
  customer?.gstNo ? `GSTIN: ${customer.gstNo}` : 'GSTIN: N.A.',
  customer?.panNo ? `PAN: ${customer.panNo}` : 'PAN: N.A.',
  customer?.state ? `State: ${customer.state}${customer.stateCode ? ` (${customer.stateCode})` : ''}` : 'State: N.A.',
  customer?.contactPerson ? `Contact: ${customer.contactPerson}` : 'Contact: N.A.',
  customer?.email ? `Email: ${customer.email}` : 'Email: N.A.',
  customer?.phone ? `Phone: ${customer.phone}` : 'Phone: N.A.',
].join('\n');

/** The order's current saved Bill To / Ship To details. */
export const savedBillShip = (order: Order, customers: Customer[]): BillShipDetails => ({
  billTo: order.billTo || defaultBillTo(order, customers.find(c => c.name === order.customerName)),
  projectSiteName: order.projectSiteName || '',
  shipTo: order.shipTo || '',
});

const toLines = (text: string) => text.split('\n').map(s => s.trim()).filter(Boolean);

export const billShipPdfLines = (d: BillShipDetails) => {
  const shipLines: string[] = [];
  if (d.projectSiteName.trim()) shipLines.push(`Site: ${d.projectSiteName.trim()}`);
  shipLines.push(...toLines(d.shipTo));
  if (shipLines.length === 0) shipLines.push('Same as Bill To');
  return { billLines: toLines(d.billTo), shipLines };
};
