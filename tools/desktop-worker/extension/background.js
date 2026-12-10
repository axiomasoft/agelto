import { readCommonInfo, sourceProblem } from './card.mjs';
import {
    RedirectTracker,
    WorkTabRetryTracker,
    buildDownloadRefererRule,
    buildRedirectAllowRules,
    buildRedirectBlockRule,
    buildSessionCookiePayload,
    buildWorkTabMediaBlockRule,
    evaluateTier2CompletionItem,
    filterProxyBypassList,
    isLoopbackHttpUrl,
    isProxyStatusAllowed,
    isTier2DangerSafe,
    normalizeProgressControlReply,
    sanitizeBasename,
} from './download-utils.mjs';

let port;
const pending = new Map();

// In-memory only: proxy & download bearer tokens never touch chrome.storage, disk, or logs.
let activeProxy = null;
let appliedGeneration = null;
let transientBlocked = false;
let applyingProxy = false;
let proxyApplyChain = Promise.resolve();
let heartbeatInFlight = null;
let syncTimer = null;
let reconnectTimer = null;
let reconnectDelayMs = 500;
let lastExportedCookieFingerprint = null;
const authAttempts = new Map();

// Active download job (max 1 concurrent download per browser profile)
const DNR_REFERER_RULE_ID = 910001;
const DNR_REDIRECT_BLOCK_RULE_ID = 910002;
const DNR_REDIRECT_ALLOW_RULE_ID = 910003;
const DNR_WORK_TAB_MEDIA_BLOCK_RULE_ID = 910004;
const DNR_REDIRECT_ALLOW_BASE_RULE_ID = 910010;
const DNR_REDIRECT_ALLOW_MAX_RULES = 90;
let activeRedirectAllowRuleIds = [];
let activeDownloadJob = null; // { job, mode, challengeRetried, dnrRuleId, tier2DownloadId, tier2Completed, aborted, relativeFilename }
let activeRedirectTracker = null;
let tier2HeartbeatTimer = null;

// Tracks works already opened in a managed tab inside the operator's real browser
// so we never spam duplicate tabs or touch operator-owned tabs.
const managedTabs = new Map(); // workId -> { tabId, openedAt, ownedByExtension }
const activeChallengeTabIds = new Set(); // tabId currently running antibot challenge resolution
const pendingTabOperations = new Map();
const tabStorageKey = workId => 'agelto.workTab.' + workId;
const operatorClosedWorks = new Set(); // workId closed explicitly by operator
const workTabRetries = new WorkTabRetryTracker();

const IDLE_TAB_DISCARD_INTERVAL_MS = 60_000;
const IDLE_DISCARD_EXCLUDED_URL_PREFIXES = [
    'chrome://',
    'browser://',
    'about:blank',
    'chrome-extension://',
    'devtools://',
    'chrome-error://',
];
let lastIdleDiscardAt = null;
let idleDiscardInFlight = null;

async function trackManagedTab(workId, entry) {
    managedTabs.set(workId, entry);
    await globalThis.chrome?.storage?.session?.set({ [tabStorageKey(workId)]: entry });
}

async function forgetManagedTab(workId) {
    managedTabs.delete(workId);
    await globalThis.chrome?.storage?.session?.remove(tabStorageKey(workId));
}

function trackOperatorClosedWork(workId) {
    if (!operatorClosedWorks.has(workId) && operatorClosedWorks.size >= 200) {
        const oldest = operatorClosedWorks.keys().next().value;
        if (oldest !== undefined) operatorClosedWorks.delete(oldest);
    }
    operatorClosedWorks.add(workId);
}

function failAllPending(error) {
    const callbacks = [...pending.values()];
    pending.clear();
    for (const done of callbacks) {
        done({ error });
    }
}

function scheduleReconnect() {
    if (reconnectTimer) return;
    const delay = reconnectDelayMs;
    reconnectDelayMs = Math.min(5000, reconnectDelayMs * 2);
    reconnectTimer = setTimeout(() => {
        reconnectTimer = null;
        heartbeat().catch(() => {});
    }, delay);
}

function normalizeHost(host) {
    return typeof host === 'string' ? host.toLowerCase().replace(/^\[|\]$/g, '') : '';
}

function sanitizeReplyForPopup(reply) {
    if (!reply || typeof reply !== 'object' || !reply.data || typeof reply.data !== 'object') {
        return reply;
    }
    const { desiredProxy: _removedProxy, downloadJob: _removedJob, ...safeData } = reply.data;
    return { ...reply, data: safeData };
}

function statusRequestPayload() {
    const extensionVersion =
        typeof chrome !== 'undefined' && typeof chrome.runtime?.getManifest === 'function'
            ? chrome.runtime.getManifest()?.version ?? null
            : null;
    return {
        method: 'status',
        hasActiveProxy: activeProxy !== null,
        appliedGeneration,
        activeProxyPort: activeProxy ? activeProxy.port : null,
        extensionVersion,
    };
}

export function connect(deps = {}) {
    if (port) return port;
    const runtimeApi = deps.runtime || (typeof chrome !== 'undefined' ? chrome.runtime : undefined);
    const channel = runtimeApi.connectNative('ru.agelto.desktop');
    port = channel;
    channel.onMessage.addListener(reply => {
        reconnectDelayMs = 500;
        pending.get(reply.id)?.(reply);
    });
    channel.onDisconnect.addListener(() => {
        const chromeLastError = typeof chrome !== 'undefined' ? chrome?.runtime?.lastError?.message : undefined;
        const error = runtimeApi?.lastError?.message || chromeLastError || 'Соединение с Agelto закрыто';
        port = undefined;
        failAllPending(error);
        abortActiveDownload(deps).catch(() => {});
        if (!deps.skipReconnect) {
            scheduleReconnect();
        }
    });
    return channel;
}

function request(message, timeoutMs = 15000) {
    const id = crypto.randomUUID();
    return new Promise(resolve => {
        const finish = reply => {
            clearTimeout(timer);
            pending.delete(id);
            resolve(reply);
        };
        const timer = setTimeout(() => {
            const stalePort = port;
            port = undefined;
            if (stalePort) {
                try { stalePort.disconnect(); } catch {}
            }
            finish({ error: `Agelto не ответил за ${Math.round(timeoutMs / 1000)} секунд` });
            failAllPending('Соединение с Agelto переподключается после таймаута');
            scheduleReconnect();
        }, timeoutMs);
        pending.set(id, finish);
        try {
            connect().postMessage({ ...message, id });
        } catch (error) {
            finish({ error: error.message });
            scheduleReconnect();
        }
    });
}

function setProxySettings(config) {
    return new Promise((resolve, reject) => {
        chrome.proxy.settings.set({ value: config, scope: 'regular' }, () => {
            if (chrome.runtime.lastError) reject(new Error(chrome.runtime.lastError.message));
            else resolve();
        });
    });
}

function getProxySettings() {
    return new Promise((resolve, reject) => {
        chrome.proxy.settings.get({ incognito: false }, details => {
            if (chrome.runtime.lastError) reject(new Error(chrome.runtime.lastError.message));
            else resolve(details);
        });
    });
}

