// Standard company logo size used in EVERY generated PDF.
// Locked to 200 x 60 px proportion (≈ 53 x 16 mm in jsPDF units).
export const PDF_LOGO_WIDTH_MM = 53;
export const PDF_LOGO_HEIGHT_MM = 16;

export const drawCompanyLogo = (
  doc: any,
  logoUrl: string | undefined,
  x: number,
  y: number,
  w: number = PDF_LOGO_WIDTH_MM,
  h: number = PDF_LOGO_HEIGHT_MM,
): { drawn: boolean; bottom: number; right: number } => {
  if (!logoUrl) return { drawn: false, bottom: y, right: x };
  try {
    doc.addImage(logoUrl, 'PNG', x, y, w, h);
    return { drawn: true, bottom: y + h, right: x + w };
  } catch {
    return { drawn: false, bottom: y, right: x };
  }
};
