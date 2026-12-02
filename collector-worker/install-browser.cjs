// Installs the collector's browser, Chrome Headless Shell, into collector-worker/chrome/ (not in git).
// It is the only browser the collector uses, on every machine: the browser engine without any desktop parts
// (~280 MB unpacked, versus ~1 GB for the Chromium snap), built for Linux x86_64 and ARM64.
//
//   node collector-worker/install-browser.cjs              download it (needs internet)
//   node collector-worker/install-browser.cjs FILE.zip     install from a zip copied here (server without internet)
//
// The zip for a machine: https://cdn.playwright.dev/builds/cft/<VERSION>/<linux64|linux-arm64>/chrome-headless-shell-<...>.zip
// Needs the `unzip` command (apt install unzip). Then: pm2 restart crm-collector
const { execFileSync } = require('child_process');
const fs = require('fs');
const os = require('os');
const path = require('path');

const VERSION = '159.0.8154.6'; // Chrome for Testing, as built by Playwright (the only builds with Linux ARM64)
const PLATFORM = { x64: 'linux64', arm64: 'linux-arm64' }[process.arch];
if (!PLATFORM || process.platform !== 'linux') {
    console.error(`Chrome Headless Shell is installed for Linux x64/arm64 only (this is ${process.platform}-${process.arch}).`);
    process.exit(1);
}
const name = `chrome-headless-shell-${PLATFORM}`;
const url = `https://cdn.playwright.dev/builds/cft/${VERSION}/${PLATFORM}/${name}.zip`;
const dest = path.join(__dirname, 'chrome');
const exe = path.join(dest, name, 'chrome-headless-shell');

(async () => {
    let zip = process.argv[2];
    let downloaded = false;
    if (!zip) {
        zip = path.join(os.tmpdir(), `${name}-${VERSION}.zip`);
        console.log(`Downloading ${url}`);
        const res = await fetch(url);
        if (!res.ok) throw new Error(`download failed: HTTP ${res.status}`);
        fs.writeFileSync(zip, Buffer.from(await res.arrayBuffer()));
        downloaded = true;
    }
    if (!fs.existsSync(zip)) throw new Error(`not found: ${zip}`);

    fs.rmSync(path.join(dest, name), { recursive: true, force: true }); // replace an older version
    fs.mkdirSync(dest, { recursive: true });
    execFileSync('unzip', ['-q', '-o', zip, '-d', dest], { stdio: 'inherit' });
    if (downloaded) fs.rmSync(zip, { force: true });
    if (!fs.existsSync(exe)) throw new Error(`the zip did not contain ${name}/chrome-headless-shell (wrong platform?)`);
    fs.writeFileSync(path.join(dest, 'VERSION'), `${VERSION} ${PLATFORM}\n`);
    console.log(`Installed: ${exe}`);
    console.log('Check it runs (missing system libraries show here):');
    console.log(`  ${exe} --version`);
})().catch((e) => {
    console.error('Failed:', e.message);
    process.exit(1);
});
