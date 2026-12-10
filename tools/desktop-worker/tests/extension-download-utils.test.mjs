import test from 'node:test';
import assert from 'node:assert/strict';
import {
    RedirectTracker,
    WorkTabRetryTracker,
    buildDownloadRefererRule,
    buildRedirectAllowRule,
    buildRedirectAllowRules,
    buildRedirectBlockRule,
    buildSessionCookiePayload,
    buildWorkTabMediaBlockRule,
    evaluateTier2CompletionItem,
    filterProxyBypassList,
    inspectInitialBytes,
    isAllowedRedirectUrl,
    isLoopbackHttpUrl,
    isProxyStatusAllowed,
    isTier2DangerSafe,
    normalizeProgressControlReply,
    parseContentDispositionFilename,
    sanitizeBasename,
    validateContentRange,
} from '../extension/download-utils.mjs';
import { fetchWithValidatedRedirects, runTier1Download } from '../extension/offscreen.js';
import {
    _getTestState,
    _setTestState,
    connect,
    discardIdleTabs,
    ensureWorkTab,
    handleOffscreenControlMessage,
    handleTier2DownloadChanged,
    setDownloadRefererRule,
    startDownloadJob,
} from '../extension/background.js';

test('discardIdleTabs only discards an eligible inactive tab', async () => {
    const url = 'https://example.test/';
    const discarded = [];
    const tabs = [
        { id: 1, url },
        { id: 2, url, autoDiscardable: false },
        { id: 3, url, active: true },
        { id: 4, url, pinned: true },
        { id: 5, url, audible: true },
        { id: 6, url, discarded: true },
        { id: 7, url, status: 'loading' },
        { id: 8, url: 'chrome://settings/' },
        { id: 9, url },
    ];

    const count = await discardIdleTabs({
        force: true,
        tabs: {
            query: async () => tabs,
            discard: async id => { discarded.push(id); },
        },
        storageSession: { get: async () => ({ 'agelto.workTab.test': { tabId: 9 } }) },
    });

    assert.equal(count, 1);
    assert.deepEqual(discarded, [1]);
});

test('filterProxyBypassList strips <-loopback> in all forms (DW-5)', () => {
    assert.deepEqual(
        filterProxyBypassList([
            '<-loopback>',
            '  <-LOOPBACK>  ',
            '*.internal,<-loopback>',
            'a.local;<-loopback>',
            '*.corp.local',
            '10.0.0.0/8',
        ]),
        ['*.corp.local', '10.0.0.0/8'],
    );
    assert.deepEqual(filterProxyBypassList(null), []);
});

test('isAllowedRedirectUrl enforces allowlist and HTTPS protocol', () => {
    const allowed = ['zakupki.gov.ru', 'filestore.zakupki.gov.ru'];
    const base = 'https://zakupki.gov.ru/44fz/filestore/public/1.0/download/priz/file.html?uid=1';

    assert.equal(isAllowedRedirectUrl('/44fz/next?x=1', base, allowed).allowed, true);
    assert.equal(
        isAllowedRedirectUrl('https://filestore.zakupki.gov.ru/file.zip', base, allowed).allowed,
        true,
    );
    assert.equal(
        isAllowedRedirectUrl('https://evil.attacker.example/steal', base, allowed).allowed,
        false,
    );
    assert.equal(
        isAllowedRedirectUrl('http://zakupki.gov.ru/downgrade', base, allowed, false).allowed,
        false,
    );
});

test('inspectInitialBytes catches Anubis PoW and HTML while allowing ZIP/PDF/GGE XML', () => {
    const enc = new TextEncoder();

    const anubis = enc.encode(
        '<!DOCTYPE html><html><head><script id="anubis_challenge">{}</script></head><body>Wait</body></html>',
    );
    assert.equal(inspectInitialBytes(anubis, 'text/html').kind, 'anubis');

    const ruRefusal = enc.encode(
        '<html><body>Не удалось подтвердить, что запрос выполнен пользователем</body></html>',
    );
    assert.equal(inspectInitialBytes(ruRefusal, 'application/octet-stream').kind, 'anubis');

    const genericHtml = enc.encode('  <!doctype html><html><body>502 Bad Gateway</body></html>');
    assert.equal(inspectInitialBytes(genericHtml, 'application/octet-stream').kind, 'html_error');

    const zipMagic = new Uint8Array([0x50, 0x4b, 0x03, 0x04, 0x14, 0x00, 0x00, 0x00]);
    assert.equal(inspectInitialBytes(zipMagic, 'application/zip').kind, 'ok');

    const pdfMagic = enc.encode('%PDF-1.7\n%binary content');
    assert.equal(inspectInitialBytes(pdfMagic, 'application/pdf').kind, 'ok');

    const ggeXml = enc.encode('<?xml version="1.0" encoding="UTF-8"?><Construction><Name>ЛСР</Name></Construction>');
    assert.equal(inspectInitialBytes(ggeXml, 'application/xml').kind, 'ok');
});

test('parseContentDispositionFilename decodes RFC 5987 UTF-8 and blocks traversal', () => {
    assert.equal(
        parseContentDispositionFilename("attachment; filename*=UTF-8''%D0%9B%D0%A1%D0%A0_01.zip"),
        'ЛСР_01.zip',
    );
    assert.equal(
        parseContentDispositionFilename('attachment; filename="../../etc/passwd"'),
        'passwd',
    );
    assert.equal(parseContentDispositionFilename('attachment; filename=".."'), null);
});

