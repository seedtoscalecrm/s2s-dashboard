(() => {
'use strict';
const cfg = JSON.parse(document.body.dataset.cfg);
const $ = i => document.getElementById(i);
const esc = s => String(s ?? '').replace(/[&<>"']/g, c => '&#' + c.charCodeAt(0) + ';');
const STAGES = [['Active','active'],['Prospect','prospect'],['On hold','hold'],['Past','past'],['To confirm','confirm']];
const TS = ['To do','Doing','Waiting on client','Done'], CH = ['Email','Call','WhatsApp','Meeting','Social message','Other'];
const VIEWS = ['today','clients','prospects','replies','files','tasks','inquiries','bd','history','team','time','accounts','security'];
let D = null, sec = null, dlg = null, raw = '';
const S = { view:'today', q:'', pq:'', stage:'', lead:0, kind:'', client:0, owner:'', area:'', cleared:'', nq:'', nc:0, ns:'', hq:'', ha:'', hw:'' };
let H = [];
const AREAS = ['Client work','Follow-up','Recruitment','Business development','Content','Admin','Other'], SRC = ['Website','Email','Instagram','LinkedIn','WhatsApp','Referral','Call','Other'];

/* ---- server ---- */
async function api(path, method = 'GET', data) {
  let r;
  try {
    r = await fetch(cfg.api + path, { method, credentials:'same-origin', cache:'no-store', headers:{ 'X-WP-Nonce':cfg.nonce, ...(data ? { 'Content-Type':'application/json' } : {}) }, body: data ? JSON.stringify(data) : undefined });
  } catch { throw Error('No connection. Check your internet and try again.'); }
  const j = await r.json().catch(() => null);
  if (r.status === 401 || j?.code === 'rest_cookie_invalid_nonce') throw Error('You have been signed out. Copy anything you were typing, then reload the page to sign in.');
  if (!r.ok || !j) throw Error(j?.message || 'Something went wrong. Try again.');
  return j;
}
async function load() {
  const j = await api('state'), t = JSON.stringify(j);
  if (t === raw) return;
  raw = t; D = j; draw();
  if (dlg?.type === 'view' && !$('cbody')?.value) show(dlg);
}

/* ---- helpers ---- */
const pad = n => String(n).padStart(2, '0');
const iso = (d = new Date()) => d.getFullYear() + '-' + pad(d.getMonth() + 1) + '-' + pad(d.getDate());
const day = s => { const m = /^(\d{4})-(\d\d)-(\d\d)/.exec(s || ''); return m ? new Date(+m[1], m[2] - 1, +m[3]) : null; };
const nice = d => { if (!d) return ''; const o = { month:'short', day:'numeric' }; if (d.getFullYear() !== new Date().getFullYear()) o.year = 'numeric'; return d.toLocaleDateString('en-CA', o); };
const when = s => { const d = new Date(s.replace(' ', 'T') + 'Z'); return nice(d) + ', ' + d.toLocaleTimeString('en-CA', { hour:'numeric', minute:'2-digit' }); };
const diff = s => { const d = day(s); return d ? Math.round((d - day(iso())) / 864e5) : null; };
const pl = (n, a, b) => n + ' ' + (n === 1 ? a : b || a + 's');
const person = id => D.people.find(p => p.id === id);
const who = id => person(id)?.name || 'Imported record';
const client = id => D.clients.find(c => c.id === id);
const boss = () => D.me.role !== 'staff', isOwner = () => D.me.role === 'owner', cash = () => ['owner','accounts'].includes(D.me.role);
const sees = (p, c) => !p.off && (p.role !== 'staff' || !c || client(c)?.people.includes(p.id));
const due = t => { const n = diff(t.due), d = nice(day(t.due)); if (n === null) return '<span class="mut">No due date</span>'; if (t.status === 'Done') return 'Due ' + d; return n < 0 ? `<span class="bad">Overdue, ${d}</span>` : n === 0 ? '<b>Due today</b>' : n === 1 ? '<b>Due tomorrow</b>' : 'Due ' + d; };
const cbtn = id => client(id) ? `<button class="name" data-open="view" data-id="${id}">${esc(client(id).name)}</button>` : '<b>S2S internal</b>';
const pill = s => `<span class="pill ${STAGES.find(a => a[0] === s)?.[1] || ''}">${esc(s)}</span>`;
const openTasks = () => D.tasks.filter(t => t.status !== 'Done').sort((a, b) => (a.due || '9').localeCompare(b.due || '9') || a.id - b.id);
const owed = l => l.kind === 'reply' && l.needs_reply && !l.answered;
const chan = c => c === 'WhatsApp' ? c : c.toLowerCase();
const logRow = (l, c = true) => `<div class="row"><div>${c ? cbtn(l.client_id) + ' ' : ''}<span class="mut small">${l.kind === 'reply' ? 'Client reply' : 'Team update'}, ${chan(l.channel)}, ${nice(day(l.day))}, ${l.user_id ? 'logged by ' + esc(who(l.user_id)) : 'imported'}</span><p class="pre">${esc(l.body)}</p>${owed(l) ? '<span class="bad small">Needs an answer from us</span>' : ''}</div><div class="act">${owed(l) ? `<button data-do="answered" data-id="${l.id}">Mark answered</button>` : ''}${boss() || l.user_id === D.me.id ? `<button class="txt small" data-open="log" data-id="${l.id}">Edit</button>` : ''}</div></div>`;
const taskRow = (t, c = true) => `<div class="row"><div><p><b>${esc(t.title)}</b></p>${c ? cbtn(t.client_id) + ' ' : ''}<span class="small mut">${t.owner_id ? esc(who(t.owner_id)) : 'No one assigned yet'}, ${t.status.toLowerCase()}. </span><span class="small">${due(t)}</span></div><div class="act"><button data-do="${t.status === 'Done' ? 'reopen' : 'done'}" data-id="${t.id}">${t.status === 'Done' ? 'Reopen' : 'Done'}</button><button class="txt small" data-open="task" data-id="${t.id}">Edit</button></div></div>`;
const PH = {}; // photos, once per version
const av = (id, k = '') => { const n = who(id).trim().split(/\s+/); return `<span class="av ${k} c${id % 6}" data-av="${id}">${esc(((n[0]?.[0] || '') + (n[1]?.[0] || '')).toUpperCase())}</span>`; };
async function photo(id, kind, stamp) {
  const k = id + kind + stamp;
  return PH[k] ||= api('photo/' + id + '/' + kind).then(j => 'url(data:image/jpeg;base64,' + j.data + ')').catch(() => { delete PH[k]; return ''; });
}
function faces() {
  document.querySelectorAll('.av[data-av]').forEach(async n => {
    const p = person(+n.dataset.av); if (!p?.face || n.dataset.f === p.face) return;
    n.dataset.f = p.face; const u = await photo(p.id, 'face', p.face); if (u) { n.style.backgroundImage = u; n.textContent = ''; }
  });
}
function greet() {
  if (!D) return;
  const d = new Date(), h = d.getHours(), me = D.me.call, late = h >= 22 || h < 5;
  $('hello').innerHTML = late ? `<em>${esc(me)}</em>, you should be sleeping` : `Good ${h < 12 ? 'morning' : h < 17 ? 'afternoon' : 'evening'}, <em>${esc(me)}</em>`;
  $('clock').textContent = d.toLocaleDateString('en-CA', { weekday:'long', month:'long', day:'numeric' }) + ', ' + d.toLocaleTimeString('en-CA', { hour:'numeric', minute:'2-digit' });
  const c = $('hero').classList; c.toggle('noon', h >= 12 && h < 17); c.toggle('eve', h >= 17 && h < 22); c.toggle('night', late); c.toggle('mini', S.view !== 'today'); 
  document.body.className = 't-' + (D.me.theme || 'peach');
  if (D.me.cover) photo(D.me.id, 'cover', D.me.cover).then(u => { if (u) $('cover').style.backgroundImage = u; }); else $('cover').style.backgroundImage = '';
  const m = $('meav'); if (m.dataset.w !== D.me.name + D.people.find(p => p.id === D.me.id)?.face) { m.dataset.w = D.me.name + D.people.find(p => p.id === D.me.id)?.face; m.innerHTML = av(D.me.id); $('hav').innerHTML = av(D.me.id, 'xl'); }
}
const link = (u, t) => /^https:\/\//.test(u || '') ? `<a href="${esc(u)}" target="_blank" rel="noopener">${t || (/(drive|docs)\.google\.com/.test(u) ? 'Open in Google Drive' : 'Open link')}</a>` : '';
const inqRow = q => `<div class="row"><div><p><b>${esc(q.name)}</b> <span class="mut small">${[q.source, when(q.created_at)].filter(Boolean).map(esc).join(', ')}</span></p>${q.body ? `<p class="pre">${esc(q.body)}</p>` : ''}<p class="small mut">${[q.email, q.phone].filter(Boolean).map(esc).join(', ')}</p><p class="small">${q.owner_id ? 'With ' + esc(who(q.owner_id)) : '<span class="bad">No one assigned yet</span>'}</p></div><div class="act">${q.cleared ? `<button data-do="unclearq" data-id="${q.id}">Bring back</button>` : `<button data-do="clearq" data-id="${q.id}">Clear</button>${boss() ? `<button data-pros="${q.id}">Add as prospect</button>` : ''}<button class="txt small" data-open="inquiry" data-id="${q.id}">Edit or assign</button>`}</div></div>`;
const card = t => { const i = TS.indexOf(t.status); return `<div class="tk"><b>${esc(t.title)}</b><p class="small">${cbtn(t.client_id)}</p><p class="small mut">${t.owner_id ? av(t.owner_id, 'sm') + esc(who(t.owner_id)) : 'No one assigned yet'}</p><p class="small">${due(t)}</p><p class="small"><span class="pill">${esc(t.area)}</span> ${link(t.link)}</p>${t.details ? `<p class="small pre">${esc(t.details)}</p>` : ''}<div>${i ? `<button data-do="move" data-to="${TS[i - 1]}" data-id="${t.id}" aria-label="Move back to ${TS[i - 1]}">←</button>` : ''}${i < 3 ? `<button data-do="move" data-to="${TS[i + 1]}" data-id="${t.id}" aria-label="Move to ${TS[i + 1]}">→</button>` : ''}<button class="txt small" data-open="task" data-id="${t.id}">Edit</button></div></div>`; };
const put = (i, h, e) => { const n = $(i), x = h || `<p class="empty">${e}</p>`; if (n._h !== x) { n._h = x; n.innerHTML = x; } };
const opts = (a, v, first) => (first !== undefined ? `<option value="">${esc(first)}</option>` : '') + a.map(x => { const [k, t] = Array.isArray(x) ? x : [x, x]; return `<option value="${esc(k)}"${String(k) === String(v) ? ' selected' : ''}>${esc(t)}</option>`; }).join('');
const sel = (i, h) => { const n = $(i); if (n._h !== h && document.activeElement !== n) { n._h = h; n.innerHTML = h; } };
const pOpts = (f = () => true, mail) => D.people.filter(p => !p.off && f(p)).map(p => [p.id, p.name + (mail && p.email ? ' (' + p.email + ')' : '')]);
const say = t => { $('note').textContent = t || ''; $('note').hidden = !t; };

/* ---- drawing ---- */
function draw() {
  if (!D) return;
  if (!isOwner() && S.view === 'security' || !boss() && S.view === 'team' || !D.me.bd && S.view === 'bd' || !cash() && ['time','accounts'].includes(S.view)) S.view = 'today';
  VIEWS.forEach(v => $('v-' + v).hidden = v !== S.view);
  document.querySelectorAll('nav a[href]').forEach(a => a.hash === '#' + S.view ? a.setAttribute('aria-current', 'page') : a.removeAttribute('aria-current'));
  document.querySelectorAll('.own').forEach(n => n.hidden = !isOwner());
  document.querySelectorAll('.bossy').forEach(n => n.hidden = !boss());
  document.querySelectorAll('.bds').forEach(n => n.hidden = !D.me.bd);
  document.querySelectorAll('.cash').forEach(n => n.hidden = !cash());
  const badge = (k, n) => { const b = $('ct-' + k); b.textContent = n; b.hidden = !n; };
  greet(); badge('inquiries', D.inquiries.filter(q => !q.cleared).length); badge('replies', D.log.filter(owed).length); badge('tasks', openTasks().filter(t => t.owner_id === D.me.id).length);
  $('drv').hidden = !D.drive; if (D.drive) $('drv').href = D.drive;
  $('addc').hidden = !boss(); $('me').textContent = D.me.name;
  const cs = D.clients, n = s => cs.filter(c => c.stage === s).length, act = n('Active'), op = openTasks(), ow = D.log.filter(owed).reverse();
  const late = op.filter(t => diff(t.due) !== null && diff(t.due) < 0), soon = op.filter(t => { const d = diff(t.due); return d !== null && d >= 0 && d <= 7; }), nod = op.filter(t => !t.due);
  $('big').textContent = act;
  $('lead').textContent = `active ${act === 1 ? 'client' : 'clients'}${boss() ? '' : ' of yours'}. ${ow.length ? pl(ow.length, 'reply', 'replies') + ' to answer' : 'No replies waiting on us'}, ${late.length ? pl(late.length, 'task') + ' overdue' + (soon.length ? ' and ' : '.') : ''}${soon.length || !late.length ? pl(soon.length, 'task') + ' due in the next 7 days.' : ''}`;
  put('mix', STAGES.filter(s => n(s[0])).map(s => `<button class="${s[1]}" data-n="${n(s[0])}" data-stage="${s[0]}"><b>${n(s[0])}</b>${s[0]}</button>`).join(''), ' ');
  put('mine', op.filter(t => t.owner_id === D.me.id).map(t => taskRow(t)).join(''), 'No tasks assigned to you.');
  const inq = D.inquiries.filter(q => !q.cleared);
  if (boss()) put('load', '<div class="ld h"><span>Person</span><span>Clients</span><span>Open tasks</span><span>Overdue</span><span>Inquiries</span></div>' + D.people.filter(p => !p.off).map(p => { const t = op.filter(x => x.owner_id === p.id), o = t.filter(x => diff(x.due) !== null && diff(x.due) < 0).length; return `<div class="ld"><span class="wh">${av(p.id)}<button class="name" data-who="${p.id}">${esc(p.name)}</button></span><span>${cs.filter(c => c.people.includes(p.id) || c.lead_id === p.id).length}</span><span>${t.length}</span><span class="${o ? 'bad' : ''}">${o}</span><span>${inq.filter(q => q.owner_id === p.id).length}</span></div>`; }).join(''), '');
  put('ilist', D.inquiries.filter(q => S.cleared ? q.cleared : !q.cleared).slice(0, 200).map(inqRow).join(''), S.cleared ? 'Nothing cleared yet.' : 'All clear. No inquiries waiting.');
  put('need', (inq.length ? `<div class="row"><p><b>${pl(inq.length, 'inquiry', 'inquiries')} waiting.</b></p><div class="act"><button data-go="inquiries">See inquiries</button></div></div>` : '') + (isOwner() && !D.two_step ? '<div class="row"><p><b>Turn on two-step sign-in before you add staff.</b></p><div class="act"><button data-go="security">Open Security</button></div></div>' : '') + ow.map(l => logRow(l)).join('') + [...late, ...soon].filter(t => t.owner_id !== D.me.id).map(t => taskRow(t)).join('') + (nod.length ? `<div class="row"><p>${pl(nod.length, 'open task has', 'open tasks have')} no due date yet.</p><div class="act"><button data-go="tasks">See tasks</button></div></div>` : ''), 'Nothing else is waiting on us today.');
  put('feed', D.log.slice(0, 8).map(l => logRow(l)).join(''), 'No replies logged yet. Log the first one when a client gets back to you.');
  sel('fs', opts(STAGES.map(s => s[0]).filter(s => s !== 'Prospect'), S.stage, 'All stages')); sel('fo', opts(pOpts(), S.lead, 'Any lead')); sel('fw', opts([[D.me.id, 'My tasks'], ...pOpts(p => p.id !== D.me.id), ['-', 'No one assigned']], S.owner, 'Everyone')); sel('fa', opts(AREAS, S.area, 'All types')); sel('fc', opts(cs.map(c => [c.id, c.name]), S.client, 'All clients'));
  const q = S.q.toLowerCase(), ord = STAGES.map(s => s[0]);
  const rows = cs.filter(c => c.stage !== 'Prospect' && (!S.stage || c.stage === S.stage) && (!+S.lead || c.lead_id === +S.lead) && (!q || [c.name, c.services, c.contact, c.industry, c.email].join(' ').toLowerCase().includes(q))).sort((a, b) => ord.indexOf(a.stage) - ord.indexOf(b.stage) || a.name.localeCompare(b.name));
  const table = (r, pr) => r.length ? `<div class="cl h"><span>${pr ? 'Prospect' : 'Client'}</span><span>${pr ? '' : 'Stage'}</span><span>Lead</span><span>Latest</span><span>Next step</span></div>` + r.map(c => { const l = D.log.find(x => x.client_id === c.id), t = op.find(x => x.client_id === c.id); return `<div class="cl"><div><button class="name" data-open="view" data-id="${c.id}">${esc(c.name)}</button><p class="small mut">${esc(c.services || c.industry)}</p></div><div>${pr && boss() ? `<button class="sm" data-do="win" data-id="${c.id}">Make client</button>` : pill(c.stage)}</div><div><i>Lead: </i>${c.lead_id ? av(c.lead_id, 'sm') + esc(who(c.lead_id)) : 'Not set'}</div><div class="small"><i>Latest: </i>${l ? esc(l.body.length > 160 ? l.body.slice(0, 160) + '…' : l.body) + ` <span class="mut">${nice(day(l.day))}</span>` : '<span class="mut">Nothing logged yet</span>'}</div><div class="small"><i>Next: </i>${t ? esc(t.title) + (t.due ? '<br>' + due(t) : '') : '<span class="mut">No open task</span>'}</div></div>`; }).join('') : '';
  put('clist', table(rows), cs.some(c => c.stage !== 'Prospect') ? 'No client matches that search.' : boss() ? 'No clients yet. Add the first one, or make a prospect a client.' : 'No clients assigned to you yet. Ask an admin to assign you one.');
  const pq = S.pq.toLowerCase(), prs = cs.filter(c => c.stage === 'Prospect');
  put('prlist', table(prs.filter(c => !pq || [c.name, c.services, c.contact, c.industry, c.email].join(' ').toLowerCase().includes(pq)).sort((a, b) => a.name.localeCompare(b.name)), true), prs.length ? 'No prospect matches that search.' : 'No prospects here yet.');
  put('rlist', D.log.filter(l => (!+S.client || l.client_id === +S.client) && (!S.kind || (S.kind === 'owed' ? owed(l) : l.kind === S.kind))).slice(0, 200).map(l => logRow(l)).join(''), 'Nothing here yet.');
  const tk = [...op, ...D.tasks.filter(t => t.status === 'Done' && !t.cleared).slice(0, 100)].filter(t => !S.area || t.area === S.area).filter(t => !S.owner || (S.owner === '-' ? !t.owner_id : t.owner_id === +S.owner));
  $('tfile').hidden = !cash(); sel('nc', opts([...(cash() ? [[-1, 'Staff contracts']] : []), ...cs.map(c => [c.id, c.name])], S.nc, 'Everything')); badge('files', boss() ? D.files.filter(f => ['Sent','Opened'].includes(f.sign?.status)).length : 0);
  const nq = S.nq.toLowerCase(); put('nlist', D.files.filter(f => (!+S.nc || f.client_id === Math.max(0, +S.nc)) && (!S.ns || (S.ns === 'wait' ? ['Sent','Opened','Expired'].includes(f.sign?.status) : f.sign?.status === S.ns)) && (!nq || [f.name, f.label, client(f.client_id)?.name, f.sign?.name].join(' ').toLowerCase().includes(nq))).slice(0, 300).map(f => fileRow(f)).join(''), D.files.length ? 'No file matches that.' : 'No files yet. Add a contract or a signed document.');
  put('tlist', TS.map(x => { const l = tk.filter(t => t.status === x); return `<div><h3>${x} <span>${l.length}</span></h3>${l.map(card).join('') || '<p class="empty">None</p>'}</div>`; }).join(''), '');
  if (boss()) put('plist', D.people.map(p => `<div class="row"><div><p>${av(p.id, 'sm')}<b>${esc(p.name)}</b> <span class="pill">${p.role === 'owner' ? 'Owner' : p.role === 'accounts' ? 'Account admin' : p.role === 'manager' ? 'Admin' : 'Staff'}</span> ${p.off ? '<span class="bad small">Switched off</span>' : p.pending ? '<span class="mut small">Invited, has not set a password yet. If nothing came, check the address below.</span>' : ''}</p><p class="small mut">${esc(p.email)}</p><p class="small">${p.role !== 'staff' ? 'Sees every client. ' : ''}${p.bd && p.role === 'staff' ? 'Sees Business development. ' : ''}${p.clients.map(client).filter(Boolean).map(c => esc(c.name)).join(', ') || (p.role === 'staff' ? 'No clients assigned yet' : '')}</p>${isOwner() && p.reset && !p.pending && !p.off ? `<p class="small"><span class="pill hold">Reset link sent ${when(p.reset)}, not used yet</span></p>` : isOwner() && p.pass_at ? `<p class="small mut">Password last changed ${when(p.pass_at)}</p>` : ''}</div><div class="act">${p.role === 'owner' || !isOwner() ? '' : (p.pending && !p.off ? `<button data-do="invite" data-id="${p.id}">Resend invitation</button>` : '') + (!p.pending && !p.off ? `<button data-do="reset" data-id="${p.id}">Send password reset</button>` : '') + `<button data-open="person" data-id="${p.id}">Change access</button><button data-do="${p.off ? 'on' : 'off'}" data-id="${p.id}">${p.off ? 'Switch back on' : 'Switch off'}</button>`}</div></div>`).join(''), '');
  faces();
}
async function loadHist() {
  if (!D || S.view !== 'history') return;
  try { H = await api('history'); drawHist(); } catch (e) { say(e.message); }
}
const KIND = { tasks:'Task', inquiries:'Inquiry', log:'Reply or update', comments:'Comment', clients:'Client', money:'Accounts', files:'File', bd:'Business development' };
function drawHist() {
  sel('hw', opts([...new Map(H.map(h => [h.user_id, h.who]))], S.hw, 'Anyone'));
  const q = S.hq.toLowerCase(), r = H.filter(h => (!S.ha || h.action === S.ha) && (S.hw === '' || h.user_id === +S.hw) && (!q || [h.title, h.details, h.client, h.who].join(' ').toLowerCase().includes(q)));
  put('hlist', r.slice(0, 300).map(h => `<div class="row"><div><p><span class="pill${h.action === 'Cleared' ? ' confirm' : ''}">${esc(h.action)}</span> <b>${esc(h.title || h.details.slice(0, 160))}</b></p>${h.title && h.details ? `<p class="small pre">${esc(h.details.slice(0, 400))}</p>` : ''}<p class="small mut">${KIND[h.kind]}${h.client && h.kind !== 'clients' ? ', ' + esc(h.client) : ''}</p><p class="small"><b>${esc(h.who)}</b>, ${when(h.created_at)}</p></div><div class="act">${h.back ? `<button data-do="${h.kind === 'tasks' ? 'reopen' : 'unclearq'}" data-id="${h.ref_id}">Bring back</button>` : ''}</div></div>`).join('') + (r.length > 300 ? `<p class="empty">Showing the latest 300 of ${r.length}. Search to find older ones.</p>` : ''), H.length ? 'Nothing matches that.' : 'Nothing here yet.');
}
/* ---- time: owner and admins ---- */
const hm = s => { const m = Math.round(s / 60); return m < 60 ? m + ' min' : Math.floor(m / 60) + ' h ' + (m % 60 ? m % 60 + ' min' : ''); };
async function loadTime() {
  if (!D || !cash() || S.view !== 'time') return;
  let t; try { t = await api('time'); } catch (e) { return say(e.message); }
  const open = new Set([...$('times').querySelectorAll('details[open]')].map(n => n.dataset.rec));
  const at = (s, tz) => new Date(s.replace(' ', 'T') + 'Z').toLocaleTimeString('en-CA', { hour:'numeric', minute:'2-digit', timeZone:tz });
  put('times', t.map(p => {
    const by = Object.fromEntries(p.days.map(d => [d.day, d])), td = by[p.today], b = day(p.today), wk = [...Array(7)].map((_, i) => { const x = new Date(b.getFullYear(), b.getMonth(), b.getDate() - 6 + i); return [x, by[iso(x)]?.seconds || 0]; }), top = Math.max(14400, ...wk.map(w => w[1]));
    const sg = {}; p.signs.forEach(s => { const d = new Date(s.at.replace(' ', 'T') + 'Z').toLocaleDateString('en-CA', { timeZone:p.tz, year:'numeric', month:'2-digit', day:'2-digit' }); (sg[d] ||= []).push(s); });
    const now = sg[p.today] || [], fi = now.find(s => !s.out), first = [td?.first_at, fi?.at].filter(Boolean).sort()[0], lo = now.filter(s => s.out).pop();
    const out = p.here ? 'Still here' : p.left && lo ? at(lo.at, p.tz) : first ? 'Did not sign out' : '–';
    const rec = [...new Set([...Object.keys(by), ...Object.keys(sg)])].sort().reverse().map(d => {
      const e = sg[d] || [], r = by[d], z = e[e.length - 1], l = e.map(s => (s.out ? 'Signed out ' : 'Signed in ') + at(s.at, p.tz));
      if (r && (!z || z.out && r.last_at > z.at || !z.out && !(p.here && d === p.today))) l.push((e.length ? 'Last active ' : `Already signed in, opened ${at(r.first_at, p.tz)}, last active `) + at(r.last_at, p.tz));
      return `<li><b>${nice(day(d))}</b> <span class="mut">${hm(r?.seconds || 0)} active</span>${l.map(x => `<br>${x}`).join('')}</li>`; }).join('');
    return `<div class="pc"><div class="top">${av(p.id, 'lg')}<div><h3>${esc(who(p.id))}</h3><p class="small mut"><span class="dot${p.here ? ' on' : ''}"></span>${p.here ? 'Here now' : p.last ? 'Last active ' + when(p.last) : 'Not signed in yet'}</p></div></div><dl><div><dt>Signed in today</dt><dd>${first ? at(first, p.tz) : 'Not yet'}</dd></div><div><dt>Signed out</dt><dd>${out}</dd></div><div><dt>Active today</dt><dd>${hm(td?.seconds || 0)}</dd></div><div><dt>Last 7 days</dt><dd>${hm(wk.reduce((a, w) => a + w[1], 0))}</dd></div></dl><div class="wk">${wk.map(w => `<div title="${nice(w[0])}: ${hm(w[1])}"><span><i data-h="${Math.round(w[1] / top * 100)}"></i></span>${w[0].toLocaleDateString('en-CA', { weekday:'narrow' })}</div>`).join('')}</div>${rec ? `<details data-rec="${p.id}"${open.has(String(p.id)) ? ' open' : ''}><summary>Every sign-in, last 14 days</summary><ul>${rec}</ul></details>` : ''}<p class="small mut">Times are in ${esc(p.tz.split('/').pop().replace(/_/g, ' '))} time</p></div>`;
  }).join(''), 'No one has signed in yet.');
  $('times').querySelectorAll('[data-h]').forEach(n => n.style.setProperty('--h', n.dataset.h + '%')); faces();
}
let used = Date.now();
['pointerdown','keydown','scroll','pointermove'].forEach(x => addEventListener(x, () => { used = Date.now(); }, { passive:true }));
const beat = () => { if (D && !document.hidden && Date.now() - used < 3e5) api('beat', 'POST', { tz:Intl.DateTimeFormat().resolvedOptions().timeZone }).catch(() => {}); };
setInterval(() => { greet(); beat(); loadTime(); }, 60000);

/* ---- my look ---- */
function shrink(file, w, h) {
  return new Promise((ok, no) => {
    const i = new Image(), rd = new FileReader();
    i.onload = () => { const k = Math.max(w / i.width, h / i.height), c = document.createElement('canvas'); c.width = w; c.height = h; const g = c.getContext('2d'); g.fillStyle = '#fff'; g.fillRect(0, 0, w, h); g.drawImage(i, (w - i.width * k) / 2, (h - i.height * k) / 2, i.width * k, i.height * k); ok(c.toDataURL('image/jpeg', .84).split(',')[1]); };
    i.onerror = () => no(Error('That picture could not be opened. Try a JPG or PNG photo.')); rd.onload = () => { i.src = rd.result; }; rd.readAsDataURL(file);
  });
}
function showMe() {
  $('dt').textContent = 'My look and photo'; const m = D.me, T = [['peach','Coral'],['berry','Rose'],['sky','Blue'],['plum','Plum'],['leaf','Green']];
  $('body').innerHTML = `<form class="f">${isOwner() ? `<label>Your full name<input id="f-name" value="${esc(m.name)}"></label>` : ''}<label>What should we call you?<input id="f-call" value="${esc(m.call)}" maxlength="40"></label></form><div class="foot"><button class="go" data-do="callme">Save name</button></div><h3>My colour</h3><div class="sw">${T.map(([k, n]) => `<button data-theme="${k}" aria-pressed="${(m.theme || 'peach') === k}"><i class="${k === 'sky' ? 'sky2' : k}"></i>${n}</button>`).join('')}</div><h3>Profile photo</h3><div class="pf">${av(m.id, 'lg')}<input type="file" id="ph-face" accept="image/*" aria-label="Choose a profile photo">${person(m.id)?.face ? '<button data-do="noface">Remove</button>' : ''}</div><h3>Cover photo</h3><p class="small mut">The wide picture above your greeting. Only you see it.</p><div class="pf"><input type="file" id="ph-cover" accept="image/*" aria-label="Choose a cover photo">${m.cover ? '<button data-do="nocover">Remove</button>' : ''}</div><p class="bad" id="err" role="alert"></p>`;
  if (!$('dlg').open) $('dlg').showModal(); faces();
}
async function drawSec() {
  if (!D || !isOwner() || S.view !== 'security') return;
  try { sec = await api('security'); } catch (e) { return say(e.message); }
  const row = (ok, t, d, x = '') => `<div class="row"><div><p><span class="${ok ? 'ok' : 'bad'}">${ok ? 'Good' : 'Fix this'}</span> <b>${t}</b></p><p class="small">${d}</p>${x}</div></div>`;
  if (!$('code')?.value && !$('ikey')?.textContent && !['dlink','repo','dgst'].includes(document.activeElement?.id)) put('checks',
    row(sec.two_step, 'Two-step sign-in', sec.recovery ? 'Off because recovery mode is on. Remove the S2S_OPS_RECOVERY line from wp-config.php.' : sec.two_step ? 'Everyone needs a password and a code.' : sec.plugin ? `We email a code to ${esc(sec.my_email)} to prove codes arrive, then turn it on for everyone.` : 'Turn on the Two Factor plugin in WordPress.', !sec.two_step && sec.plugin && !sec.recovery ? '<div class="code"><button class="go" data-do="sendcode">Email me a code</button><input id="code" inputmode="numeric" autocomplete="one-time-code" placeholder="Code" aria-label="Code from the email"><button data-do="confirm">Turn on</button></div>' : '')
    + row(sec.https, 'Secure connection', sec.https ? 'Everything sent to and from this site is encrypted.' : 'Turn on SSL and HTTPS for this site in SiteGround.')
    + row(!sec.other_admins.length, 'One owner', sec.other_admins.length ? 'Other administrator accounts exist: ' + sec.other_admins.map(esc).join(', ') + '. They cannot sign in here, but delete them in WordPress.' : 'You are the only administrator.')
    + row(true, 'Your password', `It cannot be reset by email, so nobody can change it from an inbox. Your sign-in codes go to ${esc(sec.my_email)}.`)
    + `<div class="row"><div><p><b>Activity log by email</b></p><p class="small">The list at the bottom of this page, sent to ${esc(sec.my_email)} around 7 in the morning. Nothing is sent when nothing happened.</p><div class="code"><select id="dgst" aria-label="How often">${opts([['daily','Every morning'],['weekly','Every Monday'],['off','Never']], sec.digest)}</select><button data-do="digest">Save</button><button data-do="digestnow">Email me the last 7 days now</button></div></div></div>`
    + `<div class="row"><div><p><b>Updates</b></p><p class="small">You have version ${esc(sec.version)}. ${sec.newer ? `<b>Version ${esc(sec.newer)} is ready.</b>` : ''} ${sec.repo ? `Updates come from ${esc(sec.repo)}. Nothing installs until you click Update.` : 'Paste your GitHub repository link to get updates inside WordPress.'}</p><div class="code"><input id="repo" class="wide" value="${esc(sec.repo && 'https://github.com/' + sec.repo)}" placeholder="https://github.com/name/repository" aria-label="GitHub repository"><button data-do="repo">Save</button></div>${sec.repo ? `<p><a href="${esc(sec.updates)}">Check for updates</a></p>` : ''}</div></div>`
    + '<div class="row"><div><p><b>Your records are kept apart from the plugin</b></p><p class="small">Updating or reinstalling the plugin never removes them. Download a copy whenever you like, and keep it private.</p><button data-do="backup">Download a backup</button></div></div>'
    + `<div class="row"><div><p><b>Google Drive</b></p><p class="small">Paste the link to your main S2S folder. It shows at the top for the whole team. Google still decides who can open it.</p><div class="code"><input id="dlink" type="url" class="wide" value="${esc(D.drive)}" placeholder="https://drive.google.com/…" aria-label="Google Drive link"><button data-do="drive">Save</button></div></div></div>`
    + `<div class="row"><div><p><b>Website inquiries</b></p><p class="small">${sec.intake ? 'A key exists. Forms that use it can add inquiries here.' : 'Make a key so your website forms can add inquiries here by themselves.'}</p><p class="small pre" id="ikey"></p><button data-do="intake">${sec.intake ? 'Replace key' : 'Make key'}</button></div></div>`
    + (sec.can_import ? '<div class="row"><div><p><b>Import your client records</b></p><p class="small">Choose the records file. This works once, while the dashboard is empty.</p><input type="file" id="imp" accept=".json,application/json" aria-label="Records file"></div></div>' : ''), '');
  put('audit', sec.audit.map(a => `<div class="row"><p>${esc(a.what)}</p><span class="mut small">${esc(a.who)}, ${when(a.at)}</span></div>`).join(''), 'Nothing yet.');
}

/* ---- dialogs ---- */
const F = {
  client:[['name','Client name','text',1],['stage','Stage',STAGES.map(s => s[0])],['lead_id','Lead at S2S','lead'],['industry','Industry','text'],['services','Services','text'],['contact','Contact person','text'],['email','Contact email','text'],['link','Google Drive folder link','url',1],['notes','Notes','area',1]],
  log:[['client_id','Client','client',1],['kind','What is it?',[['reply','Client reply'],['update','Team update']]],['channel','How it came in',CH],['day','Date','date'],['body','What was said or done','area',1],['needs_reply','This needs an answer from us','check',1]],
  task:[['title','What needs doing','text',1],['client_id','Client','client'],['owner_id','Assign to','owner'],['due','Due date','date'],['status','Status',TS],['area','Type of work',AREAS],['link','Google Drive or other link','url',1],['details','Details','area',1]],
  inquiry:[['name','Who is it from?','text'],['source','Where it came from',SRC],['email','Email','text'],['phone','Phone','text'],['owner_id','Assign to','anyone',1],['body','What they asked','area',1]],
  team:[], main:[],
  person:[['name','Name','text'],['email','Work email','email'],['role','Role',[['staff','Staff: assigned clients only'],['manager','Admin: every client, and assigning people'],['accounts','Account admin: also salaries, accounts and time']],1]] };
const COL = { client:'clients', log:'log', task:'tasks', person:'people', inquiry:'inquiries' };
function show(d) {
  if (d.type === 'money') { dlg = d; return showMoney(d); }
  if (d.type === 'invoice') { dlg = d; return showInvoice(d); }
  if (d.type === 'pay') { dlg = d; return showPay(d); }
  if (d.type === 'plan') { dlg = d; return showPlan(d); }
  if (d.type === 'file') { dlg = d; return showFile(d); }
  if (d.type === 'sign') { dlg = d; return showSign(d); }
  if (d.type === 'me') { dlg = d; return showMe(); }
  if (d.type === 'bd') { dlg = d; return showBd(d); }
  const old = d.id ? (['view','team'].includes(d.type) ? D.clients : D[COL[d.type]]).find(x => x.id === d.id) : null;
  if (d.id && !old) { if (dlg) shut(); return; }
  dlg = d;
  if (d.type === 'view') {
    $('dt').textContent = old.name;
    const L = D.log.filter(l => l.client_id === d.id), C = D.comments.filter(c => c.client_id === d.id), T = [...openTasks(), ...D.tasks.filter(t => t.status === 'Done')].filter(t => t.client_id === d.id);
    const fact = (k, v) => v ? `<dt>${k}</dt><dd class="pre">${esc(v)}</dd>` : '', names = D.people.filter(p => p.id !== D.me.id && sees(p, d.id));
    $('body').innerHTML = pill(old.stage) + `<dl class="facts">${fact('Lead', old.lead_id && who(old.lead_id)) + fact('Services', old.services) + fact('Industry', old.industry) + fact('Contact', old.contact) + fact('Email', old.email) + fact('Notes', old.notes) + fact('Team', old.people.map(who).join(', ') || 'No one assigned yet') + (old.link ? `<dt>Files</dt><dd>${link(old.link)}</dd>` : '')}</dl><div class="foot"><button class="go" data-open="log" data-c="${d.id}">Log a reply or update</button><button data-open="task" data-c="${d.id}">Add task</button>${boss() ? `<button data-open="team" data-id="${d.id}">Assign people</button>` : ''}<button data-open="client" data-id="${d.id}">Edit client</button></div>`
      + `<div class="hd sec"><h3>Files</h3><button class="sm" data-open="file" data-c="${d.id}">Add file</button></div><div class="list">${D.files.filter(f => f.client_id === d.id).map(f => fileRow(f, false)).join('') || '<p class="empty">No files yet. Add the contract or any signed document.</p>'}</div>`
      + `<h3>Comments</h3><div class="cm"><textarea id="cbody" aria-label="Comment" placeholder="Write a comment. Type @ and a name to email someone."></textarea>${names.length ? `<div class="chips">${names.map(p => `<button data-at="${esc(p.name)}">@${esc(p.name)}</button>`).join('')}</div>` : ''}<p class="${d.ok ? 'ok' : 'bad'}" id="err" role="alert">${esc(d.msg)}</p><button data-do="comment" data-id="${d.id}">Post comment</button></div><div class="list">${C.map(c => `<div class="row"><div><span class="mut small">${av(c.user_id, 'sm')}<b>${esc(who(c.user_id))}</b>, ${when(c.created_at)}</span><p class="pre">${esc(c.body)}</p></div><div class="act">${boss() || c.user_id === D.me.id ? `<button class="txt small" data-do="delc" data-id="${c.id}">Delete</button>` : ''}</div></div>`).join('') || '<p class="empty">No comments yet.</p>'}</div>`
      + `<h3>Tasks</h3><div class="list">${T.map(t => taskRow(t, false)).join('') || '<p class="empty">No tasks yet.</p>'}</div><h3>History</h3><div class="list">${L.map(l => logRow(l, false)).join('') || '<p class="empty">Nothing logged yet.</p>'}</div><h3>Who it was assigned to, and when</h3><div class="list" id="asg"><p class="empty">Loading…</p></div>`;
    api('history').then(h => { if (dlg === d && $('asg')) { $('asg').innerHTML = h.filter(x => x.kind === 'clients' && x.ref_id === d.id && x.action === 'Assigned').map(x => `<div class="row"><div><p><b>${esc(x.details)}</b></p><p class="small mut">${when(x.created_at)}, by ${esc(x.who)}</p></div></div>`).join('') || '<p class="empty">No changes recorded yet.</p>'; } }).catch(() => { if (dlg === d && $('asg')) $('asg').innerHTML = '<p class="empty">Could not load this. Close and open the client again.</p>'; });
  } else if (d.type === 'main') {
    $('dt').textContent = 'Choose main clients';
    $('body').innerHTML = `<p>Tick your main clients. Everyone you leave unticked moves to Prospects. Their notes, tasks and history stay with them.</p><fieldset class="pick" id="pick"><legend>Main clients</legend>${D.clients.filter(c => c.stage !== 'Past').sort((a, b) => a.name.localeCompare(b.name)).map(c => `<label><input type="checkbox" value="${c.id}"${c.stage === 'Active' ? ' checked' : ''}>${esc(c.name)}</label>`).join('')}</fieldset><p class="small mut">Past clients stay where they are.</p><p class="bad" id="err" role="alert"></p><div class="foot"><button class="go" id="save">Save</button></div>`;
  } else if (d.type === 'team') {
    $('dt').textContent = 'Assign people to ' + old.name;
    $('body').innerHTML = `<form class="f"><label class="full">Lead<select id="f-lead">${opts(pOpts(() => true, true), old.lead_id, 'Not set')}</select></label><fieldset class="pick" id="pick"><legend>Working on this client</legend>${D.people.filter(p => !p.off).map(p => `<label><input type="checkbox" value="${p.id}"${old.people.includes(p.id) ? ' checked' : ''}>${esc(p.name)}</label>`).join('')}</fieldset></form><p class="small mut">Anyone you add gets an email. Staff you untick can no longer see this client.</p><p class="bad" id="err" role="alert"></p><div class="foot"><button class="go" id="save">Save</button></div>`;
  } else {
    const v = { ...{ client:{ stage:'Prospect' }, log:{ client_id:d.c, kind:'reply', channel:'Email', day:iso() }, task:{ client_id:d.c, status:'To do' }, person:{ role:'staff' }, inquiry:{ source:'Website' } }[d.type], ...(d.pre || {}), ...(old || {}) };
    if (d.type === 'task' && !old) v.area = d.area || (d.c ? 'Client work' : 'Other');
    $('dt').textContent = d.type === 'person' ? (old ? 'Change access for ' + old.name : 'Add staff') : (old ? 'Edit ' : d.type === 'log' ? 'Log a ' : 'Add ') + { client:'client', log: old ? 'entry' : 'reply or update', task:'task', inquiry:'inquiry' }[d.type];
    const fields = F[d.type].filter(f => !(d.type === 'client' && f[0] === 'lead_id' && !boss()) && !(d.type === 'person' && old && f[0] === 'name'));
    $('body').innerHTML = '<form class="f" novalidate>' + fields.map(([k, l, t, full]) => {
      const id = 'f-' + k, x = v[k] ?? '';
      if (t === 'check') return `<label class="ck full"><input type="checkbox" id="${id}"${x ? ' checked' : ''}>${l}</label>`;
      const c = t === 'area' ? `<textarea id="${id}">${esc(x)}</textarea>` : Array.isArray(t) ? `<select id="${id}">${opts(t, x)}</select>`
        : t === 'lead' ? `<select id="${id}">${opts(pOpts(), x, 'Not set')}</select>`
        : t === 'anyone' ? `<select id="${id}">${opts(pOpts(() => true, true), x, 'No one assigned yet')}</select>`
        : t === 'owner' ? `<select id="${id}">${opts(pOpts(p => boss() || p.id === x || sees(p, v.client_id), true), x, 'No one assigned yet')}</select>`
        : t === 'client' ? `<select id="${id}"${d.type === 'log' && old ? ' disabled' : ''}>${opts(D.clients.map(c => [c.id, c.name]), x, d.type === 'task' ? 'S2S internal' : 'Choose a client')}</select>` : `<input id="${id}" type="${t}" value="${esc(x)}"${t === 'email' ? ' autocomplete="off"' : ''}>`;
      return `<label${full ? ' class="full"' : ''}>${l}${c}</label>`;
    }).join('') + (d.type === 'person' ? `<fieldset class="pick" id="pick"><legend>Clients they can see</legend>${D.clients.map(c => `<label><input type="checkbox" value="${c.id}"${old?.clients.includes(c.id) ? ' checked' : ''}>${esc(c.name)}</label>`).join('') || 'No clients yet.'}</fieldset><label class="ck full" id="w-bd"><input type="checkbox" id="p-bd"${old?.bd ? ' checked' : ''}>Can see Business development: RFPs, leads and BD tasks</label>` : '')
      + `</form><p class="bad" id="err" role="alert"></p><div class="foot"><button class="go" id="save">${d.type === 'person' && !old ? 'Add and send invitation' : 'Save'}</button>${old && d.type !== 'person' && (d.type === 'client' ? isOwner() : d.type === 'inquiry' ? boss() : boss() || old.user_id === D.me.id) ? '<button class="txt bad" id="del">Delete</button>' : ''}</div>`;
    const role = () => { if ($('pick')) $('pick').hidden = $('f-role').value !== 'staff'; if ($('w-bd')) $('w-bd').hidden = $('f-role').value !== 'staff'; }; role(); $('f-role')?.addEventListener('change', role);
    if (d.type === 'task') $('f-client_id').addEventListener('change', e => { const c = +e.target.value, was = $('f-owner_id').value; $('f-owner_id').innerHTML = opts(pOpts(p => boss() || sees(p, c), true), was, 'No one assigned yet'); });
  }
  if (!$('dlg').open) $('dlg').showModal();
  faces();
}
function shut() { dlg = null; if ($('dlg').open) $('dlg').close(); if (/^#client-/.test(location.hash)) history.replaceState(null, '', '#' + S.view); draw(); }
$('dlg').addEventListener('close', () => { if (dlg) shut(); });
const oops = e => { if ($('err')) { $('err').textContent = e.message; $('err').className = 'bad'; } else say(e.message); };

async function save(b) {
  if (dlg.type === 'money') return saveMoney(b);
  if (dlg.type === 'invoice') return saveInvoice(b);
  if (dlg.type === 'pay') return savePay(b);
  if (dlg.type === 'plan') return savePlan(b);
  if (dlg.type === 'file') return saveFile(b);
  if (dlg.type === 'sign') return sendSign(b);
  if (dlg.type === 'bd') return saveBd(b);
  const d = dlg, v = {}, old = d.id && d.type !== 'team' ? D[COL[d.type]].find(x => x.id === d.id) : null;
  F[d.type].forEach(([k, , t]) => { const n = $('f-' + k); if (!n || n.disabled) return; const x = t === 'check' ? (n.checked ? 1 : 0) : /_id$/.test(k) ? +n.value : n.value.trim(); if (!old || x !== old[k]) v[k] = x; });
  if (d.type === 'team') { v.lead_id = +$('f-lead').value; v.people = [...$('pick').querySelectorAll('input:checked')].map(n => +n.value); }
  if (d.type === 'main') v.ids = [...$('pick').querySelectorAll('input:checked')].map(n => +n.value);
  if (d.type === 'person' && v.role !== 'manager' && v.role !== 'accounts' && $('f-role').value === 'staff') v.bd = $('p-bd').checked ? 1 : 0;
  if (d.type === 'person') v.clients = [...$('pick').querySelectorAll('input:checked')].map(n => +n.value);
  const label = b.textContent; b.disabled = true; b.textContent = 'Saving…'; $('err').textContent = '';
  try {
    const r = Object.keys(v).length ? await api(d.type === 'main' ? 'main-clients' : d.type === 'team' ? 'clients/' + d.id + '/team' : COL[d.type] + (d.id ? '/' + d.id : ''), 'POST', v) : {};
    if (d.from) await api('inquiries/' + d.from, 'POST', { cleared:1 });
    if (d.bd) { await api('bd/' + d.bd.id, 'POST', { status:d.bd.kind === 'lead' ? 'Now a prospect' : 'Won' }); await loadBd(); }
    await load().catch(() => {});
    if (dlg !== d) return;
    if (d.back && client(d.back)) show({ type:'view', id:d.back }); else shut();
    if (r.told) say(r.told); if (r.again !== undefined) say(r.again ? 'Saved. A new login link is on its way to that address.' : 'Saved, but the login email did not send. Select Resend invitation.'); if (d.type === 'person' && !d.id) say(r.invited ? 'Added. Their invitation is on its way.' : 'Added, but the invitation email did not send. Fix email sending, then select Resend invitation.');
  } catch (e) { oops(e); b.disabled = false; b.textContent = label; }
}
const sure = (b, t) => b.dataset.sure ? true : (b.dataset.sure = 1, b.textContent = t, false);
const acts = {
  callme: async () => { await api('me', 'POST', { call:$('f-call').value.trim(), ...($('f-name') ? { name:$('f-name').value.trim() } : {}) }); shut(); },
  noface: () => api('me/photo/face', 'POST', { data:'' }),
  nocover: () => api('me/photo/cover', 'POST', { data:'' }),
  answered: id => api('log/' + id, 'POST', { answered:1 }),
  clearq: id => api('inquiries/' + id, 'POST', { cleared:1 }),
  unclearq: id => api('inquiries/' + id, 'POST', { cleared:0 }),
  cleardone: async () => { const r = await api('clear-done', 'POST'); say(r.cleared ? pl(r.cleared, 'finished task') + ' cleared.' : 'No finished tasks to clear.'); },
  repo: async () => { const r = await api('repo', 'POST', { repo:$('repo').value.trim() }); say(r.latest ? 'Connected. The latest version there is ' + r.latest + '.' : 'Saved.'); },
  backup: async () => { const r = await api('backup'), a = document.createElement('a'); a.href = URL.createObjectURL(new Blob([JSON.stringify(r, null, 1)], { type:'application/json' })); a.download = 'S2S dashboard backup ' + iso() + '.json'; document.body.append(a); a.click(); a.remove(); setTimeout(() => URL.revokeObjectURL(a.href), 5000); say('Backup saved to your downloads.'); },
  digest: async () => { const v = $('dgst').value; await api('digest', 'POST', { how:v }); $('dgst').blur(); say(v === 'off' ? 'Saved. The activity log will not be emailed.' : 'Saved.'); },
  digestnow: async () => { const r = await api('digest', 'POST', { now:1 }); say(r.sent ? 'Sent to ' + sec.my_email + '.' : 'Nothing happened in the last 7 days, so nothing was sent.'); },
  drive: async () => { await api('drive', 'POST', { link:$('dlink').value.trim() }); say('Google Drive link saved.'); },
  intake: async (id, b) => { if (sec.intake && !sure(b, 'Tap again to replace the old key')) return false; const r = await api('intake-key', 'POST'); $('ikey').textContent = 'Address: ' + r.url + '\nHeader: X-S2S-Key\nKey: ' + r.key + '\nCopy it now. It is not shown again.'; return false; },
  move: (id, b) => api('tasks/' + id, 'POST', { status:b.dataset.to }),
  win: async id => { const c = client(id); await api('clients/' + id, 'POST', { stage:'Active' }); say(c.name + ' is now a main client. Open it to assign people.'); },
  done: id => api('tasks/' + id, 'POST', { status:'Done' }),
  reopen: id => api('tasks/' + id, 'POST', { status:'To do' }),
  reset: async (id, b) => { if (!sure(b, 'Tap again to email them')) return false; await api('people/' + id + '/reset', 'POST'); say('Sent. They will get a link to choose a new password.'); },
  invite: async id => { await api('people/' + id + '/invite', 'POST'); say('Invitation sent.'); },
  off: (id, b) => sure(b, 'Tap again to switch off') && api('people/' + id, 'POST', { off:1 }),
  on: id => api('people/' + id, 'POST', { off:0 }),
  delc: (id, b) => sure(b, 'Tap again to delete') && api('comments/' + id, 'DELETE'),
  comment: async id => {
    const r = await api('comments', 'POST', { client_id:id, body:$('cbody').value }); $('cbody').value = '';
    const m = [r.emailed.length && 'Emailed ' + r.emailed.join(', ') + '.', r.failed.length && 'The email to ' + r.failed.join(', ') + ' did not send.', r.blocked.length && r.blocked.join(', ') + ' cannot see this client, so no email went to them.'].filter(Boolean).join(' ');
if (dlg?.type === 'view') { dlg.msg = m; dlg.ok = !r.failed.length && !r.blocked.length; }
  },
  sendcode: async () => { await api('two-step/send', 'POST'); say('Code sent. Check your email, enter it below and select Turn on.'); },
  confirm: async () => { await api('two-step/confirm', 'POST', { code:$('code').value }); $('code').value = ''; say('Two-step sign-in is on. You will need a code next time you sign in.'); },
};
/* ---- client files and signing ---- */
const size = n => n > 1048576 ? (n / 1048576).toFixed(1) + ' MB' : Math.max(1, Math.round(n / 1024)) + ' KB';
const SG = { Sent:s => `<span class="pill hold">Waiting for ${esc(s.name)}</span>`, Opened:s => `<span class="pill prospect">${esc(s.name)} has opened it</span>`, Signed:s => `<span class="pill active">Signed by ${esc(s.name)}, ${when(s.signed_at)}</span>`, Expired:s => `<span class="pill confirm">Link for ${esc(s.name)} expired</span>` };
const fileRow = (f, c = true) => { const s = f.sign, open = s && ['Sent','Opened'].includes(s.status); return `<div class="row"><div><p><b>${esc(f.name)}</b> <span class="pill">${esc(f.label)}</span>${f.private ? ` <span class="pill">${f.client_id ? 'Admins only' : 'Owner and account admins only'}</span>` : ''}</p>${c ? (f.client_id ? cbtn(f.client_id) : '<b>Staff contract</b>') + ' ' : ''}<span class="small mut">${size(f.bytes)}, added by ${esc(who(f.user_id))}, ${when(f.created_at)}</span>${s ? `<p class="sgn">${SG[s.status](s)}</p>` : ''}</div><div class="act">${s?.status === 'Signed' ? `<button data-do="signedcopy" data-id="${f.id}" data-s="${s.id}">Signed copy</button>` : `<button data-do="getfile" data-id="${f.id}">Download</button>`}${boss() && /\.pdf$/.test(f.name) && s?.status !== 'Signed' ? `<button data-open="sign" data-id="${f.id}">${s ? 'Send again' : 'Get it signed'}</button>` : ''}${open && boss() ? `<button class="txt small" data-do="cancelsign" data-id="${s.id}">Cancel</button>` : ''}${s?.status === 'Signed' ? (isOwner() ? `<button class="txt small" data-do="delfile" data-id="${f.id}">Delete</button>` : '') : boss() || f.user_id === D.me.id ? `<button class="txt small" data-do="delfile" data-id="${f.id}">Delete</button>` : ''}</div></div>`; };
function showFile(d) {
  $('dt').textContent = +d.c === -1 ? 'Send a staff contract' : 'Add file';
  $('body').innerHTML = `<form class="f" novalidate><label class="full">Who is it for?<select id="n-client">${opts([...(cash() ? [[-1, 'Our team (staff contract)']] : []), ...D.clients.map(c => [c.id, c.name])], d.c, 'Choose a client')}</select></label><label class="full">File<input id="n-file" type="file" accept=".pdf,.docx,.xlsx,.pptx,.jpg,.jpeg,.png"><span class="small mut">PDF, Word, Excel, PowerPoint, JPG or PNG, up to ${Math.floor(cfg.max / 1048576)} MB. To have it signed here, use a PDF.</span></label><label>What is it?<select id="n-label">${opts(['Contract','Proposal','Invoice','Brand file','Report','Other'], 'Contract')}</select></label>${boss() ? '<label class="ck" id="n-pw"><input id="n-private" type="checkbox" checked>Only admins can see it</label>' : ''}<p class="full small mut" id="n-team" hidden>Only the owner and account admins can see staff contracts. Next, you choose who signs.</p></form><p class="bad" id="err" role="alert"></p><div class="foot"><button class="go" id="save">Add file</button></div>`;
  const team = () => { const t = +$('n-client').value === -1; $('n-team').hidden = !t; if ($('n-pw')) $('n-pw').hidden = t; $('save').textContent = t ? 'Add and choose who signs' : 'Add file'; }; $('n-client').addEventListener('change', team); team();
  if (!$('dlg').open) $('dlg').showModal();
}
async function saveFile(b) {
  const d = dlg, f = $('n-file').files[0], c = +$('n-client').value; $('err').textContent = '';
  if (!c) return oops(Error('Choose a client first.')); if (!f) return oops(Error('Choose a file first.')); if (f.size > cfg.max) return oops(Error(`That file is over ${Math.floor(cfg.max / 1048576)} MB. Put it in Google Drive and add the link to the client.`));
  b.disabled = true; b.textContent = 'Adding…';
  try { const r = await api('files', 'POST', { client_id:c, team:c === -1 ? 1 : 0, name:f.name, label:$('n-label').value, private:$('n-private')?.checked ? 1 : 0, data:await rawFile(f) }); await load(); if (c === -1 && /\.pdf$/i.test(D.files.find(x => x.id === r.id)?.name)) return show({ type:'sign', id:r.id }); if (d.back && client(d.back)) show({ type:'view', id:d.back }); else shut(); say('File added.'); }
  catch (e) { oops(e); b.disabled = false; b.textContent = 'Add file'; }
}
function showSign(d) {
  const f = D.files.find(x => x.id === d.id), c = f && client(f.client_id); if (!f) return shut();
  const mates = f.client_id ? [] : D.people.filter(p => !p.off && p.id !== D.me.id && p.email);
  $('dt').textContent = 'Get it signed';
  $('body').innerHTML = `<p><b>${esc(f.name)}</b></p><p class="small mut">They get a private link by email, read it on any device and sign. No account needed. You both get a copy.</p><form class="f gap2" novalidate>${mates.length ? `<label class="full">Member of staff<select id="g-mate">${opts(mates.map(p => [p.id, p.name]), '', 'Choose, or type someone new below')}</select></label>` : ''}<label>${mates.length ? 'Their full name' : 'Who is signing?'}<input id="g-name" type="text" value="${esc(f.sign?.name || c?.contact || '')}"></label><label>Their email<input id="g-email" type="email" autocomplete="off" value="${esc(f.sign?.email || c?.email || '')}"></label><label class="full">Message, if you want one<textarea id="g-message" placeholder="${f.client_id ? 'Hi, here is our agreement to read and sign.' : 'Hi, here is your new contract to read and sign.'}"></textarea></label><label class="ck full"><input id="g-us" type="checkbox" checked>Sign for S2S now too</label><label class="full" id="g-w">Name to sign with for S2S<input id="g-ours" type="text" value="${esc(D.me.name.includes('@') ? '' : D.me.name)}"></label></form><p class="small mut">Good for everyday agreements such as service contracts, staff contracts and proposals. Not for wills, powers of attorney, land transfers or personal guarantees.</p><p class="bad" id="err" role="alert"></p><div class="foot"><button class="go" id="save">Email the link</button></div>`;
  $('g-mate')?.addEventListener('change', e => { const p = D.people.find(x => x.id === +e.target.value); if (p) { $('g-name').value = p.name; $('g-email').value = p.email; } });
  $('g-us').addEventListener('change', e => { $('g-w').hidden = !e.target.checked; });
  if (!$('dlg').open) $('dlg').showModal();
}
async function sendSign(b) {
  const d = dlg, us = $('g-us').checked, ours = $('g-ours').value.trim(); $('err').textContent = '';
  if (us && !ours) return oops(Error('Type the name to sign with for S2S.'));
  b.disabled = true; b.textContent = 'Sending…';
  try {
    const r = await api('files/' + d.id + '/sign', 'POST', { name:$('g-name').value, email:$('g-email').value, message:$('g-message').value, ours:us ? ours : '' }), to = $('g-email').value.trim(); await load(); if (dlg !== d) return;
    $('dt').textContent = r.sent ? 'Sent' : 'Link ready'; $('body').innerHTML = `<p>${r.sent ? 'The link is on its way to <b>' + esc(to) + '</b>.' : '<span class="bad">The email did not send.</span> Copy the link and send it yourself.'}</p><label class="nm">You can also send them this link yourself<input id="g-link" readonly value="${esc(r.link)}"></label><p class="small mut">Only send it to the person signing. Anyone with the link can sign. It works for 30 days and is not shown again.</p><div class="foot"><button class="go" id="g-copy">Copy link</button></div>`;
    $('g-copy').onclick = async () => { $('g-link').select(); try { await navigator.clipboard.writeText(r.link); } catch { document.execCommand('copy'); } $('g-copy').textContent = 'Copied'; };
  } catch (e) { oops(e); b.disabled = false; b.textContent = 'Email the link'; }
}
const lib = () => window.PDFLib ? Promise.resolve() : new Promise((ok, no) => { const s = document.createElement('script'); s.src = cfg.assets + 'pdf-lib.min.js?v=' + cfg.v; s.onload = ok; s.onerror = () => no(Error('The signed copy could not be put together. Try again.')); document.head.append(s); });

/* ---- accounts: owner and admins ---- */
let K = null;
let FX = null;
const Bk = { tab:'overview', year:0, q:'', cat:'', show:'CAD' }, KN = { expense:'Expense', income:'Income', pay:'Salary or contractor' };
const NOTX = { expense:['Payroll deductions sent to the CRA','Income tax or GST paid to the CRA'], income:['Owner put money in (not income)'] };
const cents = v => Math.round(Number(String(v || 0).replace(/[, $]/g, '')) * 100) || 0;
const money = (c, cur = 'CAD') => (c < 0 ? '-' : '') + '$' + (Math.abs(c) / 100).toLocaleString('en-CA', { minimumFractionDigits:2, maximumFractionDigits:2 }) + (cur === 'CAD' ? '' : ' ' + cur);
const foreign = (c, cur) => cur === 'CAD' ? money(c) : (c / 100).toLocaleString('en-CA', { minimumFractionDigits:2, maximumFractionDigits:2 }) + ' ' + cur;
const curName = c => { try { return new Intl.DisplayNames('en-CA', { type:'currency' }).of(c); } catch (e) { return c; } };
const curOpts = L => L.map(c => [c, c + ', ' + curName(c)]);
const pair = (x, c) => !x[1] ? '<span class="mut">0</span>' : c === 'CAD' ? `<b>${money(x[0])}</b>${Bk.show === 'CAD' ? '' : `<span class="small mut">${M(x[1])}</span>`}` : `<b>${foreign(x[0], c).replace(' ' + c, '')}</b>${Bk.show === c ? '' : `<span class="small mut">${M(x[1])}${Bk.show === 'CAD' ? ' CAD' : ''}</span>`}`;
/** What came in and went out in each currency. The Canadian figures add up to the boxes at the top of the Overview. */
function byCurrency(T) {
  const o = {}, at = c => o[c] ||= { in:[0, 0], out:[0, 0] }, raw = (r, f) => f({ ...r, rate:1 });
  T.inc.forEach(r => { if (!NOTX.income.includes(r.category)) { const x = at(r.currency).in; x[0] += raw(r, y => counts(y, T.gst)); x[1] += counts(r, T.gst); } });
  T.real.forEach(r => { const x = at(r.currency).out; x[0] += r.amount; x[1] += cad(r); });
  T.pay.filter(isPay).forEach(r => { const x = at(r.currency).out; x[0] += raw(r, y => counts(y, T.gst)); x[1] += counts(r, T.gst); });
  const all = Object.entries(o).sort((a, b) => b[1].in[1] - a[1].in[1] || b[1].out[1] - a[1].out[1]), sum = k => all.reduce((n, x) => n + x[1][k][1], 0);
  return { all, in:sum('in'), out:sum('out') };
}
function curCard(T) {
  const C = byCurrency(T);
  return `<div class="card"><h2>Money by currency</h2><p class="small mut">What came in and went out in each currency, and what it is worth in ${Bk.show === 'CAD' ? 'Canadian dollars. Each payment uses the rate from its own day' : Bk.show}.</p>${C.all.length ? `<table class="cur"><thead><tr><th scope="col">Currency</th><th scope="col">Earned</th><th scope="col">Spent</th></tr></thead><tbody>${C.all.map(([c, x]) => `<tr><th scope="row">${c}<span class="small mut">${esc(curName(c))}${x.in[1] > 0 && C.in ? `<br>${Math.round(x.in[1] / C.in * 100) || 'Under 1'}% of earnings` : ''}</span></th><td>${pair(x.in, c)}</td><td>${pair(x.out, c)}</td></tr>`).join('')}</tbody><tfoot><tr><th scope="row">All in ${Bk.show}</th><td><b>${M(C.in)}</b></td><td><b>${M(C.out)}</b></td></tr></tfoot></table><p class="small mut">Spent includes salaries and contractors.</p>` : '<p class="empty">Add income in any currency to see it here.</p>'}</div>`;
}
/* The overview can show the same money in another currency. Records and taxes always stay in Canadian dollars. */
let M = c => money(c);
function inMoney() {
  const c = Bk.show, f = c !== 'CAD' && FX?.[c]; if (!f) { Bk.show = 'CAD'; M = x => money(x); return K.rows; }
  M = x => foreign(x, c); return K.rows.map(r => ({ ...r, rate:r.currency === c ? 1 : r.rate / f.rate }));
}
const showBox = () => { const f = Bk.show !== 'CAD' && FX?.[Bk.show]; return `<div class="hd shw"><p class="small mut">${f ? `The same money, shown in ${Bk.show} at ${nice(day(f.day))} rates. Records and taxes stay in Canadian dollars.` : 'Everything earned and spent, turned into Canadian dollars.'}</p><label>Show in<select id="bshow">${opts(curOpts(K.lists.cur), Bk.show)}</select></label></div>`; };
const cad = (r, k = 'amount') => Math.round(r[k] * r.rate);
const isPay = r => r.kind === 'pay' && r.category !== 'Dividend to owner', meal = r => r.category === 'Meals and entertainment', gear = r => r.category === 'Equipment and computers';
/** What an entry counts for before tax. An estimate: the accountant has the last word. */
function counts(r, gst) {
  const g = gst ? cad(r, 'gst') : 0;
  if (r.kind === 'income') return NOTX.income.includes(r.category) ? 0 : cad(r) - g;
  if (r.kind === 'pay') return isPay(r) ? cad(r) + cad(r, 'ecpp') - g : 0;
  return NOTX.expense.includes(r.category) || gear(r) ? 0 : Math.round((cad(r) - g) * r.use_pct / 100 * (meal(r) ? .5 : 1));
}
function totals(rows = K.rows) {
  const gst = K.set.gst === 'yes', y = rows.filter(r => r.day >= K.from && r.day <= K.to), of = k => y.filter(r => r.kind === k), add = (a, f) => a.reduce((n, r) => n + f(r), 0);
  const ex = of('expense'), inc = of('income'), pay = of('pay'), real = ex.filter(r => !NOTX.expense.includes(r.category));
  const o = { gst, y, ex, inc, pay, real };
  o.income = add(inc, r => counts(r, gst)); o.meals = add(ex.filter(meal), r => counts(r, gst)); o.full = add(ex, r => counts(r, gst)) - o.meals; o.people = add(pay, r => counts(r, gst));
  o.profit = o.income - o.full - o.meals - o.people; o.gear = add(ex.filter(gear), r => Math.round((cad(r) - (gst ? cad(r, 'gst') : 0)) * r.use_pct / 100)); o.spent = add(real, r => cad(r));
  o.gin = add(inc.filter(r => !NOTX.income.includes(r.category)), r => cad(r, 'gst')); o.gout = add(real, r => Math.round(cad(r, 'gst') * r.use_pct / 100 * (meal(r) ? .5 : 1))) + add(pay, r => cad(r, 'gst'));
  o.held = add(pay, r => ['cpp','ei','tax','ecpp'].reduce((n, k) => n + cad(r, k), 0)) - add(ex.filter(r => r.category === NOTX.expense[0]), r => cad(r));
  o.noRec = real.filter(r => !r.files.length); o.owe = y.filter(r => r.status === 'Not paid yet' && r.kind !== 'income'); o.due = inc.filter(r => r.status === 'Not paid yet'); o.back = y.filter(r => r.status === 'Pay someone back');
  return o;
}
async function loadBooks(y) {
  if (!D || !cash() || S.view !== 'accounts') return;
  if (y) Bk.year = y;
  try { K = await api('books' + (Bk.year ? '?year=' + Bk.year : '')); Bk.year = K.year; drawBooks(); } catch (e) { say(e.message); }
}
const bar = (l, v, top, extra = '', f = money) => `<div class="br"><span>${esc(l)}</span><b>${f(v)}</b><u><i data-w="${Math.max(1, Math.round(v / top * 100))}"></i></u>${extra}</div>`;
const moneyRow = r => `<div class="row"><div><p><b>${esc(r.party)}</b> <span class="pill">${esc(r.category)}</span>${r.status === 'Paid' ? '' : ` <span class="pill hold">${r.kind === 'income' && r.status === 'Not paid yet' ? 'Not received yet' : r.status}</span>`}</p><p class="small mut">${nice(day(r.day))}${r.kind === 'pay' ? ', ' + esc(r.worker) : ''}${r.client_id && client(r.client_id) && client(r.client_id).name !== r.party ? ', for ' + esc(client(r.client_id).name) : ''}${r.use_pct < 100 ? ', ' + r.use_pct + '% business' : ''}, added by ${esc(r.who)}</p>${r.notes ? `<p class="small pre">${esc(r.notes)}</p>` : ''}${r.files.map(f => `<button class="txt small" data-do="receipt" data-id="${f.id}">${esc(f.name)}</button> `).join('')}${r.kind === 'expense' && !r.files.length && !NOTX.expense.includes(r.category) ? '<p class="small bad">No receipt yet</p>' : ''}</div><div class="amt"><b>${money(cad(r))}</b>${r.currency === 'CAD' ? '' : `<span class="small mut">${foreign(r.amount, r.currency)}</span>`}${r.kind === 'pay' && r.cpp + r.ei + r.tax ? `<span class="small mut">${foreign(r.amount - r.cpp - r.ei - r.tax, r.currency)} to them</span>` : ''}<span><button class="txt small" data-book="${r.id}">Edit</button> <button class="txt small" data-again="${r.id}">Repeat</button></span></div></div>`;
const ends = (y, m, n) => { const d = new Date(y, m + n, 0); while (d.getDay() % 6 === 0) d.setDate(d.getDate() + 1); return nice(d); };
function taxList(T) {
  const e = day(K.to), y = e.getFullYear(), m = e.getMonth() + 1, cy = K.year, L = [
    ['bank','Save every bank and credit card statement','Check each line against this page so nothing is missed.'],
    ['invoices','Match every client invoice to a payment','Include clients who pay in US dollars, pounds or naira.'],
    ['home','Work out the home office share','Measure the work space against the whole home. Keep rent, power, heat and internet bills.'],
    ['mileage','Finish the mileage log','Date, place, reason and kilometres for each work trip.'],
    ['equipment','List computers, phones and cameras bought','These are claimed over several years, not all at once.'],
    ['payroll','Send payroll deductions to the CRA','For most small employers, by the 15th of the month after payday.'],
    ['t4',`Give T4 slips to employees for ${cy}`,'Due ' + ends(cy + 1, 1, 1) + '.'],
    ['t4a',`Give T4A slips to contractors in Canada for ${cy}`,'Due ' + ends(cy + 1, 1, 1) + '. See who needs one below.'],
    ['gst','File the GST/HST return',K.set.gst === 'no' ? 'Not needed while S2S is not registered.' : 'The due date is in your CRA business account.'],
    ['balance','Pay any corporate tax owing','Usually by ' + ends(y, m, 2) + '. Some small Canadian companies have until ' + ends(y, m, 3) + '. This comes before the return is due.'],
    ['t2','File the T2 corporate return','Due ' + ends(y, m, 6) + '.'],
    ['at1','Ask whether the Alberta return (AT1) is needed','Alberta collects its own corporate tax.'],
    ['accountant','Send everything to the accountant','Use the two downloads below. Leave time for questions.'],
    ['keep','Store the records safely','The CRA can ask for them for 6 years after the tax year ends.'] ];
  return L.map(([k, a, b]) => { const d = K.done[k]; return `<label class="tl"><input type="checkbox" data-tax="${k}"${d ? ' checked' : ''}><span><b>${a}</b><span class="small mut">${b}${d ? ` Done by ${esc(d.who)}, ${when(d.at)}.` : ''}</span></span></label>`; }).join('');
}
function drawBooks() {
  if (!K) return;
  const tab = Bk.tab, T = totals(tab === 'overview' ? inMoney() : K.rows), L = K.lists;
  put('btabs', [['overview','Overview'],['expense','Expenses'],['invoices','Invoices'],['income','Income'],['pay','Salaries'],['tax','Taxes']].map(([k, n]) => `<button data-tab="${k}"${tab === k ? ' aria-current="page"' : ''}>${n}</button>`).join(''));
  sel('byear', opts(K.years.map(y => [y, K.set.start === 1 ? y : 'Year ending ' + y]), K.year));
  const ask = K.set.gst ? '' : `<div class="card"><h3>Two quick settings first</h3><p class="small mut">They change how the totals are worked out.</p>${setForm()}</div>`;
  let h = '';
  if (tab === 'overview') {
    const cat = {}; T.real.forEach(r => cat[r.category] = (cat[r.category] || 0) + cad(r)); const cs = Object.entries(cat).sort((a, b) => b[1] - a[1]);
    const ms = [...Array(12)].map((_, i) => { const a = day(K.from), d = new Date(a.getFullYear(), a.getMonth() + i, 1), k = iso(d).slice(0, 7), f = (t, g) => T.y.filter(r => r.day.slice(0, 7) === k && g(r)).reduce((n, r) => n + t(r), 0); return [d, f(r => cad(r) - (T.gst ? cad(r, 'gst') : 0), r => r.kind === 'income' && !NOTX.income.includes(r.category)), f(r => cad(r) + cad(r, 'ecpp'), r => r.kind === 'pay' && isPay(r) || r.kind === 'expense' && !NOTX.expense.includes(r.category))]; }), top = Math.max(1, ...ms.flatMap(m => [m[1], m[2]]));
    const todo = [...owedInvoices(), T.noRec.length && `<div class="row"><p><b>${pl(T.noRec.length, 'expense has', 'expenses have')} no receipt.</b> Without one, the CRA can refuse the claim.</p><div class="act"><button data-tab="expense" data-need="1">Show them</button></div></div>`, T.back.length && `<div class="row"><p><b>${M(T.back.reduce((n, r) => n + cad(r), 0))} to pay back</b> to people who used their own money. The notes should say who.</p></div>`, T.owe.length && `<div class="row"><p><b>${M(T.owe.reduce((n, r) => n + cad(r), 0))} still to pay</b> across ${pl(T.owe.length, 'bill')}.</p></div>`, T.due.length && `<div class="row"><p><b>${M(T.due.reduce((n, r) => n + cad(r), 0))} still owed to S2S</b> across ${pl(T.due.length, 'payment')}.</p></div>`, T.held > 0 && `<div class="row"><p><b>${M(T.held)} in payroll deductions</b> not marked as sent to the CRA yet.</p></div>`].filter(Boolean).join('');
    h = showBox() + `<div class="tiles">${[['Income', T.income, T.gst ? 'Without GST or HST' : ''],['Expenses', T.spent, 'Everything spent'],['Salaries and contractors', T.people, 'With the employer share of CPP and EI'],['Profit before tax', T.profit, 'An estimate. See Taxes.']].map(x => `<div><span>${x[0]}</span><b>${M(x[1])}</b><small>${x[2]}</small></div>`).join('')}</div>${ask}${curCard(T)}<div class="two"><div><h2>Month by month</h2><p class="small mut key"><i></i> Money in <i class="o"></i> Money out</p><div class="mo">${ms.map(m => { const n = m[0].toLocaleDateString('en-CA', { month:'short' }); return `<div role="img" aria-label="${n}: in ${M(m[1])}, out ${M(m[2])}" title="${n}: in ${M(m[1])}, out ${M(m[2])}"><span><i data-h="${m[1] / top * 100}"></i><i class="o" data-h="${m[2] / top * 100}"></i></span>${n}</div>`; }).join('')}</div></div><div><h2>To sort out</h2><div class="list">${todo || '<p class="empty">Nothing to chase right now.</p>'}</div></div></div><div class="card"><h2>Where the money goes</h2>${cs.length ? cs.slice(0, 10).map(c => bar(c[0], c[1], cs[0][1], '', M)).join('') : '<p class="empty">Add your first expense to see this.</p>'}</div>`;
  } else if (tab === 'invoices') {
    h = drawInvoices();
  } else if (tab === 'tax') {
    const used = new Set(T.ex.map(r => r.category)), miss = [['Home office','a share of rent, power, heat and internet if you work from home'],['Phone and internet','the work share of your phone plan'],['Software and subscriptions','Canva, Mailchimp, Claude, hosting, scheduling tools'],['Bank and payment fees','monthly fees, PayPal, Stripe and currency fees'],['Training and courses','courses and certificates for the work you do'],['Accounting and legal','your accountant, incorporation and contract fees'],['Meals and entertainment','client meals. Usually half counts'],['Vehicle','client visits, with a mileage log'],['Office rent and mailbox','rent for a desk or a business mailbox'],['Insurance','business insurance'],['Memberships and licences','marketing associations, the annual corporate filing'],['Equipment and computers','laptops, phones, cameras']].filter(x => !used.has(x[0]));
    const ppl = {}; K.rows.filter(r => r.kind === 'pay' && r.day.slice(0, 4) === String(K.year)).forEach(r => { const k = r.party.trim().toLowerCase() + '|' + r.worker; const o = ppl[k] ||= { n:r.party, w:r.worker, t:0, d:0, v:0 }; if (r.category === 'Dividend to owner') o.v += cad(r); else { o.t += cad(r) - cad(r, 'gst'); o.d += cad(r, 'cpp') + cad(r, 'ei') + cad(r, 'tax'); } });
    const slip = p => [p.t && (p.w === 'Contractor outside Canada' ? 'None if all the work was done outside Canada' : p.w === 'Contractor in Canada' ? (p.t >= 50000 ? 'T4A' : 'None yet, under $500') : 'T4'), p.v && 'T5 for dividends'].filter(Boolean).join(', ');
    const ln = (a, b, c = '') => `<div class="ln${c}"><span>${a}</span><b>${b}</b></div>`;
    h = `<div class="two"><div><h2>Profit estimate for ${K.year}</h2><div class="list">${ln('Income' + (T.gst ? ', without GST or HST' : ''), money(T.income)) + ln('Expenses that count in full', money(-T.full)) + ln('Half of meals and entertainment', money(-T.meals)) + ln('Salaries, contractors and employer CPP and EI', money(-T.people)) + ln('Profit before tax', money(T.profit), ' sum')}</div>${T.gear ? `<p class="small mut">Not included: ${money(T.gear)} of equipment. It is claimed over several years, so your accountant works out this year's share.</p>` : ''}<p class="small mut">This is a guide, not a tax return. Your accountant confirms the final figures.</p></div><div><h2>GST and HST</h2><div class="list">${K.set.gst === 'yes' ? ln('Collected from clients', money(T.gin)) + ln('Paid on expenses, to claim back', money(-T.gout)) + ln(T.gin - T.gout < 0 ? 'The CRA owes S2S' : 'S2S owes the CRA', money(Math.abs(T.gin - T.gout)), ' sum') : K.set.gst === 'no' ? `<p>S2S is marked as not registered, so GST you pay stays part of each expense.</p>${T.income > 2500000 ? '<p class="bad">Income is near or over $30,000. Ask your accountant whether S2S has to register now.</p>' : '<p class="small mut">Registration is required once sales pass $30,000 over four quarters in a row, or in a single quarter.</p>'}` : '<p>Choose your GST setting below.</p>'}</div><h2 class="gap">Settings</h2>${setForm()}</div></div>
    <div class="card"><h2>Often missed</h2><p class="mut small">Nothing is recorded for these yet. Add any that S2S really paid for. Each one lowers the profit you are taxed on.</p><div class="list">${miss.map(x => `<div class="row"><p><b>${x[0]}</b> <span class="small mut">${x[1]}</span></p><div class="act"><button data-book="0" data-k="expense" data-c="${x[0]}">Add</button></div></div>`).join('') || '<p class="empty">You have something in every common category.</p>'}</div></div>
    <div class="card"><h2>Tax checklist for ${K.year}</h2><div class="list">${taxList(T)}</div></div>
    <div class="card"><h2>Paid to each person, January to December ${K.year}</h2><div class="list">${Object.values(ppl).map(p => `<div class="row"><div><p><b>${esc(p.n)}</b></p><p class="small mut">${esc(p.w)}${p.d ? ', ' + money(p.d) + ' in deductions' : ''}</p></div><div class="amt"><b>${money(p.t + p.v)}</b><span class="small mut">Slip: ${slip(p)}</span></div></div>`).join('') || '<p class="empty">No salaries recorded yet.</p>'}</div></div>
    <div class="card"><h2>For your accountant</h2><p class="mut small">The spreadsheet opens in Excel or Google Sheets and lists every entry for ${K.year}.</p><div class="foot"><button class="go" data-do="csv">Download the spreadsheet</button><button data-do="zip">Download all receipts</button></div></div>`;
  } else {
    const rows = { expense:T.ex, income:T.inc, pay:T.pay }[tab], q = Bk.q.toLowerCase(), f = rows.filter(r => (!Bk.cat || (Bk.cat === '!' ? T.noRec.includes(r) : r.category === Bk.cat)) && (!q || [r.party, r.category, r.notes, client(r.client_id)?.name].join(' ').toLowerCase().includes(q)));
    h = `<div class="card"><div class="hd"><h2>${{ expense:'Expenses', income:'Income', pay:'Salaries and contractors' }[tab]}</h2><button class="go" data-book="0" data-k="${tab}">${{ expense:'Add expense', income:'Add income', pay:'Add salary' }[tab]}</button></div>${tab === 'pay' ? '<p class="mut small">This records what was paid. It does not send money or work out deductions.</p>' : ''}<div class="bar"><input id="bq" type="search" placeholder="Search" aria-label="Search entries" value="${esc(Bk.q)}"><select id="bcat" aria-label="Type">${opts([...(tab === 'expense' ? [['!', 'No receipt yet']] : []), ...L[tab].map(x => [x, x])], Bk.cat, 'All types')}</select></div><div class="ln sum"><span>${pl(f.length, 'entry', 'entries')}</span><b>${money(f.reduce((n, r) => n + cad(r), 0))}</b></div><div class="list">${f.slice(0, 500).map(moneyRow).join('') || `<p class="empty">${rows.length ? 'Nothing matches that.' : { expense:'No expenses yet. Add one and attach its receipt.', income:'No income yet. Add each client payment as it arrives.', pay:'No salaries yet. Add each payment, then use Repeat next month.' }[tab]}</p>`}</div></div>`;
  }
  const foc = document.activeElement?.id === 'bq' ? $('bq').selectionStart : -1;
  put('bbody', h);
  $('bbody').querySelectorAll('[data-h]').forEach(n => n.style.setProperty('--h', n.dataset.h + '%')); $('bbody').querySelectorAll('[data-w]').forEach(n => n.style.setProperty('--w', n.dataset.w + '%'));
  if (foc >= 0 && $('bq')) { $('bq').focus(); $('bq').setSelectionRange(foc, foc); }
}
const setForm = () => `<div class="f"><label>Is S2S registered for GST?<select id="sgst">${opts([['yes','Yes'],['no','No']], K.set.gst, 'Choose')}</select></label><label>Tax year starts in<select id="sstart">${opts([...Array(12)].map((_, i) => [i + 1, new Date(2026, i, 1).toLocaleDateString('en-CA', { month:'long' })]), K.set.start)}</select></label></div><p class="small mut">Most companies start in January. Your last T2 return shows yours.</p><div class="foot"><button data-do="bset">Save settings</button></div>`;
/** Fills in the day's exchange rate and shows what the amount is in Canadian dollars. */
function rateBox(d, own, cur, amount) {
  let note = own ? 'Saved with this entry.' : '', turn = 0;
  const worth = () => { const r = Number($('m-rate').value), a = amount(), c = cur(); if (c !== 'CAD') $('m-fx').textContent = [r > 0 && a ? `${foreign(a, c)} = ${money(Math.round(a * r))} CAD.` : '', note].filter(Boolean).join(' '); };
  const look = async () => {
    const c = cur(), x = $('m-day').value, me = ++turn; if (c === 'CAD' || !x) return;
    own = false; $('m-rate').value = ''; note = 'Looking up the rate…'; worth();
    let r, e; try { r = await api('fx?cur=' + c + '&day=' + x); } catch (z) { e = z.message; }
    if (me !== turn || !$('m-rate') || dlg !== d) return;
    if (r) { $('m-rate').value = r.rate.toFixed(8).replace(/\.?0+$/, ''); note = `${r.by} rate for ${nice(day(r.day))}. Change it if your bank gave you a different one.`; } else note = e || 'No rate found. Type it yourself.';
    worth();
  };
  $('m-currency')?.addEventListener('change', look); $('m-day').addEventListener('change', () => { if (!own) look(); else if (cur() !== 'CAD') { note = 'Check this is still the right rate for the new date.'; worth(); } });
  $('m-rate').addEventListener('input', () => { turn++; own = true; note = 'Your own rate.'; worth(); }); $('m-rate').addEventListener('worth', worth);
  if (own) worth(); else look();
}

/* ---- invoices ---- */
const today = () => iso(), late = v => v.status === 'Unpaid' && v.due < today(), soon = v => v.status === 'Unpaid' && v.day > today();
/** Invoices go to paying clients only. Anyone else is made Active first, from the same box. */
const payers = (v, back = true) => { const a = D.clients.filter(c => c.stage === 'Active' || c.id === v), g = (l, x) => x.length ? `<optgroup label="${l}">${x.map(c => `<option value="${c.id}"${c.id === v ? ' selected' : ''}>${esc(c.name)}</option>`).join('')}</optgroup>` : ''; return `<option value="">Choose</option>${g('Paying clients', a)}${back ? '<option value="-2">A past or new client is paying\u2026</option>' : g('Past clients', D.clients.filter(c => c.stage === 'Past' && c.id !== v)) + `<option value="-1"${v === -1 ? ' selected' : ''}>Someone else</option>`}`; };
const backBox = '<label class="full" id="w-back" hidden>Who is it?<select id="i-back"></select><span class="small mut">Choosing them moves them to Active, so they show with your paying clients.</span></label>';
function wireBack() {
  const pick = $('i-client'); pick.addEventListener('change', () => { $('w-back').hidden = pick.value !== '-2'; if (pick.value === '-2') $('i-back').innerHTML = opts(D.clients.filter(c => c.stage !== 'Active').sort((a, b) => a.name.localeCompare(b.name)).map(c => [c.id, `${c.name} (${c.stage})`]), '', 'Choose'); });
  $('i-back').addEventListener('change', async e => { const id = +e.target.value, d = dlg; if (!id) return; try { await api('clients/' + id, 'POST', { stage:'Active' }); const s = await api('state'); if (dlg !== d) return; D = s; pick.innerHTML = payers(id); $('w-back').hidden = true; pick.dispatchEvent(new Event('change')); } catch (x) { oops(x); } });
}
const tally = a => { const o = {}; a.forEach(v => o[v.currency] = (o[v.currency] || 0) + v.total); return Object.entries(o).map(([c, n]) => c === 'CAD' ? money(n) : foreign(n, c)).join(' and '); };
function owedInvoices() {
  const u = K.inv.filter(v => v.status === 'Unpaid' && !soon(v)), o = u.filter(late), n = K.inv.filter(soon).sort((a, b) => a.due.localeCompare(b.due));
  return [n.length && `<div class="row"><p><b>${tally(n)} coming up</b> from ${pl(n.length, 'scheduled payment')}. Next: ${esc(n[0].bill_name)}, ${foreign(n[0].total, n[0].currency)} on ${nice(day(n[0].due))}.</p><div class="act"><button data-tab="invoices">See them</button></div></div>`, u.length && `<div class="row"><p><b>${tally(u)} waiting</b> on ${pl(u.length, 'unpaid invoice')}.${o.length ? ` <span class="bad">${o.length} overdue.</span>` : ''}</p><div class="act"><button data-tab="invoices">See them</button></div></div>`];
}
const mailTo = (v, rec) => 'https://mail.google.com/mail/?' + new URLSearchParams({ authuser:K.bill.email, view:'cm', to:v.bill_email, cc:K.bill.cc, su:`${rec ? 'Receipt for invoice' : 'Invoice'} ${v.no} from ${v.biz.name}`, body:rec ? `Hi,\n\nThank you for your payment of ${foreign(v.total, v.currency).replace('$', '')}${v.currency === 'CAD' ? ' CAD' : ''}. Your receipt for invoice ${v.no} is attached.\n\n${v.biz.name}` : `Hi,\n\nInvoice ${v.no} for ${foreign(v.total, v.currency).replace('$', '')}${v.currency === 'CAD' ? ' CAD' : ''} is attached. It is due on ${day(v.due).toLocaleDateString('en-CA', { month:'long', day:'numeric', year:'numeric' })}, and the payment details are on the invoice.\n\nThank you,\n${v.biz.name}` });
const invRow = v => `<div class="row"><div><p><b>${esc(v.bill_name)}</b> <span class="pill ${v.status === 'Paid' ? 'active' : late(v) ? 'confirm' : v.status === 'Unpaid' ? 'hold' : ''}">${late(v) ? 'Overdue' : soon(v) ? 'Scheduled' : v.status}</span></p><p class="small mut">${v.no}, ${nice(day(v.day))}.${v.plan ? ` Payment ${v.part} of ${v.parts}.` : ''} ${v.status === 'Paid' ? `Paid ${nice(day(v.paid_day))} by ${esc(v.method)}` : 'Due ' + nice(day(v.due))}</p><div class="foot inv">${v.status === 'Unpaid' ? `<button class="go" data-pay="${v.id}">Mark as paid</button>` : ''}${v.status === 'Paid' ? `<button class="go" data-do="paper" data-id="${v.id}" data-r="1">Download receipt</button>` : ''}<button data-do="paper" data-id="${v.id}">Download invoice</button>${v.bill_email && v.status !== 'Cancelled' ? `<a class="btn" href="${esc(mailTo(v, v.status === 'Paid'))}" target="_blank" rel="noopener noreferrer">Write the email</a>` : ''}${v.status === 'Unpaid' ? `<button class="txt" data-inv="${v.id}">Edit</button>` : ''}<button class="txt" data-copy="${v.id}">Copy</button>${v.status === 'Paid' ? '' : `<button class="txt" data-do="invcancel" data-id="${v.id}" data-on="${v.status === 'Unpaid' ? 1 : ''}">${v.status === 'Unpaid' ? 'Cancel' : 'Reopen'}</button>`}</div></div><div class="amt"><b>${foreign(v.total, v.currency)}</b></div></div>`;
const planName = a => a[0].items[0].d.replace(/, payment \d+ of \d+$/, '');
const plans = () => { const o = {}; K.inv.forEach(v => { if (v.plan && v.status !== 'Cancelled') (o[v.plan] ||= []).push(v); }); return Object.entries(o).map(([id, a]) => [+id, a.sort((x, y) => x.part - y.part)]); };
function planCard([id, a]) {
  const sum = f => a.filter(f).reduce((n, v) => n + v.total, 0), all = sum(() => true), got = sum(v => v.status === 'Paid'), c = a[0].currency, tax = a.some(v => v.tax);
  return `<div class="pln"><div class="hd"><div><p><b>${esc(a[0].bill_name)}</b></p><p class="small mut">${esc(planName(a))}</p></div><div class="amt"><b>${foreign(all, c)}</b><span class="small mut">${tax ? 'with tax' : 'no tax added'}</span></div></div><div class="br"><span>${foreign(got, c)} paid</span><b>${foreign(all - got, c)} left</b><u><i data-w="${Math.round(got / all * 100)}"></i></u></div><div class="list">${a.map(v => `<div class="row"><p>Payment ${v.part} <span class="small mut">${v.status === 'Paid' ? 'paid ' + nice(day(v.paid_day)) : 'due ' + nice(day(v.due))}</span> ${late(v) ? '<span class="pill confirm">Overdue</span>' : v.status === 'Paid' ? '<span class="pill active">Paid</span>' : ''}</p><div class="act"><b>${foreign(v.total, c)}</b>${v.status === 'Paid' ? `<button data-do="paper" data-id="${v.id}" data-r="1">Receipt</button>` : `<button data-do="paper" data-id="${v.id}">Invoice</button><button class="go" data-pay="${v.id}">Mark as paid</button>`}</div></div>`).join('')}</div>${got < all ? `<button class="txt" data-plan="${id}">Edit plan</button>` : ''}</div>`;
}
function drawInvoices() {
  const q = Bk.q.toLowerCase(), all = K.inv, f = all.filter(v => (!Bk.cat || (Bk.cat === 'Overdue' ? late(v) : Bk.cat === 'Scheduled' ? soon(v) : v.status === Bk.cat && !(Bk.cat === 'Unpaid' && soon(v)))) && (!q || [v.no, v.bill_name, v.notes, ...v.items.map(i => i.d)].join(' ').toLowerCase().includes(q)));
  if (!K.bill.name) return isOwner() ? `<div class="card"><h2>Set up your invoices once</h2><p class="small mut">This goes at the top of every invoice.</p>${billForm()}</div>` : '<div class="card"><p class="empty">The owner needs to fill in the invoice details first.</p></div>';
  const P = plans();
  return `<div class="card"><div class="hd"><h2>Payment plans</h2><button data-plan="0">New payment plan</button></div>${P.length ? P.map(planCard).join('') : '<p class="empty">For clients who pay in instalments. Set the dates once, then mark each payment as it comes in.</p>'}</div><div class="card"><div class="hd"><h2>Invoices</h2><button class="go" data-inv="0">New invoice</button></div><p class="mut small">Download it, attach it to the email, then mark it paid when the money arrives. The income is recorded for you and the receipt downloads.</p><div class="bar"><input id="bq" type="search" placeholder="Search" aria-label="Search invoices" value="${esc(Bk.q)}"><select id="bcat" aria-label="Status">${opts(['Unpaid','Scheduled','Overdue','Paid','Cancelled'], Bk.cat, 'All')}</select></div><div class="list">${f.slice(0, 300).map(invRow).join('') || `<p class="empty">${all.length ? 'Nothing matches that.' : 'No invoices yet. Make the first one.'}</p>`}</div></div>${isOwner() ? `<details class="card"><summary>Your details and how clients pay</summary>${billForm()}</details>` : ''}`;
}
const billForm = () => { const b = K.bill, i = (k, l, t = 'text', e = '') => `<label>${l}<input id="bi-${k}" type="${t}" value="${esc(b[k])}" ${e}></label>`; return `<div class="f gap2">${i('name', 'Business name')}${i('email', 'Email on the invoice', 'email')}<label class="full">Address<textarea id="bi-address">${esc(b.address)}</textarea></label>${i('gst_no', 'GST/HST number, if registered')}${i('days', 'Days to pay', 'number', 'min="0" max="120"')}${i('cc', 'Always copy this address', 'email')}<label class="full">How clients pay you<textarea id="bi-pay" placeholder="For example: Interac e-Transfer to your accounts email. Naira: your bank, account name and number.">${esc(b.pay)}</textarea><span class="small mut">This prints on every invoice. Check it carefully, because clients send money to what it says.</span></label></div><div class="foot"><button class="go" data-do="bill">Save details</button></div>`; };
const plus = (d, n) => { const x = day(d); x.setDate(x.getDate() + n); return iso(x); };
function showInvoice(d) {
  const src = K.inv.find(v => v.id === (d.id || d.copy)), day0 = iso(), v = src ? { ...src, ...(d.copy ? { day:day0, due:plus(day0, K.bill.days) } : {}) } : { client_id:'', bill_name:'', bill_email:'', bill_address:'', day:day0, due:plus(day0, K.bill.days), currency:'CAD', tax_name:'No tax', notes:'', items:[] };
  const row = (i = { d:'', q:100, p:0 }) => `<div class="it"><label>What it is for<input class="i-d" type="text" value="${esc(i.d)}"></label><label>Quantity<input class="i-q" type="text" inputmode="decimal" value="${i.q / 100}"></label><label>Price each<input class="i-p" type="text" inputmode="decimal" placeholder="0.00" value="${i.p ? (i.p / 100).toFixed(2) : ''}"></label><button type="button" class="txt bad i-x" aria-label="Remove this line">Remove</button></div>`;
  $('dt').textContent = d.id ? 'Edit invoice ' + v.no : 'New invoice';
  $('body').innerHTML = `<form class="f" novalidate><label>Client<select id="i-client">${payers(v.client_id)}</select></label>${backBox}<label>Name on the invoice<input id="i-name" type="text" value="${esc(v.bill_name)}"></label><label>Client email<input id="i-email" type="email" autocomplete="off" value="${esc(v.bill_email)}"></label><label>Currency<select id="i-cur">${opts(curOpts(K.lists.cur), v.currency)}</select></label><label>Invoice date<input id="i-day" type="date" value="${v.day}"></label><label>Due date<input id="i-due" type="date" value="${v.due}"></label><label class="full">Client address, if they need it<textarea id="i-addr" class="low">${esc(v.bill_address)}</textarea></label><div class="full" id="its">${(v.items.length ? v.items : [undefined]).map(row).join('')}</div><div class="full"><button type="button" id="i-add">Add a line</button></div>${K.set.gst === 'yes' ? `<label>Tax<select id="i-tax">${opts(K.lists.tax, v.tax_name)}</select><span class="small mut">Clients in Alberta pay 5% GST. Clients outside Canada usually pay none. Your accountant can confirm.</span></label>` : ''}<label class="full">Notes, if any<textarea id="i-notes" class="low">${esc(v.notes)}</textarea></label></form><p class="isum" id="isum"></p><p class="bad" id="err" role="alert"></p><div class="foot"><button class="go" id="save">${d.id ? 'Save' : 'Create and download'}</button></div>`;
  const sum = () => { let t = 0; document.querySelectorAll('#its .it').forEach(n => t += Math.round(cents(n.querySelector('.i-q').value) * cents(n.querySelector('.i-p').value) / 100)); const x = $('i-tax') ? Math.round(t * (parseInt(($('i-tax').value.match(/\d+/) || [0])[0], 10)) / 100) : 0; $('isum').textContent = `Total: ${foreign(t + x, $('i-cur').value)}`; };
  $('body').oninput = e => { if (d === dlg && $('isum')) sum(); };
  wireBack();
  $('i-client').addEventListener('change', e => { const c = client(+e.target.value), was = K.inv.find(x => x.client_id === c?.id); if (e.target.value === '-2') return; $('i-name').value = c ? was?.bill_name || c.name : ''; $('i-email').value = was?.bill_email || c?.email || ''; $('i-addr').value = was?.bill_address || ''; if (was) { $('i-cur').value = was.currency; if ($('i-tax')) $('i-tax').value = was.tax_name; } sum(); });
  $('i-day').addEventListener('change', e => { if (e.target.value) $('i-due').value = plus(e.target.value, K.bill.days); });
  $('i-add').addEventListener('click', () => { $('its').insertAdjacentHTML('beforeend', row()); $('its').lastElementChild.querySelector('input').focus(); });
  $('its').addEventListener('click', e => { if (e.target.closest('.i-x')) { if ($('its').children.length > 1) e.target.closest('.it').remove(); else $('its').innerHTML = row(); sum(); } });
  sum(); if (!$('dlg').open) $('dlg').showModal();
}
function showPlan(d) {
  const a = d.id ? plans().find(x => x[0] === d.id)[1] : [], v = a[0] || { client_id:'', bill_name:'', bill_email:'', bill_address:'', currency:'CAD', tax_name:'No tax', notes:'' }, d0 = iso();
  const row = (x = {}) => x.status === 'Paid' ? `<div class="it pt"><p class="full">Payment ${x.part}, ${foreign(x.sub, x.currency)}, paid ${nice(day(x.paid_day))}</p></div>` : `<div class="it pt" data-pid="${x.id || 0}"><label>Due date<input class="p-d" type="date" value="${x.due || ''}"></label><label>Amount before tax<input class="p-a" type="text" inputmode="decimal" placeholder="0.00" value="${x.sub ? (x.sub / 100).toFixed(2) : ''}"></label><button type="button" class="txt bad i-x" aria-label="Remove this payment">Remove</button></div>`;
  $('dt').textContent = d.id ? 'Edit payment plan' : 'New payment plan';
  $('body').innerHTML = `<form class="f" novalidate><label>Client<select id="i-client">${payers(v.client_id)}</select></label>${backBox}<label>Name on the invoices<input id="i-name" type="text" value="${esc(v.bill_name)}"></label><label>Client email<input id="i-email" type="email" autocomplete="off" value="${esc(v.bill_email)}"></label><label>Currency<select id="i-cur">${opts(curOpts(K.lists.cur), v.currency)}</select></label><label class="full">What it is for<input id="p-title" type="text" value="${a.length ? esc(planName(a)) : ''}"></label>${d.id ? '' : `<div class="full f split"><label>Total before tax<input id="p-tot" type="text" inputmode="decimal" placeholder="0.00"></label><label>How many payments<input id="p-n" type="number" min="2" max="36" value="3"></label><label>First payment due<input id="p-first" type="date" value="${d0}"></label><div><button type="button" id="p-split">Split it monthly</button></div></div>`}<div class="full" id="its">${a.map(row).join('')}</div><div class="full"><button type="button" id="i-add">Add a payment</button></div>${K.set.gst === 'yes' ? `<label>Tax added to each payment<select id="i-tax">${opts(K.lists.tax, v.tax_name)}</select></label>` : ''}<label class="full">Notes, if any<textarea id="i-notes" class="low">${esc(v.notes)}</textarea></label></form><input type="hidden" id="i-addr" value="${esc(v.bill_address)}"><p class="isum" id="isum"></p><p class="bad" id="err" role="alert"></p><div class="foot"><button class="go" id="save">${d.id ? 'Save' : 'Create the plan'}</button></div>`;
  const paid = a.filter(x => x.status === 'Paid').reduce((n, x) => n + x.sub, 0), sum = () => { $('isum').textContent = `Plan total before tax: ${foreign(paid + [...document.querySelectorAll('.p-a')].reduce((n, x) => n + cents(x.value), 0), $('i-cur').value)}`; };
  $('body').oninput = () => { if (d === dlg && $('isum')) sum(); };
  wireBack(); $('i-client').addEventListener('change', e => { const c = client(+e.target.value); if (!c) return; const was = K.inv.find(x => x.client_id === c.id); $('i-name').value = was?.bill_name || c.name; $('i-email').value = was?.bill_email || c.email || ''; $('i-addr').value = was?.bill_address || ''; });
  $('p-split')?.addEventListener('click', () => { const t = cents($('p-tot').value), n = Math.min(36, Math.max(2, +$('p-n').value || 0)), f = $('p-first').value; if (!t || !f) { $('err').textContent = 'Add the total and the first date.'; return; } $('err').textContent = ''; const each = Math.round(t / n), [y, m, dd] = f.split('-').map(Number); $('its').innerHTML = [...Array(n)].map((_, i) => { const last = new Date(y, m + i, 0).getDate(); return row({ due:iso(new Date(y, m - 1 + i, Math.min(dd, last))), sub:i === n - 1 ? t - each * (n - 1) : each }); }).join(''); sum(); });
  $('i-add').addEventListener('click', () => { $('its').insertAdjacentHTML('beforeend', row()); $('its').lastElementChild.querySelector('input').focus(); });
  $('its').addEventListener('click', e => { if (e.target.closest('.i-x')) { e.target.closest('.it').remove(); sum(); } });
  sum(); if (!$('dlg').open) $('dlg').showModal();
}
async function savePlan(b) {
  const d = dlg, label = b.textContent, c = +$('i-client').value; b.disabled = true; b.textContent = 'Saving…'; $('err').textContent = '';
  try {
    await api('plans' + (d.id ? '/' + d.id : ''), 'POST', { client_id:c > 0 ? c : 0, bill_name:$('i-name').value, bill_email:$('i-email').value.trim(), bill_address:$('i-addr').value, currency:$('i-cur').value, tax_name:$('i-tax')?.value || 'No tax', title:$('p-title').value, notes:$('i-notes').value, parts:[...document.querySelectorAll('#its [data-pid]')].map(n => ({ id:+n.dataset.pid, due:n.querySelector('.p-d').value, amount:n.querySelector('.p-a').value })) });
    shut(); Bk.tab = 'invoices'; await loadBooks(); say('Payment plan saved.');
  } catch (e) { if (dlg === d) { oops(e); b.disabled = false; b.textContent = label; } else say(e.message); }
}
async function saveInvoice(b) {
  const d = dlg, c = +$('i-client').value, label = b.textContent; b.disabled = true; b.textContent = 'Saving…'; $('err').textContent = '';
  const v = { client_id:c > 0 ? c : 0, bill_name:$('i-name').value, bill_email:$('i-email').value.trim(), bill_address:$('i-addr').value, day:$('i-day').value, due:$('i-due').value, currency:$('i-cur').value, tax_name:$('i-tax')?.value || 'No tax', notes:$('i-notes').value, items:[...document.querySelectorAll('#its .it')].map(n => ({ d:n.querySelector('.i-d').value, q:n.querySelector('.i-q').value, p:n.querySelector('.i-p').value })) };
  try { const r = await api('invoices' + (d.id ? '/' + d.id : ''), 'POST', v); shut(); Bk.tab = 'invoices'; Bk.q = ''; Bk.cat = ''; await loadBooks(); if (!d.id) { await paper(r.id); say('Invoice made and downloaded. Attach it to the email to your client.'); } else say('Saved.'); } catch (e) { if (dlg === d) { oops(e); b.disabled = false; b.textContent = label; } else say(e.message); }
}
function showPay(d) {
  const v = K.inv.find(x => x.id === d.id); $('dt').textContent = 'Mark ' + v.no + ' as paid';
  $('body').innerHTML = `<p><b>${esc(v.bill_name)}</b>, ${foreign(v.total, v.currency)}</p><form class="f gap2" novalidate><label>Date the money arrived<input id="m-day" type="date" value="${iso()}"></label><label>How they paid<select id="p-how">${opts(K.lists.how, '', 'Choose')}</select></label><label class="full" id="w-rate"${v.currency === 'CAD' ? ' hidden' : ''}>What 1 ${v.currency} was worth in Canadian dollars that day<input id="m-rate" type="text" inputmode="decimal"><span class="small mut" id="m-fx" role="status"></span></label></form><p class="small mut">This adds the payment to Income and downloads the receipt.</p><p class="bad" id="err" role="alert"></p><div class="foot"><button class="go" id="save">Paid, make the receipt</button></div>`;
  rateBox(d, false, () => v.currency, () => v.total); if (!$('dlg').open) $('dlg').showModal();
}
async function savePay(b) {
  const d = dlg, label = b.textContent; b.disabled = true; b.textContent = 'Saving…'; $('err').textContent = '';
  try {
    const r = await api('invoices/' + d.id + '/paid', 'POST', { day:$('m-day').value, method:$('p-how').value, rate:$('m-rate').value.trim() }); shut(); await loadBooks();
    const file = await paper(d.id, true); let kept = true; try { await api('books/' + r.money_id + '/receipt', 'POST', { name:file.name, data:file.data }); await loadBooks(); } catch (e) { kept = false; }
    say(kept ? 'Paid. The income is recorded and the receipt is downloaded.' : 'Paid and recorded. The receipt is downloaded, but a copy could not be kept with the income.');
  } catch (e) { if (dlg === d) { oops(e); b.disabled = false; b.textContent = label; } else say(e.message); }
}
let LOGO = null;
async function paper(id, rec) {
  const v = K.inv.find(x => x.id === id); await lib();
  if (!LOGO) LOGO = await fetch(cfg.assets + 'logo.png?v=' + cfg.v).then(r => r.ok ? r.arrayBuffer() : null).catch(() => null);
  const x = await S2S.paper(v, rec, LOGO), name = `${rec ? 'Receipt' : 'Invoice'} ${v.no} ${v.bill_name.replace(/[^\p{L}\p{N} _-]+/gu, ' ').trim()}.pdf`; S2S.give(x, name);
  let s = ''; for (let i = 0; i < x.length; i += 8192) s += String.fromCharCode(...x.subarray(i, i + 8192)); return { name, data:btoa(s) };
}

function showMoney(d) {
  const old = d.id ? K.rows.find(r => r.id === d.id) : null, v = { day:iso(), currency:'CAD', rate:1, status:'Paid', use_pct:100, worker:'Employee', category:'', files:[], ...(d.pre || {}), ...(old || {}) }, k = v.kind, L = K.lists, m = x => x ? (x / 100).toFixed(2) : '';
  d.kind = k;
  const inp = (i, l, x, t = 'text', e = '') => `<label>${l}<input id="m-${i}" type="${t}" value="${esc(x)}" ${e}></label>`, num = (i, l) => inp(i, l, m(v[i]), 'text', 'inputmode="decimal" placeholder="0.00"'), names = [...new Set([...(k === 'pay' ? D.people.map(p => p.name) : k === 'income' ? D.clients.map(c => c.name) : []), ...K.rows.filter(r => r.kind === k).map(r => r.party)])];
  $('dt').textContent = (old ? 'Edit ' : 'Add ') + { expense:'expense', income:'income', pay:'salary or contractor payment' }[k];
  $('body').innerHTML = `<form class="f" novalidate>${k === 'income' ? `<label>Who paid you<select id="m-client_id">${payers(v.client_id || (v.party ? -1 : ''), false)}</select></label>` : ''}<label id="w-party">${{ expense:'Who you paid', income:'Their name', pay:'Who was paid' }[k]}<input id="m-party" type="text" value="${esc(v.party || '')}" list="m-names" autocomplete="off"></label><datalist id="m-names">${names.map(n => `<option value="${esc(n)}">`).join('')}</datalist>${inp('day', 'Date', v.day, 'date')}<label>Type<select id="m-category">${opts(L[k], v.category, 'Choose')}</select></label>${k === 'pay' ? `<label>They are<select id="m-worker">${opts(L.worker, v.worker)}</select></label>` : k === 'income' ? '' : `<label>Spent on a client's project?<select id="m-client_id">${opts(D.clients.map(c => [c.id, c.name]), v.client_id, 'No')}</select></label>`}${num('amount', k === 'pay' ? 'Pay before deductions' : 'Total, with tax')}<label>Currency<select id="m-currency">${opts(curOpts(L.cur), v.currency)}</select></label><label class="full" id="w-rate">What 1 unit was worth in Canadian dollars that day<input id="m-rate" type="text" inputmode="decimal" value="${old && v.currency !== 'CAD' ? v.rate : ''}"><span class="small mut" id="m-fx" role="status"></span></label><div class="full f sub" id="w-gst">${num('gst', 'GST or HST inside that total')}</div>${k === 'pay' ? `<div class="full f sub" id="w-emp">${num('cpp', 'CPP taken off')}${num('ei', 'EI taken off')}${num('tax', 'Income tax taken off')}${num('ecpp', 'CPP and EI S2S pays on top')}</div>` : ''}<label>Status<select id="m-status">${opts(k === 'income' ? [['Paid','Received'],['Not paid yet','Not received yet']] : [['Paid','Paid by S2S'],['Not paid yet','Not paid yet'],['Pay someone back','Paid personally, S2S owes them']], v.status)}</select></label>${k === 'expense' ? inp('use_pct', 'How much was for work, in %', v.use_pct, 'number', 'min="1" max="100"') : ''}<label class="full">Notes<textarea id="m-notes">${esc(v.notes || '')}</textarea></label><div class="full"><b class="small">${k === 'pay' ? 'Pay stub or invoice' : k === 'income' ? 'Invoice' : 'Receipt'}</b>${v.files.map(f => `<p class="small">${esc(f.name)} <button type="button" class="txt small" data-do="receipt" data-id="${f.id}">Open</button> <button type="button" class="txt small bad" data-do="delreceipt" data-id="${f.id}">Remove</button></p>`).join('')}<div class="pf"><input type="file" id="m-file" accept="image/*,application/pdf" aria-label="Attach a photo or PDF"></div><p class="small mut">A photo or a PDF under 3 MB.</p></div></form><p class="small mut">Never type a social insurance, bank or card number here.</p><p class="bad" id="err" role="alert"></p><div class="foot"><button class="go" id="save">Save</button>${old && isOwner() ? '<button class="txt bad" id="del">Delete</button>' : ''}</div>`;
  const fit = () => { const w = $('m-worker')?.value; if (k === 'income') $('w-party').hidden = $('m-client_id').value !== '-1'; $('w-rate').hidden = $('m-currency').value === 'CAD'; $('w-gst').hidden = k === 'pay' && w !== 'Contractor in Canada'; if ($('w-emp')) $('w-emp').hidden = !['Employee','Owner'].includes(w); };
  ['m-currency','m-worker','m-client_id'].forEach(i => $(i)?.addEventListener('change', fit)); fit();
  rateBox(d, !!old, () => $('m-currency').value, () => cents($('m-amount').value));
  $('m-amount').addEventListener('input', () => $('m-rate').dispatchEvent(new Event('worth')));
  if (!$('dlg').open) $('dlg').showModal();
}
const rawFile = f => new Promise((ok, no) => { const r = new FileReader(); r.onload = () => ok(r.result.split(',')[1]); r.onerror = () => no(Error('That file could not be read.')); r.readAsDataURL(f); });
const snap = f => new Promise((ok, no) => { const i = new Image(), r = new FileReader(); i.onload = () => { const k = Math.min(1, 1900 / Math.max(i.width, i.height)), c = document.createElement('canvas'); c.width = Math.max(1, Math.round(i.width * k)); c.height = Math.max(1, Math.round(i.height * k)); const g = c.getContext('2d'); g.fillStyle = '#fff'; g.fillRect(0, 0, c.width, c.height); g.drawImage(i, 0, 0, c.width, c.height); ok(c.toDataURL('image/jpeg', .85).split(',')[1]); }; i.onerror = () => no(Error('That picture could not be opened. Use a JPG, PNG or PDF.')); r.onload = () => { i.src = r.result; }; r.readAsDataURL(f); });
async function saveMoney(b) {
  const d = dlg, v = { kind:d.kind }, file = $('m-file').files[0]; b.disabled = true; b.textContent = 'Saving…'; $('err').textContent = '';
  ['party','day','category','worker','client_id','amount','currency','rate','gst','cpp','ei','tax','ecpp','status','use_pct','notes'].forEach(k => { const n = $('m-' + k); if (n) v[k] = n.closest('[hidden]') ? (k === 'rate' ? 1 : 0) : n.value.trim(); });
  if (d.kind === 'income') { const c = +v.client_id; if (c > 0) v.party = client(c)?.name || ''; else { v.client_id = 0; if (!c) v.party = ''; } }
  try {
    let data; if (file) { if (file.type === 'application/pdf') { if (file.size > 3e6) throw Error('That PDF is over 3 MB. Use a smaller one.'); data = await rawFile(file); } else data = await snap(file); }
    const r = await api('books' + (d.id ? '/' + d.id : ''), 'POST', v); d.id = r.id;
    if (data) await api('books/' + r.id + '/receipt', 'POST', { name:file.name, data });
    const y = +v.day.slice(0, 4); shut(); await loadBooks(v.day < K.from || v.day > K.to ? (K.set.start > 1 && +v.day.slice(5, 7) >= K.set.start ? y + 1 : y) : 0); say(data ? 'Saved with its receipt.' : 'Saved.');
  } catch (e) { oops(e); b.disabled = false; b.textContent = 'Save'; }
}
const give = (blob, name) => { const a = document.createElement('a'); a.href = URL.createObjectURL(blob); a.download = name; document.body.append(a); a.click(); a.remove(); setTimeout(() => URL.revokeObjectURL(a.href), 5000); };
function csv() {
  const c = v => { let s = String(v ?? ''); if (/^[=+\-@\t\r]/.test(s)) s = "'" + s; return '"' + s.replace(/"/g, '""') + '"'; }, n = x => (x / 100).toFixed(2), T = totals();
  const out = [['Date','Kind','Who','Type','Worker','Client','Currency','Total','Rate to CAD','Total in CAD','GST or HST in CAD','CPP in CAD','EI in CAD','Income tax in CAD','Employer CPP and EI in CAD','Business use %','Counts before tax in CAD','Status','Receipts','Notes'], ...[...T.y].reverse().map(r => [r.day, KN[r.kind], r.party, r.category, r.worker, client(r.client_id)?.name || '', r.currency, n(r.amount), r.rate, n(cad(r)), n(cad(r, 'gst')), n(cad(r, 'cpp')), n(cad(r, 'ei')), n(cad(r, 'tax')), n(cad(r, 'ecpp')), r.use_pct, n(counts(r, T.gst)), r.status, r.files.map(f => f.name).join('; '), r.notes])];
  give(new Blob(['\ufeff' + out.map(r => r.map(c).join(',')).join('\r\n')], { type:'text/csv' }), 'S2S accounts ' + K.year + '.csv');
}
document.addEventListener('click', e => {
  const b = e.target.closest('button'); if (!b || !K) return; const s = b.dataset;
  if (s.tab) { Bk.tab = s.tab; Bk.q = ''; Bk.cat = s.need ? '!' : ''; drawBooks(); }
  else if (s.inv !== undefined) { if (K.bill.name) show({ type:'invoice', id:+s.inv }); else { Bk.tab = 'invoices'; drawBooks(); } }
  else if (s.plan !== undefined) { if (K.bill.name) show({ type:'plan', id:+s.plan }); }
  else if (s.copy) show({ type:'invoice', id:0, copy:+s.copy });
  else if (s.pay) show({ type:'pay', id:+s.pay });
  else if (s.book !== undefined) show({ type:'money', id:+s.book, pre:{ kind:s.k, category:s.c || '' } });
  else if (s.again) { const { id, day:x, files, client_id, ...r } = K.rows.find(r => r.id === +s.again); show({ type:'money', id:0, pre:{ ...r, client_id } }); }
});
document.addEventListener('input', e => { if (e.target.id === 'bq') { Bk.q = e.target.value; drawBooks(); } });
document.addEventListener('change', async e => {
  const n = e.target;
  if (n.id === 'bshow') { const c = n.value; try { if (c !== 'CAD' && !FX) FX = (await api('fx')).rates; if (c !== 'CAD' && !FX[c]) throw Error('No rate for ' + c + ' right now.'); Bk.show = c; } catch (x) { say(x.message); n.value = Bk.show; return; } n.blur(); drawBooks(); }
  if (n.id === 'bcat') { Bk.cat = n.value; drawBooks(); }
  if (n.id === 'byear') { $('byear').blur(); loadBooks(+n.value); }
  if (n.dataset.tax) { try { await api('books-done', 'POST', { year:K.year, key:n.dataset.tax, done:n.checked ? 1 : 0 }); await loadBooks(); } catch (x) { n.checked = !n.checked; say(x.message); } }
});
Object.assign(acts, {
  getfile: async id => { const r = await api('files/' + id); S2S.give(S2S.bytes(r.data), r.name, 'application/octet-stream'); return false; },
  signedcopy: async (id, b) => { const [f, c] = await Promise.all([api('files/' + id), api('signs/' + b.dataset.s + '/cert'), lib()]); if (!await S2S.signed(f.data, c.data, f.name)) say('This PDF is locked, so the document and its certificate were downloaded as two files. Keep them together.'); return false; },
  cancelsign: async (id, b) => sure(b, 'Tap again to cancel') && (await api('signs/' + id + '/cancel', 'POST'), true),
  delfile: async (id, b) => sure(b, 'Tap again to delete') && (await api('files/' + id, 'DELETE'), true),
  bset: async () => { await api('books-settings', 'POST', { gst:$('sgst').value, start:+$('sstart').value }); Bk.year = 0; await loadBooks(); say('Settings saved.'); return false; },
  receipt: async id => { const r = await api('receipts/' + id), x = Uint8Array.from(atob(r.data), c => c.charCodeAt(0)); give(new Blob([x], { type:r.name.endsWith('.pdf') ? 'application/pdf' : 'image/jpeg' }), r.name); return false; },
  delreceipt: async (id, b) => { if (!sure(b, 'Tap again to remove')) return false; await api('receipts/' + id, 'DELETE'); b.closest('p').remove(); await loadBooks(); return false; },
  csv: () => { csv(); return false; },
  paper: async (id, b) => { await paper(id, !!b.dataset.r); return false; },
  invcancel: async (id, b) => { if (b.dataset.on && !sure(b, 'Tap again to cancel it')) return false; await api('invoices/' + id + '/cancel', 'POST', { cancel:b.dataset.on ? 1 : 0 }); await loadBooks(); return false; },
  bill: async () => { const v = {}; ['name','address','email','gst_no','pay','days','cc'].forEach(k => v[k] = $('bi-' + k).value); await api('invoice-settings', 'POST', v); await loadBooks(); say('Invoice details saved.'); return false; },
  zip: async () => { const r = await fetch(cfg.api + 'receipts-zip' + (cfg.api.includes('?') ? '&' : '?') + 'year=' + K.year, { credentials:'same-origin', headers:{ 'X-WP-Nonce':cfg.nonce } }); if (!r.ok) throw Error((await r.json().catch(() => null))?.message || 'The receipts could not be downloaded.'); give(await r.blob(), 'S2S receipts ' + K.year + '.zip'); return false; },
});

/* ---- business development ---- */
let B = null, N = 60; const Bd = { tab:'applied', q:'', st:'' };
const RST = ['Found','Need the document','Writing it','Ready to send','Applied','Won','Not chosen','Ruled out','Closed'], LST = ['New','Ready to email','Contacted','Replied','Interested','Call booked','Now a prospect','No reply','Do not contact'];
const LOOK = RST.slice(0, 4), BPILL = { Applied:'prospect', Won:'active', 'Ready to send':'hold', 'Writing it':'hold', 'Need the document':'confirm', Replied:'hold', Interested:'active', 'Call booked':'active', 'Now a prospect':'active', Contacted:'prospect', 'Ready to email':'hold', 'Do not contact':'confirm' };
const gone = r => r.due && diff(r.due) < 0, web = u => /^https?:\/\//i.test(u || '') ? `<a class="btn" href="${esc(u)}" target="_blank" rel="noopener">Open</a>` : '';
const look = r => r.kind === 'rfp' && LOOK.includes(r.status) && !gone(r), bdTasks = () => openTasks().filter(t => t.area === 'Business development');
const BT = [['applied','Applied',r => r.kind === 'rfp' && ['Applied','Won','Not chosen'].includes(r.status)],['look','RFPs to look at',look],['tasks','Tasks'],['leads','Leads',r => r.kind === 'lead'],['all','All RFPs',r => r.kind === 'rfp']];
async function loadBd() {
  if (!D?.me.bd || S.view !== 'bd') return;
  try { B = await api('bd'); drawBd(); } catch (e) { say(e.message); }
}
const bdRow = r => { const rfp = r.kind === 'rfp', ap = ['Applied','Won','Not chosen'].includes(r.status);
  const facts = [r.type && esc(r.type), r.place && esc(r.place), ap ? r.price && 'Our price: ' + esc(r.price) : r.budget && 'Budget: ' + esc(r.budget), rfp ? '' : [r.contact, r.email].filter(Boolean).map(esc).join(', ')].filter(Boolean).join(' · ');
  const time = [r.sent_on && (rfp ? 'Sent ' : 'First emailed ') + nice(day(r.sent_on)), rfp && (ap ? r.due && 'Deadline ' + nice(day(r.due)) : LOOK.includes(r.status) ? (gone(r) ? '<span class="bad">Deadline passed, ' + nice(day(r.due)) + '</span>' : r.due ? due(r) : 'No deadline recorded') : r.due && 'Deadline ' + nice(day(r.due))), r.owner_id ? 'With ' + esc(who(r.owner_id)) : ''].filter(Boolean).join(' · ');
  return `<div class="row"><div><p><b>${esc(r.name)}</b> <span class="pill ${BPILL[r.status] || ''}">${esc(r.status)}</span></p>${r.work ? `<p>${esc(r.work)}</p>` : ''}${facts ? `<p class="small mut">${facts}</p>` : ''}${time ? `<p class="small">${time}</p>` : ''}${r.reply ? `<p class="small"><b>They said:</b> ${esc(r.reply)}</p>` : ''}${r.next ? `<p class="small"><b>Next:</b> ${esc(r.next)}</p>` : ''}</div><div class="act">${web(r.link)}<button data-bd="${r.id}">Details</button></div></div>`; };
function drawBd() {
  if (!B || !D || S.view !== 'bd') return;
  const ap = B.filter(r => r.status === 'Applied'), lk = B.filter(look), T = bdTasks(), ld = B.filter(r => r.kind === 'lead');
  put('bdn', [['Applications sent', B.filter(BT[0][2]).length, ap.length + ' waiting for a decision'], ['RFPs to look at', lk.length, pl(lk.filter(r => r.due && diff(r.due) <= 7).length, 'deadline') + ' in the next 7 days'], ['Open tasks', T.length, pl(T.filter(t => t.due && diff(t.due) <= 7).length, 'task') + ' due in the next 7 days'], ['Leads', ld.length, ld.filter(r => r.sent_on).length + ' emailed, ' + ld.filter(r => ['Replied','Interested','Call booked','Now a prospect'].includes(r.status)).length + ' replied']].map(x => `<div><span>${x[0]}</span><b>${x[1]}</b><small>${x[2]}</small></div>`).join(''), '');
  put('bdt', BT.map(([k, n]) => `<button data-bt="${k}"${Bd.tab === k ? ' aria-current="page"' : ''}>${n}</button>`).join(''), '');
  const tab = BT.find(b => b[0] === Bd.tab); $('bdbar').hidden = Bd.tab === 'tasks';
  if (Bd.tab === 'tasks') return put('bdl', T.map(t => `<div class="row"><div><p><b>${esc(t.title)}</b></p>${t.details ? `<p class="pre">${esc(t.details)}</p>` : ''}<p class="small mut">${t.client_id ? cbtn(t.client_id) + ' · ' : ''}${t.owner_id ? 'With ' + esc(who(t.owner_id)) : 'No one assigned yet'}, ${t.status.toLowerCase()}</p><p class="small">${due(t)}</p></div><div class="act">${web(t.link)}<button data-do="done" data-id="${t.id}">Done</button><button class="txt small" data-open="task" data-id="${t.id}">Edit</button></div></div>`).join(''), 'No open business development tasks.');
  const base = B.filter(tab[2]), q = Bd.q.toLowerCase();
  sel('bds', opts((Bd.tab === 'leads' ? LST : RST).filter(x => base.some(r => r.status === x)).map(x => [x, x + ' (' + base.filter(r => r.status === x).length + ')']), Bd.st, 'Any status'));
  const late = r => r.sent_on || '0', r = base.filter(r => (!Bd.st || r.status === Bd.st) && (!q || [r.name, r.work, r.place, r.type, r.contact, r.email, r.notes].join(' ').toLowerCase().includes(q)))
    .sort((a, b) => Bd.tab === 'look' ? (a.due || '9').localeCompare(b.due || '9') : Bd.tab === 'applied' ? late(b).localeCompare(late(a)) : Bd.tab === 'leads' ? (b.reply ? 1 : 0) - (a.reply ? 1 : 0) || late(b).localeCompare(late(a)) || b.id - a.id : b.id - a.id);
  put('bdl', r.slice(0, N).map(bdRow).join('') + (r.length > N ? `<p class="empty">Showing ${N} of ${r.length}. <button data-more="1">Show more</button></p>` : ''), base.length ? 'Nothing matches that.' : 'Nothing here yet.');
}
const BF = { rfp:[['name','Who is the RFP from?','text',1],['work','What they want','text',1],['status','Status',RST],['owner_id','Who is on it','bdp'],['due','Deadline','date'],['sent_on','Date we applied','date'],['price','Our price','text'],['budget','Their budget','text'],['type','Kind of work','text'],['place','Where they are','text'],['link','Link to the RFP','url',1],['how','How to apply','area',1],['reply','What they said back','area',1],['next','Next step','text',1],['notes','Notes','area',1]],
  lead:[['name','Business','text',1],['work','What they need','area',1],['status','Status',LST],['owner_id','Who is on it','bdp'],['contact','Contact person','text'],['email','Email','text'],['type','Industry','text'],['place','Where they are','text'],['sent_on','First contacted','date'],['link','Link','url'],['reply','What they said','area',1],['next','Next step','text',1],['notes','Notes','area',1]] };
function showBd(d) {
  const old = d.id ? B.find(r => r.id === d.id) : null, k = old ? old.kind : d.k, v = old || { status:k === 'rfp' ? 'Found' : 'New' };
  $('dt').textContent = old ? old.name : k === 'rfp' ? 'Add RFP' : 'Add lead';
  $('body').innerHTML = `${old ? `<div class="foot">${web(old.link)}<button data-bdtask="${old.id}">Add task</button>${boss() && old.status !== 'Now a prospect' ? `<button data-bdcl="${old.id}">${k === 'lead' ? 'Make a prospect' : 'We won it: add as client'}</button>` : ''}</div>` : ''}<form class="f gap2" novalidate>` + BF[k].map(([f, l, t, full]) => `<label${full ? ' class="full"' : ''}>${l}${t === 'area' ? `<textarea class="low" id="b-${f}">${esc(v[f])}</textarea>` : Array.isArray(t) ? `<select id="b-${f}">${opts(t, v[f])}</select>` : t === 'bdp' ? `<select id="b-${f}">${opts(pOpts(p => p.role !== 'staff' || p.bd || p.id === D.me.id || p.id === v.owner_id, true), v.owner_id, 'No one yet')}</select>` : `<input id="b-${f}" type="${t}" value="${esc(v[f])}">`}</label>`).join('') + `</form><p class="bad" id="err" role="alert"></p><div class="foot"><button class="go" id="save">Save</button>${old && (boss() || old.user_id === D.me.id) ? '<button class="txt bad" id="del">Delete</button>' : ''}</div>`;
  if (!$('dlg').open) $('dlg').showModal(); $('dlg').scrollTop = 0;
}
async function saveBd(b) {
  const d = dlg, old = d.id ? B.find(r => r.id === d.id) : null, k = old ? old.kind : d.k, v = old ? {} : { kind:k };
  BF[k].forEach(([f]) => { const x = f === 'owner_id' ? +$('b-' + f).value : $('b-' + f).value.trim(); if (!old || x !== (old[f] ?? '')) v[f] = x; });
  if (old && !Object.keys(v).length) return shut();
  b.disabled = true; $('err').textContent = '';
  try { const r = await api('bd' + (d.id ? '/' + d.id : ''), 'POST', v); await loadBd(); if (dlg === d) shut(); say(r.told || ''); } catch (e) { oops(e); b.disabled = false; }
}
document.addEventListener('click', e => {
  const s = e.target.closest('button')?.dataset; if (!s || !D) return;
  if (s.bt) { Bd.tab = s.bt; Bd.st = ''; $('bds')._h = ''; N = 60; drawBd(); }
  else if (s.more) { N += 120; drawBd(); }
  else if (s.bd !== undefined && B) show({ type:'bd', id:+s.bd, k:s.k });
  else if (s.bdtask) { const r = B.find(x => x.id === +s.bdtask); show({ type:'task', id:0, area:'Business development', pre:{ title:r.name + ': ', due:look(r) ? r.due : '', link:/^https:/.test(r.link) ? r.link : '' } }); }
  else if (s.bdcl) { const r = B.find(x => x.id === +s.bdcl); show({ type:'client', id:0, bd:r, pre:{ name:r.name, contact:r.contact, email:r.email, industry:r.kind === 'lead' ? r.type : '', services:r.kind === 'rfp' ? r.work : '', notes:[r.work, r.reply, r.notes].filter(Boolean).join('\n'), stage:r.kind === 'lead' ? 'Prospect' : 'Active' } }); }
});
['bdq','bds'].forEach(i => $(i).addEventListener('input', e => { Bd[i === 'bdq' ? 'q' : 'st'] = e.target.value; N = 60; drawBd(); }));
$('bdf').addEventListener('change', async e => {
  const f = e.target.files[0]; if (!f) return;
  say('Reading the sheet…');
  try { const r = await api('bd-sheet', 'POST', { rows:await S2S.sheet(await f.arrayBuffer()) }); await loadBd(); say(r.added || r.changed ? `Done. ${r.added} new and ${r.changed} updated.` : 'Everything in that sheet is already here.'); } catch (x) { say(x.message); }
  e.target.value = '';
});

document.addEventListener('submit', e => { e.preventDefault(); if (dlg && $('save')) save($('save')); else if (dlg?.type === 'me') document.querySelector('[data-do=callme]').click(); });
document.addEventListener('click', async e => {
  const b = e.target.closest('button'); if (!b || !D) return;
  const s = b.dataset, id = +s.id || 0;
  if (b.id === 'x') return shut();
  if (b.id === 'save') { e.preventDefault(); return save(b); }
  if (b.id === 'del') { if (!sure(b, dlg.type === 'money' ? 'Tap again to delete it and its receipts' : 'Tap again to delete for everyone')) return; if (dlg.type === 'bd') { try { await api('bd/' + dlg.id, 'DELETE'); shut(); await loadBd(); } catch (x) { oops(x); } return; } if (dlg.type === 'money') { try { await api('books/' + dlg.id, 'DELETE'); shut(); await loadBooks(); } catch (x) { oops(x); } return; } try { await api(COL[dlg.type] + '/' + dlg.id, 'DELETE'); shut(); await load(); } catch (x) { oops(x); } return; }
  if (s.theme) { try { await api('me', 'POST', { theme:s.theme }); await load(); showMe(); } catch (x) { oops(x); } return; }
  if (s.at) { const t = $('cbody'); t.value += (t.value && !/\s$/.test(t.value) ? ' ' : '') + '@' + s.at + ' '; t.focus(); return; }
  if (s.open) return show({ type:s.open, id, c:+s.c || 0, area:s.area, back: dlg?.type === 'view' && s.open !== 'view' ? dlg.id : 0 });
  if (s.who) { S.owner = s.who; S.area = ''; $('fw')._h = ''; $('fa')._h = ''; location.hash = 'tasks'; return; }
  if (s.pros) { const q = D.inquiries.find(x => x.id === +s.pros); return show({ type:'client', id:0, from:q.id, pre:{ name:q.name, contact:q.name, email:q.email, notes:q.body, stage:'Prospect' } }); }
  if (s.go) { location.hash = s.go; return; }
  if (s.stage === 'Prospect') { location.hash = 'prospects'; return; }
  if (s.stage) { S.stage = s.stage; $('fs')._h = ''; if (S.view === 'clients') draw(); else location.hash = 'clients'; return; }
  if (s.do) {
    b.disabled = true;
    try { const r = await acts[s.do](id, b); if (r !== false) { await load(); await drawSec(); await loadHist(); drawBd(); if (dlg?.type === 'me') showMe(); } } catch (x) { oops(x); }
    b.disabled = false;
  }
});
document.addEventListener('change', async e => {
  const ph = /^ph-(face|cover)$/.exec(e.target.id);
  if (ph && e.target.files[0]) { try { $('err').textContent = ''; const d = ph[1] === 'face' ? await shrink(e.target.files[0], 256, 256) : await shrink(e.target.files[0], 1400, 560); await api('me/photo/' + ph[1], 'POST', { data:d }); await load(); showMe(); } catch (x) { oops(x); } return; }
  if (e.target.id !== 'imp' || !e.target.files[0]) return;
  try { const r = await api('import', 'POST', JSON.parse(await e.target.files[0].text())); say(`Imported ${pl(r.clients, 'client')}, ${pl(r.log, 'entry', 'entries')} and ${pl(r.tasks, 'task')}.`); await load(); await drawSec(); }
  catch (x) { say(x instanceof SyntaxError ? 'That is not an S2S records file.' : x.message); }
});
[['q','q'],['pq','pq'],['fs','stage'],['fo','lead'],['fk','kind'],['fc','client'],['fw','owner'],['fa','area'],['fi','cleared'],['nq','nq'],['nc','nc'],['ns','ns']].forEach(([i, k]) => $(i).addEventListener('input', e => { S[k] = e.target.value; draw(); }));
function route() {
  const h = location.hash.slice(1), m = /^client-(\d+)$/.exec(h);
  if (m) { draw(); if (client(+m[1])) show({ type:'view', id:+m[1] }); else say('That client is not on your list. Ask an admin to assign it to you.'); return; }
  S.view = VIEWS.includes(h) ? h : 'today'; draw(); drawSec(); loadHist(); loadTime(); loadBooks(); loadBd();
}
[['hq','hq'],['ha','ha'],['hw','hw']].forEach(([i, k]) => $(i).addEventListener('input', e => { S[k] = e.target.value; drawHist(); }));
addEventListener('hashchange', () => { say(''); if (dlg) { dlg = null; $('dlg').close(); } if (D) route(); });
$('out').href = cfg.logout; $('prof').href = cfg.profile;
load().then(() => { if (!isOwner()) S.owner = D.me.id; route(); beat(); }).catch(e => { $('lead').textContent = 'The dashboard could not load.'; say(e.message); });
setInterval(() => { if (!document.hidden && D) load().catch(e => say(e.message)); }, 30000);
document.addEventListener('visibilitychange', () => { if (!document.hidden && D) load().catch(() => {}); });
})();
