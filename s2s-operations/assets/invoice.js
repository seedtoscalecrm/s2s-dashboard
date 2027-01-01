/* Draws an invoice or its receipt as a PDF, in the browser. Plain black on white, with the S2S logo. */
S2S.paper = async function (v, receipt, logo) {
  const { PDFDocument, StandardFonts, rgb } = window.PDFLib, doc = await PDFDocument.create(), R = await doc.embedFont(StandardFonts.Helvetica), B = await doc.embedFont(StandardFonts.HelveticaBold);
  const W = 612, H = 792, M = 54, ink = rgb(.1, .1, .1), mut = rgb(.38, .38, .38), line = rgb(.8, .8, .8), E = W - M;
  // The built-in PDF letters have no naira sign or dotted vowels, so those fall back to plain ones.
  const fit = new Map(), one = c => { if (fit.has(c)) return fit.get(c); let o = ''; for (const t of [c, { '\u20a6':'NGN ', '\u20b5':'GHS ', '\u20b9':'INR ' }[c], c.normalize('NFKD').replace(/[\u0300-\u036f]/g, ''), '?']) { if (!t) continue; try { R.encodeText(t); o = t; break; } catch (e) { /* next */ } } fit.set(c, o); return o; };
  const safe = s => [...String(s ?? '').normalize('NFC')].map(c => c === '\n' ? c : one(c)).join('');
  const num = c => (c / 100).toLocaleString('en-CA', { minimumFractionDigits:2, maximumFractionDigits:2 }), amt = c => v.currency + ' ' + num(c);
  const date = s => new Date(s + 'T12:00:00').toLocaleDateString('en-CA', { year:'numeric', month:'long', day:'numeric' });
  const wrap = (s, w, f = R, z = 10) => safe(s).split('\n').flatMap(p => { const out = []; let l = ''; for (let word of p.split(' ')) { while (f.widthOfTextAtSize(word, z) > w) { let n = word.length; while (n > 1 && f.widthOfTextAtSize(word.slice(0, n), z) > w) n--; if (l) { out.push(l); l = ''; } out.push(word.slice(0, n)); word = word.slice(n); } const t = l ? l + ' ' + word : word; if (f.widthOfTextAtSize(t, z) > w) { out.push(l); l = word; } else l = t; } out.push(l); return out; });
  let pg = doc.addPage([W, H]), y = H - M;
  const put = (s, x, f = R, z = 10, c = ink) => pg.drawText(safe(s), { x, y, font:f, size:z, color:c }), right = (s, x, f = R, z = 10, c = ink) => put(s, x - f.widthOfTextAtSize(safe(s), z), f, z, c), rule = () => pg.drawLine({ start:{ x:M, y }, end:{ x:E, y }, thickness:.7, color:line });
  const room = n => { if (y - n < M + 24) { pg = doc.addPage([W, H]); y = H - M; return true; } return false; };
  const b = v.biz, top = y;
  if (logo) { const im = await doc.embedPng(logo), h = 62, w = im.width * h / im.height; pg.drawImage(im, { x:M, y:top - h + 8, width:w, height:h }); }
  y = top - 14; right(receipt ? 'Receipt' : 'Invoice', E, B, 24);
  const facts = [['Invoice number', v.no], ['Invoice date', date(v.day)], ...(receipt ? [['Date paid', date(v.paid_day)], ['Paid by', v.method]] : [['Due date', date(v.due)]])];
  y -= 24; facts.forEach(([k, t]) => { right(t, E, B); right(k, E - 130, R, 10, mut); y -= 15; });
  const low = y; y = top - 76;
  put(b.name, M, B, 10.5); y -= 14; [...wrap(b.address, 250), b.email, b.gst_no && 'GST/HST number: ' + b.gst_no].filter(Boolean).forEach(t => { put(t, M, R, 10, mut); y -= 13; });
  y = Math.min(y, low) - 18; put(receipt ? 'Received from' : 'Bill to', M, R, 10, mut); y -= 15; put(v.bill_name, M, B, 11); y -= 14;
  [...wrap(v.bill_address, 300), v.bill_email].filter(Boolean).forEach(t => { put(t, M, R, 10, mut); y -= 13; });
  const X = [E - 190, E - 95, E], head = () => { put('Description', M, B, 10); right('Quantity', X[0], B, 10); right('Price', X[1], B, 10); right('Amount', X[2], B, 10); y -= 8; rule(); y -= 17; };
  y -= 20; head();
  v.items.forEach(i => { const L = wrap(i.d, X[0] - M - 62); if (room(L.length * 13 + 12)) head(); const s = y; L.forEach((t, n) => { y = s - n * 13; put(t, M); }); y = s; right(String(i.q / 100), X[0]); right(num(i.p), X[1]); right(num(i.a), X[2]); y = s - (L.length - 1) * 13 - 9; rule(); y -= 17; });
  room(90); y -= 4;
  const sum = (k, t, f = R, z = 10) => { right(k, X[1], f, z, f === B ? ink : mut); right(t, X[2], f, z); y -= z + 8; };
  if (v.tax) { sum('Subtotal', num(v.sub)); sum(v.tax_name, num(v.tax)); }
  y -= 3; sum(receipt ? 'Amount paid' : 'Total due', amt(v.total), B, 12.5);
  if (receipt) sum('Balance', amt(0));
  const block = (h, s) => { const L = wrap(s, E - M); room(Math.min(L.length, 4) * 13 + 34); y -= 14; put(h, M, B, 10.5); y -= 15; L.forEach(t => { room(13); put(t, M); y -= 13; }); };
  if (receipt) block('Paid in full', `Thank you. We received ${amt(v.total)} on ${date(v.paid_day)}.`); else if (b.pay) block('How to pay', b.pay + `\nPlease include invoice number ${v.no} with your payment.`);
  if (v.notes) block('Notes', v.notes);
  doc.getPages().forEach((p, n, a) => { const t = `${v.no}${a.length > 1 ? `, page ${n + 1} of ${a.length}` : ''}`; p.drawText(t, { x:M, y:M - 22, font:R, size:9, color:mut }); });
  doc.setTitle((receipt ? 'Receipt ' : 'Invoice ') + v.no); doc.setAuthor(safe(b.name));
  return doc.save();
};