test('validateContentRange checks exact resume offset', () => {
    assert.equal(validateContentRange('bytes 4194304-8388607/10000000', 4194304), true);
    assert.equal(validateContentRange('bytes 0-100/1000', 4194304), false);
    assert.equal(validateContentRange('invalid', 0), false);
});

test('isProxyStatusAllowed is strictly fail-closed (DW-5)', () => {
    assert.equal(isProxyStatusAllowed({ data: { proxy: { status: 'applied' } } }), true);
    assert.equal(isProxyStatusAllowed({ data: { proxy: { status: 'unmanaged' } } }), true);
    assert.equal(isProxyStatusAllowed({ data: { proxy: { status: 'pending_drain' } } }), true);
    assert.equal(isProxyStatusAllowed({ data: { proxy: { status: 'blocked' } } }), false);
    assert.equal(isProxyStatusAllowed({ data: { proxy: { status: 'proxy_auth_failed' } } }), false);
    assert.equal(isProxyStatusAllowed({ data: { proxy: {} } }), false);
    assert.equal(isProxyStatusAllowed({ data: {} }), false);
    assert.equal(isProxyStatusAllowed({ error: 'disconnected', data: { proxy: { status: 'applied' } } }), false);
    assert.equal(isProxyStatusAllowed(null), false);
});

test('DOWNLOAD_PROGRESS fails closed with abort: true when native-host disconnects or errors', async () => {
    assert.equal(normalizeProgressControlReply({ error: 'Соединение с Agelto закрыто' }).abort, true);
    assert.equal(normalizeProgressControlReply(null).abort, true);
    assert.equal(normalizeProgressControlReply({ data: { ok: true, abort: false } }).abort, false);

    const res = await handleOffscreenControlMessage(
        { type: 'DOWNLOAD_PROGRESS', job_id: 'job-1', bytes_sent: 1024, chunk_seq: 0 },
        async () => ({ error: 'Native host disconnected' }),
    );
    assert.equal(res.abort, true);
});

test('Tier-1 fetchWithValidatedRedirects and Tier-2 RedirectTracker enforce identical EIS redirect allowlist and max hops', async () => {
    const allowed = ['zakupki.gov.ru', 'filestore.zakupki.gov.ru'];
    const baseUrl = 'https://zakupki.gov.ru/44fz/filestore/public/1.0/download/priz/file.html?uid=1';

    // Tier-1: allowed EIS redirect (via redirect:'follow' final res.url)
    const okRes = await fetchWithValidatedRedirects(
        baseUrl,
        allowed,
        new AbortController().signal,
        {},
        async (_url, opts) => {
            assert.equal(opts.redirect, 'follow');
            return {
                status: 200,
                type: 'basic',
                redirected: true,
                url: 'https://filestore.zakupki.gov.ru/44fz/docs/contract.pdf',
            };
        },
    );
    assert.equal(okRes.finalUrl, 'https://filestore.zakupki.gov.ru/44fz/docs/contract.pdf');

    // Tier-1: denied off-domain redirect
    await assert.rejects(
        () => fetchWithValidatedRedirects(
            baseUrl,
            allowed,
            new AbortController().signal,
            {},
            async () => ({
                status: 200,
                type: 'basic',
                redirected: true,
                url: 'https://evil.attacker.example/steal',
                body: { cancel: async () => {} },
            }),
        ),
        err => err.errorCode === 'redirect_disallowed',
    );

    // Tier-2: RedirectTracker enforces same allowlist & max 3 hops
    const tracker = new RedirectTracker(allowed, false, 3);
    assert.equal(tracker.recordRedirect('r1', baseUrl, 'https://filestore.zakupki.gov.ru/hop1').allowed, true);
    assert.equal(tracker.recordRedirect('r1', 'https://filestore.zakupki.gov.ru/hop1', 'https://zakupki.gov.ru/hop2').allowed, true);
    assert.equal(tracker.recordRedirect('r1', 'https://zakupki.gov.ru/hop2', 'https://filestore.zakupki.gov.ru/hop3').allowed, true);
    assert.equal(tracker.recordRedirect('r1', 'https://filestore.zakupki.gov.ru/hop3', 'https://zakupki.gov.ru/hop4').allowed, false);
    assert.equal(tracker.recordRedirect('r2', baseUrl, 'https://evil.attacker.example/steal').allowed, false);

    // Tier-2 finalUrl check
    assert.equal(
        evaluateTier2CompletionItem(
            { danger: 'safe', finalUrl: 'https://evil.attacker.example/steal' },
            { target_url: baseUrl, allowed_redirect_hosts: allowed },
        ).errorCode,
        'redirect_disallowed',
    );
});

