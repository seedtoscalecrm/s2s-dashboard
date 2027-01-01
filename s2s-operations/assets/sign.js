import * as pdfjs from './pdf.min.js';
pdfjs.GlobalWorkerOptions.workerSrc = new URL('./pdf.worker.min.js', import.meta.url).href;
const $ = i => document.getElementById(i), m = /^(\d+)-([A-Za-z0-9]{43})$/.exec(new URLSearchParams(location.search).get('sign') || '');
const call = async (p, d) => { let r; try { r = await fetch(document.body.dataset.api + p, { method:'POST', credentials:'omit', cache:'no-store', headers:{ 'Content-Type':'application/json' }, body:JSON.stringify({ id:+m[1], key:m[2], ...d }) }); } catch { throw Error('No connection. Check your internet and try again.'); } const j = await r.json().catch(() => null); if (!r.ok || !j) throw Error(j?.message || 'Something went wrong. Try again.'); return j; };
let D, cert, drawn = 0;
async function pages() {
  const box = $('pages');
  try {
    const pdf = await pdfjs.getDocument({ data:S2S.bytes(D.data), isEvalSupported:false }).promise, w = Math.min(box.clientWidth - 24, 860), k = Math.min(2, devicePixelRatio || 1);
    for (let i = 1; i <= pdf.numPages; i++) {
      const p = await pdf.getPage(i), v = p.getViewport({ scale:1 }), vp = p.getViewport({ scale:w / v.width * k }), c = document.createElement('canvas');
      c.width = vp.width; c.height = vp.height; c.setAttribute('role', 'img'); c.setAttribute('aria-label', `Page ${i} of ${pdf.numPages}`); box.append(c); await p.render({ canvasContext:c.getContext('2d'), viewport:vp }).promise;
    }
  } catch { box.innerHTML = '<p class="empty">This document cannot be shown here. Download it to read it, then come back to sign.</p>'; }
}
function done(at, sent) {
  $('f').hidden = true; $('end').hidden = false;
  $('em').textContent = 'Signed ' + new Date(at.replace(' ', 'T') + 'Z').toLocaleString('en-CA', { dateStyle:'long', timeStyle:'short' }).replace(/\.$/, '') + '.' + (sent === true ? ' A copy is on its way to ' + D.email + '.' : sent === false ? ' The email with your copy did not send, so download it now.' : '');
}
const cv = $('c'), g = cv.getContext('2d'); const clear = () => { g.fillStyle = '#fff'; g.fillRect(0, 0, cv.width, cv.height); g.lineWidth = 5; g.lineCap = g.lineJoin = 'round'; g.strokeStyle = g.fillStyle = '#14213d'; drawn = 0; };
let on = false; const at = e => { const r = cv.getBoundingClientRect(); return [(e.clientX - r.left) * cv.width / r.width, (e.clientY - r.top) * cv.height / r.height]; };
cv.addEventListener('pointerdown', e => { on = true; cv.setPointerCapture(e.pointerId); g.beginPath(); g.moveTo(...at(e)); e.preventDefault(); });
cv.addEventListener('pointermove', e => { if (!on) return; g.lineTo(...at(e)); g.stroke(); drawn++; });
['pointerup','pointercancel'].forEach(x => cv.addEventListener(x, () => { on = false; }));
$('clr').onclick = clear; clear();
$('typ').onclick = async () => { const n = $('n').value.trim(); if (!n) { $('e').textContent = 'Type your full name first.'; $('n').focus(); return; } $('e').textContent = ''; clear(); await document.fonts.load('italic 100px Newsreader').catch(() => {}); let s = 120; do { g.font = `italic ${s}px Newsreader, Georgia, serif`; s -= 6; } while (g.measureText(n).width > 820 && s > 24); g.textBaseline = 'middle'; g.fillText(n, 40, 140); drawn = 99; };
$('get').onclick = () => S2S.give(S2S.bytes(D.data), D.title);
$('copy').onclick = () => S2S.signed(D.data, cert, D.title);
$('f').addEventListener('submit', async e => {
  e.preventDefault(); const b = $('go'); $('e').textContent = '';
  const bad = $('n').value.trim().length < 2 ? 'Type your full name.' : drawn < 4 ? 'Add your signature first.' : !$('ok').checked ? 'Tick the box to agree first.' : '';
  if (bad) { $('e').textContent = bad; return; }
  b.disabled = true; b.textContent = 'Signing…';
  try { const r = await call('done', { name:$('n').value.trim(), agree:1, mark:cv.toDataURL('image/jpeg', .9).split(',')[1] }); cert = r.cert; done(r.signed, r.sent); $('end').scrollIntoView({ block:'center' }); }
  catch (x) { $('e').textContent = x.message; b.disabled = false; b.textContent = 'Sign the document'; }
});
(async () => {
  try {
    if (!m) throw Error('This link is not complete. Open it again from the email, or ask S2S Growth for a new one.');
    D = await call('open'); cert = D.cert;
    $('t').textContent = D.title.replace(/\.pdf$/i, ''); $('m').textContent = D.message || D.from + ' from S2S Growth has sent you this to read and sign.'; $('n').value = D.name; $('who').textContent = 'Signing as ' + D.email + (D.ours ? '. ' + D.ours + ' has signed for S2S Growth.' : '.');
    $('doc').hidden = false; if (D.signed) done(D.signed); else $('f').hidden = false; pages();
  } catch (x) { $('t').textContent = 'This document cannot be opened'; $('m').textContent = x.message; }
})();
