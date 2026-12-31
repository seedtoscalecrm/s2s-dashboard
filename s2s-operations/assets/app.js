(() => {
'use strict';
const cfg = JSON.parse(document.body.dataset.cfg);
const $ = i => document.getElementById(i);
const esc = s => String(s ?? '').replace(/[&<>"']/g, c => '&#' + c.charCodeAt(0) + ';');
const STAGES = [['Active','active'],['Prospect','prospect'],['On hold','hold'],['Past','past'],['To confirm','confirm']];
const TS = ['To do','Doing','Waiting on client','Done'], CH = ['Email','Call','WhatsApp','Meeting','Social message','Other'];
const VIEWS = ['today','clients','prospects','replies','tasks','inquiries','history','team','time','security'];
let D = null, sec = null, dlg = null, raw = '';
const S = { view:'today', q:'', pq:'', stage:'', lead:0, kind:'', client:0, owner:'', area:'', cleared:'', hq:'', ha:'', hw:'' };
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
const boss = () => D.me.role !== 'staff', isOwner = () => D.me.role === 'owner';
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
  if (!isOwner() && S.view === 'security' || !boss() && ['team','time'].includes(S.view)) S.view = 'today';
  VIEWS.forEach(v => $('v-' + v).hidden = v !== S.view);
  document.querySelectorAll('nav a[href]').forEach(a => a.hash === '#' + S.view ? a.setAttribute('aria-current', 'page') : a.removeAttribute('aria-current'));
  document.querySelectorAll('.own').forEach(n => n.hidden = !isOwner());
  document.querySelectorAll('.bossy').forEach(n => n.hidden = !boss());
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
  put('tlist', TS.map(x => { const l = tk.filter(t => t.status === x); return `<div><h3>${x} <span>${l.length}</span></h3>${l.map(card).join('') || '<p class="empty">None</p>'}</div>`; }).join(''), '');
  if (boss()) put('plist', D.people.map(p => `<div class="row"><div><p>${av(p.id, 'sm')}<b>${esc(p.name)}</b> <span class="pill">${p.role === 'owner' ? 'Owner' : p.role === 'manager' ? 'Admin' : 'Staff'}</span> ${p.off ? '<span class="bad small">Switched off</span>' : p.pending ? '<span class="mut small">Invited, has not set a password yet</span>' : ''}</p><p class="small mut">${esc(p.email)}</p><p class="small">${p.role !== 'staff' ? 'Sees every client. ' : ''}${p.clients.map(client).filter(Boolean).map(c => esc(c.name)).join(', ') || (p.role === 'staff' ? 'No clients assigned yet' : '')}</p></div><div class="act">${p.role === 'owner' || !isOwner() ? '' : (p.pending && !p.off ? `<button data-do="invite" data-id="${p.id}">Resend invitation</button>` : '') + `<button data-open="person" data-id="${p.id}">Change access</button><button data-do="${p.off ? 'on' : 'off'}" data-id="${p.id}">${p.off ? 'Switch back on' : 'Switch off'}</button>`}</div></div>`).join(''), '');
  faces();
}
async function loadHist() {
  if (!D || S.view !== 'history') return;
  try { H = await api('history'); drawHist(); } catch (e) { say(e.message); }
}
const KIND = { tasks:'Task', inquiries:'Inquiry', log:'Reply or update', comments:'Comment', clients:'Client' };
function drawHist() {
  sel('hw', opts([...new Map(H.map(h => [h.user_id, h.who]))], S.hw, 'Anyone'));
  const q = S.hq.toLowerCase(), r = H.filter(h => (!S.ha || h.action === S.ha) && (S.hw === '' || h.user_id === +S.hw) && (!q || [h.title, h.details, h.client, h.who].join(' ').toLowerCase().includes(q)));
  put('hlist', r.slice(0, 300).map(h => `<div class="row"><div><p><span class="pill${h.action === 'Cleared' ? ' confirm' : ''}">${esc(h.action)}</span> <b>${esc(h.title || h.details.slice(0, 160))}</b></p>${h.title && h.details ? `<p class="small pre">${esc(h.details.slice(0, 400))}</p>` : ''}<p class="small mut">${KIND[h.kind]}${h.client && h.kind !== 'clients' ? ', ' + esc(h.client) : ''}</p><p class="small"><b>${esc(h.who)}</b>, ${when(h.created_at)}</p></div><div class="act">${h.back ? `<button data-do="${h.kind === 'tasks' ? 'reopen' : 'unclearq'}" data-id="${h.ref_id}">Bring back</button>` : ''}</div></div>`).join('') + (r.length > 300 ? `<p class="empty">Showing the latest 300 of ${r.length}. Search to find older ones.</p>` : ''), H.length ? 'Nothing matches that.' : 'Nothing here yet.');
}
/* ---- time: owner and admins ---- */
const hm = s => { const m = Math.round(s / 60); return m < 60 ? m + ' min' : Math.floor(m / 60) + ' h ' + (m % 60 ? m % 60 + ' min' : ''); };
async function loadTime() {
  if (!D || !boss() || S.view !== 'time') return;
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
  if (!$('code')?.value && !$('ikey')?.textContent && !['dlink','repo'].includes(document.activeElement?.id)) put('checks',
    row(sec.two_step, 'Two-step sign-in', sec.recovery ? 'Off because recovery mode is on. Remove the S2S_OPS_RECOVERY line from wp-config.php.' : sec.two_step ? 'Everyone needs a password and a code.' : sec.plugin ? `We email a code to ${esc(sec.my_email)} to prove codes arrive, then turn it on for everyone.` : 'Turn on the Two Factor plugin in WordPress.', !sec.two_step && sec.plugin && !sec.recovery ? '<div class="code"><button class="go" data-do="sendcode">Email me a code</button><input id="code" inputmode="numeric" autocomplete="one-time-code" placeholder="Code" aria-label="Code from the email"><button data-do="confirm">Turn on</button></div>' : '')
    + row(sec.https, 'Secure connection', sec.https ? 'Everything sent to and from this site is encrypted.' : 'Turn on SSL and HTTPS for this site in SiteGround.')
    + row(!sec.other_admins.length, 'One owner', sec.other_admins.length ? 'Other administrator accounts exist: ' + sec.other_admins.map(esc).join(', ') + '. They cannot sign in here, but delete them in WordPress.' : 'You are the only administrator.')
    + row(true, 'Your password', `It cannot be reset by email, so nobody can change it from an inbox. Your sign-in codes go to ${esc(sec.my_email)}.`)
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
  person:[['name','Name','text'],['email','Work email','email'],['role','Role',[['staff','Staff: assigned clients only'],['manager','Admin: every client, assigning and time']],1]] };
const COL = { client:'clients', log:'log', task:'tasks', person:'people', inquiry:'inquiries' };
function show(d) {
  if (d.type === 'me') { dlg = d; return showMe(); }
  const old = d.id ? (['view','team'].includes(d.type) ? D.clients : D[COL[d.type]]).find(x => x.id === d.id) : null;
  if (d.id && !old) { if (dlg) shut(); return; }
  dlg = d;
  if (d.type === 'view') {
    $('dt').textContent = old.name;
    const L = D.log.filter(l => l.client_id === d.id), C = D.comments.filter(c => c.client_id === d.id), T = [...openTasks(), ...D.tasks.filter(t => t.status === 'Done')].filter(t => t.client_id === d.id);
    const fact = (k, v) => v ? `<dt>${k}</dt><dd class="pre">${esc(v)}</dd>` : '', names = D.people.filter(p => p.id !== D.me.id && sees(p, d.id));
    $('body').innerHTML = pill(old.stage) + `<dl class="facts">${fact('Lead', old.lead_id && who(old.lead_id)) + fact('Services', old.services) + fact('Industry', old.industry) + fact('Contact', old.contact) + fact('Email', old.email) + fact('Notes', old.notes) + fact('Team', old.people.map(who).join(', ') || 'No one assigned yet') + (old.link ? `<dt>Files</dt><dd>${link(old.link)}</dd>` : '')}</dl><div class="foot"><button class="go" data-open="log" data-c="${d.id}">Log a reply or update</button><button data-open="task" data-c="${d.id}">Add task</button>${boss() ? `<button data-open="team" data-id="${d.id}">Assign people</button>` : ''}<button data-open="client" data-id="${d.id}">Edit client</button></div>`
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
    if (d.type === 'task' && !old) v.area = d.c ? 'Client work' : 'Other';
    $('dt').textContent = d.type === 'person' ? (old ? 'Change access for ' + old.name : 'Add staff') : (old ? 'Edit ' : d.type === 'log' ? 'Log a ' : 'Add ') + { client:'client', log: old ? 'entry' : 'reply or update', task:'task', inquiry:'inquiry' }[d.type];
    const fields = F[d.type].filter(f => !(d.type === 'client' && f[0] === 'lead_id' && !boss()) && !(d.type === 'person' && old && f[0] !== 'role'));
    $('body').innerHTML = '<form class="f" novalidate>' + fields.map(([k, l, t, full]) => {
      const id = 'f-' + k, x = v[k] ?? '';
      if (t === 'check') return `<label class="ck full"><input type="checkbox" id="${id}"${x ? ' checked' : ''}>${l}</label>`;
      const c = t === 'area' ? `<textarea id="${id}">${esc(x)}</textarea>` : Array.isArray(t) ? `<select id="${id}">${opts(t, x)}</select>`
        : t === 'lead' ? `<select id="${id}">${opts(pOpts(), x, 'Not set')}</select>`
        : t === 'anyone' ? `<select id="${id}">${opts(pOpts(() => true, true), x, 'No one assigned yet')}</select>`
        : t === 'owner' ? `<select id="${id}">${opts(pOpts(p => boss() || p.id === x || sees(p, v.client_id), true), x, 'No one assigned yet')}</select>`
        : t === 'client' ? `<select id="${id}"${d.type === 'log' && old ? ' disabled' : ''}>${opts(D.clients.map(c => [c.id, c.name]), x, d.type === 'task' ? 'S2S internal' : 'Choose a client')}</select>` : `<input id="${id}" type="${t}" value="${esc(x)}"${t === 'email' ? ' autocomplete="off"' : ''}>`;
      return `<label${full ? ' class="full"' : ''}>${l}${c}</label>`;
    }).join('') + (d.type === 'person' ? `<fieldset class="pick" id="pick"><legend>Clients they can see</legend>${D.clients.map(c => `<label><input type="checkbox" value="${c.id}"${old?.clients.includes(c.id) ? ' checked' : ''}>${esc(c.name)}</label>`).join('') || 'No clients yet.'}</fieldset>` : '')
      + `</form><p class="bad" id="err" role="alert"></p><div class="foot"><button class="go" id="save">${d.type === 'person' && !old ? 'Add and send invitation' : 'Save'}</button>${old && d.type !== 'person' && (d.type === 'client' ? isOwner() : d.type === 'inquiry' ? boss() : boss() || old.user_id === D.me.id) ? '<button class="txt bad" id="del">Delete</button>' : ''}</div>`;
    const role = () => { if ($('pick')) $('pick').hidden = $('f-role').value === 'manager'; }; role(); $('f-role')?.addEventListener('change', role);
    if (d.type === 'task') $('f-client_id').addEventListener('change', e => { const c = +e.target.value, was = $('f-owner_id').value; $('f-owner_id').innerHTML = opts(pOpts(p => boss() || sees(p, c), true), was, 'No one assigned yet'); });
  }
  if (!$('dlg').open) $('dlg').showModal();
  faces();
}
function shut() { dlg = null; if ($('dlg').open) $('dlg').close(); if (/^#client-/.test(location.hash)) history.replaceState(null, '', '#' + S.view); draw(); }
$('dlg').addEventListener('close', () => { if (dlg) shut(); });
const oops = e => { if ($('err')) { $('err').textContent = e.message; $('err').className = 'bad'; } else say(e.message); };

async function save(b) {
  const d = dlg, v = {}, old = d.id && d.type !== 'team' ? D[COL[d.type]].find(x => x.id === d.id) : null;
  F[d.type].forEach(([k, , t]) => { const n = $('f-' + k); if (!n || n.disabled) return; const x = t === 'check' ? (n.checked ? 1 : 0) : /_id$/.test(k) ? +n.value : n.value.trim(); if (!old || x !== old[k]) v[k] = x; });
  if (d.type === 'team') { v.lead_id = +$('f-lead').value; v.people = [...$('pick').querySelectorAll('input:checked')].map(n => +n.value); }
  if (d.type === 'main') v.ids = [...$('pick').querySelectorAll('input:checked')].map(n => +n.value);
  if (d.type === 'person') v.clients = [...$('pick').querySelectorAll('input:checked')].map(n => +n.value);
  const label = b.textContent; b.disabled = true; b.textContent = 'Saving…'; $('err').textContent = '';
  try {
    const r = Object.keys(v).length ? await api(d.type === 'main' ? 'main-clients' : d.type === 'team' ? 'clients/' + d.id + '/team' : COL[d.type] + (d.id ? '/' + d.id : ''), 'POST', v) : {};
    if (d.from) await api('inquiries/' + d.from, 'POST', { cleared:1 });
    await load().catch(() => {});
    if (dlg !== d) return;
    if (d.back && client(d.back)) show({ type:'view', id:d.back }); else shut();
    if (r.told) say(r.told); if (d.type === 'person' && !d.id) say(r.invited ? 'Added. Their invitation is on its way.' : 'Added, but the invitation email did not send. Fix email sending, then select Resend invitation.');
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
  drive: async () => { await api('drive', 'POST', { link:$('dlink').value.trim() }); say('Google Drive link saved.'); },
  intake: async (id, b) => { if (sec.intake && !sure(b, 'Tap again to replace the old key')) return false; const r = await api('intake-key', 'POST'); $('ikey').textContent = 'Address: ' + r.url + '\nHeader: X-S2S-Key\nKey: ' + r.key + '\nCopy it now. It is not shown again.'; return false; },
  move: (id, b) => api('tasks/' + id, 'POST', { status:b.dataset.to }),
  win: async id => { const c = client(id); await api('clients/' + id, 'POST', { stage:'Active' }); say(c.name + ' is now a main client. Open it to assign people.'); },
  done: id => api('tasks/' + id, 'POST', { status:'Done' }),
  reopen: id => api('tasks/' + id, 'POST', { status:'To do' }),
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
document.addEventListener('submit', e => { e.preventDefault(); if (dlg && $('save')) save($('save')); else if (dlg?.type === 'me') document.querySelector('[data-do=callme]').click(); });
document.addEventListener('click', async e => {
  const b = e.target.closest('button'); if (!b || !D) return;
  const s = b.dataset, id = +s.id || 0;
  if (b.id === 'x') return shut();
  if (b.id === 'save') { e.preventDefault(); return save(b); }
  if (b.id === 'del') { if (!sure(b, 'Tap again to delete for everyone')) return; try { await api(COL[dlg.type] + '/' + dlg.id, 'DELETE'); shut(); await load(); } catch (x) { oops(x); } return; }
  if (s.theme) { try { await api('me', 'POST', { theme:s.theme }); await load(); showMe(); } catch (x) { oops(x); } return; }
  if (s.at) { const t = $('cbody'); t.value += (t.value && !/\s$/.test(t.value) ? ' ' : '') + '@' + s.at + ' '; t.focus(); return; }
  if (s.open) return show({ type:s.open, id, c:+s.c || 0, back: dlg?.type === 'view' && s.open !== 'view' ? dlg.id : 0 });
  if (s.who) { S.owner = s.who; S.area = ''; $('fw')._h = ''; $('fa')._h = ''; location.hash = 'tasks'; return; }
  if (s.pros) { const q = D.inquiries.find(x => x.id === +s.pros); return show({ type:'client', id:0, from:q.id, pre:{ name:q.name, contact:q.name, email:q.email, notes:q.body, stage:'Prospect' } }); }
  if (s.go) { location.hash = s.go; return; }
  if (s.stage === 'Prospect') { location.hash = 'prospects'; return; }
  if (s.stage) { S.stage = s.stage; $('fs')._h = ''; if (S.view === 'clients') draw(); else location.hash = 'clients'; return; }
  if (s.do) {
    b.disabled = true;
    try { const r = await acts[s.do](id, b); if (r !== false) { await load(); await drawSec(); await loadHist(); if (dlg?.type === 'me') showMe(); } } catch (x) { oops(x); }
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
[['q','q'],['pq','pq'],['fs','stage'],['fo','lead'],['fk','kind'],['fc','client'],['fw','owner'],['fa','area'],['fi','cleared']].forEach(([i, k]) => $(i).addEventListener('input', e => { S[k] = e.target.value; draw(); }));
function route() {
  const h = location.hash.slice(1), m = /^client-(\d+)$/.exec(h);
  if (m) { draw(); if (client(+m[1])) show({ type:'view', id:+m[1] }); else say('That client is not on your list. Ask an admin to assign it to you.'); return; }
  S.view = VIEWS.includes(h) ? h : 'today'; draw(); drawSec(); loadHist(); loadTime();
}
[['hq','hq'],['ha','ha'],['hw','hw']].forEach(([i, k]) => $(i).addEventListener('input', e => { S[k] = e.target.value; drawHist(); }));
addEventListener('hashchange', () => { say(''); if (dlg) { dlg = null; $('dlg').close(); } if (D) route(); });
$('out').href = cfg.logout; $('prof').href = cfg.profile;
load().then(() => { if (!isOwner()) S.owner = D.me.id; route(); beat(); }).catch(e => { $('lead').textContent = 'The dashboard could not load.'; say(e.message); });
setInterval(() => { if (!document.hidden && D) load().catch(e => say(e.message)); }, 30000);
document.addEventListener('visibilitychange', () => { if (!document.hidden && D) load().catch(() => {}); });
})();