test('Protect check strictly requires danger === safe and rejects accepted and file as protect_quarantined', async () => {
    assert.equal(isTier2DangerSafe('safe'), true);
    assert.equal(isTier2DangerSafe('accepted'), false);
    assert.equal(isTier2DangerSafe('file'), false);
    assert.equal(isTier2DangerSafe('uncommon'), false);

    for (const dangerState of ['accepted', 'file']) {
        const failedEvents = [];
        let cancelledId = null;
        let erasedId = null;
        _setTestState({
            downloadJob: {
                job: {
                    job_id: 'job-protect-1',
                    target_url: 'https://zakupki.gov.ru/doc.pdf',
                    allowed_redirect_hosts: ['zakupki.gov.ru'],
                    expected_filename: 'doc.pdf',
                },
                mode: 'downloads_api',
                challengeRetried: false,
                tier2DownloadId: 77,
                relativeFilename: 'agelto-jobs/job-protect-1.bin',
            },
        });
        const handled = await handleTier2DownloadChanged(
            { id: 77, danger: { current: dangerState } },
            {
                request: async msg => {
                    failedEvents.push(msg);
                    return { data: { ok: true } };
                },
                downloads: {
                    cancel: async id => { cancelledId = id; },
                    erase: async ({ id }) => { erasedId = id; },
                    removeFile: async () => {},
                    search: async () => [],
                },
            },
        );
        assert.equal(handled, true);
        assert.equal(cancelledId, 77);
        assert.equal(erasedId, 77);
        assert.equal(failedEvents[0].method, 'download_failed');
        assert.equal(failedEvents[0].error_code, 'protect_quarantined');
    }
});

test('Tier-2 complete only deletes browser file and history after explicit cleanup_download_id ACK and sanitizes basename', async () => {
    const job = {
        job_id: '0194b8c0-7f2a-7d10-9a11-4f8c2a1b3e77',
        target_url: 'https://zakupki.gov.ru/doc.pdf',
        allowed_redirect_hosts: ['zakupki.gov.ru'],
        expected_filename: null,
    };

    // Case 1: Native request fails -> browser file MUST NOT be deleted!
    let removed = [];
    let erased = [];
    let sentPayloads = [];
    _setTestState({
        downloadJob: {
            job,
            mode: 'downloads_api',
            challengeRetried: false,
            tier2DownloadId: 88,
            relativeFilename: `agelto-jobs/${job.job_id}.bin`,
        },
    });
    await handleTier2DownloadChanged(
        { id: 88, state: { current: 'complete' } },
        {
            request: async msg => {
                sentPayloads.push(msg);
                return { error: 'timeout' };
            },
            downloads: {
                cancel: async () => {},
                removeFile: async id => { removed.push(id); },
                erase: async ({ id }) => { erased.push(id); },
                search: async () => [{
                    id: 88,
                    danger: 'safe',
                    finalUrl: 'https://zakupki.gov.ru/doc.pdf',
                    filename: `/home/operator/.local/state/agelto/downloads/agelto-jobs/${job.job_id}.bin`,
                    mime: 'application/pdf',
                    fileSize: 1234,
                }],
            },
        },
    );
    assert.equal(sentPayloads[0].method, 'download_tier2_complete');
    assert.equal(sentPayloads[0].filename, null, 'must never leak local path or .bin staging filename');
    assert.deepEqual(removed, []);
    assert.deepEqual(erased, []);

    // Case 2: Explicit cleanup_download_id returned -> removes & erases cleanly, sanitizing expected_filename
    removed = [];
    erased = [];
    sentPayloads = [];
    _setTestState({
        downloadJob: {
            job: { ...job, expected_filename: '/tmp/local/ЛСР_01.zip' },
            mode: 'downloads_api',
            challengeRetried: false,
            tier2DownloadId: 99,
            relativeFilename: `agelto-jobs/${job.job_id}.bin`,
        },
    });
    await handleTier2DownloadChanged(
        { id: 99, state: { current: 'complete' } },
        {
            request: async msg => {
                sentPayloads.push(msg);
                return { data: { ok: true, cleanup_download_id: 99 } };
            },
            downloads: {
                cancel: async () => {},
                removeFile: async id => { removed.push(id); },
                erase: async ({ id }) => { erased.push(id); },
                search: async () => [{
                    id: 99,
                    danger: 'safe',
                    finalUrl: 'https://zakupki.gov.ru/doc.pdf',
                    filename: `/home/operator/downloads/agelto-jobs/${job.job_id}.bin`,
                    mime: 'application/zip',
                    fileSize: 4096,
                }],
            },
        },
    );
    assert.equal(sentPayloads[0].filename, 'ЛСР_01.zip');
    assert.deepEqual(removed, [99]);
    assert.deepEqual(erased, [99]);

    assert.equal(sanitizeBasename('/home/user/docs/report.pdf', job.job_id), 'report.pdf');
    assert.equal(sanitizeBasename('C:\\Users\\op\\file.gge', job.job_id), 'file.gge');
    assert.equal(sanitizeBasename(`/tmp/${job.job_id}.bin`, job.job_id), null);

    // Case 3: downloads.search rejects -> MUST NEVER call removeFile or erase!
    removed = [];
    erased = [];
    _setTestState({
        downloadJob: {
            job,
            mode: 'downloads_api',
            challengeRetried: false,
            tier2DownloadId: 101,
            relativeFilename: `agelto-jobs/${job.job_id}.bin`,
        },
    });
    await handleTier2DownloadChanged(
        { id: 101, state: { current: 'complete' } },
        {
            request: async () => ({ data: { ok: true } }),
            downloads: {
                cancel: async () => {},
                removeFile: async id => { removed.push(id); },
                erase: async ({ id }) => { erased.push(id); },
                search: async () => { throw new Error('downloads db error'); },
            },
        },
    );
    assert.deepEqual(removed, []);
    assert.deepEqual(erased, []);

    // Case 4: cleanup_download_id does NOT match completed downloadId -> MUST NOT delete!
    removed = [];
    erased = [];
    _setTestState({
        downloadJob: {
            job,
            mode: 'downloads_api',
            challengeRetried: false,
            tier2DownloadId: 102,
            relativeFilename: `agelto-jobs/${job.job_id}.bin`,
        },
    });
    await handleTier2DownloadChanged(
        { id: 102, state: { current: 'complete' } },
        {
            request: async () => ({ data: { ok: true, cleanup_download_id: 999 } }),
            downloads: {
                cancel: async () => {},
                removeFile: async id => { removed.push(id); },
                erase: async ({ id }) => { erased.push(id); },
                search: async () => [{
                    id: 102,
                    danger: 'safe',
                    finalUrl: 'https://zakupki.gov.ru/doc.pdf',
                    filename: `/tmp/${job.job_id}.bin`,
                    mime: 'application/pdf',
                    fileSize: 100,
                }],
            },
        },
    );
    assert.deepEqual(removed, []);
    assert.deepEqual(erased, []);
});

