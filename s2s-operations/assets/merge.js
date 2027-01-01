/* Joins a document and its signature certificate into one PDF. Both come from the server. */
window.S2S = {
  bytes: b => Uint8Array.from(atob(b), c => c.charCodeAt(0)),
  give(data, name, type = 'application/pdf') { const a = document.createElement('a'); a.href = URL.createObjectURL(new Blob([data], { type })); a.download = name; document.body.append(a); a.click(); a.remove(); setTimeout(() => URL.revokeObjectURL(a.href), 8000); },
  async signed(doc, cert, name) {
    const base = name.replace(/\.pdf$/i, '');
    try { const L = window.PDFLib, d = await L.PDFDocument.load(this.bytes(doc)), c = await L.PDFDocument.load(this.bytes(cert)); (await d.copyPages(c, c.getPageIndices())).forEach(p => d.addPage(p)); this.give(await d.save(), base + ' - signed.pdf'); return true; }
    catch { this.give(this.bytes(doc), base + '.pdf'); setTimeout(() => this.give(this.bytes(cert), base + ' - certificate.pdf'), 900); return false; } // A locked PDF cannot be joined, so both files are given.
  }
};
