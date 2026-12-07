import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { randomUUID } from 'node:crypto';
import { once } from 'node:events';
import { mkdtemp, readFile, rm } from 'node:fs/promises';
import { createServer, request as httpRequest } from 'node:http';
import { tmpdir } from 'node:os';
import path from 'node:path';
import { setTimeout as delay } from 'node:timers/promises';
import { fileURLToPath } from 'node:url';
import { chromium } from '@playwright/test';
import { startSyncAgent } from '../sync/agent.mjs';

const root = fileURLToPath(new URL('../', import.meta.url));
const temp = await mkdtemp(path.join(tmpdir(), 'agelto-proxy-sync-'));
const db = path.join(temp, 'jobs.sqlite');
const binary = path.join(root, 'target/release/agelto-desktop-worker');
const extensionPath = path.join(root, 'extension');
const extId = 'decojboedmjojiohafogfjiginklijdh';
const cli = (...args) => JSON.parse(execFileSync(binary, ['--db', db, ...args], { encoding: 'utf8' }));

// 1. Local target echo server (shows which proxy forwarded the request, or 'direct').
const targetHits = [];
const targetServer = createServer((req, res) => {
    const via = req.headers['x-test-proxy'] || 'direct';
    targetHits.push(via);
    res.writeHead(200, { 'Content-Type': 'application/json' });
    res.end(JSON.stringify({ via, ok: true }));
});
targetServer.listen(0, '127.0.0.1');
await once(targetServer, 'listening');
const targetPort = targetServer.address().port;
const targetUrl = `http://127.0.0.1:${targetPort}/probe`;

// 2. Helper to create an authenticated HTTP forward proxy.
async function startProxy(name, username, password) {
    let expected = 'Basic ' + Buffer.from(`${username}:${password}`).toString('base64');
    const authFailures = [];
    const srv = createServer((req, res) => {
        if (req.headers['proxy-authorization'] !== expected) {
            authFailures.push(req.headers['proxy-authorization'] || 'none');
            res.writeHead(407, {
                'Proxy-Authenticate': `Basic realm="${name}"`,
                'Connection': 'close',
            });
            res.end('Proxy auth required');
            return;
        }
        const upstreamUrl = new URL(req.url);
        const upstream = httpRequest(
            {
                hostname: upstreamUrl.hostname,
                port: upstreamUrl.port || 80,
                path: upstreamUrl.pathname + upstreamUrl.search,
                method: req.method,
                headers: { ...req.headers, 'x-test-proxy': name },
            },
            upRes => {
                res.writeHead(upRes.statusCode || 502, upRes.headers);
                upRes.pipe(res);
            },
        );
        upstream.on('error', () => {
            if (!res.headersSent) res.writeHead(502);
            res.end();
        });
        req.pipe(upstream);
    });
    srv.on('clientError', (_, socket) => socket.destroy());
    srv.listen(0, '127.0.0.1');
    await once(srv, 'listening');
    return {
        server: srv,
        port: srv.address().port,
        authFailures,
        setCredentials(u, p) {
            expected = 'Basic ' + Buffer.from(`${u}:${p}`).toString('base64');
        },
    };
}

const proxy1 = await startProxy('proxy-1', 'user1', 'secret-pass-1');
const proxy2 = await startProxy('proxy-2', 'user2', 'secret-pass-2');

// 3. Controlled mock Agelto server implementing /api/desktop/v1/{config,ack,captures}
const token = 'test-workstation-token';
const workstationId = randomUUID();
const route1Id = randomUUID();
const route2Id = randomUUID();
const route3Id = randomUUID();
let serverProfiles = [];
const serverAcks = new Map();
let dropNextAck = false;
let forceUnauthorized = false;