test('DNR Referer rule uses exact anchored regexFilter with isUrlFilterCaseSensitive and never matches neighboring URLs', () => {
    const target = 'https://zakupki.gov.ru/44fz/filestore/public/1.0/download/priz/file.html?uid=1&a=b';
    const referer = 'https://zakupki.gov.ru/epz/order/notice/ea20/view/documents.html?regNumber=123';
    const rule = buildDownloadRefererRule(910001, target, referer, ['xmlhttprequest', 'other']);
    assert.ok(rule);
    assert.equal(rule.condition.isUrlFilterCaseSensitive, true);
    assert.equal(rule.priority > 2, true);
    assert.equal(typeof rule.condition.regexFilter, 'string');
    const re = new RegExp(rule.condition.regexFilter);
    assert.equal(re.test(target), true);
    assert.equal(re.test(target.toUpperCase()), false);
    assert.equal(re.test(target + '0'), false);
    assert.equal(re.test(target + '&extra=1'), false);
    assert.equal(re.test('https://evil.example/?next=' + target), false);
    assert.equal(re.test('https://zakupki.gov.ru/44fz/filestore/public/1.0/download/priz/fileXhtml?uid=1&a=b'), false);
});

test('DNR allowlist uses exact-host anchored regexFilter with isUrlFilterCaseSensitive and blocks subdomains', async () => {
    const target = 'https://zakupki.gov.ru/44fz/filestore/public/1.0/download/priz/file.html?uid=1';
    const referer = 'https://zakupki.gov.ru/card';
    const allowed = ['zakupki.gov.ru', 'filestore.zakupki.gov.ru'];
    const allowRule = buildRedirectAllowRule(910003, target, allowed, ['xmlhttprequest', 'other'], false);
    const blockRule = buildRedirectBlockRule(910002, allowed, ['xmlhttprequest', 'other'], target);
    assert.ok(allowRule);
    assert.ok(blockRule);
    assert.equal(allowRule.action.type, 'allow');
    assert.equal(allowRule.condition.isUrlFilterCaseSensitive, true);
    assert.equal(blockRule.action.type, 'block');
    assert.equal(blockRule.condition.isUrlFilterCaseSensitive, true);
    assert.equal('excludedRequestDomains' in blockRule.condition, false);

    const allowRe = new RegExp(allowRule.condition.regexFilter);
    assert.equal(allowRe.test('https://zakupki.gov.ru/doc.pdf'), true);
    assert.equal(allowRe.test('https://filestore.zakupki.gov.ru/blob.zip'), true);
    assert.equal(allowRe.test('http://127.0.0.1:45678/v1/jobs/1/chunks/0'), true);
    assert.equal(allowRe.test('https://evil.zakupki.gov.ru/steal'), false, 'must block subdomain');
    assert.equal(allowRe.test('https://zakupki.gov.ru.evil.com/steal'), false, 'must block suffix domain');
    assert.equal(allowRe.test('https://zakupki.gov.ru@evil.com/steal'), false, 'must block userinfo');
    assert.equal(allowRe.test('http://zakupki.gov.ru/downgrade'), false, 'must block http downgrade');
    assert.equal(isLoopbackHttpUrl('http://127.0.0.1:8080/a'), true);
    assert.equal(isLoopbackHttpUrl('http://127.0.0.1.evil.com/a'), false);
    assert.equal(isLoopbackHttpUrl('http://localhost.evil.com/a'), false);

    let capturedUpdate = null;
    const ok = await setDownloadRefererRule(target, referer, ['xmlhttprequest', 'other'], allowed, {
        async updateSessionRules(arg) {
            capturedUpdate = arg;
        },
    });
    assert.equal(ok, true);
    const refRule = capturedUpdate.addRules.find(r => r.action.type === 'modifyHeaders');
    const alRules = capturedUpdate.addRules.filter(r => r.action.type === 'allow');
    const blRule = capturedUpdate.addRules.find(r => r.action.type === 'block');
    assert.ok(refRule && blRule && alRules.length >= 1);
    for (const alRule of alRules) {
        assert.ok(refRule.priority > alRule.priority && alRule.priority > blRule.priority);
        assert.equal('regexFilter' in alRule.condition, false, 'urlFilter rules avoid Chrome 2KB RE2 limit');
        assert.equal(typeof alRule.condition.urlFilter, 'string');
    }
});

