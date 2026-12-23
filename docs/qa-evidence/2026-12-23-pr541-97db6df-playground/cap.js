const { chromium } = require('/Users/handl/.npm/_npx/9833c18b2d85bc59/node_modules/playwright');
const fs = require('fs');
const [tag, base, dir, sha] = process.argv.slice(2);
(async () => {
  const b = await chromium.launch({ executablePath: '/Applications/Google Chrome.app/Contents/MacOS/Google Chrome' });
  const p = await b.newPage({ viewport: { width: 1440, height: 900 } });
  const bar = await b.newPage();
  const out = {};
  const dash = '/wp-admin/index.php', act = '/wp-admin/admin.php?page=handl-aicac-activity';
  // [name, state to apply, path, caption]
  const steps = [
    ['1-demo-widget', '', dash, 'Demo on, logging off, setup unfinished'],
    ['2-demo-activity', '', act, 'Demo on, logging off, setup unfinished'],
    ['3-removed', 'remove', dash, 'sample data removed, setup unfinished'],
    ['4-real-unfinished', 'real', dash, 'real denies, logging on, setup unfinished'],
    ['5-real-finished', 'finish', dash, 'real denies, logging on, setup finished'],
    ['6-real-off', 'realoff', dash, 'real denies, logging off, setup finished'],
    ['7-demo-finished', 'demo', dash, 'Demo on, logging off, setup finished'],
    ['8-demo-logging-on', 'demolog', dash, 'Demo on, logging ON, setup finished'],
    ['9-demo-on-plus-real', 'demomix', dash, 'Demo on, logging ON, one real deny added'],
    ['10-dismissed', 'dismiss', dash, 'Demo on, logging ON, one real deny, Quick setup dismissed'],
  ];
  for (const [name, state, path, caption] of steps) {
    if (state) await p.goto(base + dash + '?qa=' + state, { waitUntil: 'load' });
    await p.goto(base + path, { waitUntil: 'load' });
    await p.waitForTimeout(1500);
    const w = p.locator('#handl_aicac_dashboard, .postbox[id*="aicac"]').first();
    if (path === dash) await w.evaluate(e => e.scrollIntoView({ block: 'center' }));
    out[name] = await p.evaluate(() => ({
      adminbar: document.querySelector('#wp-admin-bar-handl-aicac-adminbar > a')?.innerText,
      widget: document.querySelector('.handl-aicac-dash-widget')?.innerText || null,
      setupHref: [...document.querySelectorAll('.handl-aicac-dash-widget a')].find(a => a.innerText.includes('setup not finished'))?.getAttribute('href') || null,
      phpNotice: /(Warning|Fatal error|Deprecated|Notice):\s.+ on line/.test(document.body.innerText),
    }));
    const png = (await p.screenshot()).toString('base64');
    const d = await bar.evaluate(async ([d, label]) => {
      const i = new Image(); i.src = 'data:image/png;base64,' + d; await i.decode();
      const c = document.createElement('canvas'); c.width = i.width; c.height = i.height + 32;
      const x = c.getContext('2d'); x.drawImage(i, 0, 0); x.fillStyle = '#000'; x.fillRect(0, i.height, i.width, 32);
      x.fillStyle = '#fff'; x.font = '15px Menlo, monospace'; x.textBaseline = 'middle'; x.fillText(label, 12, i.height + 16);
      return c.toDataURL('image/png').split(',')[1];
    }, [png, `${tag} ${sha} | ${name} | 1440x900 | ${caption}`]);
    fs.writeFileSync(`${dir}/${tag}-${name}.png`, Buffer.from(d, 'base64'));
  }
  // Follow the setup link once.
  await p.goto(base + dash + '?qa=demo', { waitUntil: 'load' });
  if (tag === 'pr') {
    await p.goto(base + '/wp-admin/admin.php?page=handl-aicac&handl_aicac_onboard=1', { waitUntil: 'load' });
    out.setupLinkShowsWizard = await p.evaluate(() => /Quick setup/.test(document.body.innerText));
  }
  fs.writeFileSync(`${dir}/${tag}.json`, JSON.stringify(out, null, 1));
  console.log(JSON.stringify(out, null, 1));
  await b.close();
})();