const syncServer = createServer(async (req, res) => {
    if (forceUnauthorized || req.headers.authorization !== 'Bearer ' + token) {
        res.writeHead(401).end(JSON.stringify({ error: 'Unauthorized' }));
        return;
    }
    const chunks = [];
    for await (const c of req) chunks.push(c);
    const body = chunks.length ? JSON.parse(Buffer.concat(chunks).toString('utf8')) : null;

    if (req.method === 'GET' && req.url === '/api/desktop/v1/config') {
        res.writeHead(200, { 'Content-Type': 'application/json', 'Cache-Control': 'no-store' });
        res.end(JSON.stringify({ workstation_id: workstationId, profiles: serverProfiles }));
        return;
    }
    if (req.method === 'POST' && req.url === '/api/desktop/v1/ack') {
        if (dropNextAck) {
            dropNextAck = false;
            res.writeHead(500).end(JSON.stringify({ error: 'simulated ack loss' }));
            return;
        }
        serverAcks.set(body.profile, body);
        res.writeHead(200, { 'Content-Type': 'application/json' });
        res.end(JSON.stringify({ stale: false, ...body }));
        return;
    }
    if (req.method === 'POST' && req.url === '/api/desktop/v1/captures') {
        res.writeHead(200, { 'Content-Type': 'application/json' });
        res.end(JSON.stringify({ accepted: true, duplicate: false }));
        return;
    }
    res.writeHead(404).end();
});
syncServer.listen(0, '127.0.0.1');
await once(syncServer, 'listening');
const serverUrl = `http://127.0.0.1:${syncServer.address().port}`;

async function launchProfile(name) {
    const dir = path.join(temp, 'jobs.profiles', name, 'data');
    const browser = await chromium.launchPersistentContext(dir, {
        executablePath: '/usr/bin/yandex-browser',
        headless: false,
        chromiumSandbox: true,
        timeout: 20000,
        ignoreDefaultArgs: ['--disable-extensions'],
        env: {
            ...process.env,
            XDG_CONFIG_HOME: path.dirname(dir),
            GDK_BACKEND: 'x11',
            GTK_USE_PORTAL: '0',
            DBUS_SESSION_BUS_ADDRESS: 'unix:path=' + path.join(temp, 'isolated-bus-' + name),
        },
        args: [
            '--ozone-platform=x11',
            '--disable-background-networking',
            '--enable-unsafe-extension-debugging',
        ],
    });
    const cdp = await browser.browser().newBrowserCDPSession();
    assert.equal((await cdp.send('Extensions.loadUnpacked', { path: extensionPath })).id, extId);
    await cdp.detach();
    const panel = await browser.newPage();
    await panel.goto(`chrome-extension://${extId}/popup.html`);
    await panel.getByRole('status').filter({ hasText: 'Профиль ' + name }).waitFor({ timeout: 10000 });
    return { browser, panel };
}

async function waitForAck(profile, expectedGen, expectedStatus = 'applied') {
    for (let i = 0; i < 40; i++) {
        await agent.syncOnce();
        const ack = serverAcks.get(profile);
        if (ack && ack.applied_generation === expectedGen && ack.status === expectedStatus) {
            return ack;
        }
        await delay(250);
    }
    throw new Error(`Timeout waiting for ACK on ${profile}: wanted ${expectedGen}/${expectedStatus}, got ${JSON.stringify(serverAcks.get(profile))}`);
}

async function fetchViaBrowser(browser) {
    const page = await browser.newPage();
    try {
        await page.goto(targetUrl, { waitUntil: 'domcontentloaded', timeout: 8000 });
        return JSON.parse(await page.locator('body').innerText());
    } finally {
        await page.close();
    }
}

const agent = startSyncAgent({
    binary,
    db,
    serverUrl,
    token,
    intervalMs: 0, // driven explicitly in test for determinism
    bypassList: ['<-loopback>'], // force 127.0.0.1 target through local test proxies
});
await agent.ready;

