// node brand/source/render-portal.js -> features-img/*.webp (new-design screenshots for features.html)
const { chromium } = require('playwright');
const path = require('path'), fs = require('fs');
const OUT = path.join(__dirname, '..', '..', 'features-img');
const toWebp = async (page, pngPath, webpPath) => {
  const b64 = fs.readFileSync(pngPath).toString('base64');
  const data = await page.evaluate(async (src) => {
    const img = new Image(); img.src = src; await img.decode();
    const c = document.createElement('canvas'); c.width = img.width; c.height = img.height;
    c.getContext('2d').drawImage(img, 0, 0); return c.toDataURL('image/webp', 0.86);
  }, 'data:image/png;base64,' + b64);
  fs.writeFileSync(webpPath, Buffer.from(data.split(',')[1], 'base64')); fs.unlinkSync(pngPath);
};
(async () => {
  const b = await chromium.launch();
  const p = await b.newPage({ viewport: { width: 1480, height: 1000 }, deviceScaleFactor: 2 });
  const jobs = [['portal.html', ['p_dashboard','p_approve','p_posts','p_insights','p_leads','p_inbox','pm_dashboard','pm_approve','pm_posts','pm_insights','pm_leads']],
                ['concept.html', [['calendar','calendar'],['client','client_page'],['settings','settings_connections']]]];
  for (const [file, ids] of jobs) {
    await p.goto('file://' + path.join(__dirname, file)); await p.waitForTimeout(1200);
    for (const it of ids) { const [id, name] = Array.isArray(it) ? it : [it, it];
      const png = path.join(OUT, name + '.png'); await (await p.$('#' + id)).screenshot({ path: png });
      await toWebp(p, png, path.join(OUT, name + '.webp')); }
  }
  // phone shot of the client page used in the mobile section
  await p.goto('file://' + path.join(__dirname, 'portal.html')); await p.waitForTimeout(800);
  const png = path.join(OUT, 'm_client.png'); await (await p.$('#pm_dashboard')).screenshot({ path: png }); await toWebp(p, png, path.join(OUT, 'm_client.webp'));
  await b.close();
})();
