// Google Maps collector worker.
//
// The Laravel app queues runs in PostgreSQL (table scrape_runs, status "queued"). This process picks them up one
// at a time, drives Chrome with Puppeteer, saves businesses straight into the businesses table, and writes
// progress (scrape_runs) and log lines (scrape_logs) that the collector page shows.
//
//   node worker.js            run forever (use pm2 or systemd on the server)
//   node worker.js --once     run the queued run (if any) and exit
//
// Settings come from ../.env (the Laravel app's DB_* values) unless set in the environment.
//   CHROME_PATH   browser to use (default: Puppeteer's own Chrome, then /usr/bin/google-chrome)
//   HEADFUL=1     show the browser window   NICE=15   CPU priority (0-19, higher = yields to other work)
const fs = require('fs');
const os = require('os');
const path = require('path');
const { Pool } = require('pg');
const puppeteer = require('puppeteer');

try { process.loadEnvFile(path.join(__dirname, '..', '.env')); } catch (err) { if (err.code !== 'ENOENT') console.warn('Could not read ../.env:', err.message); }
try { os.setPriority(Number(process.env.NICE ?? 15)); } catch (err) { console.warn('Could not set CPU priority:', err.message); }

const pool = new Pool({
  host: process.env.DB_HOST || '127.0.0.1',
  port: Number(process.env.DB_PORT || 5432),
  database: process.env.DB_DATABASE,
  user: process.env.DB_USERNAME,
  password: process.env.DB_PASSWORD,
  max: 3,
  options: '-c timezone=UTC',
});
const q = (sql, params) => pool.query(sql, params);

const ONCE = process.argv.includes('--once');
const POLL_MS = 3000;
const HEARTBEAT_MS = 15000;
let shuttingDown = false;

const sleep = (ms) => new Promise((r) => setTimeout(r, ms));
const ts = () => new Date().toISOString().replace('T', ' ').slice(0, 19);

/* ------------------------------------------------------------------ */
/*  Run state in the database                                          */
/* ------------------------------------------------------------------ */
class Run {
  constructor(row) {
    Object.assign(this, row);
    this.totals = { saved: 0, skipped: 0, duplicates: 0 };
    this.progress = { current: 0, total: 0, saved: 0, skipped: 0, duplicates: 0 };
    this.stopRequested = false;
  }

  async log(message, level = 'info') {
    console.log(`${ts()} [run ${this.id}] [${level}] ${message}`);
    await q('INSERT INTO scrape_logs (scrape_run_id, level, message) VALUES ($1, $2, $3)', [this.id, level, String(message).slice(0, 2000)])
      .catch((err) => console.error('Could not write log line:', err.message));
  }

  async save() {
    await q(`UPDATE scrape_runs SET progress = $2, totals = $3, current_job = $4, heartbeat_at = now(), updated_at = now() WHERE id = $1`,
      [this.id, JSON.stringify(this.progress), JSON.stringify(this.totals), this.current_job]);
  }

  /** Reads the Stop button (and our own shutdown). */
  async checkStop() {
    if (shuttingDown) return (this.stopRequested = true);
    const { rows } = await q('SELECT stop_requested FROM scrape_runs WHERE id = $1', [this.id]);
    this.stopRequested = !rows[0] || rows[0].stop_requested;
    return this.stopRequested;
  }

  async finish(status, error = null) {
    await q(`UPDATE scrape_runs SET status = $2, error = $3, progress = $4, totals = $5, finished_at = now(), heartbeat_at = now(), updated_at = now() WHERE id = $1`,
      [this.id, status, error, JSON.stringify(this.progress), JSON.stringify(this.totals)]);
  }
}

/** Sleeps for `ms`, but wakes up within a second when Stop is pressed. */
async function interruptibleSleep(run, ms) {
  const end = Date.now() + ms;
  while (Date.now() < end) {
    if (await run.checkStop()) return;
    await sleep(Math.min(1000, end - Date.now()));
  }
}

/* ------------------------------------------------------------------ */
/*  Scraping (same logic as the old Express app)                       */
/* ------------------------------------------------------------------ */
const cleanText = (s) => String(s || '')
  .replace(/[-]/g, '') // Maps icon glyphs (private-use characters)
  .replace(/\s+/g, ' ')
  .trim();
const isValidPhone = (phone) => { const d = String(phone || '').replace(/\D/g, ''); return d.length >= 8 && d.length <= 15; };
const isValidAddress = (a) => !!a && a.trim().length >= 8;
const normalizeMapUrl = (url) => url.split('?')[0]; // the same place always yields the same URL
const isBlocked = (page) => /google\.com\/sorry|recaptcha/i.test(page.url());