function applyDesiredProxy(desired) {
    const run = async () => {
        if (!desired || !desired.generation) return;
        if (desired.pending_drain) return;

        const isTransient = desired.mode === 'blocked'
            && (desired.block_reason === 'sync_agent_unavailable'
                || String(desired.generation).startsWith('transient:'));

        if (!isTransient && appliedGeneration === desired.generation && !desired.force_reapply) {
            return;
        }
        if (isTransient && transientBlocked && !desired.force_reapply) {
            return;
        }

        applyingProxy = true;
        try {
            if (desired.mode === 'blocked') {
                // Fail-closed: point browser at unreachable loopback port 1 so traffic never leaks direct.
                activeProxy = null;
                authAttempts.clear();
                await setProxySettings({
                    mode: 'fixed_servers',
                    rules: {
                        singleProxy: { scheme: 'http', host: '127.0.0.1', port: 1 },
                        bypassList: ['<-loopback>'],
                    },
                });
                const check = await getProxySettings();
                if (check.levelOfControl !== 'controlled_by_this_extension') {
                    await request({
                        method: 'proxy_ack',
                        generation: isTransient ? 'transient:sync_agent_unavailable' : desired.generation,
                        status: 'proxy_conflict',
                        error: 'levelOfControl=' + check.levelOfControl,
                    });
                    return;
                }
                if (isTransient) {
                    // DW-1: never poison `appliedGeneration` with a real generation during transient unavailability.
                    appliedGeneration = null;
                    transientBlocked = true;
                    await request({
                        method: 'proxy_ack',
                        generation: 'transient:sync_agent_unavailable',
                        status: 'blocked',
                        error: 'sync_agent_unavailable',
                    });
                } else {
                    transientBlocked = false;
                    appliedGeneration = desired.generation;
                    await request({
                        method: 'proxy_ack',
                        generation: desired.generation,
                        status: 'blocked',
                        error: desired.block_reason || 'route_blocked',
                    });
                }
                return;
            }

            if (desired.mode === 'direct') {
                activeProxy = null;
                authAttempts.clear();
                await setProxySettings({ mode: 'direct' });
                const check = await getProxySettings();
                if (check.levelOfControl !== 'controlled_by_this_extension') {
                    await request({
                        method: 'proxy_ack',
                        generation: desired.generation,
                        status: 'proxy_conflict',
                        error: 'levelOfControl=' + check.levelOfControl,
                    });
                    return;
                }
                transientBlocked = false;
                appliedGeneration = desired.generation;
                await request({
                    method: 'proxy_ack',
                    generation: desired.generation,
                    status: 'applied',
                    error: null,
                });
                return;
            }

            if (desired.mode === 'proxy' && desired.proxy) {
                const { scheme, host, port: proxyPort, username, password } = desired.proxy;
                if (!['http', 'https'].includes(scheme) || !host || !Number.isInteger(proxyPort)) {
                    await request({
                        method: 'proxy_ack',
                        generation: desired.generation,
                        status: 'apply_failed',
                        error: 'invalid_proxy_descriptor',
                    });
                    return;
                }
                // DW-5 / 03 §3.1: STRICTLY ban `<-loopback>` in `mode === 'proxy'` so 127.0.0.1 ingest never hits upstream proxy.
                const bypassList = filterProxyBypassList(desired.bypassList);
                activeProxy = {
                    scheme,
                    host,
                    port: proxyPort,
                    username: username || null,
                    password: password || null,
                    generation: desired.generation,
                };
                authAttempts.clear();
                await setProxySettings({
                    mode: 'fixed_servers',
                    rules: {
                        singleProxy: { scheme, host, port: proxyPort },
                        bypassList,
                    },
                });
                const check = await getProxySettings();
                if (check.levelOfControl !== 'controlled_by_this_extension') {
                    activeProxy = null;
                    await request({
                        method: 'proxy_ack',
                        generation: desired.generation,
                        status: 'proxy_conflict',
                        error: 'levelOfControl=' + check.levelOfControl,
                    });
                    return;
                }
                transientBlocked = false;
                appliedGeneration = desired.generation;
                await request({
                    method: 'proxy_ack',
                    generation: desired.generation,
                    status: 'applied',
                    error: null,
                });
            }
        } catch (error) {
            await request({
                method: 'proxy_ack',
                generation: isTransient ? 'transient:sync_agent_unavailable' : desired.generation,
                status: 'apply_failed',
                error: String(error.message || error).slice(0, 200),
            });
        } finally {
            applyingProxy = false;
        }
    };
    proxyApplyChain = proxyApplyChain.then(run, run);
    return proxyApplyChain;
}

if (typeof chrome !== 'undefined' && chrome.proxy?.settings?.onChange) {
    chrome.proxy.settings.onChange.addListener(details => {
        if (applyingProxy || (!appliedGeneration && !transientBlocked)) return;
        if (details.levelOfControl !== 'controlled_by_this_extension') {
            appliedGeneration = null;
            transientBlocked = false;
            activeProxy = null;
            request({
                method: 'proxy_ack',
                generation: null,
                status: 'proxy_conflict',
                error: 'external_proxy_change:' + details.levelOfControl,
            }).catch(() => {});
        }
    });
}

if (typeof chrome !== 'undefined' && chrome.webRequest?.onAuthRequired) {
    chrome.webRequest.onAuthRequired.addListener(
        (details, callback) => {
            const handleAuth = () => {
                if (!activeProxy) {
                    callback({ cancel: true });
                    return;
                }
                if (!activeProxy.username || !activeProxy.password) {
                    request({
                        method: 'proxy_ack',
                        generation: activeProxy.generation,
                        status: 'proxy_auth_failed',
                        error: 'HTTP 407: прокси требует авторизацию, но учётные данные не настроены',
                    }).catch(() => {});
                    callback({ cancel: true });
                    return;
                }
                const sameHost = normalizeHost(details.challenger?.host) === normalizeHost(activeProxy.host);
                const samePort = details.challenger?.port === activeProxy.port;
                if (!sameHost || !samePort) {
                    callback({ cancel: true });
                    return;
                }
                const key = details.requestId + ':' + activeProxy.generation;
                const count = authAttempts.get(key) || 0;
                if (count >= 1) {
                    authAttempts.delete(key);
                    request({
                        method: 'proxy_ack',
                        generation: activeProxy.generation,
                        status: 'proxy_auth_failed',
                        error: 'HTTP 407 proxy authentication rejected',
                    }).catch(() => {});
                    callback({ cancel: true });
                    return;
                }
                authAttempts.set(key, count + 1);
                if (authAttempts.size > 200) {
                    const oldestKey = authAttempts.keys().next().value;
                    if (oldestKey !== undefined) authAttempts.delete(oldestKey);
                }
                callback({
                    authCredentials: {
                        username: activeProxy.username,
                        password: activeProxy.password,
                    },
                });
            };

            if (!details.isProxy) {
                callback({});
                return;
            }
            if (!activeProxy) {
                Promise.race([
                    heartbeat().catch(() => {}),
                    new Promise(resolve => setTimeout(resolve, 3000)),
                ]).then(handleAuth, () => callback({ cancel: true }));
                return;
            }
            handleAuth();
        },
        { urls: ['<all_urls>'] },
        ['asyncBlocking'],
    );
}