test('DNR rules stay within Chrome 2KB RE2 limit for long EIS listing CSV URLs', () => {
    const longParams = Array.from({ length: 120 }, (_, i) => `param${i}=value_${i}`).join('&');
    const longCsvUrl = `https://zakupki.gov.ru/epz/order/orderCsvSettings/download.html?${longParams}`;
    assert.ok(longCsvUrl.length > 1000);

    const refRule = buildDownloadRefererRule(910001, longCsvUrl, 'https://zakupki.gov.ru/', ['xmlhttprequest', 'other']);
    assert.ok(refRule);
    assert.equal(refRule.condition.urlFilter, `|${longCsvUrl}|`);
    assert.equal('regexFilter' in refRule.condition, false);

    const allowRules = buildRedirectAllowRules(
        910010,
        longCsvUrl,
        ['zakupki.gov.ru', 'filestore.zakupki.gov.ru', 'epz.zakupki.gov.ru', 'storage.zakupki.gov.ru'],
        ['xmlhttprequest', 'other'],
        false,
    );
    assert.ok(allowRules.length >= 10);
    const matchesUrlFilter = (url) => allowRules.some(r => {
        const f = r.condition.urlFilter;
        return f.startsWith('|') && url.startsWith(f.slice(1));
    });
    assert.equal(matchesUrlFilter(longCsvUrl), true);
    assert.equal(matchesUrlFilter('https://filestore.zakupki.gov.ru/blob.zip'), true);
    assert.equal(matchesUrlFilter('http://127.0.0.1:45678/v1/jobs/1/chunks/0'), true);
    assert.equal(matchesUrlFilter('https://evil.zakupki.gov.ru/steal'), false);
    assert.equal(matchesUrlFilter('https://zakupki.gov.ru.evil.com/steal'), false);
    assert.equal(matchesUrlFilter('https://zakupki.gov.ru@evil.com/steal'), false);
    assert.equal(matchesUrlFilter('http://zakupki.gov.ru/downgrade'), false);
});

test('Tier-1 stalled stream triggers no-progress stall AbortController and recommends Tier-2 fallback', async () => {
    const sent = [];
    let abortFetchCalled = false;
    let signalAborted = false;

    const stalledJob = {
        job_id: 'job-stall-1',
        target_url: 'https://zakupki.gov.ru/44fz/filestore/public/1.0/download/priz/file.html?uid=9',
        allowed_redirect_hosts: ['zakupki.gov.ru'],
        max_bytes: 10 * 1024 * 1024,
        upload: {
            endpoint: 'http://127.0.0.1:45678/v1/jobs/job-stall-1',
            bearer_token: 'tok',
            chunk_bytes: 4 * 1024 * 1024,
        },
    };

    const mockFetch = async (url, opts) => {
        if (String(url).endsWith('/abort')) {
            abortFetchCalled = true;
            return { status: 204, ok: true };
        }
        opts.signal.addEventListener('abort', () => {
            signalAborted = true;
        });
        return {
            status: 200,
            type: 'basic',
            redirected: false,
            url: stalledJob.target_url,
            headers: new Headers({
                'content-type': 'application/pdf',
                'content-length': '1048576',
            }),
            body: {
                getReader() {
                    return {
                        read() {
                            return new Promise(() => {}); // hangs forever with 0 bytes
                        },
                        async cancel() {},
                    };
                },
            },
        };
    };

    await runTier1Download(stalledJob, {
        fetch: mockFetch,
        sendToBackground: async msg => {
            sent.push(msg);
            return { ok: true, abort: false };
        },
        stallTimeoutMs: 40,
        heartbeatIntervalMs: 5000,
    });

    assert.equal(signalAborted, true);
    assert.equal(abortFetchCalled, true);
    const failed = sent.find(m => m.type === 'DOWNLOAD_FAILED');
    assert.ok(failed, 'expected DOWNLOAD_FAILED event on stall');
    assert.equal(failed.error_code, 'browser_timeout');
    assert.equal(failed.fallback_to_downloads_recommended, true);
});

