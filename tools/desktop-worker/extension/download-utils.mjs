export const MAX_CHUNK_BYTES = 4 * 1024 * 1024;
export const ANUBIS_PREFIX_BYTES = 8 * 1024;
export const MAX_REDIRECTS = 3;
export const HEARTBEAT_INTERVAL_MS = 8500;
export const STALL_TIMEOUT_MS = 30_000;
export const MIN_TIER1_SPEED_BYTES_PER_SEC = 0.85 * 1024 * 1024;
export const MAX_CHROME_ERROR_RETRIES = 2;
export const CHROME_ERROR_BACKOFF_MS = 5000;

export function isLoopbackHttpUrl(rawUrl) {
    if (typeof rawUrl !== 'string' || !rawUrl.trim()) return false;
    try {
        const parsed = new URL(rawUrl);
        return parsed.protocol === 'http:'
            && (parsed.hostname === '127.0.0.1' || parsed.hostname === 'localhost');
    } catch {
        return false;
    }
}

export function filterProxyBypassList(rawBypass) {
    if (!Array.isArray(rawBypass)) return [];
    const out = [];
    for (const item of rawBypass) {
        if (typeof item !== 'string') continue;
        const trimmed = item.trim();
        if (!trimmed) continue;
        const tokens = trimmed.split(/[,;]/).map(t => t.trim()).filter(Boolean);
        if (tokens.some(t => t.toLowerCase() === '<-loopback>')) {
            continue;
        }
        out.push(trimmed);
    }
    return out;
}

export function isAllowedRedirectUrl(location, currentUrl, allowedHosts, allowHttp = false) {
    if (typeof location !== 'string' || !location.trim()) {
        return { allowed: false, url: null, reason: 'empty_redirect_location' };
    }
    let resolved;
    try {
        resolved = new URL(location, currentUrl);
    } catch {
        return { allowed: false, url: null, reason: 'invalid_redirect_url' };
    }
    const protoOk = resolved.protocol === 'https:' || (allowHttp && resolved.protocol === 'http:');
    if (!protoOk) {
        return { allowed: false, url: null, reason: 'disallowed_redirect_protocol' };
    }
    const host = resolved.hostname.toLowerCase();
    const allowSet = new Set(
        (Array.isArray(allowedHosts) ? allowedHosts : [])
            .filter(h => typeof h === 'string' && h.trim() !== '')
            .map(h => h.trim().toLowerCase()),
    );
    if (!allowSet.has(host)) {
        return { allowed: false, url: resolved.href, reason: 'redirect_host_not_allowed:' + host };
    }
    return { allowed: true, url: resolved.href, reason: null };
}

export function inspectInitialBytes(bytes, contentType = '', options = {}) {
    const allowHtml = Boolean(options && options.allowHtml);
    const ct = typeof contentType === 'string' ? contentType.toLowerCase().trim() : '';
    const slice = bytes instanceof Uint8Array
        ? bytes.subarray(0, Math.min(bytes.byteLength, ANUBIS_PREFIX_BYTES))
        : new Uint8Array(0);
    const decoded = new TextDecoder('utf-8', { fatal: false }).decode(slice);
    const lower = decoded.toLowerCase();

    if (
        lower.includes('id="anubis_challenge"')
        || lower.includes("id='anubis_challenge'")
        || lower.includes('anubis_challenge')
        || lower.includes('/.within.website/x/')
        || lower.includes('techaro.lol-anubis')
        || lower.includes('не удалось подтвердить, что запрос выполнен пользователем')
    ) {
        return { kind: 'anubis', reason: 'anubis_pow_detected' };
    }

    if (!allowHtml) {
        const stripped = decoded.replace(/^\uFEFF/, '').trimStart().toLowerCase();
        const startsWithHtml = /^(?:<!doctype\s+html\b|<html\b|<head\b|<body\b|<form\b)/i.test(stripped);
        const htmlContentType = ct.startsWith('text/html') || ct.startsWith('application/xhtml+xml');
        if (startsWithHtml || htmlContentType) {
            return { kind: 'html_error', reason: 'html_payload_received' };
        }
    }

    const hasHtmlShell = !lower.includes('cardmaininfo__purchaselink')
        && (lower.includes('<html') || lower.includes('<!doctype') || lower.includes('<body') || lower.includes('<title'));
    if (hasHtmlShell) {
        const transientMarkers = [
            'произошла ошибка при обработке',
            '<h1>произошла ошибка',
            '<title>ошибка',
            'произошла непредвиденная ошибка',
            'ведутся технические работы',
            'проводятся технические работы',
            'регламентные работы',
            'портал временно недоступен',
            'сервис временно недоступен',
            'сайт находится на реконструкции',
        ];
        if (transientMarkers.some(m => lower.includes(m))) {
            return { kind: 'html_error', reason: 'eis_transient_error_html' };
        }
    }

    return { kind: 'ok', reason: null };
}