// =========================================================================
// Dual-Plane Download Bridge (Tier-1 Offscreen + DNR, Tier-2 chrome.downloads)
// =========================================================================

export async function setDownloadRefererRule(targetUrl, refererUrl, resourceTypes, allowedHosts = [], dnrApi = null) {
    const api = dnrApi || (typeof chrome !== 'undefined' ? chrome.declarativeNetRequest : undefined);
    if (!api?.updateSessionRules) return false;
    await clearDownloadRefererRule(api);
    const addRules = [];
    const allowHttp = isLoopbackHttpUrl(targetUrl);
    const refRule = buildDownloadRefererRule(DNR_REFERER_RULE_ID, targetUrl, refererUrl, resourceTypes);
    if (refRule) addRules.push(refRule);
    const allowRules = buildRedirectAllowRules(
        DNR_REDIRECT_ALLOW_BASE_RULE_ID,
        targetUrl,
        allowedHosts,
        resourceTypes,
        allowHttp,
    ).slice(0, DNR_REDIRECT_ALLOW_MAX_RULES);
    for (const rule of allowRules) {
        addRules.push(rule);
    }
    const blockRule = buildRedirectBlockRule(DNR_REDIRECT_BLOCK_RULE_ID, allowedHosts, resourceTypes, targetUrl);
    if (blockRule) addRules.push(blockRule);
    if (addRules.length === 0) return false;
    const removeIds = [
        DNR_REFERER_RULE_ID,
        DNR_REDIRECT_BLOCK_RULE_ID,
        DNR_REDIRECT_ALLOW_RULE_ID,
        ...allowRules.map(r => r.id),
    ];
    await api.updateSessionRules({
        removeRuleIds: removeIds,
        addRules,
    });
    activeRedirectAllowRuleIds = allowRules.map(r => r.id);
    return true;
}

async function clearDownloadRefererRule(dnrApi = null) {
    const api = dnrApi || (typeof chrome !== 'undefined' ? chrome.declarativeNetRequest : undefined);
    if (!api?.updateSessionRules) return;
    const removeIds = new Set([
        DNR_REFERER_RULE_ID,
        DNR_REDIRECT_BLOCK_RULE_ID,
        DNR_REDIRECT_ALLOW_RULE_ID,
        ...activeRedirectAllowRuleIds,
    ]);
    try {
        if (typeof api.getSessionRules === 'function') {
            const existing = await api.getSessionRules();
            for (const rule of existing || []) {
                if (
                    rule?.id >= DNR_REDIRECT_ALLOW_BASE_RULE_ID
                    && rule.id < DNR_REDIRECT_ALLOW_BASE_RULE_ID + DNR_REDIRECT_ALLOW_MAX_RULES
                ) {
                    removeIds.add(rule.id);
                }
            }
        }
    } catch {}
    try {
        await api.updateSessionRules({
            removeRuleIds: [...removeIds],
        });
    } catch {}
    activeRedirectAllowRuleIds = [];
}

export async function syncWorkTabMediaBlockRule(dnrApi = null) {
    const api = dnrApi || (typeof chrome !== 'undefined' ? chrome.declarativeNetRequest : undefined);
    if (!api?.updateSessionRules) return false;
    const ownedTabIds = [];
    for (const entry of managedTabs.values()) {
        if (entry?.ownedByExtension && Number.isInteger(entry.tabId) && entry.tabId > 0) {
            ownedTabIds.push(entry.tabId);
        }
    }
    const rule = buildWorkTabMediaBlockRule(DNR_WORK_TAB_MEDIA_BLOCK_RULE_ID, ownedTabIds);
    try {
        await api.updateSessionRules({
            removeRuleIds: [DNR_WORK_TAB_MEDIA_BLOCK_RULE_ID],
            addRules: rule ? [rule] : [],
        });
        return Boolean(rule);
    } catch {
        return false;
    }
}

async function ensureOffscreenDocument() {
    if (!chrome.offscreen?.createDocument) {
        throw new Error('chrome.offscreen API unavailable');
    }
    const offscreenUrl = chrome.runtime.getURL('offscreen.html');
    if (chrome.runtime.getContexts) {
        const contexts = await chrome.runtime.getContexts({
            contextTypes: ['OFFSCREEN_DOCUMENT'],
            documentUrls: [offscreenUrl],
        });
        if (contexts.length > 0) return;
    } else if (chrome.offscreen.hasDocument && await chrome.offscreen.hasDocument()) {
        return;
    }
    await chrome.offscreen.createDocument({
        url: 'offscreen.html',
        reasons: ['BLOBS'],
        justification: 'Stream EIS document downloads to local loopback ingest server in 4 MiB PUT chunks',
    });
}

async function closeOffscreenDocumentIfIdle(offscreenApi = null) {
    const api = offscreenApi || (typeof chrome !== 'undefined' ? chrome.offscreen : undefined);
    if (activeDownloadJob || !api?.closeDocument) return;
    try {
        if (api.hasDocument) {
            const exists = await api.hasDocument();
            if (!exists) return;
        }
        await api.closeDocument();
    } catch {}
}

function stopTier2Heartbeat() {
    if (tier2HeartbeatTimer) {
        clearInterval(tier2HeartbeatTimer);
        tier2HeartbeatTimer = null;
    }
}

async function cleanupActiveDownload(deps = {}) {
    stopTier2Heartbeat();
    await clearDownloadRefererRule(deps.declarativeNetRequest);
    activeRedirectTracker?.reset();
    activeRedirectTracker = null;
    if (activeDownloadJob?.job?.upload && typeof activeDownloadJob.job.upload === 'object') {
        activeDownloadJob.job.upload.bearer_token = '';
    }
    activeDownloadJob = null;
    await closeOffscreenDocumentIfIdle(deps.offscreen);
}

async function abortActiveDownload(deps = {}) {
    const current = activeDownloadJob;
    if (!current) {
        stopTier2Heartbeat();
        return;
    }
    current.aborted = true;
    const runtimeApi = deps.runtime || (typeof chrome !== 'undefined' ? chrome.runtime : undefined);
    const downloadsApi = deps.downloads || (typeof chrome !== 'undefined' ? chrome.downloads : undefined);
    const jobId = current.job.job_id;
    const mode = current.mode;
    const tier2Id = current.tier2DownloadId;
    const tier2Completed = Boolean(current.tier2Completed);
    await cleanupActiveDownload(deps);

    if (mode === 'mv3_loopback' && runtimeApi?.sendMessage) {
        await runtimeApi.sendMessage({
            target: 'offscreen',
            type: 'ABORT_DOWNLOAD',
            job_id: jobId,
        }).catch(() => {});
    } else if (mode === 'downloads_api' && tier2Id != null && !tier2Completed && downloadsApi) {
        await downloadsApi.cancel?.(tier2Id).catch(() => {});
        await downloadsApi.erase?.({ id: tier2Id }).catch(() => {});
    }
}