test('5 heartbeats with mocked chrome-error tab do not infinitely reopen and report failure after bounded retries', async () => {
    _setTestState({ clearWorkTabs: true });
    const work = {
        id: '3dad8e0b-502b-418d-a0e7-3dfdcbb327df',
        url: 'https://zakupki.gov.ru/epz/order/notice/ea20/view/common-info.html?regNumber=0338200009125000001',
    };

    let nextTabId = 100;
    const activeTabs = new Map();
    let createCalls = 0;
    let removeCalls = 0;
    const problemReports = [];
    let clock = 1000;

    const tabsApi = {
        async query() {
            return [...activeTabs.values()];
        },
        async create({ url }) {
            createCalls += 1;
            const id = ++nextTabId;
            // Tab immediately resolves to chrome-error://
            const tab = { id, url: 'chrome-error://chromewebdata/', targetUrl: url, status: 'complete' };
            activeTabs.set(id, tab);
            return tab;
        },
        async get(id) {
            return activeTabs.get(id) || null;
        },
        async remove(id) {
            removeCalls += 1;
            activeTabs.delete(id);
        },
    };

    const deps = {
        tabs: tabsApi,
        now: () => clock,
        request: async msg => {
            problemReports.push(msg);
            return { data: { ok: true } };
        },
    };

    // Simulate 5 heartbeats advancing past backoff (2s, then 10s, etc.)
    const times = [1000, 3000, 10000, 12000, 30000];
    for (const t of times) {
        clock = t;
        await ensureWorkTab(work, deps);
    }

    assert.equal(createCalls, 2, 'must open at most MAX_CHROME_ERROR_RETRIES (2) times across 5 heartbeats');
    assert.equal(removeCalls, 2, 'must close each failed chrome-error tab');
    assert.equal(problemReports.length, 1);
    assert.equal(problemReports[0].method, 'problem');
    assert.equal(problemReports[0].work, work.id);
    assert.equal(problemReports[0].reason, 'eis_error_page');

    // Also verify WorkTabRetryTracker backoff & clear behavior directly
    const tracker = new WorkTabRetryTracker({ maxRetries: 2, baseBackoffMs: 5000 });
    assert.equal(tracker.canAttempt('w1', 1000), true);
    const r1 = tracker.recordChromeError('w1', 1000);
    assert.equal(r1.exhausted, false);
    assert.equal(tracker.canAttempt('w1', 3000), false);
    assert.equal(tracker.canAttempt('w1', 6000), true);
    const r2 = tracker.recordChromeError('w1', 6000);
    assert.equal(r2.exhausted, true);
    assert.equal(tracker.canAttempt('w1', 999999), false);
    tracker.clear('w1');
    assert.equal(tracker.canAttempt('w1', 999999), true);
});

test('DW-5 advances retry counter on script injection failure with destination URL and retries problem report until acknowledged', async () => {
    _setTestState({ clearWorkTabs: true });
    const work = {
        id: '4dad8e0b-502b-418d-a0e7-3dfdcbb327df',
        url: 'https://zakupki.gov.ru/epz/order/notice/ea20/view/common-info.html?regNumber=0338200009125000002',
    };

    let nextTabId = 200;
    const activeTabs = new Map();
    let createCalls = 0;
    let removeCalls = 0;
    let problemAttempts = 0;
    let clock = 1000;

    const tabsApi = {
        async query() { return [...activeTabs.values()]; },
        async create({ url }) {
            createCalls += 1;
            const id = ++nextTabId;
            // Tab keeps destination URL even though Chromium rendered an internal error page
            const tab = { id, url, status: 'complete' };
            activeTabs.set(id, tab);
            return tab;
        },
        async get(id) { return activeTabs.get(id) || null; },
        async remove(id) { removeCalls += 1; activeTabs.delete(id); },
    };

    const scriptingApi = {
        async executeScript() {
            throw new Error('Cannot access contents of error page');
        },
    };

    const deps = {
        tabs: tabsApi,
        scripting: scriptingApi,
        now: () => clock,
        request: async msg => {
            if (msg.method === 'problem') {
                problemAttempts += 1;
                if (problemAttempts === 1) {
                    return { error: 'journal_temporarily_locked' };
                }
                return { data: { ok: true } };
            }
            return { data: { ok: true } };
        },
    };

    // Heartbeat 1 (t=1000): creates tab 1
    assert.equal(await ensureWorkTab(work, deps), false);
    // Heartbeat 2 (t=2000): executeScript fails -> closes tab 1, attempt=1 -> timeout
    clock = 2000;
    assert.equal(await ensureWorkTab(work, deps), 'timeout');
    // Heartbeat 3 (t=10000): creates tab 2
    clock = 10000;
    assert.equal(await ensureWorkTab(work, deps), false);
    // Heartbeat 4 (t=11000): executeScript fails -> closes tab 2, attempt=2 (exhausted), journal fails -> save_error!
    clock = 11000;
    assert.equal(await ensureWorkTab(work, deps), 'save_error');
    // Heartbeat 5 (t=20000): retries journal problem WITHOUT opening a 3rd tab -> acknowledged -> problem_reported!
    clock = 20000;
    assert.equal(await ensureWorkTab(work, deps), 'problem_reported');
    // Heartbeat 6 (t=30000): already acknowledged, no extra tabs or problem reports
    clock = 30000;
    assert.equal(await ensureWorkTab(work, deps), false);

    assert.equal(createCalls, 2);
    assert.equal(removeCalls, 2);
    assert.equal(problemAttempts, 2);
});