export function parseContentDispositionFilename(header) {
    if (typeof header !== 'string' || !header.trim()) return null;
    const starMatch = header.match(/filename\*\s*=\s*(?:UTF-8''|utf-8'')([^;\r\n]+)/i);
    let raw = null;
    if (starMatch && starMatch[1]) {
        try {
            raw = decodeURIComponent(starMatch[1].trim().replace(/^"|"$/g, ''));
        } catch {
            raw = starMatch[1].trim().replace(/^"|"$/g, '');
        }
    } else {
        const quoted = header.match(/filename\s*=\s*"([^"\r\n]+)"/i);
        const unquoted = quoted ? null : header.match(/filename\s*=\s*([^;\r\n]+)/i);
        raw = quoted?.[1] ?? unquoted?.[1] ?? null;
    }
    if (!raw) return null;
    const cleaned = raw.replace(/[\x00-\x1F\x7F]/g, '').trim();
    const base = cleaned.replace(/\\/g, '/').split('/').pop() || '';
    if (!base || base === '.' || base === '..' || base.length > 255) {
        return null;
    }
    return base;
}

export function validateContentRange(header, expectedOffset) {
    if (typeof header !== 'string') return false;
    const match = header.trim().match(/^bytes\s+(\d+)-(\d+)\/(\d+|\*)$/i);
    if (!match) return false;
    const start = Number(match[1]);
    const end = Number(match[2]);
    return Number.isSafeInteger(start) && start === expectedOffset && end >= start;
}

export function isProxyStatusAllowed(reply) {
    return Boolean(
        reply
        && !reply.error
        && typeof reply.data?.proxy?.status === 'string'
        && ['applied', 'unmanaged', 'pending_drain'].includes(reply.data.proxy.status),
    );
}

export function normalizeProgressControlReply(reply) {
    if (!reply || reply.error || !reply.data || typeof reply.data !== 'object') {
        return {
            abort: true,
            error: reply?.error || 'control_plane_unavailable',
        };
    }
    return {
        ...reply.data,
        abort: Boolean(reply.data.abort),
    };
}

export function sanitizeBasename(raw, jobId = '') {
    if (typeof raw !== 'string') return null;
    const base = raw.replace(/[\x00-\x1F\x7F]/g, '').trim().replace(/\\/g, '/').split('/').pop()?.trim() || '';
    if (!base || base === '.' || base === '..') {
        return null;
    }
    const lower = base.toLowerCase();
    const jobLower = typeof jobId === 'string' ? jobId.trim().toLowerCase() : '';
    if (
        jobLower
        && (lower === `${jobLower}.bin`
            || lower === `${jobLower}.part`
            || lower === `${jobLower}.tier2.part`)
    ) {
        return null;
    }
    if (base.length > 255) {
        return base.slice(0, 255);
    }
    return base;
}

export function isTier2DangerSafe(danger) {
    return danger === 'safe';
}

export function evaluateTier2CompletionItem(item, job, allowHttp = false) {
    if (!item || !isTier2DangerSafe(item.danger)) {
        return {
            ok: false,
            errorCode: 'protect_quarantined',
            detail: 'Yandex Protect danger=' + (item?.danger ?? 'unknown'),
            retryable: false,
        };
    }
    const finalUrl = item.finalUrl || item.url;
    if (finalUrl && job?.target_url && finalUrl !== job.target_url) {
        const verdict = isAllowedRedirectUrl(
            finalUrl,
            job.target_url,
            job.allowed_redirect_hosts,
            allowHttp,
        );
        if (!verdict.allowed) {
            return {
                ok: false,
                errorCode: 'redirect_disallowed',
                detail: verdict.reason || 'Tier-2 redirect host outside allowlist',
                retryable: false,
            };
        }
    }
    return { ok: true, errorCode: null, detail: null, retryable: false };
}