async function waitForAnubisChallengeResolution(job) {
    const challengeUrl = job.referer_url || job.target_url;
    const tab = await chrome.tabs.create({ url: challengeUrl, active: true }).catch(() => null);
    if (!tab?.id) return false;
    const tabId = tab.id;
    activeChallengeTabIds.add(tabId);
    const deadline = Date.now() + 45000;
    try {
        while (Date.now() < deadline) {
            await new Promise(resolve => setTimeout(resolve, 1500));
            const current = await chrome.tabs.get(tabId).catch(() => null);
            if (!current) return false;
            if (current.status === 'complete' && typeof current.url === 'string' && current.url.startsWith('https://')) {
                const [check] = await chrome.scripting.executeScript({
                    target: { tabId },
                    func: () => {
                        const html = document.documentElement?.innerHTML || '';
                        return !html.includes('anubis_challenge') && !html.includes('/.within.website/x/');
                    },
                }).catch(() => [{ result: false }]);
                if (check?.result === true) {
                    return true;
                }
            }
        }
        return false;
    } finally {
        activeChallengeTabIds.delete(tabId);
        await chrome.tabs.remove(tabId).catch(() => {});
    }
}

async function abortActiveDownloadOnRedirect(reason, deps = {}) {
    const current = activeDownloadJob;
    if (!current) return;
    const jobId = current.job.job_id;
    const leaseAttempt = current.job.lease_attempt ?? null;
    const leaseToken = current.job.lease_token ?? null;
    const requestFn = deps.request || request;
    await abortActiveDownload(deps);
    await requestFn({
        method: 'download_failed',
        job_id: jobId,
        lease_attempt: leaseAttempt,
        lease_token: leaseToken,
        error_code: 'redirect_disallowed',
        detail: String(reason || 'Redirect outside allowlist or max hops exceeded').slice(0, 300),
        http_status: null,
        retryable: false,
        fallback_to_downloads_recommended: false,
    }).catch(() => {});
}

if (typeof chrome !== 'undefined' && chrome.webRequest?.onBeforeRedirect) {
    chrome.webRequest.onBeforeRedirect.addListener(
        details => {
            if (!activeDownloadJob || activeDownloadJob.aborted || !activeRedirectTracker || details.tabId !== -1) return;
            const ingestEndpoint = activeDownloadJob.job?.upload?.endpoint;
            if (ingestEndpoint && typeof details.url === 'string' && details.url.startsWith(ingestEndpoint)) {
                return;
            }
            const verdict = activeRedirectTracker.recordRedirect(
                details.requestId,
                details.url,
                details.redirectUrl,
            );
            if (!verdict.allowed) {
                activeDownloadJob.aborted = true;
                activeDownloadJob.redirectError = verdict.reason;
                abortActiveDownloadOnRedirect(verdict.reason).catch(() => {});
            }
        },
        { urls: ['<all_urls>'] },
    );
}

export async function startDownloadJob(job, deps = {}) {
    if (!job || !job.job_id || !job.target_url) return;
    if (activeDownloadJob) return;

    const runtimeApi = deps.runtime || (typeof chrome !== 'undefined' ? chrome.runtime : undefined);
    const downloadsApi = deps.downloads || (typeof chrome !== 'undefined' ? chrome.downloads : undefined);
    const requestFn = deps.request || request;
    const mode = job.mode === 'downloads_api' ? 'downloads_api' : 'mv3_loopback';
    const allowHttp = isLoopbackHttpUrl(job.target_url);
    activeRedirectTracker = new RedirectTracker(job.allowed_redirect_hosts, allowHttp);
    const jobEntry = {
        job,
        mode,
        challengeRetried: false,
        tier2DownloadId: null,
        tier2Completed: false,
        aborted: false,
        redirectError: null,
        relativeFilename: job.relative_filename || `agelto-jobs/${job.job_id}.bin`,
    };
    activeDownloadJob = jobEntry;

    try {
        if (mode === 'mv3_loopback') {
            await setDownloadRefererRule(
                job.target_url,
                job.referer_url,
                ['xmlhttprequest', 'other'],
                job.allowed_redirect_hosts,
                deps.declarativeNetRequest,
            );
            if (jobEntry.aborted || activeDownloadJob !== jobEntry) return;
            if (!deps.skipEnsureOffscreen) {
                await ensureOffscreenDocument();
            }
            if (jobEntry.aborted || activeDownloadJob !== jobEntry) return;
            try {
                await runtimeApi.sendMessage({
                    target: 'offscreen',
                    type: 'START_DOWNLOAD',
                    job,
                });
            } catch {
                if (jobEntry.aborted || activeDownloadJob !== jobEntry) return;
                await new Promise(resolve => setTimeout(resolve, 100));
                if (jobEntry.aborted || activeDownloadJob !== jobEntry) return;
                await runtimeApi.sendMessage({
                    target: 'offscreen',
                    type: 'START_DOWNLOAD',
                    job,
                });
            }
            if (jobEntry.aborted || activeDownloadJob !== jobEntry) {
                await runtimeApi?.sendMessage?.({
                    target: 'offscreen',
                    type: 'ABORT_DOWNLOAD',
                    job_id: job.job_id,
                }).catch(() => {});
            }
            return;
        }

        // Tier-2 Fallback: chrome.downloads.download()
        if (!downloadsApi?.download) {
            throw new Error('chrome.downloads API unavailable');
        }
        await setDownloadRefererRule(
            job.target_url,
            job.referer_url,
            ['main_frame', 'sub_frame', 'other'],
            job.allowed_redirect_hosts,
            deps.declarativeNetRequest,
        );
        if (jobEntry.aborted || activeDownloadJob !== jobEntry) return;
        const downloadId = await downloadsApi.download({
            url: job.target_url,
            filename: jobEntry.relativeFilename,
            conflictAction: 'overwrite',
            saveAs: false,
        });
        if (jobEntry.aborted || !activeDownloadJob || activeDownloadJob !== jobEntry) {
            await downloadsApi.cancel?.(downloadId).catch(() => {});
            await downloadsApi.erase?.({ id: downloadId }).catch(() => {});
            return;
        }
        jobEntry.tier2DownloadId = downloadId;

        stopTier2Heartbeat();
        tier2HeartbeatTimer = setInterval(async () => {
            if (!activeDownloadJob || activeDownloadJob !== jobEntry || jobEntry.tier2DownloadId !== downloadId) return;
            const [item] = await downloadsApi.search({ id: downloadId }).catch(() => []);
            const reply = await requestFn({
                method: 'download_progress',
                job_id: job.job_id,
                lease_attempt: job.lease_attempt ?? null,
                lease_token: job.lease_token ?? null,
                bytes_sent: item?.bytesReceived || 0,
                chunk_seq: 0,
            });
            const verdict = normalizeProgressControlReply(reply);
            if (verdict.abort) {
                await abortActiveDownload(deps);
            }
        }, 9000);
    } catch (error) {
        const failedJobId = job.job_id;
        const wasAborted = jobEntry.aborted;
        await cleanupActiveDownload(deps);
        if (!wasAborted) {
            await requestFn({
                method: 'download_failed',
                job_id: failedJobId,
                lease_attempt: job.lease_attempt ?? null,
                lease_token: job.lease_token ?? null,
                error_code: 'source_unavailable',
                detail: String(error?.message || error).slice(0, 300),
                http_status: null,
                retryable: true,
                fallback_to_downloads_recommended: mode === 'mv3_loopback',
            }).catch(() => {});
        }
    }
}

