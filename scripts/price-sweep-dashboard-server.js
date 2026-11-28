import fs from 'node:fs';
import http from 'node:http';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const root = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..');
const batchesPath = path.join(root, 'database', 'scraped', 'prod-batches');
const logsPath = path.join(batchesPath, 'logs');
const runnerStatusPath = path.join(root, 'storage', 'logs', 'prod-price-sweep-resume.log');
const port = Number(process.env.PRICE_SWEEP_DASHBOARD_PORT || 8787);
const sweepStartedAt = new Date(2026, 9, 23, 17, 14, 10).getTime();

const page = `<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width,initial-scale=1">
  <meta name="theme-color" content="#101916">
  <title>PCTG · Price Sweep Monitor</title>
  <style>
    :root{color-scheme:dark;--ink:#eff4e9;--muted:#9ba99d;--panel:#17221e;--panel2:#1c2a24;--line:#334239;--lime:#d4fc66;--mint:#8fe3b0;--red:#ff8379;--amber:#f3c76e}
    *{box-sizing:border-box}body{margin:0;background:#101916;color:var(--ink);font-family:ui-sans-serif,system-ui,-apple-system,"Segoe UI",sans-serif;min-height:100vh}
    body:before{content:"";position:fixed;inset:0;pointer-events:none;opacity:.14;background:repeating-linear-gradient(135deg,transparent 0 44px,#b0d4a8 45px,transparent 46px 90px);mask-image:linear-gradient(120deg,#000,transparent 64%)}
    .shell{position:relative;max-width:1180px;margin:auto;padding:36px 26px 64px}.top{display:flex;justify-content:space-between;align-items:center;gap:20px;border-bottom:1px solid var(--line);padding-bottom:22px}.brand{font:700 12px ui-monospace,monospace;letter-spacing:.19em;color:var(--lime);text-transform:uppercase}.updated{font:12px ui-monospace,monospace;color:var(--muted);display:flex;align-items:center;gap:9px}.pulse{width:8px;height:8px;border-radius:50%;background:var(--mint);box-shadow:0 0 14px var(--mint);animation:pulse 1.6s infinite}@keyframes pulse{50%{opacity:.35}}
    h1{font-size:clamp(34px,6vw,68px);line-height:.98;letter-spacing:-.055em;margin:34px 0 12px;font-weight:650}.subtitle{color:var(--muted);max-width:660px;font-size:15px;line-height:1.6}.hero{display:grid;grid-template-columns:1.5fr .8fr;gap:18px;margin:30px 0}.card{background:linear-gradient(145deg,var(--panel2),var(--panel));border:1px solid var(--line);border-radius:14px;padding:24px}.eyebrow{font:11px ui-monospace,monospace;letter-spacing:.15em;text-transform:uppercase;color:var(--muted)}.big{font-size:clamp(40px,6vw,66px);letter-spacing:-.06em;font-variant-numeric:tabular-nums;margin:12px 0 3px}.big span{font-size:24px;color:var(--muted);letter-spacing:-.02em}.meter{height:7px;background:#29352e;border-radius:8px;overflow:hidden;margin:19px 0 10px}.meter i{display:block;height:100%;width:0;background:var(--lime);border-radius:inherit;transition:width .5s ease;box-shadow:0 0 16px #d4fc6670}.hint{font-size:12px;color:var(--muted);line-height:1.5}.kpi{display:grid;grid-template-columns:1fr 1fr;gap:14px;margin-top:18px}.kpi b{display:block;font:600 25px ui-monospace,monospace;color:var(--ink);margin-top:6px}.kpi small{font:10px ui-monospace,monospace;letter-spacing:.1em;color:var(--muted);text-transform:uppercase}.grid{display:grid;grid-template-columns:repeat(4,1fr);gap:12px;margin-bottom:28px}.stat{background:var(--panel);border:1px solid var(--line);border-radius:12px;padding:16px}.stat b{display:block;font:600 25px ui-monospace,monospace;margin-top:8px;font-variant-numeric:tabular-nums}.stat .up{color:var(--mint)}.stat .down{color:var(--red)}
    .section-head{display:flex;justify-content:space-between;align-items:end;margin:30px 0 12px;gap:12px}.section-head h2{margin:0;font-size:18px;letter-spacing:-.02em}.table{border:1px solid var(--line);border-radius:12px;overflow:hidden;background:var(--panel)}.row{display:grid;grid-template-columns:1.1fr 1fr 1.2fr .8fr;gap:12px;align-items:center;padding:14px 17px;border-bottom:1px solid #29362f;font:12px ui-monospace,monospace}.row:last-child{border:0}.row.head{color:var(--muted);font-size:10px;letter-spacing:.13em;text-transform:uppercase;background:#1a2620}.tag{display:inline-flex;align-items:center;gap:7px;color:var(--muted)}.dot{width:7px;height:7px;border-radius:50%;background:#66756a}.tag.running{color:var(--lime)}.tag.running .dot{background:var(--lime);box-shadow:0 0 10px var(--lime)}.tag.complete{color:var(--mint)}.tag.complete .dot{background:var(--mint)}.tag.failed{color:var(--red)}.tag.failed .dot{background:var(--red)}.note{margin-top:18px;padding:14px 16px;border-left:2px solid var(--amber);background:#22271e;color:#bec4b1;font-size:12px;line-height:1.55}.foot{display:flex;justify-content:space-between;gap:16px;margin-top:28px;color:var(--muted);font:11px ui-monospace,monospace}
    @media(max-width:760px){.shell{padding:22px 15px 44px}.hero{grid-template-columns:1fr}.grid{grid-template-columns:1fr 1fr}.row{grid-template-columns:.8fr 1.2fr 1fr;font-size:11px}.row>*:last-child{display:none}.row.head>*:last-child{display:none}.card{padding:19px}.foot{flex-direction:column}}
  </style>
</head>
<body><main class="shell">
  <header class="top"><div class="brand">PCTG / Operations</div><div class="updated"><i class="pulse"></i><span id="connection">Connecting</span><span>·</span><span id="clock">—</span></div></header>
  <h1>Price sweep<br>monitor.</h1><p class="subtitle">Live view of the production catalogue refresh. This page polls local batch logs; prices are written only after retailer availability is confirmed.</p>
  <section class="hero">
    <div class="card"><div class="eyebrow">Current batch · <span id="batchName">—</span></div><div class="big"><span id="batchDone">—</span><span> / </span><span id="batchTotal">—</span></div><div class="meter"><i id="bar"></i></div><div class="hint" id="batchMessage">Waiting for sweep progress…</div></div>
    <div class="card"><div class="eyebrow">Batch sequence</div><div class="big"><span id="doneBatches">0</span><span> / </span><span id="totalBatches">14</span></div><div class="kpi"><div><small>IDs in queue</small><b id="ids">—</b></div><div><small>Run state</small><b id="state">—</b></div></div></div>
  </section>
  <section class="grid">
    <div class="stat"><span class="eyebrow">Price changes</span><b class="up" id="changed">0</b></div><div class="stat"><span class="eyebrow">Unchanged / checked</span><b id="unchanged">0</b></div><div class="stat"><span class="eyebrow">Out of stock</span><b class="down" id="oos">0</b></div><div class="stat"><span class="eyebrow">Fetch failures</span><b class="down" id="failed">0</b></div>
  </section>
  <div class="section-head"><h2>Batch activity</h2><span class="eyebrow">Auto-refresh · 3 sec</span></div><div class="table"><div class="row head"><span>Batch</span><span>Status</span><span>Progress</span><span>Last update</span></div><div id="rows"></div></div>
  <div class="note">This dashboard is served from this PC on loopback only. “IDs in queue” is the batch-file coverage; inactive or recently checked parts may be skipped by the price command.</div>
  <footer class="foot"><span>Source: production sweep logs · write lane: merchant-confirmed</span><span id="stamp">Waiting for first poll</span></footer>
</main>
<script>
const fmt = new Intl.NumberFormat('en-GB');
async function update(){
  try {
    const response=await fetch('/status',{cache:'no-store'}); if(!response.ok)throw new Error('HTTP '+response.status);
    const data=await response.json();
    document.querySelector('#connection').textContent='LIVE';
    document.querySelector('#clock').textContent=new Date().toLocaleTimeString('en-GB');
    document.querySelector('#batchName').textContent=data.currentBatch||'—';
    document.querySelector('#batchDone').textContent=fmt.format(data.currentDone||0);
    document.querySelector('#batchTotal').textContent=fmt.format(data.currentTotal||0);
    document.querySelector('#bar').style.width=(data.currentTotal?Math.min(100,data.currentDone/data.currentTotal*100):0)+'%';
    document.querySelector('#batchMessage').textContent=data.message||'Waiting for sweep progress…';
    document.querySelector('#doneBatches').textContent=fmt.format(data.completedBatches);
    document.querySelector('#totalBatches').textContent=fmt.format(data.totalBatches);
    document.querySelector('#ids').textContent=fmt.format(data.totalIds);
    document.querySelector('#state').textContent=data.state;
    document.querySelector('#changed').textContent=fmt.format(data.changed);
    document.querySelector('#unchanged').textContent=fmt.format(data.unchanged);
    document.querySelector('#oos').textContent=fmt.format(data.outOfStock);
    document.querySelector('#failed').textContent=fmt.format(data.failed);
    document.querySelector('#stamp').textContent='Updated '+new Date(data.updatedAt).toLocaleTimeString('en-GB');
    document.querySelector('#rows').innerHTML=data.batches.map(batch=>'<div class="row"><span>'+batch.name+'</span><span class="tag '+batch.state+'"><i class="dot"></i>'+batch.stateLabel+'</span><span>'+batch.progress+'</span><span>'+batch.updated+'</span></div>').join('');
  } catch(error){document.querySelector('#connection').textContent='RETRYING';document.querySelector('#batchMessage').textContent='Status endpoint unavailable; retrying automatically.';}
}
update();setInterval(update,3000);
</script></body></html>`;

