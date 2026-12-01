// Puts the native packages for every server platform into .npm-cache/ (the offline npm cache in git).
//
// Packages such as rolldown, Tailwind's oxide and lightningcss ship one binary per platform. npm only downloads the
// one for the machine it runs on, and an offline `npm ci` silently skips a platform whose binary is not in the
// cache (the build then fails with "Cannot find native binding"). The server is Linux ARM64, a PC usually x86_64,
// so after adding or updating JavaScript packages run (needs internet once):
//
//   node deploy/npm-cache-platforms.cjs
//   git add .npm-cache
const { execFileSync } = require('child_process');
const fs = require('fs');
const path = require('path');

const root = path.join(__dirname, '..');
const PLATFORMS = [
    { os: 'linux', cpu: 'arm64', libc: 'glibc' }, // the server
    { os: 'linux', cpu: 'x64', libc: 'glibc' }, // PCs and GitLab CI
];

const wanted = new Map(); // "name@version" -> integrity (sha512-...) from the lock file
for (const lock of ['package-lock.json', 'collector-worker/package-lock.json']) {
    const { packages = {} } = require(path.join(root, lock));
    for (const [where, p] of Object.entries(packages)) {
        if (!p.os && !p.cpu) continue; // not platform-specific
        const fits = PLATFORMS.some((t) => (!p.os || p.os.includes(t.os)) && (!p.cpu || p.cpu.includes(t.cpu)) && (!p.libc || p.libc.includes(t.libc)));
        if (fits) wanted.set(`${where.replace(/^.*node_modules\//, '')}@${p.version}`, p.integrity);
    }
}

// npm's cache keeps a tarball at _cacache/content-v2/sha512/<hex of the integrity hash>.
const cached = (integrity) => {
    const hex = Buffer.from(String(integrity).replace(/^sha512-/, ''), 'base64').toString('hex');
    return hex.length === 128 && fs.existsSync(path.join(root, '.npm-cache/_cacache/content-v2/sha512', hex.slice(0, 2), hex.slice(2, 4), hex.slice(4)));
};

let added = 0;
for (const [spec, integrity] of [...wanted].sort()) {
    if (cached(integrity)) { // re-adding would only rewrite the cache index (git noise)
        console.log('already cached:', spec);
        continue;
    }
    execFileSync('npm', ['cache', 'add', spec, '--offline=false'], { cwd: root, stdio: ['ignore', 'ignore', 'inherit'] });
    if (!cached(integrity)) throw new Error(`${spec}: downloaded, but not with the integrity in the lock file`);
    console.log('added:         ', spec);
    added++;
}
console.log(added ? `${added} added. Now: git add .npm-cache` : 'Nothing to add: every platform package is cached.');