if (typeof chrome !== 'undefined' && chrome.downloads?.onDeterminingFilename) {
    chrome.downloads.onDeterminingFilename.addListener((item, suggest) => {
        if (
            activeDownloadJob
            && activeDownloadJob.mode === 'downloads_api'
            && (activeDownloadJob.tier2DownloadId === item.id
                || item.byExtensionId === chrome.runtime.id)
        ) {
            suggest({
                filename: activeDownloadJob.relativeFilename,
                conflictAction: 'overwrite',
            });
            return true;
        }
        return false;
    });
}

export async function handleTier2DownloadChanged(delta, deps = {}) {
    if (!activeDownloadJob || activeDownloadJob.mode !== 'downloads_api' || activeDownloadJob.aborted) return false;
    if (delta.id !== activeDownloadJob.tier2DownloadId) return false;

    const requestFn = deps.request || request;
    const downloadsApi = deps.downloads || (typeof chrome !== 'undefined' ? chrome.downloads : undefined);
    const currentJob = activeDownloadJob;
    const jobId = currentJob.job.job_id;
    const leaseAttempt = currentJob.job.lease_attempt ?? null;
    const leaseToken = currentJob.job.lease_token ?? null;

    // Yandex Protect quarantine / dangerous file detection: STRICTLY require `danger === 'safe'`.
    if (delta.danger?.current && !isTier2DangerSafe(delta.danger.current)) {
        await downloadsApi.cancel(delta.id).catch(() => {});
        await downloadsApi.erase({ id: delta.id }).catch(() => {});
        await requestFn({
            method: 'download_failed',
            job_id: jobId,
            lease_attempt: leaseAttempt,
            lease_token: leaseToken,
            error_code: 'protect_quarantined',
            detail: 'Yandex Protect danger=' + delta.danger.current,
            http_status: null,
            retryable: false,
            fallback_to_downloads_recommended: false,
        });
        await cleanupActiveDownload(deps);
        return true;
    }

    if (delta.state?.current === 'interrupted') {
        await downloadsApi.erase({ id: delta.id }).catch(() => {});
        await requestFn({
            method: 'download_failed',
            job_id: jobId,
            lease_attempt: leaseAttempt,
            lease_token: leaseToken,
            error_code: 'source_unavailable',
            detail: 'chrome.downloads interrupted: ' + (delta.error?.current || 'unknown'),
            http_status: null,
            retryable: true,
            fallback_to_downloads_recommended: false,
        });
        await cleanupActiveDownload(deps);
        return true;
    }

    if (delta.state?.current === 'complete') {
        currentJob.tier2Completed = true;
        stopTier2Heartbeat();
        let searchError = null;
        const searchResults = await downloadsApi.search({ id: delta.id }).catch(err => {
            searchError = err;
            return null;
        });
        const item = Array.isArray(searchResults) ? searchResults[0] : null;
        if (searchError || !item) {
            // NEVER call removeFile or erase when downloads.search fails or item is missing!
            await requestFn({
                method: 'download_failed',
                job_id: jobId,
                lease_attempt: leaseAttempt,
                lease_token: leaseToken,
                error_code: 'source_unavailable',
                detail: searchError
                    ? 'chrome.downloads.search failed'
                    : 'chrome.downloads item missing after complete',
                http_status: null,
                retryable: true,
                fallback_to_downloads_recommended: false,
            });
            await cleanupActiveDownload(deps);
            return true;
        }
        const allowHttp = isLoopbackHttpUrl(currentJob.job.target_url);
        const completionVerdict = evaluateTier2CompletionItem(item, currentJob.job, allowHttp);
        if (!completionVerdict.ok) {
            await downloadsApi.removeFile(delta.id).catch(() => {});
            await downloadsApi.erase({ id: delta.id }).catch(() => {});
            await requestFn({
                method: 'download_failed',
                job_id: jobId,
                lease_attempt: leaseAttempt,
                lease_token: leaseToken,
                error_code: completionVerdict.errorCode,
                detail: completionVerdict.detail,
                http_status: null,
                retryable: completionVerdict.retryable,
                fallback_to_downloads_recommended: false,
            });
            await cleanupActiveDownload(deps);
            return true;
        }

        const safeFilename = sanitizeBasename(currentJob.job.expected_filename, jobId)
            || sanitizeBasename(item?.filename, jobId)
            || null;

        const reply = await requestFn({
            method: 'download_tier2_complete',
            job_id: jobId,
            lease_attempt: leaseAttempt,
            lease_token: leaseToken,
            download_id: delta.id,
            relative_path: currentJob.relativeFilename,
            filename: safeFilename,
            mime: item?.mime || 'application/octet-stream',
            bytes_transferred: item?.fileSize || item?.bytesReceived || 0,
        });
        // Only delete browser file & download history AFTER receiving explicit ACK matching `cleanup_download_id === delta.id`.
        if (!reply?.error && reply?.data?.cleanup_download_id === delta.id) {
            const cleanupId = reply.data.cleanup_download_id;
            await downloadsApi.removeFile(cleanupId).catch(() => {});
            await downloadsApi.erase({ id: cleanupId }).catch(() => {});
        }
        await cleanupActiveDownload(deps);
        return true;
    }
    return false;
}

if (typeof chrome !== 'undefined' && chrome.downloads?.onChanged) {
    chrome.downloads.onChanged.addListener(delta => {
        handleTier2DownloadChanged(delta).catch(() => {});
    });
}

// =========================================================================
// Card Tab Automation (with DW-5 chrome-error:// & bounded retry backoff)
// =========================================================================

async function handleTabErrorPage(work, entry, tabId, tabsApi, requestFn, nowFn, dnrApi = null) {
    await forgetManagedTab(work.id);
    if (entry.ownedByExtension) {
        await tabsApi.remove(tabId).catch(() => {});
        await syncWorkTabMediaBlockRule(dnrApi);
    }
    const retry = workTabRetries.recordChromeError(work.id, nowFn(), 'eis_error_page');
    if (retry.exhausted) {
        const reply = await requestFn({
            method: 'problem',
            work: work.id,
            url: work.url,
            reason: 'eis_error_page',
        }).catch(err => ({ error: String(err?.message || err) }));
        if (!reply?.error) {
            workTabRetries.markProblemReported(work.id);
            return 'problem_reported';
        }
        return 'save_error';
    }
    return 'timeout';
}