test('native-host onDisconnect immediately aborts active Tier-1 and active/pending Tier-2 transfers', async () => {
    const makePortHarness = () => {
        let disconnectCb = null;
        let messageCb = null;
        const runtime = {
            lastError: null,
            sentMessages: [],
            connectNative() {
                return {
                    onMessage: { addListener: fn => { messageCb = fn; } },
                    onDisconnect: { addListener: fn => { disconnectCb = fn; } },
                    postMessage: () => {},
                };
            },
            async sendMessage(msg) {
                runtime.sentMessages.push(msg);
                return { ok: true };
            },
        };
        return { runtime, triggerDisconnect: () => disconnectCb?.(), messageCb };
    };

    // 1. Tier-1 offscreen transfer active when native-host disconnects between requests
    {
        _setTestState({ resetPort: true, downloadJob: null });
        const harness = makePortHarness();
        connect({ runtime: harness.runtime, skipReconnect: true });
        _setTestState({
            downloadJob: {
                job: { job_id: 'job-t1-disc', lease_attempt: 1, lease_token: 't1', upload: { bearer_token: 'sec' } },
                mode: 'mv3_loopback',
                challengeRetried: false,
                tier2DownloadId: null,
                tier2Completed: false,
                aborted: false,
                relativeFilename: 'agelto-jobs/job-t1-disc.bin',
            },
        });
        harness.triggerDisconnect();
        await new Promise(r => setTimeout(r, 10));
        assert.equal(_getTestState().activeDownloadJob, null);
        assert.deepEqual(harness.runtime.sentMessages, [
            { target: 'offscreen', type: 'ABORT_DOWNLOAD', job_id: 'job-t1-disc' },
        ]);
    }

    // 2. Active Tier-2 chrome.downloads ID when native-host disconnects between requests
    {
        _setTestState({ resetPort: true, downloadJob: null });
        const harness = makePortHarness();
        const cancelled = [];
        const erased = [];
        const downloads = {
            cancel: async id => { cancelled.push(id); },
            erase: async ({ id }) => { erased.push(id); },
        };
        connect({ runtime: harness.runtime, downloads, skipReconnect: true });
        _setTestState({
            downloadJob: {
                job: { job_id: 'job-t2-disc', lease_attempt: 1, lease_token: 't2' },
                mode: 'downloads_api',
                challengeRetried: false,
                tier2DownloadId: 501,
                tier2Completed: false,
                aborted: false,
                relativeFilename: 'agelto-jobs/job-t2-disc.bin',
            },
        });
        harness.triggerDisconnect();
        await new Promise(r => setTimeout(r, 10));
        assert.equal(_getTestState().activeDownloadJob, null);
        assert.deepEqual(cancelled, [501]);
        assert.deepEqual(erased, [501]);
    }

    // 3. Pending Tier-2 chrome.downloads.download() call in flight when native-host disconnects
    {
        _setTestState({ resetPort: true, downloadJob: null });
        const harness = makePortHarness();
        const cancelled = [];
        const erased = [];
        let resolveDownload;
        const downloads = {
            download: () => new Promise(res => { resolveDownload = res; }),
            cancel: async id => { cancelled.push(id); },
            erase: async ({ id }) => { erased.push(id); },
        };
        connect({ runtime: harness.runtime, downloads, skipReconnect: true });
        const startPromise = startDownloadJob(
            {
                job_id: 'job-t2-pending',
                mode: 'downloads_api',
                target_url: 'https://zakupki.gov.ru/doc.pdf',
                allowed_redirect_hosts: ['zakupki.gov.ru'],
                lease_attempt: 1,
                lease_token: 't3',
            },
            { runtime: harness.runtime, downloads, request: async () => ({ error: 'disconnected' }) },
        );
        await new Promise(r => setTimeout(r, 10));
        harness.triggerDisconnect();
        resolveDownload(601);
        await startPromise;
        assert.equal(_getTestState().activeDownloadJob, null);
        assert.deepEqual(cancelled, [601]);
        assert.deepEqual(erased, [601]);
    }

    _setTestState({ resetPort: true, downloadJob: null, clearWorkTabs: true });
});

test('buildWorkTabMediaBlockRule blocks image/media/font strictly for unique positive tabIds', () => {
    assert.equal(buildWorkTabMediaBlockRule(910004, []), null);
    assert.equal(buildWorkTabMediaBlockRule(910004, [0, -1, '5']), null);
    assert.deepEqual(buildWorkTabMediaBlockRule(910004, [12, 12, 15]), {
        id: 910004,
        priority: 1,
        action: { type: 'block' },
        condition: {
            tabIds: [12, 15],
            resourceTypes: ['image', 'media', 'font'],
        },
    });
});

