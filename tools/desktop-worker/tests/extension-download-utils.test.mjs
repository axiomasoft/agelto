import test from 'node:test';
import assert from 'node:assert/strict';
import {
    RedirectTracker,
    WorkTabRetryTracker,
    buildDownloadRefererRule,
    evaluateTier2CompletionItem,
    filterProxyBypassList,
    inspectInitialBytes,
    isAllowedRedirectUrl,
    isProxyStatusAllowed,
    isTier2DangerSafe,
    normalizeProgressControlReply,
    parseContentDispositionFilename,
    sanitizeBasename,
    validateContentRange,
} from '../extension/download-utils.mjs';
import { fetchWithValidatedRedirects, runTier1Download } from '../extension/offscreen.js';
import {
    _setTestState,
    ensureWorkTab,
    handleOffscreenControlMessage,
    handleTier2DownloadChanged,
} from '../extension/background.js';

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
});

test('DNR Referer rule uses exact anchored regexFilter and never matches neighboring URLs', () => {
    const target = 'https://zakupki.gov.ru/44fz/filestore/public/1.0/download/priz/file.html?uid=1&a=b';
    const referer = 'https://zakupki.gov.ru/epz/order/notice/ea20/view/documents.html?regNumber=123';
    const rule = buildDownloadRefererRule(910001, target, referer, ['xmlhttprequest', 'other']);
    assert.ok(rule);
    assert.equal(typeof rule.condition.regexFilter, 'string');
    const re = new RegExp(rule.condition.regexFilter);
    assert.equal(re.test(target), true);
    assert.equal(re.test(target + '0'), false);
    assert.equal(re.test(target + '&extra=1'), false);
    assert.equal(re.test('https://evil.example/?next=' + target), false);
    assert.equal(re.test('https://zakupki.gov.ru/44fz/filestore/public/1.0/download/priz/fileXhtml?uid=1&a=b'), false);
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