async function tryProcessManagedTab(work, entry, deps = {}) {
    const tabId = entry.tabId;
    const tabsApi = deps.tabs || (typeof chrome !== 'undefined' ? chrome.tabs : undefined);
    const scriptingApi = deps.scripting || (typeof chrome !== 'undefined' ? chrome.scripting : undefined);
    const dnrApi = deps.declarativeNetRequest || null;
    const requestFn = deps.request || request;
    const nowFn = deps.now || Date.now;
    try {
        const tab = await tabsApi.get(tabId);
        if (!tab) return false;

        // DW-5: never hang forever or spin infinitely on `chrome-error://` tabs owned by the extension.
        if (typeof tab.url === 'string' && tab.url.startsWith('chrome-error://')) {
            if (tab.status === 'complete' || nowFn() - entry.openedAt > 15000) {
                return await handleTabErrorPage(work, entry, tabId, tabsApi, requestFn, nowFn, dnrApi);
            }
            return false;
        }

        if (tab.status !== 'complete') {
            if (nowFn() - entry.openedAt > 45000) {
                await forgetManagedTab(work.id);
                if (entry.ownedByExtension) {
                    await tabsApi.remove(tabId).catch(() => {});
                    await syncWorkTabMediaBlockRule(dnrApi);
                }
                return 'timeout';
            }
            return false;
        }

        const onExpectedUrl = tab.url === work.url;
        const onEisOrigin = typeof tab.url === 'string' && tab.url.startsWith('https://zakupki.gov.ru/');
        if (!onExpectedUrl && !onEisOrigin) return false;

        let probResult;
        try {
            const [prob] = await scriptingApi.executeScript({ target: { tabId }, func: sourceProblem });
            probResult = prob?.result;
        } catch {
            // Error pages in Chromium often keep the destination `tab.url` while blocking script injection.
            return await handleTabErrorPage(work, entry, tabId, tabsApi, requestFn, nowFn, dnrApi);
        }
        if (probResult) {
            const reply = await requestFn({ method: 'problem', work: work.id, url: work.url, reason: probResult });
            if (reply?.error) {
                return 'save_error';
            }
            await forgetManagedTab(work.id);
            operatorClosedWorks.delete(work.id);
            workTabRetries.clear(work.id);
            if (entry.ownedByExtension) {
                await tabsApi.remove(tabId).catch(() => {});
                await syncWorkTabMediaBlockRule(dnrApi);
            }
            return true;
        }
        if (!onExpectedUrl) return false;
        let cardRes;
        try {
            const [res] = await scriptingApi.executeScript({
                target: { tabId },
                func: readCommonInfo,
                args: [work.url],
            });
            cardRes = res?.result;
        } catch {
            return await handleTabErrorPage(work, entry, tabId, tabsApi, requestFn, nowFn, dnrApi);
        }
        if (cardRes?.fields) {
            const reply = await requestFn({ method: 'capture', work: work.id, url: tab.url, card: cardRes });
            if (reply?.error) {
                return 'save_error';
            }
            await forgetManagedTab(work.id);
            operatorClosedWorks.delete(work.id);
            workTabRetries.clear(work.id);
            if (entry.ownedByExtension) {
                await tabsApi.remove(tabId).catch(() => {});
                await syncWorkTabMediaBlockRule(dnrApi);
            }
            return true;
        }
        return false;
    } catch {
        return false;
    }
}

export async function ensureWorkTab(work, deps = {}) {
    if (!work || !work.id || !work.url) return false;
    if (pendingTabOperations.has(work.id)) return pendingTabOperations.get(work.id);
    const operation = processWorkTab(work, deps);
    pendingTabOperations.set(work.id, operation);
    try {
        return await operation;
    } finally {
        pendingTabOperations.delete(work.id);
    }
}

async function processWorkTab(work, deps) {
    const tabsApi = deps.tabs || (typeof chrome !== 'undefined' ? chrome.tabs : undefined);
    const dnrApi = deps.declarativeNetRequest || (typeof chrome !== 'undefined' ? chrome.declarativeNetRequest : undefined);
    const requestFn = deps.request || request;
    const nowFn = deps.now || Date.now;
    if (operatorClosedWorks.has(work.id)) {
        return false;
    }
    const pendingReason = workTabRetries.hasPendingProblem(work.id);
    if (pendingReason) {
        const reply = await requestFn({
            method: 'problem',
            work: work.id,
            url: work.url,
            reason: pendingReason,
        }).catch(err => ({ error: String(err?.message || err) }));
        if (!reply?.error) {
            workTabRetries.markProblemReported(work.id);
            return 'problem_reported';
        }
        return 'save_error';
    }
    if (!managedTabs.has(work.id)) {
        const key = tabStorageKey(work.id);
        const stored = await globalThis.chrome?.storage?.session?.get(key);
        const entry = stored?.[key];
        if (entry?.ownedByExtension === true && Number.isInteger(entry.tabId) && entry.tabId > 0) {
            managedTabs.set(work.id, entry);
        }
    }
    if (managedTabs.has(work.id)) {
        const entry = managedTabs.get(work.id);
        const existing = await tabsApi.get(entry.tabId).catch(() => null);
        if (existing) {
            return await tryProcessManagedTab(work, entry, deps);
        }
        await forgetManagedTab(work.id);
        trackOperatorClosedWork(work.id);
        if (entry.ownedByExtension) {
            await syncWorkTabMediaBlockRule(dnrApi);
        }
        return false;
    }
    if (!workTabRetries.canAttempt(work.id, nowFn())) {
        return false;
    }
    if (typeof tabsApi.update === 'function' && dnrApi?.updateSessionRules) {
        const created = await tabsApi.create({ url: 'about:blank', active: false }).catch(() => null);
        if (created?.id) {
            await trackManagedTab(work.id, { tabId: created.id, openedAt: nowFn(), ownedByExtension: true });
            await syncWorkTabMediaBlockRule(dnrApi);
            await tabsApi.update(created.id, { url: work.url }).catch(() => null);
        }
        return false;
    }
    const created = await tabsApi.create({ url: work.url, active: false }).catch(() => null);
    if (created?.id) {
        await trackManagedTab(work.id, { tabId: created.id, openedAt: nowFn(), ownedByExtension: true });
        await syncWorkTabMediaBlockRule(dnrApi);
    }
    return false;
}

function heartbeat() {
    if (heartbeatInFlight) return heartbeatInFlight;
    heartbeatInFlight = (async () => {
        let reply = await request(statusRequestPayload());
        if (!reply.error && reply.data?.desiredProxy) {
            await applyDesiredProxy(reply.data.desiredProxy);
            reply = await request(statusRequestPayload());
        }
        if (!reply.error && Array.isArray(reply.data?.cleanupDownloadIds) && typeof chrome !== 'undefined' && chrome.downloads) {
            for (const cleanupId of reply.data.cleanupDownloadIds) {
                if (Number.isInteger(cleanupId) && cleanupId > 0) {
                    await chrome.downloads.removeFile(cleanupId).catch(() => {});
                    await chrome.downloads.erase({ id: cleanupId }).catch(() => {});
                }
            }
        }
        // DW-5: strictly fail-closed proxyOk (missing proxy.status or reply.error -> false).
        const proxyOk = isProxyStatusAllowed(reply);

        if (!reply.error && proxyOk && typeof chrome !== 'undefined' && chrome.cookies?.getAll) {
            syncSessionCookies().catch(() => {});
        }

        let tabProblem = false;
        if (!reply.error && proxyOk && !reply.data?.maintenance) {
            if (reply.data?.work) {
                const tabState = await ensureWorkTab(reply.data.work);
                tabProblem = tabState === 'save_error' || tabState === 'timeout' || tabState === 'problem_reported';
            } else if (reply.data?.downloadJob && !activeDownloadJob) {
                startDownloadJob(reply.data.downloadJob).catch(() => {});
            }
        } else if (activeDownloadJob && (reply.error || !proxyOk)) {
            await abortActiveDownload();
        }
        const badge = (reply.error || tabProblem)
            ? '!'
            : !proxyOk
                ? 'X'
                : (reply.data?.work || activeDownloadJob) ? '1' : '';
        await chrome.action.setBadgeText({ text: badge });
    })().finally(() => {
        heartbeatInFlight = null;
    });
    return heartbeatInFlight;
}

