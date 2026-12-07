import { readCommonInfo, sourceProblem } from './card.mjs';
import { filterProxyBypassList, isProxyStatusAllowed } from './download-utils.mjs';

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
const authAttempts = new Map();

// Active download job (max 1 concurrent download per browser profile)
const DNR_REFERER_RULE_ID = 910001;
let activeDownloadJob = null; // { job, mode, challengeRetried, dnrRuleId, tier2DownloadId, relativeFilename }
let tier2HeartbeatTimer = null;

// Tracks works already opened in a managed tab inside the operator's real browser
// so we never spam duplicate tabs or touch operator-owned tabs.
const managedTabs = new Map(); // workId -> { tabId, openedAt, ownedByExtension }
const operatorClosedWorks = new Set(); // workId closed explicitly by operator

function trackManagedTab(workId, entry) {
    if (!managedTabs.has(workId) && managedTabs.size >= 200) {
        const oldest = managedTabs.keys().next().value;
        if (oldest !== undefined) managedTabs.delete(oldest);
    }
    managedTabs.set(workId, entry);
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
    return {
        method: 'status',
        hasActiveProxy: activeProxy !== null,
        appliedGeneration,
        activeProxyPort: activeProxy ? activeProxy.port : null,
    };
}

function connect() {
    if (port) return port;
    const channel = chrome.runtime.connectNative('ru.agelto.desktop');
    port = channel;
    channel.onMessage.addListener(reply => {
        reconnectDelayMs = 500;
        pending.get(reply.id)?.(reply);
    });
    channel.onDisconnect.addListener(() => {
        const error = chrome.runtime.lastError?.message || 'Соединение с Agelto закрыто';
        port = undefined;
        failAllPending(error);
        scheduleReconnect();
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

if (chrome.proxy?.settings?.onChange) {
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

if (chrome.webRequest?.onAuthRequired) {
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

async function setDownloadRefererRule(targetUrl, refererUrl, resourceTypes) {
    if (!chrome.declarativeNetRequest?.updateSessionRules) return false;
    await clearDownloadRefererRule();
    if (!refererUrl || !targetUrl) return false;
    await chrome.declarativeNetRequest.updateSessionRules({
        removeRuleIds: [DNR_REFERER_RULE_ID],
        addRules: [{
            id: DNR_REFERER_RULE_ID,
            priority: 1,
            action: {
                type: 'modifyHeaders',
                requestHeaders: [{
                    header: 'Referer',
                    operation: 'set',
                    value: refererUrl,
                }],
            },
            condition: {
                urlFilter: targetUrl,
                resourceTypes,
            },
        }],
    });
    return true;
}

async function clearDownloadRefererRule() {
    if (!chrome.declarativeNetRequest?.updateSessionRules) return;
    try {
        await chrome.declarativeNetRequest.updateSessionRules({
            removeRuleIds: [DNR_REFERER_RULE_ID],
        });
    } catch {}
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

async function closeOffscreenDocumentIfIdle() {
    if (activeDownloadJob || !chrome.offscreen?.closeDocument) return;
    try {
        if (chrome.offscreen.hasDocument) {
            const exists = await chrome.offscreen.hasDocument();
            if (!exists) return;
        }
        await chrome.offscreen.closeDocument();
    } catch {}
}

function stopTier2Heartbeat() {
    if (tier2HeartbeatTimer) {
        clearInterval(tier2HeartbeatTimer);
        tier2HeartbeatTimer = null;
    }
}

async function cleanupActiveDownload() {
    stopTier2Heartbeat();
    await clearDownloadRefererRule();
    if (activeDownloadJob?.job?.upload && typeof activeDownloadJob.job.upload === 'object') {
        activeDownloadJob.job.upload.bearer_token = '';
    }
    activeDownloadJob = null;
    await closeOffscreenDocumentIfIdle();
}

async function waitForAnubisChallengeResolution(job) {
    const challengeUrl = job.referer_url || job.target_url;
    const tab = await chrome.tabs.create({ url: challengeUrl, active: true }).catch(() => null);
    if (!tab?.id) return false;
    const tabId = tab.id;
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
        await chrome.tabs.remove(tabId).catch(() => {});
    }
}

async function startDownloadJob(job) {
    if (!job || !job.job_id || !job.target_url) return;
    if (activeDownloadJob) return;

    const mode = job.mode === 'downloads_api' ? 'downloads_api' : 'mv3_loopback';
    activeDownloadJob = {
        job,
        mode,
        challengeRetried: false,
        tier2DownloadId: null,
        relativeFilename: job.relative_filename || `agelto-jobs/${job.job_id}.bin`,
    };

    try {
        if (mode === 'mv3_loopback') {
            await setDownloadRefererRule(job.target_url, job.referer_url, ['xmlhttprequest', 'other']);
            await ensureOffscreenDocument();
            try {
                await chrome.runtime.sendMessage({
                    target: 'offscreen',
                    type: 'START_DOWNLOAD',
                    job,
                });
            } catch {
                await new Promise(resolve => setTimeout(resolve, 100));
                await chrome.runtime.sendMessage({
                    target: 'offscreen',
                    type: 'START_DOWNLOAD',
                    job,
                });
            }
            return;
        }

        // Tier-2 Fallback: chrome.downloads.download()
        if (!chrome.downloads?.download) {
            throw new Error('chrome.downloads API unavailable');
        }
        await setDownloadRefererRule(job.target_url, job.referer_url, ['main_frame', 'sub_frame', 'other']);
        const downloadId = await chrome.downloads.download({
            url: job.target_url,
            filename: activeDownloadJob.relativeFilename,
            conflictAction: 'overwrite',
            saveAs: false,
        });
        if (!activeDownloadJob || activeDownloadJob.job.job_id !== job.job_id) {
            await chrome.downloads.cancel(downloadId).catch(() => {});
            return;
        }
        activeDownloadJob.tier2DownloadId = downloadId;

        stopTier2Heartbeat();
        tier2HeartbeatTimer = setInterval(async () => {
            if (!activeDownloadJob || activeDownloadJob.tier2DownloadId !== downloadId) return;
            const [item] = await chrome.downloads.search({ id: downloadId }).catch(() => []);
            const reply = await request({
                method: 'download_progress',
                job_id: job.job_id,
                bytes_sent: item?.bytesReceived || 0,
                chunk_seq: 0,
            });
            if (reply?.data?.abort) {
                await chrome.downloads.cancel(downloadId).catch(() => {});
                await chrome.downloads.erase({ id: downloadId }).catch(() => {});
                await cleanupActiveDownload();
            }
        }, 9000);
    } catch (error) {
        const failedJobId = job.job_id;
        await cleanupActiveDownload();
        await request({
            method: 'download_failed',
            job_id: failedJobId,
            error_code: 'source_unavailable',
            detail: String(error?.message || error).slice(0, 300),
            http_status: null,
            retryable: true,
            fallback_to_downloads_recommended: mode === 'mv3_loopback',
        });
    }
}

if (chrome.downloads?.onDeterminingFilename) {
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

if (chrome.downloads?.onChanged) {
    chrome.downloads.onChanged.addListener(delta => {
        if (!activeDownloadJob || activeDownloadJob.mode !== 'downloads_api') return;
        if (delta.id !== activeDownloadJob.tier2DownloadId) return;

        const currentJob = activeDownloadJob;
        const jobId = currentJob.job.job_id;

        // Yandex Protect quarantine / dangerous file detection (03 §3.7)
        if (
            delta.danger?.current
            && delta.danger.current !== 'safe'
            && delta.danger.current !== 'accepted'
        ) {
            (async () => {
                await chrome.downloads.cancel(delta.id).catch(() => {});
                await chrome.downloads.erase({ id: delta.id }).catch(() => {});
                await request({
                    method: 'download_failed',
                    job_id: jobId,
                    error_code: 'protect_quarantined',
                    detail: 'Yandex Protect danger=' + delta.danger.current,
                    http_status: null,
                    retryable: false,
                    fallback_to_downloads_recommended: false,
                });
                await cleanupActiveDownload();
            })().catch(() => {});
            return;
        }

        if (delta.state?.current === 'interrupted') {
            (async () => {
                await chrome.downloads.erase({ id: delta.id }).catch(() => {});
                await request({
                    method: 'download_failed',
                    job_id: jobId,
                    error_code: 'source_unavailable',
                    detail: 'chrome.downloads interrupted: ' + (delta.error?.current || 'unknown'),
                    http_status: null,
                    retryable: true,
                    fallback_to_downloads_recommended: false,
                });
                await cleanupActiveDownload();
            })().catch(() => {});
            return;
        }

        if (delta.state?.current === 'complete') {
            (async () => {
                stopTier2Heartbeat();
                const [item] = await chrome.downloads.search({ id: delta.id }).catch(() => []);
                const reply = await request({
                    method: 'download_tier2_complete',
                    job_id: jobId,
                    download_id: delta.id,
                    relative_path: currentJob.relativeFilename,
                    filename: currentJob.job.expected_filename || item?.filename || null,
                    mime: item?.mime || 'application/octet-stream',
                    bytes_transferred: item?.fileSize || item?.bytesReceived || 0,
                }, 90000);
                const cleanupId = reply?.data?.cleanup_download_id ?? delta.id;
                await chrome.downloads.removeFile(cleanupId).catch(() => {});
                await chrome.downloads.erase({ id: cleanupId }).catch(() => {});
                await cleanupActiveDownload();
            })().catch(() => {});
        }
    });
}

// =========================================================================
// Card Tab Automation (with DW-5 chrome-error:// & timeout cleanup)
// =========================================================================

async function tryProcessManagedTab(work, entry) {
    const tabId = entry.tabId;
    try {
        const tab = await chrome.tabs.get(tabId);
        if (!tab) return false;

        // DW-5: never hang forever on `chrome-error://` tabs owned by the extension.
        if (typeof tab.url === 'string' && tab.url.startsWith('chrome-error://')) {
            if (tab.status === 'complete' || Date.now() - entry.openedAt > 15000) {
                managedTabs.delete(work.id);
                if (entry.ownedByExtension) {
                    await chrome.tabs.remove(tabId).catch(() => {});
                }
                return 'timeout';
            }
            return false;
        }

        if (tab.status !== 'complete') {
            if (Date.now() - entry.openedAt > 45000) {
                managedTabs.delete(work.id);
                if (entry.ownedByExtension) {
                    await chrome.tabs.remove(tabId).catch(() => {});
                }
                return 'timeout';
            }
            return false;
        }

        const onExpectedUrl = tab.url === work.url;
        const onEisOrigin = typeof tab.url === 'string' && tab.url.startsWith('https://zakupki.gov.ru/');
        if (!onExpectedUrl && !onEisOrigin) return false;

        const [prob] = await chrome.scripting.executeScript({ target: { tabId }, func: sourceProblem });
        if (prob?.result) {
            const reply = await request({ method: 'problem', work: work.id, url: work.url, reason: prob.result });
            if (reply?.error) {
                return 'save_error';
            }
            managedTabs.delete(work.id);
            operatorClosedWorks.delete(work.id);
            if (entry.ownedByExtension) {
                await chrome.tabs.remove(tabId).catch(() => {});
            }
            return true;
        }
        if (!onExpectedUrl) return false;
        const [res] = await chrome.scripting.executeScript({
            target: { tabId },
            func: readCommonInfo,
            args: [work.url],
        });
        if (res?.result?.fields) {
            const reply = await request({ method: 'capture', work: work.id, url: tab.url, card: res.result });
            if (reply?.error) {
                return 'save_error';
            }
            managedTabs.delete(work.id);
            operatorClosedWorks.delete(work.id);
            if (entry.ownedByExtension) {
                await chrome.tabs.remove(tabId).catch(() => {});
            }
            return true;
        }
        return false;
    } catch {
        return false;
    }
}

async function ensureWorkTab(work) {
    if (!work || !work.id || !work.url) return false;
    if (operatorClosedWorks.has(work.id)) {
        return false;
    }
    if (managedTabs.has(work.id)) {
        const entry = managedTabs.get(work.id);
        const existing = await chrome.tabs.get(entry.tabId).catch(() => null);
        if (existing) {
            return await tryProcessManagedTab(work, entry);
        }
        managedTabs.delete(work.id);
        trackOperatorClosedWork(work.id);
        return false;
    }
    const allTabs = await chrome.tabs.query({}).catch(() => []);
    const matching = allTabs.filter(t => t.url === work.url);
    if (matching.length > 0) {
        const entry = { tabId: matching[0].id, openedAt: Date.now(), ownedByExtension: false };
        trackManagedTab(work.id, entry);
        return await tryProcessManagedTab(work, entry);
    }
    const created = await chrome.tabs.create({ url: work.url, active: false }).catch(() => null);
    if (created?.id) {
        trackManagedTab(work.id, { tabId: created.id, openedAt: Date.now(), ownedByExtension: true });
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
        // DW-5: strictly fail-closed proxyOk (missing proxy.status or reply.error -> false).
        const proxyOk = isProxyStatusAllowed(reply);

        let tabProblem = false;
        if (!reply.error && proxyOk && !reply.data?.maintenance) {
            if (reply.data?.work) {
                const tabState = await ensureWorkTab(reply.data.work);
                tabProblem = tabState === 'save_error' || tabState === 'timeout';
            } else if (reply.data?.downloadJob && !activeDownloadJob) {
                startDownloadJob(reply.data.downloadJob).catch(() => {});
            }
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

function ensureAlarm() {
    chrome.alarms.get('heartbeat', alarm => {
        if (!alarm) chrome.alarms.create('heartbeat', { periodInMinutes: 1 });
    });
    if (!syncTimer) {
        syncTimer = setInterval(() => { heartbeat().catch(() => {}); }, 2000);
    }
}

function start() {
    ensureAlarm();
    heartbeat();
}
chrome.runtime.onInstalled.addListener(start);
chrome.runtime.onStartup.addListener(start);
chrome.alarms.onAlarm.addListener(alarm => { if (alarm.name === 'heartbeat') heartbeat(); });
ensureAlarm();
if (!port) heartbeat();

chrome.runtime.onMessage.addListener((message, sender, respond) => {
    const popupUrl = chrome.runtime.getURL('popup.html');
    const offscreenUrl = chrome.runtime.getURL('offscreen.html');

    // Control messages from Offscreen Download Worker
    if (sender.url === offscreenUrl && message?.target === 'background') {
        (async () => {
            switch (message.type) {
                case 'DOWNLOAD_HEADERS': {
                    const reply = await request({
                        method: 'download_headers',
                        job_id: message.job_id,
                        http_status: message.http_status,
                        content_type: message.content_type,
                        content_length: message.content_length,
                        filename: message.filename,
                        accept_ranges: message.accept_ranges,
                    });
                    respond(reply?.data || { abort: Boolean(reply?.error) });
                    return;
                }
                case 'DOWNLOAD_PROGRESS': {
                    const reply = await request({
                        method: 'download_progress',
                        job_id: message.job_id,
                        bytes_sent: message.bytes_sent,
                        chunk_seq: message.chunk_seq,
                    });
                    respond(reply?.data || { abort: false });
                    return;
                }
                case 'DOWNLOAD_NEED_CHALLENGE': {
                    const current = activeDownloadJob;
                    await request({
                        method: 'download_need_challenge',
                        job_id: message.job_id,
                        http_status: message.http_status,
                        reason: message.reason,
                    });
                    if (current && current.job.job_id === message.job_id && !current.challengeRetried) {
                        current.challengeRetried = true;
                        respond({ retrying: true });
                        const resolved = await waitForAnubisChallengeResolution(current.job);
                        if (resolved && activeDownloadJob?.job?.job_id === message.job_id) {
                            await chrome.runtime.sendMessage({
                                target: 'offscreen',
                                type: 'START_DOWNLOAD',
                                job: current.job,
                            });
                            return;
                        }
                    } else {
                        respond({ retrying: false });
                    }
                    await request({
                        method: 'download_failed',
                        job_id: message.job_id,
                        error_code: 'anubis_blocked',
                        detail: 'Anubis PoW challenge did not resolve in browser tab',
                        http_status: message.http_status || 200,
                        retryable: true,
                        fallback_to_downloads_recommended: false,
                    });
                    await cleanupActiveDownload();
                    return;
                }
                case 'DOWNLOAD_DONE': {
                    const reply = await request({
                        method: 'download_done',
                        job_id: message.job_id,
                        mode: message.mode,
                        bytes_transferred: message.bytes_transferred,
                        sha256: message.sha256,
                        filename: message.filename,
                        content_type: message.content_type,
                    });
                    await cleanupActiveDownload();
                    respond(reply?.data || { ok: !reply?.error });
                    return;
                }
                case 'DOWNLOAD_FAILED': {
                    const reply = await request({
                        method: 'download_failed',
                        job_id: message.job_id,
                        error_code: message.error_code,
                        detail: message.detail,
                        http_status: message.http_status,
                        retryable: message.retryable,
                        fallback_to_downloads_recommended: message.fallback_to_downloads_recommended,
                    });
                    await cleanupActiveDownload();
                    respond(reply?.data || { ok: !reply?.error });
                    return;
                }
                default:
                    respond({ error: 'unknown_offscreen_message' });
            }
        })().catch(err => {
            respond({ error: String(err?.message || err) });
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
                heartbeat();
            }
        })
        .catch(err => {
            respond({ error: String(err?.message || err) });
        });
    return true;
});
