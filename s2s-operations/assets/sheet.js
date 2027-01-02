/* Reads the daily business development sheet in the browser and turns it into dashboard rows. */
(() => {
'use strict';
async function unzip(buf) {
  const v = new DataView(buf), u = new Uint8Array(buf), out = {};
  let e = buf.byteLength - 22; while (e >= 0 && v.getUint32(e, true) !== 0x06054b50) e--;
  if (e < 0) throw Error('That is not an Excel file. Choose the S2S_Master_Lead_Sheet from the daily email.');
  let p = v.getUint32(e + 16, true);
  for (let n = v.getUint16(e + 10, true); n--;) {
    const how = v.getUint16(p + 10, true), size = v.getUint32(p + 20, true), nl = v.getUint16(p + 28, true), at = v.getUint32(p + 42, true), name = new TextDecoder().decode(u.subarray(p + 46, p + 46 + nl));
    const s = at + 30 + v.getUint16(at + 26, true) + v.getUint16(at + 28, true);
    if (/\.(xml|rels)$/.test(name)) out[name] = () => how ? new Response(new Blob([u.subarray(s, s + size)]).stream().pipeThrough(new DecompressionStream('deflate-raw'))).text() : Promise.resolve(new TextDecoder().decode(u.subarray(s, s + size)));
    p += 46 + nl + v.getUint16(p + 30, true) + v.getUint16(p + 32, true);
  }
  return out;
}
const xml = t => new DOMParser().parseFromString(t, 'application/xml'), all = (n, t) => [...n.getElementsByTagNameNS('*', t)];
const words = n => all(n, 't').filter(t => t.parentNode.localName !== 'rPh').map(t => t.textContent).join('');
/** Every tab as rows of plain text, by tab name. */
async function tabs(buf) {
  const z = await unzip(buf); if (!z['xl/workbook.xml']) throw Error('That is not an Excel file. Choose the S2S_Master_Lead_Sheet from the daily email.');
  const rel = Object.fromEntries(all(xml(await z['xl/_rels/workbook.xml.rels']()), 'Relationship').map(r => [r.getAttribute('Id'), r.getAttribute('Target')]));
  const ss = z['xl/sharedStrings.xml'] ? all(xml(await z['xl/sharedStrings.xml']()), 'si').map(words) : [], out = {};
  for (const s of all(xml(await z['xl/workbook.xml']()), 'sheet')) {
    const t = rel[s.getAttribute('r:id')] || '', f = z[t.startsWith('/') ? t.slice(1) : 'xl/' + t]; if (!f) continue;
    out[s.getAttribute('name')] = all(xml(await f()), 'row').map(r => { const a = []; all(r, 'c').forEach(c => { let i = 0; for (const ch of c.getAttribute('r').replace(/\d/g, '')) i = i * 26 + ch.charCodeAt(0) - 64; const k = c.getAttribute('t'), x = all(c, 'v')[0]?.textContent ?? ''; a[i - 1] = k === 's' ? ss[+x] : k === 'inlineStr' ? words(c) : k === 'e' ? '' : x; }); return a; });
  }
  return out;
}
/** Rows as objects, using the first row that holds all the named headings. */
function table(rows, need) {
  const i = (rows || []).findIndex(r => need.every(h => r.includes(h))); if (i < 0) return [];
  const h = rows[i]; return rows.slice(i + 1).map(r => { const o = {}; h.forEach((k, j) => { if (k) o[k] = String(r[j] ?? '').trim(); }); return o; });
}
const date = v => /^\d{5}(\.\d+)?$/.test(v || '') ? new Date(Math.round((+v - 25569) * 864e5)).toISOString().slice(0, 10) : /^\d{4}-\d\d-\d\d/.test(v || '') ? v.slice(0, 10) : '';
const flat = s => s.toLowerCase().normalize('NFKD').replace(/[^a-z0-9 ]+/g, ' ').replace(/\s+/g, ' ').trim();
const not = v => /^(not (known|stated|recorded|checked yet)|see first email|none)$/i.test(v || '') ? '' : v || '', join = (...a) => a.filter(Boolean).join('\n');
const RS = { 'Sent':'Applied', 'Draft ready':'Ready to send', 'Need the document':'Need the document', 'Ruled out':'Ruled out', 'Closed':'Closed', 'Won':'Won', 'Awarded to someone else':'Not chosen', 'Not chosen':'Not chosen' };
const LS = { 'Not contacted':'New', 'Ready to send':'Ready to email', 'Contacted':'Contacted', 'No reply':'Contacted', 'Auto-reply':'Contacted', 'Replied':'Replied', 'Interested':'Interested', 'Call booked':'Call booked', 'Closed':'No reply', 'Opted out':'Do not contact', 'Bounced or blocked':'Do not contact' };
function rows(t) {
  const out = [], rf = new Map();
  table(t['RFP pipeline'], ['ID', 'Buyer', 'Status']).filter(r => r.ID && r.Buyer).forEach(r => {
    const o = { kind:'rfp', ref:r.ID, name:r.Buyer, work:r.Work, type:r.Kind, place:r.Location, budget:not(r.Budget), due:date(r.Deadline), found_on:date(r['Date added']), status:RS[r.Status] || 'Found', link:r.Link, how:not(r['How to submit']), next:/Chiamaka/.test(r.Status) ? 'Waiting for an answer from Chiamaka' : '', notes:join(r['Reason if ruled out'] && 'Why: ' + r['Reason if ruled out'], r.Notes) };
    rf.set(r.ID, o); out.push(o);
  });
  const sent = [...rf.values()].filter(o => o.status === 'Applied'), took = new Set();
  const ap = table(t['RFPs applied to'], ['Buyer', 'Date sent', 'Reply']).filter(r => r.Buyer), pair = new Map();
  // The applied tab has no IDs: match on the buyer's name first, then on a deadline only one of them has.
  const named = (r, o) => { const a = flat(r.Buyer.split(':')[0].replace(/\(.*?\)/g, '')), b = flat(o.name.replace(/\(.*?\)/g, '')); return a && b && (a === b || a.includes(b) || b.includes(a)); };
  ap.forEach(r => { const c = [...rf.values()].filter(o => !took.has(o) && named(r, o) && (o.status === 'Applied' || o.due && o.due === date(r.Deadline))); const o = c.find(x => x.due === date(r.Deadline)) || (c.length === 1 ? c[0] : null); if (o) { pair.set(r, o); took.add(o); } });
  sent.filter(o => !took.has(o) && o.due).forEach(o => {
    const near = r => flat(r.Buyer + ' ' + (r.Work || '')).split(' ').filter(x => x.length > 4 && flat(o.work).includes(x)).length;
    const c = ap.filter(r => !pair.has(r) && date(r.Deadline) === o.due).sort((x, y) => near(y) - near(x));
    if (c.length && near(c[0]) && (c.length === 1 || near(c[0]) > near(c[1])) && sent.filter(x => !took.has(x) && x.due === o.due).length === 1) { pair.set(c[0], o); took.add(o); }
  });
  ap.forEach(r => {
    let o = pair.get(r); if (!o) { o = { kind:'rfp', ref:'A ' + flat(r.Buyer).slice(0, 90), type:'', due:date(r.Deadline) }; out.push(o); }
    const aw = r['Awarded to'] || '', [b, ...w] = r.Buyer.split(': ');
    Object.assign(o, { name:b, work:flat(w.join(' ')).split(' ').every(x => flat(r.Work || '').includes(x)) ? r.Work : [w.join(': '), r.Work].filter(Boolean).join(': '), sent_on:date(r['Date sent']), price:not(r.Price), status:/^(S2S|Seed to Scale|Won)/i.test(aw) ? 'Won' : !aw || /^(no sign|not checked|not recorded|no award)/i.test(aw) ? 'Applied' : 'Not chosen', reply:/^(no|not recorded)$/i.test(r.Reply || '') ? '' : (r.Reply || '').replace(/^Yes: /, ''), next:r['Next step'] || '' });
    if (aw && !/^not (checked|recorded)/i.test(aw)) o.notes = join('Who got it: ' + aw, o.notes);
  });
  table(t.Leads, ['ID', 'Business', 'Status']).filter(r => r.ID && r.Business && r.Status !== 'Duplicate').forEach(r => out.push({ kind:'lead', ref:r.ID, name:r.Business, work:not(r['What they need']), type:r.Industry, place:not(r.Location), found_on:date(r['Date added']), sent_on:date(r['First contacted']), status:/^y/i.test(r['Call booked'] || '') ? 'Call booked' : LS[r.Status] || 'New', link:r['Source link'], contact:r.Contact, email:/@/.test(r.Email || '') ? r.Email : '', reply:not(r['What they said']), next:r['Next step'], notes:join(r['Reason and date'], r['Emails sent'] && +r['Emails sent'] ? 'Emails sent: ' + r['Emails sent'] + (date(r['Last contacted']) ? ', last one ' + date(r['Last contacted']) : '') : '', r.Notes) }));
  return out.map(o => Object.fromEntries(Object.entries(o).filter(([, v]) => v)));
}
window.S2S.sheet = async buf => { const r = rows(await tabs(buf)); if (!r.length) throw Error('That file has no RFPs or leads in it. Choose the S2S_Master_Lead_Sheet from the daily email.'); return r; };
})();