async function syncSessionCookies() {
    if (typeof chrome === 'undefined' || !chrome.cookies?.getAll) return;
    const unpartitioned = await chrome.cookies.getAll({ domain: 'zakupki.gov.ru' }).catch(() => []) || [];
    const partitioned = await chrome.cookies.getAll({
        domain: 'zakupki.gov.ru',
        partitionKey: { topLevelSite: 'https://zakupki.gov.ru' },
    }).catch(() => []) || [];
    const allPartitioned = partitioned.length > 0
        ? partitioned
        : (await chrome.cookies.getAll({ domain: 'zakupki.gov.ru', partitionKey: {} }).catch(() => []) || []);
    const byName = new Map();
    for (const c of [...unpartitioned, ...allPartitioned]) {
        if (c && c.name) byName.set(c.name, c);
    }
    const cookies = Array.from(byName.values());
    if (cookies.length === 0) return;
    const ua = typeof navigator !== 'undefined' ? navigator.userAgent : null;
    const payload = buildSessionCookiePayload(cookies, 'zakupki.gov.ru', ua);
    if (!payload) return;
    const key = `${appliedGeneration ?? ''}|${payload.fingerprint}`;
    if (key === lastExportedCookieFingerprint) return;
    const reply = await request({
        method: 'session_cookies',
        domain: payload.domain,
        cookie_header: payload.cookie_header,
        user_agent: payload.user_agent,
        expires_at: payload.expires_at,
    }).catch(() => null);
    if (reply && !reply.error) {
        lastExportedCookieFingerprint = key;
    }
}

function isIdleDiscardExcludedUrl(url) {
    if (typeof url !== 'string') return false;
    const normalized = url.trim().toLowerCase();
    if (!normalized) return false;
    return IDLE_DISCARD_EXCLUDED_URL_PREFIXES.some(prefix => normalized.startsWith(prefix));
}

export async function discardIdleTabs(deps = {}) {
    const tabsApi = deps.tabs || (typeof chrome !== 'undefined' ? chrome.tabs : undefined);
    if (typeof tabsApi?.query !== 'function' || typeof tabsApi?.discard !== 'function') {
        return 0;
    }
    const nowFn = deps.now || Date.now;
    const now = nowFn();
    if (!deps.force && lastIdleDiscardAt !== null && now - lastIdleDiscardAt < IDLE_TAB_DISCARD_INTERVAL_MS) {
        return 0;
    }
    if (idleDiscardInFlight) {
        return idleDiscardInFlight;
    }

    lastIdleDiscardAt = now;
    const storageSession = deps.storageSession !== undefined
        ? deps.storageSession
        : (typeof chrome !== 'undefined' ? chrome.storage?.session : undefined);

    idleDiscardInFlight = (async () => {
        const busyTabIds = new Set();
        for (const entry of managedTabs.values()) {
            if (Number.isInteger(entry?.tabId) && entry.tabId > 0) {
                busyTabIds.add(entry.tabId);
            }
        }
        for (const tabId of activeChallengeTabIds) {
            if (Number.isInteger(tabId) && tabId > 0) {
                busyTabIds.add(tabId);
            }
        }
        if (typeof storageSession?.get === 'function') {
            try {
                const stored = await storageSession.get(null);
                if (stored && typeof stored === 'object') {
                    for (const [key, entry] of Object.entries(stored)) {
                        if (key.startsWith('agelto.workTab.') && Number.isInteger(entry?.tabId) && entry.tabId > 0) {
                            busyTabIds.add(entry.tabId);
                        }
                    }
                }
            } catch {}
        }

        const tabs = await tabsApi.query({}).catch(() => []);
        if (!Array.isArray(tabs) || tabs.length === 0) {
            return 0;
        }

        let discardedCount = 0;
        for (const tab of tabs) {
            if (!tab || !Number.isInteger(tab.id) || tab.id <= 0) continue;
            if (tab.active || tab.pinned || tab.audible || tab.discarded || tab.autoDiscardable === false) continue;
            if (tab.status === 'loading') continue;
            if (busyTabIds.has(tab.id)) continue;

            const currentUrl = typeof tab.url === 'string' ? tab.url.trim() : '';
            const pendingUrl = typeof tab.pendingUrl === 'string' ? tab.pendingUrl.trim() : '';
            if (!currentUrl && !pendingUrl) continue;
            if (isIdleDiscardExcludedUrl(currentUrl) || isIdleDiscardExcludedUrl(pendingUrl)) continue;

            try {
                await tabsApi.discard(tab.id);
                discardedCount += 1;
            } catch {
                // Ignore if the tab closed, became active, or is not discardable.
            }
        }
        return discardedCount;
    })().finally(() => {
        idleDiscardInFlight = null;
    });

    return idleDiscardInFlight;
}

function ensureAlarm() {
    chrome.alarms.get('heartbeat', alarm => {
        if (!alarm) chrome.alarms.create('heartbeat', { periodInMinutes: 1 });
    });
    if (!syncTimer) {
        syncTimer = setInterval(() => {
            heartbeat().catch(() => {});
            discardIdleTabs().catch(() => {});
        }, 2000);
    }
}