async function handleConsent(page) {
  if (!page.url().includes('consent.google')) return;
  const clicked = await page.evaluate(() => {
    const btn = [...document.querySelectorAll('button')].find((b) => /accept all|reject all/i.test(b.innerText));
    if (btn) btn.click();
    return !!btn;
  });
  if (clicked) await page.waitForNavigation({ waitUntil: 'domcontentloaded' }).catch(() => {});
}

// Scrolls the results panel until enough listings are loaded or the list ends.
async function collectListingLinks(run, page, maxResults) {
  const feed = 'div[role="feed"]';
  // A search with a single match opens the place page directly (no results panel).
  const hasFeed = await page.waitForSelector(feed, { timeout: 15000 }).then(() => true).catch(() => false);
  if (!hasFeed) return page.url().includes('/maps/place/') ? [page.url()] : [];

  const links = new Map(); // normalized URL -> original href
  let stagnantRounds = 0;
  // Google loads results in batches and sometimes stalls for a few seconds, so be patient.
  while (links.size < maxResults && stagnantRounds < 8 && !(await run.checkStop())) {
    const found = await page.$$eval(`${feed} a[href*="/maps/place/"]`, (as) => as.map((a) => a.href));
    const before = links.size;
    found.forEach((l) => links.set(normalizeMapUrl(l), l));
    stagnantRounds = links.size === before ? stagnantRounds + 1 : 0;

    const reachedEnd = await page.evaluate(() => /you've reached the end of the list/i.test(document.body.innerText));
    if (reachedEnd) {
      await run.log('Google Maps has no more results for this search.');
      break;
    }
    // Jump to the last loaded card (triggers lazy loading), then scroll the panel to the bottom.
    await page.evaluate((sel) => {
      const el = document.querySelector(sel);
      if (!el) return;
      const cards = el.querySelectorAll('a[href*="/maps/place/"]');
      if (cards.length) cards[cards.length - 1].scrollIntoView({ block: 'end' });
      el.scrollBy(0, el.scrollHeight);
    }, feed);
    await sleep(stagnantRounds > 0 ? 3000 : 2000);
    await run.log(`Loaded ${links.size} listings so far...`);
  }
  return [...links.values()].slice(0, maxResults);
}

async function extractDetails(page) {
  await page.waitForSelector('h1', { timeout: 15000 });
  // Phone/address buttons render slightly after the title; wait briefly but don't fail.
  await page.waitForSelector('button[data-item-id="address"]', { timeout: 5000 }).catch(() => {});
  return page.evaluate(() => {
    const label = (el) => (el ? el.getAttribute('aria-label') || el.innerText || '' : '');
    const name = document.querySelector('h1')?.innerText || '';
    const phoneEl = document.querySelector('button[data-item-id^="phone:tel:"]');
    const addressEl = document.querySelector('button[data-item-id="address"]');
    let phone = label(phoneEl).replace(/^\s*Phone:\s*/i, '');
    if (!phone && phoneEl) phone = phoneEl.getAttribute('data-item-id').replace('phone:tel:', '');
    const address = label(addressEl).replace(/^\s*Address:\s*/i, '');
    return { name, phone, address };
  });
}

/**
 * Saves a business unless one with the same map link or phone (last 10 digits, any format) exists.
 * Returns true if inserted. The unique map_url index settles a race with a manual add.
 */
async function insertBusiness(b) {
  const { rowCount } = await q(`
    INSERT INTO businesses (business_type, district, thana, name, phone, address, map_url, created_at, updated_at)
    SELECT $1::text, $2::text, $3::text, $4::text, $5::text, $6::text, $7::text, now(), now()
    WHERE NOT EXISTS (
      SELECT 1 FROM businesses WHERE map_url = $7::text OR phone_tail = right(regexp_replace($5::text, '[^0-9]', '', 'g'), 10)
    )
    ON CONFLICT (map_url) DO NOTHING`,
  [b.business_type, b.district, b.thana, b.name, b.phone, b.address, b.map_url]);
  return rowCount > 0;
}

async function chromePath() {
  if (process.env.CHROME_PATH) return process.env.CHROME_PATH;
  const bundled = await Promise.resolve().then(() => puppeteer.executablePath()).catch(() => null); // a Promise in Puppeteer 25
  if (bundled && fs.existsSync(bundled)) return bundled;
  for (const p of ['/usr/bin/google-chrome', '/usr/bin/google-chrome-stable', '/usr/bin/chromium', '/usr/bin/chromium-browser', '/snap/bin/chromium',
    // Chrome Headless Shell unpacked into /opt (see deploy/SWITCHOVER.md): much smaller than the Chromium snap
    '/opt/chrome-headless-shell-linux-arm64/chrome-headless-shell', '/opt/chrome-headless-shell-linux64/chrome-headless-shell']) {
    if (fs.existsSync(p)) return p;
  }
  throw new Error('No Chrome found. Install Chrome or Chromium on this machine (e.g. apt install chromium), or set CHROME_PATH.');
}

/** Scrapes one district/thana of a run. */
async function scrapeLocation(run, { district, thana }) {
  const p = (run.progress = { current: 0, total: 0, saved: 0, skipped: 0, duplicates: 0 });
  await run.save();
  const where = `${thana ? thana + ', ' : ''}${district}`;
  let browser;
  try {
    await run.log(`Starting: "${run.business_type}" in ${where} | delay ${run.delay}s | max ${run.max_results} listings`);
    const exe = await chromePath();
    browser = await puppeteer.launch({
      executablePath: exe,
      // Chrome Headless Shell (a small, browser-only build, e.g. on the ARM64 server) runs in Puppeteer's "shell" mode.
      headless: process.env.HEADFUL ? false : /headless[-_]shell/.test(exe) ? 'shell' : true,
      args: [
        '--no-sandbox', '--disable-setuid-sandbox', '--lang=en-US',
        // Cut Chromium's CPU/RAM use: no GPU, no extensions, no background work, small /dev/shm friendly
        '--disable-gpu', '--disable-dev-shm-usage', '--disable-extensions', '--mute-audio', '--disable-background-networking',
        '--disable-sync', '--disable-default-apps', '--no-first-run', '--disable-features=Translate,MediaRouter',
      ],
    });
    const page = await browser.newPage();
    await page.setViewport({ width: 1366, height: 900 });
    // Map tiles, photos, fonts and media are the heaviest part of a Maps page and we only read text.
    await page.setRequestInterception(true);
    page.on('request', (r) => (['image', 'media', 'font'].includes(r.resourceType()) ? r.abort() : r.continue()));
    await page.setExtraHTTPHeaders({ 'Accept-Language': 'en-US,en;q=0.9' });

    const query = `${run.business_type} in ${where}, Bangladesh`;
    await run.log(`Searching Google Maps for "${query}"`);
    await page.goto(`https://www.google.com/maps/search/${encodeURIComponent(query)}?hl=en`, { waitUntil: 'domcontentloaded', timeout: 60000 });
    await handleConsent(page);
    if (isBlocked(page)) {
      await run.log('Google is showing a verification page. Stopping. Wait a while and retry with a longer delay.', 'error');
      return 'blocked';
    }

    const links = await collectListingLinks(run, page, run.max_results);
    p.total = links.length;
    await run.save();
    await run.log(`Found ${links.length} listings to check.`, links.length ? 'info' : 'warn');

    for (let i = 0; i < links.length; i++) {
      if (await run.checkStop()) break;
      p.current = i + 1;
      const n = `[${i + 1}/${links.length}]`;
      try {
        await page.goto(links[i], { waitUntil: 'domcontentloaded', timeout: 60000 });
        if (isBlocked(page)) {
          await run.log('Google is showing a verification page. Stopping to avoid a block. Retry later with a longer delay.', 'error');
          return 'blocked';
        }
        const raw = await extractDetails(page);
        const name = cleanText(raw.name);
        const phone = cleanText(raw.phone).slice(0, 40);
        const address = cleanText(raw.address);
        if (!name || !isValidPhone(phone) || !isValidAddress(address)) {
          p.skipped++; run.totals.skipped++;
          await run.log(`${n} Skipped "${name || 'unknown'}" (missing phone or address)`, 'warn');
        } else if (await insertBusiness({ business_type: run.business_type, district, thana, name, phone, address, map_url: normalizeMapUrl(links[i]) })) {
          p.saved++; run.totals.saved++;
          await run.log(`${n} Saved "${name}" (${phone})`, 'success');
        } else {
          p.duplicates++; run.totals.duplicates++;
          await run.log(`${n} Duplicate, not saved: "${name}"`, 'warn');
        }
      } catch (err) {
        p.skipped++; run.totals.skipped++;
        await run.log(`${n} Error: ${err.message}`, 'error');
      }
      await run.save();
      if (i < links.length - 1 && !run.stopRequested) {
        await run.log(`Waiting ${run.delay}s before the next listing...`);
        await interruptibleSleep(run, run.delay * 1000);
      }
    }
    await run.log(`${run.stopRequested ? 'Stopped' : 'Finished'} ${where}. Saved ${p.saved}, skipped ${p.skipped}, duplicates ${p.duplicates}.`, 'success');
    return 'ok';
  } finally {
    if (browser) await browser.close().catch(() => {});
  }
}

/** Runs every location of a run, one after another (one browser at a time). */
async function execute(run) {
  const heartbeat = setInterval(() => q('UPDATE scrape_runs SET heartbeat_at = now() WHERE id = $1', [run.id]).catch(() => {}), HEARTBEAT_MS);
  try {
    const jobs = run.jobs || [];
    let outcome = 'ok';
    for (run.current_job = 0; run.current_job < jobs.length; run.current_job++) {
      if (await run.checkStop()) break;
      if (jobs.length > 1) await run.log(`--- Queue ${run.current_job + 1}/${jobs.length}: ${jobs[run.current_job].thana ? jobs[run.current_job].thana + ', ' : ''}${jobs[run.current_job].district} ---`);
      outcome = await scrapeLocation(run, jobs[run.current_job]);
      if (outcome === 'blocked') break;
    }
    run.current_job = Math.min(run.current_job, Math.max(0, jobs.length - 1));
    const left = jobs.length - run.current_job - 1;
    const t = run.totals;
    if (run.stopRequested || outcome === 'blocked') {
      if (left > 0) await run.log(`Queue stopped. ${left} remaining location(s) were cancelled.`, 'warn');
      await run.log(`Stopped. Saved ${t.saved}, skipped ${t.skipped}, duplicates ${t.duplicates}.`, 'warn');
      await run.finish(outcome === 'blocked' ? 'failed' : 'stopped', outcome === 'blocked' ? 'Google verification page' : null);
    } else {
      await run.log(`All done. Saved ${t.saved}, skipped ${t.skipped}, duplicates ${t.duplicates}.`, 'success');
      await run.finish('done');
    }
  } catch (err) {
    await run.log(`Collector failed: ${err.message}`, 'error');
    await run.finish('failed', err.message);
  } finally {
    clearInterval(heartbeat);
  }
}

/* ------------------------------------------------------------------ */
/*  Main loop                                                          */
/* ------------------------------------------------------------------ */
/** Takes the oldest queued run (SKIP LOCKED: safe even if a second worker is started by mistake). */
async function claim() {
  const { rows } = await q(`
    UPDATE scrape_runs SET status = 'running', started_at = now(), heartbeat_at = now(), updated_at = now()
    WHERE id = (SELECT id FROM scrape_runs WHERE status = 'queued' ORDER BY id LIMIT 1 FOR UPDATE SKIP LOCKED)
    RETURNING *`);
  return rows[0] ? new Run(rows[0]) : null;
}

/** A run left "running" by a worker that died (crash, reboot) can never finish: close it. */
async function recoverAbandoned() {
  const { rows } = await q(`
    UPDATE scrape_runs SET status = 'failed', error = 'The collector worker stopped while this was running.', finished_at = now(), updated_at = now()
    WHERE status = 'running' AND (heartbeat_at IS NULL OR heartbeat_at < now() - interval '2 minutes') RETURNING id`);
  for (const r of rows) {
    await q('INSERT INTO scrape_logs (scrape_run_id, level, message) VALUES ($1, $2, $3)', [r.id, 'error', 'The collector worker stopped while this was running. Start a new search to continue.']);
    console.warn(`Closed abandoned run ${r.id}`);
  }
}

let lastPrune = 0;
async function pruneLogs() {
  if (Date.now() - lastPrune < 24 * 3600 * 1000) return;
  lastPrune = Date.now();
  const { rowCount } = await q("DELETE FROM scrape_logs WHERE created_at < now() - interval '30 days'");
  if (rowCount) console.log(`Pruned ${rowCount} old log lines.`);
}

async function main() {
  console.log(`${ts()} Collector worker started (database ${process.env.DB_DATABASE} on ${process.env.DB_HOST || '127.0.0.1'}). Chrome: ${await chromePath()}`);
  while (!shuttingDown) {
    try {
      await recoverAbandoned();
      await pruneLogs();
      const run = await claim();
      if (run) await execute(run);
      else if (ONCE) break;
      else await sleep(POLL_MS);
      if (run && ONCE) break;
    } catch (err) {
      console.error(`${ts()} Worker error:`, err.message);
      if (ONCE) break;
      await sleep(10000); // e.g. database down: retry later
    }
  }
  await pool.end();
}

// pm2/systemd stop: finish the current listing, mark the run stopped, then exit.
for (const sig of ['SIGINT', 'SIGTERM']) {
  process.on(sig, () => {
    if (shuttingDown) process.exit(1);
    console.log(`${ts()} ${sig}: stopping after the current listing...`);
    shuttingDown = true;
  });
}

main().catch((err) => { console.error(err); process.exit(1); });
