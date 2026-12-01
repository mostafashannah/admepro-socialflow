// node brand/source/render.js  -> brand/concept/*.png + brand/SocialFlow-Redesign-Demo.pdf
const { chromium } = require('playwright');
const path = require('path'), fs = require('fs');
const SRC = path.join(__dirname, 'concept.html'), OUT = path.join(__dirname, '..', 'concept');
const PAGES = [
 ['dashboard','Dashboard','What needs you today: action list, money, leads and what goes live next.'],
 ['mytasks','My tasks','The designer / writer view: today\'s tasks, a timer, and their own score.'],
 ['posts','All posts & tasks','One board for every client, from copy to scheduled.'],
 ['calendar','My calendar','The month at a glance, coloured by status.'],
 ['client','Client page','Everything about one client: platforms, results, what\'s coming.'],
 ['leads','Leads','Pipeline with owner, next step and one-tap call or message.'],
 ['inbox','Inbox','WhatsApp, Instagram and Messenger in one place, with Sara\'s suggested replies.'],
 ['finance','Finance','Cash in and out, and the invoices to chase.'],
 ['team','Team performance','Who is doing what, on-time rate and who needs help.'],
 ['pro','Pro','Ask the agency assistant; it answers with live data and can act.'],
 ['settings','Settings · Connections','Every client\'s platforms and what needs reconnecting.'],
 ['portal','Client portal (mobile)','What the client sees: approve posts, see results and leads.'],
];
(async () => {
  fs.mkdirSync(OUT, { recursive: true });
  const b = await chromium.launch();
  const p = await b.newPage({ viewport: { width: 1480, height: 1000 }, deviceScaleFactor: 2 });
  await p.goto('file://' + SRC); await p.waitForTimeout(1500);
  for (const [id] of PAGES) await (await p.$('#' + id)).screenshot({ path: path.join(OUT, id + '.png') });
  const wm = 'file://' + path.join(__dirname, '..', 'socialflow', 'socialflow-wordmark-black.svg');
  let html = `<html><head><style>@page{size:A4 landscape;margin:0}body{margin:0;font-family:Inter,Arial,sans-serif}
  .pg{width:297mm;height:210mm;page-break-after:always;padding:12mm 14mm;box-sizing:border-box;display:flex;flex-direction:column}
  .hd{display:flex;align-items:baseline;gap:14px;margin-bottom:6mm}.hd b{font-size:22px}.hd span{color:#757575;font-size:13px}
  .im{flex:1;display:flex;align-items:center;justify-content:center;min-height:0}.im img{max-width:100%;max-height:100%;border:1px solid #E2E2E2;border-radius:8px}</style></head><body>
  <div class="pg" style="justify-content:center"><img src="${wm}" style="height:44px;align-self:flex-start"><div style="font-size:40px;font-weight:700;margin-top:14mm;letter-spacing:-.02em">Redesign concept</div><div style="color:#757575;font-size:16px;margin-top:4mm">12 screens on the real SocialFlow menu: Pro, Dashboard, My work, Clients, CRM, Growth, Finance, Team, Tools.<br>Word logo inside the product, icon only as the favicon. Demo data.</div></div>`;
  PAGES.forEach(([id, t, d], i) => { html += `<div class="pg"><div class="hd"><b>${i + 1}. ${t}</b><span>${d}</span></div><div class="im"><img src="file://${path.join(OUT, id + '.png')}"></div></div>`; });
  html += '</body></html>';
  const tmp = path.join(__dirname, '.deck.html'); fs.writeFileSync(tmp, html);
  await p.goto('file://' + tmp); await p.waitForTimeout(800);
  await p.pdf({ path: path.join(__dirname, '..', 'SocialFlow-Redesign-Demo.pdf'), width: '297mm', height: '210mm', printBackground: true });
  fs.unlinkSync(tmp); await b.close();
})();