function start() {
    ensureAlarm();
    heartbeat();
}
export async function handleOffscreenControlMessage(message, requestFn = request) {
    const leaseAttempt = message.lease_attempt ?? activeDownloadJob?.job?.lease_attempt ?? null;
    const leaseToken = message.lease_token ?? activeDownloadJob?.job?.lease_token ?? null;
    switch (message.type) {
        case 'DOWNLOAD_HEADERS': {
            if (activeDownloadJob?.aborted && activeDownloadJob.job?.job_id === message.job_id) {
                return { abort: true, error: activeDownloadJob.redirectError || 'download_aborted' };
            }
            const reply = await requestFn({
                method: 'download_headers',
                job_id: message.job_id,
                lease_attempt: leaseAttempt,
                lease_token: leaseToken,
                http_status: message.http_status,
                content_type: message.content_type,
                content_length: message.content_length,
                filename: message.filename,
                accept_ranges: message.accept_ranges,
            });
            return normalizeProgressControlReply(reply);
        }
        case 'DOWNLOAD_PROGRESS': {
            if (activeDownloadJob?.aborted && activeDownloadJob.job?.job_id === message.job_id) {
                return { abort: true, error: activeDownloadJob.redirectError || 'download_aborted' };
            }
            const reply = await requestFn({
                method: 'download_progress',
                job_id: message.job_id,
                lease_attempt: leaseAttempt,
                lease_token: leaseToken,
                bytes_sent: message.bytes_sent,
                chunk_seq: message.chunk_seq,
            });
            return normalizeProgressControlReply(reply);
        }
        case 'DOWNLOAD_NEED_CHALLENGE': {
            if (activeDownloadJob?.aborted && activeDownloadJob.job?.job_id === message.job_id) {
                return { retrying: false, abort: true };
            }
            const current = activeDownloadJob;
            const chReply = await requestFn({
                method: 'download_need_challenge',
                job_id: message.job_id,
                lease_attempt: leaseAttempt,
                lease_token: leaseToken,
                http_status: message.http_status,
                reason: message.reason,
            });
            if (normalizeProgressControlReply(chReply).abort) {
                await cleanupActiveDownload();
                return { retrying: false, abort: true };
            }
            if (current && current.job.job_id === message.job_id && !current.challengeRetried) {
                current.challengeRetried = true;
                (async () => {
                    const resolved = await waitForAnubisChallengeResolution(current.job);
                    if (resolved && activeDownloadJob?.job?.job_id === message.job_id && !activeDownloadJob.aborted) {
                        await chrome.runtime.sendMessage({
                            target: 'offscreen',
                            type: 'START_DOWNLOAD',
                            job: current.job,
                        });
                        return;
                    }
                    await requestFn({
                        method: 'download_failed',
                        job_id: message.job_id,
                        lease_attempt: leaseAttempt,
                        lease_token: leaseToken,
                        error_code: 'anubis_blocked',
                        detail: 'Anubis PoW challenge did not resolve in browser tab',
                        http_status: message.http_status || 200,
                        retryable: true,
                        fallback_to_downloads_recommended: false,
                    });
                    await cleanupActiveDownload();
                })().catch(() => {});
                return { retrying: true };
            }
            await requestFn({
                method: 'download_failed',
                job_id: message.job_id,
                lease_attempt: leaseAttempt,
                lease_token: leaseToken,
                error_code: 'anubis_blocked',
                detail: 'Anubis PoW challenge did not resolve in browser tab',
                http_status: message.http_status || 200,
                retryable: true,
                fallback_to_downloads_recommended: false,
            });
            await cleanupActiveDownload();
            return { retrying: false };
        }
        case 'DOWNLOAD_DONE': {
            if (activeDownloadJob?.aborted && activeDownloadJob.job?.job_id === message.job_id) {
                return { ok: false, abort: true, error: activeDownloadJob.redirectError || 'download_aborted' };
            }
            const reply = await requestFn({
                method: 'download_done',
                job_id: message.job_id,
                lease_attempt: leaseAttempt,
                lease_token: leaseToken,
                mode: message.mode,
                bytes_transferred: message.bytes_transferred,
                sha256: message.sha256,
                filename: message.filename,
                content_type: message.content_type,
            });
            await cleanupActiveDownload();
            return reply?.data || { ok: !reply?.error };
        }
        case 'DOWNLOAD_FAILED': {
            const reply = await requestFn({
                method: 'download_failed',
                job_id: message.job_id,
                lease_attempt: leaseAttempt,
                lease_token: leaseToken,
                error_code: message.error_code,
                detail: message.detail,
                http_status: message.http_status,
                retryable: message.retryable,
                fallback_to_downloads_recommended: message.fallback_to_downloads_recommended,
            });
            await cleanupActiveDownload();
            return reply?.data || { ok: !reply?.error };
        }
        default:
            return { error: 'unknown_offscreen_message' };
    }
}

export function _setTestState({ downloadJob = undefined, clearWorkTabs = false, resetPort = false } = {}) {
    if (downloadJob !== undefined) {
        activeDownloadJob = downloadJob;
    }
    if (clearWorkTabs) {
        managedTabs.clear();
        activeChallengeTabIds.clear();
        operatorClosedWorks.clear();
        workTabRetries.state.clear();
        lastIdleDiscardAt = null;
    }
    if (resetPort) {
        port = undefined;
        pending.clear();
        stopTier2Heartbeat();
        if (reconnectTimer) {
            clearTimeout(reconnectTimer);
            reconnectTimer = null;
        }
    }
}

export function _getTestState() {
    return {
        activeDownloadJob,
        port,
    };
}

if (typeof chrome !== 'undefined' && chrome.runtime?.onInstalled) {
    chrome.runtime.onInstalled.addListener(start);
    chrome.runtime.onStartup.addListener(start);
    chrome.alarms.onAlarm.addListener(alarm => {
        if (alarm.name === 'heartbeat') {
            heartbeat();
            discardIdleTabs().catch(() => {});
        }
    });
    ensureAlarm();
    if (!port) heartbeat();
}

if (typeof chrome !== 'undefined' && chrome.runtime?.onMessage) {
    chrome.runtime.onMessage.addListener((message, sender, respond) => {
        const popupUrl = chrome.runtime.getURL('popup.html');
        const offscreenUrl = chrome.runtime.getURL('offscreen.html');

        // Control messages from Offscreen Download Worker
        if (sender.url === offscreenUrl && message?.target === 'background') {
            handleOffscreenControlMessage(message)
                .then(respond)
                .catch(err => {
                    respond({ abort: true, error: String(err?.message || err) });
                });
            return true;
        }

        // Popup messages
        if (sender.url !== popupUrl) return false;
        if (!message || typeof message !== 'object' || !['status', 'capture', 'problem'].includes(message.method)) {
            respond({ error: 'Недопустимая команда расширения.' });
            return false;
        }
        const outboundMessage = message.method === 'status' ? statusRequestPayload() : message;
        request(outboundMessage)
            .then(async reply => {
                if (!reply.error && message.method === 'status' && reply.data?.desiredProxy) {
                    await applyDesiredProxy(reply.data.desiredProxy);
                    const refreshed = await request(statusRequestPayload());
                    respond(sanitizeReplyForPopup(refreshed));
                    return;
                }
                respond(sanitizeReplyForPopup(reply));
                if (!reply.error && (message.method === 'capture' || message.method === 'problem')) {
                    operatorClosedWorks.delete(message.work);
                    workTabRetries.clear(message.work);
                    heartbeat();
                }
            })
            .catch(err => {
                respond({ error: String(err?.message || err) });
            });
        return true;
    });
}

if (typeof chrome !== 'undefined' && chrome.tabs?.onRemoved) {
    chrome.tabs.onRemoved.addListener(tabId => {
        activeChallengeTabIds.delete(tabId);
        let removedOwned = false;
        for (const [workId, entry] of managedTabs.entries()) {
            if (entry?.tabId === tabId) {
                forgetManagedTab(workId).catch(() => {});
                if (entry.ownedByExtension) {
                    removedOwned = true;
                }
            }
        }
        if (removedOwned) {
            syncWorkTabMediaBlockRule().catch(() => {});
        }
    });
}