let profA;
let profB;
try {
    // STEP 1: Dynamic auto-creation — neither alpha nor beta exists locally yet.
    serverProfiles = [
        {
            profile: 'alpha',
            route_id: route1Id,
            generation: 'b1:r1:e1:c1',
            mode: 'proxy',
            force_revoke: false,
            proxy: { scheme: 'http', host: '127.0.0.1', port: proxy1.port, username: 'user1', password: 'secret-pass-1', credential_version: 1 },
        },
        {
            profile: 'beta',
            route_id: route2Id,
            generation: 'b1:r1:e1:c1',
            mode: 'proxy',
            force_revoke: false,
            proxy: { scheme: 'http', host: '127.0.0.1', port: proxy2.port, username: 'user2', password: 'secret-pass-2', credential_version: 1 },
        },
    ];
    await agent.syncOnce();
    assert.deepEqual(cli('profiles').map(p => p.name), ['alpha', 'beta']);

    profA = await launchProfile('alpha');
    profB = await launchProfile('beta');

    await waitForAck('alpha', 'b1:r1:e1:c1', 'applied');
    await waitForAck('beta', 'b1:r1:e1:c1', 'applied');

    assert.equal((await fetchViaBrowser(profA.browser)).via, 'proxy-1');
    assert.equal((await fetchViaBrowser(profB.browser)).via, 'proxy-2');

    // STEP 2: Change alpha from proxy-1 to proxy-2 (using its own distinct route3Id); beta must stay untouched on route2Id.
    serverProfiles[0] = {
        profile: 'alpha',
        route_id: route3Id,
        generation: 'b2:r1:e2:c2',
        mode: 'proxy',
        force_revoke: false,
        proxy: { scheme: 'http', host: '127.0.0.1', port: proxy2.port, username: 'user2', password: 'secret-pass-2', credential_version: 2 },
    };
    await waitForAck('alpha', 'b2:r1:e2:c2', 'applied');
    assert.equal((await fetchViaBrowser(profA.browser)).via, 'proxy-2');
    assert.equal((await fetchViaBrowser(profB.browser)).via, 'proxy-2');
    assert.equal(serverAcks.get('beta').applied_generation, 'b1:r1:e1:c1');

    // STEP 2B: Browser restart with the EXACT SAME generation must re-hydrate RAM credentials (no 407 bricking!)
    // and closing an `applied` profile must report `browser_disconnected` to the server.
    await profA.browser.close();
    profA = null;
    await agent.syncOnce();
    assert.equal(serverAcks.get('alpha')?.status, 'browser_disconnected', 'closing applied profile must report browser_disconnected');
    profA = await launchProfile('alpha');
    await waitForAck('alpha', 'b2:r1:e2:c2', 'applied');
    assert.equal((await fetchViaBrowser(profA.browser)).via, 'proxy-2', 'browser restart with same generation must re-hydrate credentials in RAM');

    // STEP 2C: Atomic route swap (alpha <-> beta) in a single sync tick must NOT deadlock on 1:1 exclusivity!
    serverProfiles = [
        {
            profile: 'alpha',
            route_id: route2Id,
            generation: 'b3:r1:e1:c1',
            mode: 'proxy',
            force_revoke: false,
            proxy: { scheme: 'http', host: '127.0.0.1', port: proxy1.port, username: 'user1', password: 'secret-pass-1', credential_version: 1 },
        },
        {
            profile: 'beta',
            route_id: route3Id,
            generation: 'b2:r1:e2:c2',
            mode: 'proxy',
            force_revoke: false,
            proxy: { scheme: 'http', host: '127.0.0.1', port: proxy2.port, username: 'user2', password: 'secret-pass-2', credential_version: 2 },
        },
    ];
    await waitForAck('alpha', 'b3:r1:e1:c1', 'applied');
    await waitForAck('beta', 'b2:r1:e2:c2', 'applied');
    assert.equal((await fetchViaBrowser(profA.browser)).via, 'proxy-1');
    assert.equal((await fetchViaBrowser(profB.browser)).via, 'proxy-2');

    // Restore route2Id back to beta for subsequent steps.
    serverProfiles = [
        {
            profile: 'alpha',
            route_id: route3Id,
            generation: 'b4:r1:e2:c2',
            mode: 'proxy',
            force_revoke: false,
            proxy: { scheme: 'http', host: '127.0.0.1', port: proxy2.port, username: 'user2', password: 'secret-pass-2', credential_version: 2 },
        },
        {
            profile: 'beta',
            route_id: route2Id,
            generation: 'b3:r1:e1:c1',
            mode: 'proxy',
            force_revoke: false,
            proxy: { scheme: 'http', host: '127.0.0.1', port: proxy2.port, username: 'user2', password: 'secret-pass-2', credential_version: 1 },
        },
    ];
    await waitForAck('alpha', 'b4:r1:e2:c2', 'applied');
    await waitForAck('beta', 'b3:r1:e1:c1', 'applied');

    // Verify ZERO secrets in SQLite!
    const sqliteBytes = await readFile(db, 'latin1');
    for (const secret of ['secret-pass-1', 'secret-pass-2', 'user1', 'user2', token]) {
        assert.ok(!sqliteBytes.includes(secret), `Secret ${secret} leaked into SQLite!`);
    }

    // STEP 3: Offline station (2 changes while alpha is closed) + Lost ACK retry!
    await profA.browser.close();
    profA = null;
    serverProfiles[0] = { ...serverProfiles[0], generation: 'b5:r2:e2:c2' };
    await agent.syncOnce();
    serverProfiles[0] = {
        profile: 'alpha',
        route_id: route1Id,
        generation: 'b6:r3:e1:c1',
        mode: 'proxy',
        force_revoke: false,
        proxy: { scheme: 'http', host: '127.0.0.1', port: proxy1.port, username: 'user1', password: 'secret-pass-1', credential_version: 1 },
    };
    await agent.syncOnce();

    dropNextAck = true; // Simulate first ACK lost in transit
    profA = await launchProfile('alpha');
    await waitForAck('alpha', 'b6:r3:e1:c1', 'applied');
    assert.equal((await fetchViaBrowser(profA.browser)).via, 'proxy-1');

    // STEP 4: Change during active in-progress job (drain on job boundary)
    const activeWork = randomUUID();
    cli('queue-card', activeWork, 'ea20', '0338200009125000001', '--profile', 'alpha');
    execFileSync(binary, ['--db', db, 'checkpoint', activeWork, '1'], { input: '{"tab":"open"}' });

    serverProfiles[0] = {
        profile: 'alpha',
        route_id: route3Id,
        generation: 'b7:r4:e2:c2',
        mode: 'proxy',
        force_revoke: false,
        proxy: { scheme: 'http', host: '127.0.0.1', port: proxy2.port, username: 'user2', password: 'secret-pass-2', credential_version: 2 },
    };
    await agent.syncOnce();
    // Wait briefly for heartbeat to notice active job and enter pending_drain
    let drained = false;
    for (let i = 0; i < 20; i++) {
        const st = cli('proxy-status').find(p => p.profile === 'alpha');
        if (st?.apply_status === 'pending_drain') { drained = true; break; }
        await delay(250);
    }
    assert.ok(drained, 'alpha must enter pending_drain while card is active');
    // Still using proxy-1 while card is active!
    assert.equal((await fetchViaBrowser(profA.browser)).via, 'proxy-1');

    // Finish active job -> alpha immediately drains and applies b7:r4:e2:c2 (proxy-2)
    execFileSync(binary, ['--db', db, 'cancel', activeWork, '2']);
    await waitForAck('alpha', 'b7:r4:e2:c2', 'applied');
    assert.equal((await fetchViaBrowser(profA.browser)).via, 'proxy-2');

    // STEP 5: Auth failure (HTTP 407) — proxy rotates password on its side, alpha has wrong password ->
    // no infinite loop, no direct fallback, proxy_auth_failed reported, work blocked, AND popup NEVER sees desiredProxy/password!
    const proxy3 = await startProxy('proxy-3', 'user3', 'real-pass-3');
    try {
        serverProfiles[0] = {
            profile: 'alpha',
            route_id: route3Id,
            generation: 'b8:r4:e3:c3',
            mode: 'proxy',
            force_revoke: false,
            proxy: { scheme: 'http', host: '127.0.0.1', port: proxy3.port, username: 'user3', password: 'WRONG-PASSWORD', credential_version: 3 },
        };
        await waitForAck('alpha', 'b8:r4:e3:c3', 'applied');
        const hitsBefore407 = targetHits.length;
        await assert.rejects(() => fetchViaBrowser(profA.browser));
        assert.equal(targetHits.length, hitsBefore407, '407 must never silently fall back to direct');
        await waitForAck('alpha', 'b8:r4:e3:c3', 'proxy_auth_failed');

        const popupReply = await profA.panel.evaluate(() => new Promise(resolve => chrome.runtime.sendMessage({ method: 'status' }, resolve)));
        assert.equal(popupReply?.data?.desiredProxy, undefined, 'popup renderer must never receive desiredProxy or proxy password');
    } finally {
        proxy3.server.close();
    }

    // STEP 6: Disabled / deleted route -> fail-closed blocked, zero direct fallback
    serverProfiles[0] = {
        profile: 'alpha',
        route_id: route3Id,
        generation: 'b9:r5:disabled',
        mode: 'blocked',
        block_reason: 'route_disabled',
        force_revoke: true,
    };
    await waitForAck('alpha', 'b9:r5:disabled', 'blocked');
    const hitsBeforeBlocked = targetHits.length;
    await assert.rejects(() => fetchViaBrowser(profA.browser));
    assert.equal(targetHits.length, hitsBeforeBlocked, 'blocked route must never leak direct traffic');

    // Profile B is still completely unaffected!
    assert.equal((await fetchViaBrowser(profB.browser)).via, 'proxy-2');

    // STEP 7: Singleton lockfile protects against a second sync-agent racing on the same db.
    assert.throws(
        () => startSyncAgent({ binary, db, serverUrl, token, intervalMs: 0 }),
        /already running/,
    );

    // STEP 8: Workstation revocation (HTTP 401) immediately fails-closed all profiles locally.
    forceUnauthorized = true;
    await assert.rejects(() => agent.syncOnce(), /HTTP 401/);
    const after401 = cli('proxy-status');
    assert.ok(after401.every(p => p.mode === 'blocked'), 'HTTP 401 must immediately block all profiles locally');
    // Wait briefly for profB to pick up the local fail-closed block without server access.
    for (let i = 0; i < 20; i++) {
        const stB = cli('proxy-status').find(p => p.profile === 'beta');
        if (stB?.apply_status === 'blocked') break;
        await delay(250);
    }
    const hitsBefore401Block = targetHits.length;
    await assert.rejects(() => fetchViaBrowser(profB.browser));
    assert.equal(targetHits.length, hitsBefore401Block, 'revoked workstation must fail closed without direct fallback');

    console.log('PASS: dynamic profile creation, live proxy switch, same-gen restart rehydration, atomic route swap, browser_disconnected on applied, popup secret isolation, singleton lock, HTTP 401 fail-closed, zero SQLite secrets, offline catch-up, lost ACK retry, drain-on-job-boundary, HTTP 407 fail-closed, and disabled-route fail-closed');
} finally {
    await profA?.browser?.close().catch(() => {});
    await profB?.browser?.close().catch(() => {});
    await agent.stop();
    syncServer.close();
    proxy1.server.close();
    proxy2.server.close();
    targetServer.close();
    await rm(temp, { recursive: true, force: true });
}