const MAX_DNR_EXACT_REGEX_URL_LEN = 256;

function escapeRegex(str) {
    return str.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
}

export function buildDownloadRefererRule(ruleId, targetUrl, refererUrl, resourceTypes) {
    if (!targetUrl || !refererUrl) return null;
    let parsed;
    try {
        parsed = new URL(targetUrl);
    } catch {
        return null;
    }
    const normalized = parsed.href;
    let condition;
    if (normalized.length <= MAX_DNR_EXACT_REGEX_URL_LEN) {
        condition = {
            regexFilter: `^${escapeRegex(normalized)}$`,
            isUrlFilterCaseSensitive: true,
            resourceTypes,
        };
    } else if (!/[*^|]/.test(normalized)) {
        // Длинные URL (например, CSV листинга ЕИС > 1 КБ) превышают лимит 2 КБ RE2 в Chrome DNR;
        // urlFilter с якорями `|...|` выполняет точное совпадение без компиляции regex.
        condition = {
            urlFilter: `|${normalized}|`,
            isUrlFilterCaseSensitive: true,
            resourceTypes,
        };
    } else {
        condition = {
            regexFilter: `^${escapeRegex(parsed.origin + parsed.pathname)}(?:\\?|#|$)`,
            isUrlFilterCaseSensitive: true,
            resourceTypes,
        };
    }
    return {
        id: ruleId,
        priority: 10,
        action: {
            type: 'modifyHeaders',
            requestHeaders: [{
                header: 'Referer',
                operation: 'set',
                value: refererUrl,
            }],
        },
        condition,
    };
}

export function buildRedirectAllowRule(ruleId, targetUrl, allowedHosts, resourceTypes, allowHttp = false) {
    const normalizedHosts = [...new Set(
        (Array.isArray(allowedHosts) ? allowedHosts : [])
            .filter(h => typeof h === 'string' && h.trim() !== '')
            .map(h => h.trim().toLowerCase().replace(/^\[|\]$/g, ''))
            .filter(Boolean),
    )];
    let parsedTarget = null;
    if (typeof targetUrl === 'string' && targetUrl.trim() !== '') {
        try {
            parsedTarget = new URL(targetUrl);
        } catch {
            parsedTarget = null;
        }
    }
    const normalizedTarget = parsedTarget ? parsedTarget.href : null;
    if (!normalizedTarget && normalizedHosts.length === 0) {
        return null;
    }
    const branches = [
        '^chrome-extension://',
        '^https?://(?:127\\.0\\.0\\.1|localhost)(?::[0-9]+)?(?:/|\\?|#|$)',
    ];
    const targetSchemeAllowed = Boolean(
        parsedTarget && (parsedTarget.protocol === 'https:' || (allowHttp && parsedTarget.protocol === 'http:')),
    );
    const targetHost = parsedTarget ? parsedTarget.hostname.toLowerCase().replace(/^\[|\]$/g, '') : '';
    const targetCoveredByHosts = Boolean(
        targetSchemeAllowed && targetHost !== '' && normalizedHosts.includes(targetHost),
    );
    if (normalizedTarget && !targetCoveredByHosts) {
        if (normalizedTarget.length <= MAX_DNR_EXACT_REGEX_URL_LEN) {
            branches.push(`^${escapeRegex(normalizedTarget)}$`);
        } else {
            branches.push(`^${escapeRegex(parsedTarget.origin + parsedTarget.pathname)}(?:\\?|#|$)`);
        }
    }
    if (normalizedHosts.length > 0) {
        const hostAlternation = normalizedHosts.map(escapeRegex).join('|');
        const scheme = allowHttp ? 'https?' : 'https';
        branches.push(`^${scheme}://(?:${hostAlternation})(?::[0-9]+)?(?:/|\\?|#|$)`);
    }
    return {
        id: ruleId,
        priority: 2,
        action: { type: 'allow' },
        condition: {
            tabIds: [-1],
            regexFilter: branches.join('|'),
            isUrlFilterCaseSensitive: true,
            resourceTypes,
        },
    };
}

