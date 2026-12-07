import { readCommonInfo, sourceProblem } from './card.mjs';

let port;
const pending = new Map();

// In-memory only: proxy credentials never touch chrome.storage, disk, or logs.
let activeProxy = null;
let appliedGeneration = null;
let applyingProxy = false;
let proxyApplyChain = Promise.resolve();
let heartbeatInFlight = null;
let syncTimer = null;
let reconnectTimer = null;
let reconnectDelayMs = 500;
const authAttempts = new Map();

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
    const { desiredProxy: _removed, ...safeData } = reply.data;
    return { ...reply, data: safeData };
}

function statusRequestPayload() {
    return {
        method: 'status',
        hasActiveProxy: activeProxy !== null,
        appliedGeneration,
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

function request(message) {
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
            finish({error:'Agelto не ответил за 15 секунд'});
            failAllPending('Соединение с Agelto переподключается после таймаута');
        }, 15000);
        pending.set(id, finish);
        try {
            connect().postMessage({...message, id});
        } catch (error) {
            finish({error:error.message});
        }
    });
}

function setProxySettings(config) {
    return new Promise((resolve, reject) => {
        chrome.proxy.settings.set({value: config, scope: 'regular'}, () => {
            if (chrome.runtime.lastError) reject(new Error(chrome.runtime.lastError.message));
            else resolve();
        });
    });
}

function getProxySettings() {
    return new Promise((resolve, reject) => {
        chrome.proxy.settings.get({incognito: false}, details => {
            if (chrome.runtime.lastError) reject(new Error(chrome.runtime.lastError.message));
            else resolve(details);
        });
    });
}

function applyDesiredProxy(desired) {
    const run = async () => {
        if (!desired || !desired.generation) return;
        if (desired.pending_drain) return;
        if (appliedGeneration === desired.generation && !desired.force_reapply) return;

        applyingProxy = true;
        try {
            if (desired.mode === 'blocked') {
                // Fail-closed: point browser at unreachable loopback port 1 so traffic never leaks direct.
                activeProxy = null;
                authAttempts.clear();
                await setProxySettings({
                    mode: 'fixed_servers',
                    rules: {
                        singleProxy: {scheme: 'http', host: '127.0.0.1', port: 1},
                        bypassList: ['<-loopback>']
                    }
                });
                const check = await getProxySettings();
                if (check.levelOfControl !== 'controlled_by_this_extension') {
                    await request({
                        method: 'proxy_ack',
                        generation: desired.generation,
                        status: 'proxy_conflict',
                        error: 'levelOfControl=' + check.levelOfControl
                    });
                    return;
                }
                appliedGeneration = desired.generation;
                await request({
                    method: 'proxy_ack',
                    generation: desired.generation,
                    status: 'blocked',
                    error: desired.block_reason || 'route_blocked'
                });
                return;
            }

            if (desired.mode === 'proxy' && desired.proxy) {
                const {scheme, host, port: proxyPort, username, password} = desired.proxy;
                if (!['http', 'https'].includes(scheme) || !host || !Number.isInteger(proxyPort)) {
                    await request({
                        method: 'proxy_ack',
                        generation: desired.generation,
                        status: 'apply_failed',
                        error: 'invalid_proxy_descriptor'
                    });
                    return;
                }
                const bypassList = Array.isArray(desired.bypassList) ? desired.bypassList : [];
                activeProxy = {
                    scheme,
                    host,
                    port: proxyPort,
                    username: username || null,
                    password: password || null,
                    generation: desired.generation
                };
                authAttempts.clear();
                await setProxySettings({
                    mode: 'fixed_servers',
                    rules: {
                        singleProxy: {scheme, host, port: proxyPort},
                        bypassList
                    }
                });
                const check = await getProxySettings();
                if (check.levelOfControl !== 'controlled_by_this_extension') {
                    activeProxy = null;
                    await request({
                        method: 'proxy_ack',
                        generation: desired.generation,
                        status: 'proxy_conflict',
                        error: 'levelOfControl=' + check.levelOfControl
                    });
                    return;
                }
                appliedGeneration = desired.generation;
                await request({
                    method: 'proxy_ack',
                    generation: desired.generation,
                    status: 'applied',
                    error: null
                });
            }
        } catch (error) {
            await request({
                method: 'proxy_ack',
                generation: desired.generation,
                status: 'apply_failed',
                error: String(error.message || error).slice(0, 200)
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
        if (applyingProxy || !appliedGeneration) return;
        if (details.levelOfControl !== 'controlled_by_this_extension') {
            appliedGeneration = null;
            activeProxy = null;
            request({
                method: 'proxy_ack',
                generation: null,
                status: 'proxy_conflict',
                error: 'external_proxy_change:' + details.levelOfControl
            }).catch(() => {});
        }
    });
}

if (chrome.webRequest?.onAuthRequired) {
    chrome.webRequest.onAuthRequired.addListener(
        (details, callback) => {
            const handleAuth = () => {
                if (!activeProxy) {
                    callback({cancel: true});
                    return;
                }
                if (!activeProxy.username || !activeProxy.password) {
                    request({
                        method: 'proxy_ack',
                        generation: activeProxy.generation,
                        status: 'proxy_auth_failed',
                        error: 'HTTP 407: прокси требует авторизацию, но учётные данные не настроены'
                    }).catch(() => {});
                    callback({cancel: true});
                    return;
                }
                const sameHost = normalizeHost(details.challenger?.host) === normalizeHost(activeProxy.host);
                const samePort = details.challenger?.port === activeProxy.port;
                if (!sameHost || !samePort) {
                    callback({cancel: true});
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
                        error: 'HTTP 407 proxy authentication rejected'
                    }).catch(() => {});
                    callback({cancel: true});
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
                        password: activeProxy.password
                    }
                });
            };

            // Do not cancel non-proxy (origin) HTTP auth challenges.
            if (!details.isProxy) {
                callback({});
                return;
            }
            if (!activeProxy) {
                // Service worker may have just restarted and lost RAM credentials; await bounded re-hydration once.
                Promise.race([
                    heartbeat().catch(() => {}),
                    new Promise(resolve => setTimeout(resolve, 3000)),
                ]).then(handleAuth, () => callback({cancel: true}));
                return;
            }
            handleAuth();
        },
        {urls: ['<all_urls>']},
        ['asyncBlocking']
    );
}

