export const MAX_CHUNK_BYTES = 4 * 1024 * 1024;
export const ANUBIS_PREFIX_BYTES = 8 * 1024;
export const MAX_REDIRECTS = 3;
export const HEARTBEAT_INTERVAL_MS = 8500;
export const MIN_TIER1_SPEED_BYTES_PER_SEC = 0.85 * 1024 * 1024;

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

export function inspectInitialBytes(bytes, contentType = '') {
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

    const stripped = decoded.replace(/^\uFEFF/, '').trimStart().toLowerCase();
    const startsWithHtml = /^(?:<!doctype\s+html\b|<html\b|<head\b|<body\b|<form\b)/i.test(stripped);
    const htmlContentType = ct.startsWith('text/html') || ct.startsWith('application/xhtml+xml');
    if (startsWithHtml || htmlContentType) {
        return { kind: 'html_error', reason: 'html_payload_received' };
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