export function buildRedirectAllowRules(baseRuleId, targetUrl, allowedHosts, resourceTypes, allowHttp = false) {
    const normalizedHosts = [...new Set(
        (Array.isArray(allowedHosts) ? allowedHosts : [])
            .filter(h => typeof h === 'string' && h.trim() !== '')
            .map(h => h.trim().toLowerCase().replace(/^\[|\]$/g, ''))
            .filter(Boolean),
    )];
    let parsedTarget = null;
    if (typeof targetUrl === 'string' && targetUrl.trim() !== '') {
        try {
            parsedTarget = new URL(targetUrl);
        } catch {
            parsedTarget = null;
        }
    }
    if (!parsedTarget && normalizedHosts.length === 0) {
        return [];
    }

    // Используем urlFilter (без компиляции RE2 regex), чтобы Chrome DNR никогда не падал
    // по лимиту 2 КБ памяти на длинных URL (CSV листинга ЕИС) или списке из нескольких хостов.
    const urlFilters = [
        '|chrome-extension://',
        '|http://127.0.0.1/',
        '|http://127.0.0.1:',
        '|https://127.0.0.1/',
        '|https://127.0.0.1:',
        '|http://localhost/',
        '|http://localhost:',
        '|https://localhost/',
        '|https://localhost:',
    ];

    const schemes = allowHttp ? ['https', 'http'] : ['https'];
    for (const host of normalizedHosts) {
        for (const scheme of schemes) {
            urlFilters.push(`|${scheme}://${host}/`);
            urlFilters.push(`|${scheme}://${host}:`);
        }
    }

    if (parsedTarget) {
        const targetHost = parsedTarget.hostname.toLowerCase().replace(/^\[|\]$/g, '');
        const targetScheme = parsedTarget.protocol.replace(/:$/, '').toLowerCase();
        const coveredByHosts = schemes.includes(targetScheme) && normalizedHosts.includes(targetHost);
        if (!coveredByHosts) {
            urlFilters.push(`|${parsedTarget.origin}${parsedTarget.pathname}`);
        }
    }

    const uniqueFilters = [...new Set(urlFilters)];
    return uniqueFilters.map((urlFilter, idx) => ({
        id: baseRuleId + idx,
        priority: 2,
        action: { type: 'allow' },
        condition: {
            tabIds: [-1],
            urlFilter,
            isUrlFilterCaseSensitive: true,
            resourceTypes,
        },
    }));
}

export function buildRedirectBlockRule(ruleId, allowedHosts, resourceTypes, targetUrl = null) {
    const hasHosts = Array.isArray(allowedHosts) && allowedHosts.some(h => typeof h === 'string' && h.trim() !== '');
    if (!hasHosts && !targetUrl) return null;
    return {
        id: ruleId,
        priority: 1,
        action: { type: 'block' },
        condition: {
            tabIds: [-1],
            urlFilter: '*',
            isUrlFilterCaseSensitive: true,
            resourceTypes,
        },
    };
}

export class RedirectTracker {
    constructor(allowedHosts, allowHttp = false, maxRedirects = MAX_REDIRECTS) {
        this.allowedHosts = allowedHosts;
        this.allowHttp = allowHttp;
        this.maxRedirects = maxRedirects;
        this.hopsByRequest = new Map();
    }

    recordRedirect(requestId, fromUrl, toUrl) {
        const key = String(requestId);
        const hops = (this.hopsByRequest.get(key) || 0) + 1;
        this.hopsByRequest.set(key, hops);
        if (this.hopsByRequest.size > 200) {
            const oldest = this.hopsByRequest.keys().next().value;
            if (oldest !== undefined) this.hopsByRequest.delete(oldest);
        }
        if (hops > this.maxRedirects) {
            return { allowed: false, url: toUrl || null, reason: 'maximum_redirects_exceeded' };
        }
        return isAllowedRedirectUrl(toUrl, fromUrl, this.allowedHosts, this.allowHttp);
    }

    clearRequest(requestId) {
        this.hopsByRequest.delete(String(requestId));
    }

    reset() {
        this.hopsByRequest.clear();
    }
}