function latestLogFor(batchName) {
  if (!fs.existsSync(logsPath)) return null;
  return fs.readdirSync(logsPath)
    .filter((name) => name.startsWith(`${batchName}-`) && name.endsWith('.log'))
    .map((name) => ({ name, fullPath: path.join(logsPath, name), mtime: fs.statSync(path.join(logsPath, name)).mtimeMs }))
    .filter((entry) => entry.mtime >= sweepStartedAt)
    .sort((a, b) => b.mtime - a.mtime)[0] || null;
}

function readRunText(log) {
  if (!log) return '';
  const files = [log.fullPath, `${log.fullPath}.err`];
  return files.map((file) => {
    try { return fs.readFileSync(file, 'utf8'); } catch { return ''; }
  }).join('\n');
}

function lastMatch(text, regex) {
  let found = null;
  for (const match of text.matchAll(regex)) found = match;
  return found;
}

function getStatus() {
  const batchFiles = fs.readdirSync(batchesPath)
    .filter((name) => /^batch-\d+\.json$/.test(name))
    .sort();
  const batches = batchFiles.map((file) => {
    const name = path.basename(file, '.json');
    const batchFile = path.join(batchesPath, file);
    let idCount = 0;
    try { idCount = JSON.parse(fs.readFileSync(batchFile, 'utf8')).ids.length; } catch {}
    const log = latestLogFor(name);
    const text = readRunText(log);
    const progressMatch = lastMatch(text, /(\d+)\s*\/\s*(\d+)\s*\[/g);
    const isComplete = text.includes('written through PriceIntegrityService::markChecked()');
    const isFailed = text.includes('Every fetch failed') || text.includes('STOPPED:');
    const hasStarted = Boolean(log && (text.includes('Candidates') || progressMatch));
    const state = isFailed ? 'failed' : isComplete ? 'complete' : hasStarted ? 'running' : 'queued';
    const done = progressMatch ? Number(progressMatch[1]) : 0;
    const total = progressMatch ? Number(progressMatch[2]) : 0;
    const priceChanged = lastMatch(text, /price corrected\s*:\s*(\d+)/gi);
    const samePrice = lastMatch(text, /within tolerance:\s*(\d+)/gi);
    const stock = lastMatch(text, /out of stock\s*:\s*(\d+)/gi);
    const failures = lastMatch(text, /failed\s*:\s*(\d+)/gi);
    const noUrl = lastMatch(text, /no source url\s*:\s*(\d+)/gi);
    return {
      name,
      idCount,
      state,
      done,
      total,
      text,
      log,
      changed: priceChanged ? Number(priceChanged[1]) : 0,
      unchanged: samePrice ? Number(samePrice[1]) : 0,
      outOfStock: stock ? Number(stock[1]) : 0,
      failed: failures ? Number(failures[1]) : 0,
      noUrl: noUrl ? Number(noUrl[1]) : 0,
      updated: log ? new Date(log.mtime).toLocaleTimeString('en-GB') : '—',
    };
  });
  const runnerText = fs.existsSync(runnerStatusPath) ? fs.readFileSync(runnerStatusPath, 'utf8') : '';
  const completedBatches = batches.filter((batch) => batch.state === 'complete').length;
  const current = batches.find((batch) => batch.state === 'running') || null;
  const stopped = runnerText.includes('STOPPED:');
  const state = completedBatches === batches.length ? 'DONE' : stopped ? 'STOPPED' : current ? 'RUNNING' : runnerText.includes('first batch verified') ? 'RUNNING' : 'WAITING';
  const currentTotal = current?.total || Number((current?.text.match(/Candidates\s*:\s*(\d+)/) || [])[1] || 0);
  const currentDone = current?.done || 0;
  return {
    updatedAt: new Date().toISOString(),
    totalBatches: batches.length,
    completedBatches,
    totalIds: batches.reduce((sum, batch) => sum + batch.idCount, 0),
    currentBatch: current?.name || (completedBatches === batches.length ? 'All batches complete' : '—'),
    currentDone,
    currentTotal,
    message: current ? `${current.state === 'running' ? 'Merchant-confirmed price checks underway.' : 'Batch active.'} ${current.failed} fetch failures recorded so far.` : stopped ? 'Sweep stopped after a batch error; inspect the batch logs.' : 'Waiting for the next batch to start.',
    changed: batches.reduce((sum, batch) => sum + batch.changed, 0),
    unchanged: batches.reduce((sum, batch) => sum + batch.unchanged, 0),
    outOfStock: batches.reduce((sum, batch) => sum + batch.outOfStock, 0),
    failed: batches.reduce((sum, batch) => sum + batch.failed, 0),
    state,
    batches: batches.map((batch) => ({
      name: batch.name,
      state: batch.state,
      stateLabel: batch.state === 'complete' ? 'complete' : batch.state === 'running' ? 'in progress' : batch.state === 'failed' ? 'failed' : 'queued',
      progress: batch.state === 'complete' ? `${batch.total || batch.idCount} rows finished` : batch.state === 'running' ? `${batch.done} / ${batch.total || currentTotal || '…'}` : `${batch.idCount} IDs`,
      updated: batch.updated,
    })),
  };
}

const server = http.createServer((request, response) => {
  if (request.method !== 'GET') {
    response.writeHead(405).end();
    return;
  }
  if (request.url === '/status') {
    response.writeHead(200, { 'content-type': 'application/json; charset=utf-8', 'cache-control': 'no-store' });
    response.end(JSON.stringify(getStatus()));
    return;
  }
  if (request.url === '/' || request.url === '/index.html') {
    response.writeHead(200, { 'content-type': 'text/html; charset=utf-8', 'cache-control': 'no-store' });
    response.end(page);
    return;
  }
  response.writeHead(404).end();
});

server.listen(port, '127.0.0.1', () => process.stdout.write(`Price sweep dashboard listening on http://127.0.0.1:${port}\n`));