test('ensureWorkTab attaches image/media/font DNR block rule before navigating owned background tabs and removes it on completion', async () => {
    _setTestState({ resetPort: true, downloadJob: null, clearWorkTabs: true });

    const events = [];
    const tabs = new Map();
    let nextTabId = 700;
    const tabsApi = {
        async query() {
            return [...tabs.values()];
        },
        async create({ url, active }) {
            const id = nextTabId++;
            events.push({ op: 'create', id, url, active });
            tabs.set(id, { id, url, status: 'loading' });
            return { id, url };
        },
        async update(id, { url }) {
            events.push({ op: 'update', id, url });
            tabs.set(id, { id, url, status: 'complete' });
            return { id, url };
        },
        async get(id) {
            return tabs.get(id) || null;
        },
        async remove(id) {
            events.push({ op: 'remove', id });
            tabs.delete(id);
        },
    };
    const dnrApi = {
        async updateSessionRules({ removeRuleIds, addRules }) {
            events.push({ op: 'dnr', removeRuleIds, addRules });
        },
    };
    const scriptingApi = {
        async executeScript({ func }) {
            if (func.name === 'sourceProblem') {
                return [{ result: null }];
            }
            return [{ result: { schema: 'eis.common_info_fields.v1', regNumber: '0123456789012345678', fields: [{ label: 'ИКЗ', value: '1'.repeat(36) }] } }];
        },
    };

    const work = {
        id: 'work-media-block-1',
        url: 'https://zakupki.gov.ru/epz/order/notice/ea20/view/common-info.html?regNumber=0123456789012345678',
    };
    const deps = {
        tabs: tabsApi,
        declarativeNetRequest: dnrApi,
        scripting: scriptingApi,
        request: async () => ({ ok: true }),
    };

    // 1. Opening background tab creates about:blank -> sets DNR rule -> navigates via tabs.update
    assert.equal(await ensureWorkTab(work, deps), false);
    assert.deepEqual(
        events.map(e => e.op),
        ['create', 'dnr', 'update'],
    );
    assert.equal(events[0].url, 'about:blank');
    assert.equal(events[0].active, false);
    assert.deepEqual(events[1].addRules, [
        {
            id: 910004,
            priority: 1,
            action: { type: 'block' },
            condition: {
                tabIds: [700],
                resourceTypes: ['image', 'media', 'font'],
            },
        },
    ]);
    assert.equal(events[2].url, work.url);

    // 2. Completing capture closes tab and removes the DNR rule
    assert.equal(await ensureWorkTab(work, deps), true);
    const lastDnr = events.filter(e => e.op === 'dnr').at(-1);
    assert.deepEqual(lastDnr, { op: 'dnr', removeRuleIds: [910004], addRules: [] });

    // Two jobs and an operator can use the same URL. Only each job's own tab is released.
    const operatorWork = {
        id: 'work-operator-tab-1',
        url: 'https://zakupki.gov.ru/epz/order/notice/ea20/view/common-info.html?regNumber=9999999999999999999',
    };
    tabs.set(800, { id: 800, url: operatorWork.url, status: 'loading' });
    const otherWork = { ...operatorWork, id: 'other-owner' };
    const before = events.filter(e => e.op === 'create').length;
    await Promise.all([ensureWorkTab(operatorWork, deps), ensureWorkTab(operatorWork, deps), ensureWorkTab(otherWork, deps)]);
    assert.equal(events.filter(e => e.op === 'create').length - before, 2);
    assert.equal(await ensureWorkTab(operatorWork, deps), true);
    assert.deepEqual([...tabs.keys()].sort(), [702, 800]);
    assert.equal(await ensureWorkTab(otherWork, deps), true);
    assert.deepEqual([...tabs.keys()], [800]);

    _setTestState({ resetPort: true, downloadJob: null, clearWorkTabs: true });
});

test('buildSessionCookiePayload exports antibot JWT session cookies strictly when auth token is present', () => {
    assert.equal(buildSessionCookiePayload([]), null);
    assert.equal(
        buildSessionCookiePayload([{ name: 'session-cookie', value: 'abc', expirationDate: 1900000000 }]),
        null,
        'without antibot auth cookie, session must not be exported',
    );
    const payload = buildSessionCookiePayload(
        [
            { name: 'session-cookie', value: 'xyz' },
            { name: 'techaro.lol-anubis-auth-347ddb4a', value: 'hdr.pay.sig', expirationDate: 1800000123.9 },
            { name: 'bad;name', value: 'ignored' },
        ],
        'zakupki.gov.ru',
        'Mozilla/5.0 YaBrowser',
    );
    assert.ok(payload);
    assert.equal(payload.domain, 'zakupki.gov.ru');
    assert.equal(payload.antibot_auth_present, true);
    assert.equal(payload.expires_at, 1800000123);
    assert.equal(payload.user_agent, 'Mozilla/5.0 YaBrowser');
    assert.equal(
        payload.cookie_header,
        'session-cookie=xyz; techaro.lol-anubis-auth-347ddb4a=hdr.pay.sig',
    );
});

test('inspectInitialBytes allows valid detail HTML when allowHtml=true but still blocks Anubis and maintenance pages', () => {
    const enc = new TextEncoder();
    const cardHtml = enc.encode('<!doctype html><html><body><a class="cardMainInfo__purchaseLink">0338200009125000001</a></body></html>');
    assert.equal(inspectInitialBytes(cardHtml, 'text/html; charset=utf-8').kind, 'html_error');
    assert.equal(inspectInitialBytes(cardHtml, 'text/html; charset=utf-8', { allowHtml: true }).kind, 'ok');

    const anubisHtml = enc.encode('<!doctype html><html><script id="anubis_challenge">{}</script></html>');
    assert.equal(inspectInitialBytes(anubisHtml, 'text/html; charset=utf-8', { allowHtml: true }).kind, 'anubis');

    const maintenanceHtml = enc.encode('<!doctype html><html><body>Ведутся технические работы</body></html>');
    assert.equal(inspectInitialBytes(maintenanceHtml, 'text/html; charset=utf-8', { allowHtml: true }).kind, 'html_error');
});