export class WorkTabRetryTracker {
    constructor({ maxRetries = MAX_CHROME_ERROR_RETRIES, baseBackoffMs = CHROME_ERROR_BACKOFF_MS } = {}) {
        this.maxRetries = maxRetries;
        this.baseBackoffMs = baseBackoffMs;
        this.state = new Map();
    }

    canAttempt(workId, now = Date.now()) {
        const entry = this.state.get(workId);
        if (!entry) return true;
        if (entry.exhausted) return false;
        return now >= entry.nextRetryAt;
    }

    hasPendingProblem(workId) {
        const entry = this.state.get(workId);
        if (!entry || !entry.exhausted || entry.problemReported) return null;
        return entry.pendingProblemReason || 'eis_error_page';
    }

    recordChromeError(workId, now = Date.now(), reason = 'eis_error_page') {
        const prev = this.state.get(workId) || {
            attempts: 0,
            nextRetryAt: 0,
            exhausted: false,
            pendingProblemReason: null,
            problemReported: false,
        };
        const attempts = prev.attempts + 1;
        const exhausted = attempts >= this.maxRetries;
        const delay = this.baseBackoffMs * (2 ** Math.max(0, attempts - 1));
        const next = {
            attempts,
            nextRetryAt: exhausted ? Infinity : now + delay,
            exhausted,
            pendingProblemReason: exhausted ? (prev.pendingProblemReason || reason) : null,
            problemReported: exhausted ? prev.problemReported : false,
        };
        if (!this.state.has(workId) && this.state.size >= 200) {
            const oldest = this.state.keys().next().value;
            if (oldest !== undefined) this.state.delete(oldest);
        }
        this.state.set(workId, next);
        return next;
    }

    markProblemReported(workId) {
        const entry = this.state.get(workId);
        if (!entry) return;
        entry.problemReported = true;
        entry.pendingProblemReason = null;
    }

    clear(workId) {
        this.state.delete(workId);
    }
}

export const WORK_TAB_BLOCKED_RESOURCE_TYPES = Object.freeze(['image', 'media', 'font']);

export function buildWorkTabMediaBlockRule(ruleId, tabIds) {
    if (!Number.isInteger(ruleId) || ruleId <= 0 || !Array.isArray(tabIds)) {
        return null;
    }
    const uniqueTabIds = [...new Set(tabIds.filter(id => Number.isInteger(id) && id > 0))];
    if (uniqueTabIds.length === 0) {
        return null;
    }
    return {
        id: ruleId,
        priority: 1,
        action: { type: 'block' },
        condition: {
            tabIds: uniqueTabIds,
            resourceTypes: [...WORK_TAB_BLOCKED_RESOURCE_TYPES],
        },
    };
}

export function buildSessionCookiePayload(cookies, domain = 'zakupki.gov.ru', userAgent = null) {
    if (!Array.isArray(cookies) || cookies.length === 0) {
        return null;
    }
    const pairs = [];
    let antibotAuthPresent = false;
    let earliestAuthExp = null;

    for (const c of cookies) {
        if (!c || typeof c.name !== 'string' || typeof c.value !== 'string') continue;
        const name = c.name.trim();
        const value = c.value.trim();
        if (!name || !value || /[\r\n;]/.test(name) || /[\r\n;]/.test(value)) continue;
        pairs.push(`${name}=${value}`);
        const lower = name.toLowerCase();
        if (lower.includes('anubis-auth') || lower === 'anubis-cookie') {
            antibotAuthPresent = true;
            if (typeof c.expirationDate === 'number' && Number.isFinite(c.expirationDate) && c.expirationDate > 0) {
                const exp = Math.floor(c.expirationDate);
                earliestAuthExp = earliestAuthExp === null ? exp : Math.min(earliestAuthExp, exp);
            }
        }
    }

    if (pairs.length === 0 || !antibotAuthPresent) {
        return null;
    }

    pairs.sort();
    const cookieHeader = pairs.join('; ');
    return {
        domain,
        cookie_header: cookieHeader,
        user_agent: typeof userAgent === 'string' && userAgent.trim() ? userAgent.trim() : null,
        expires_at: earliestAuthExp,
        antibot_auth_present: antibotAuthPresent,
        fingerprint: `${domain}|${earliestAuthExp ?? ''}|${cookieHeader}`,
    };
}