async function tryProcessManagedTab(work, entry) {
    const tabId = entry.tabId;
    try {
        const tab = await chrome.tabs.get(tabId);
        if (!tab) return false;
        if (tab.status !== 'complete') {
            return Date.now() - entry.openedAt > 45000 ? 'timeout' : false;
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
        // If neither valid card nor terminal problem (e.g. manual verification needed),
        // leave the tab open for the operator in their real Yandex Browser window.
        return false;
    } catch {
        // Tab may have been closed or navigated by the operator.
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
        return false; // Operator closed the tab; do not spam-reopen automatically.
    }
    // Check if operator already has this card URL open in a tab.
    const matching = await chrome.tabs.query({ url: work.url }).catch(() => []);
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
        const proxyOk = !reply.data?.proxy?.status
            || ['applied', 'unmanaged', 'pending_drain'].includes(reply.data.proxy.status);
        let tabProblem = false;
        if (!reply.error && proxyOk && reply.data?.work && !reply.data?.maintenance) {
            const tabState = await ensureWorkTab(reply.data.work);
            tabProblem = tabState === 'save_error' || tabState === 'timeout';
        }
        const badge = (reply.error || tabProblem)
            ? '!'
            : !proxyOk
                ? 'X'
                : reply.data?.work ? '1' : '';
        await chrome.action.setBadgeText({text: badge});
    })().finally(() => {
        heartbeatInFlight = null;
    });
    return heartbeatInFlight;
}

function ensureAlarm() {
    chrome.alarms.get('heartbeat', alarm => {
        if (!alarm) chrome.alarms.create('heartbeat', {periodInMinutes:1});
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
    if (sender.url !== chrome.runtime.getURL('popup.html')) return false;
    if (!message || typeof message !== 'object' || !['status', 'capture', 'problem'].includes(message.method)) {
        respond({ error: 'Недопустимая команда расширения.' });
        return false;
    }
    const outboundMessage = message.method === 'status' ? statusRequestPayload() : message;
    request(outboundMessage).then(async reply => {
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
    });
    return true;
});
