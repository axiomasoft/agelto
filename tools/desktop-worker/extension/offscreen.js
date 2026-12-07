import {
    ANUBIS_PREFIX_BYTES,
    HEARTBEAT_INTERVAL_MS,
    MAX_CHUNK_BYTES,
    MAX_REDIRECTS,
    MIN_TIER1_SPEED_BYTES_PER_SEC,
    inspectInitialBytes,
    isAllowedRedirectUrl,
    parseContentDispositionFilename,
    validateContentRange,
} from './download-utils.mjs';

const activeControllers = new Map();

class DownloadError extends Error {
    constructor(errorCode, detail, { httpStatus = null, retryable = true, fallbackRecommended = false } = {}) {
        super(detail || errorCode);
        this.errorCode = errorCode;
        this.httpStatus = httpStatus;
        this.retryable = retryable;
        this.fallbackRecommended = fallbackRecommended;
    }
}

async function fetchWithManualRedirects(targetUrl, allowedHosts, signal, extraHeaders = {}) {
    let currentUrl = targetUrl;
    const allowHttp = currentUrl.startsWith('http://127.0.0.1') || currentUrl.startsWith('http://localhost');

    for (let hop = 0; hop <= MAX_REDIRECTS; hop++) {
        const res = await fetch(currentUrl, {
            method: 'GET',
            credentials: 'include',
            redirect: 'manual',
            signal,
            headers: extraHeaders,
        });

        if (res.type === 'opaqueredirect') {
            throw new DownloadError('redirect_disallowed', 'Opaque redirect rejected', {
                httpStatus: 302,
                retryable: false,
            });
        }

        if ([301, 302, 303, 307, 308].includes(res.status)) {
            if (hop >= MAX_REDIRECTS) {
                throw new DownloadError('redirect_disallowed', 'Maximum redirect hops exceeded', {
                    httpStatus: res.status,
                    retryable: false,
                });
            }
            const location = res.headers.get('location');
            const verdict = isAllowedRedirectUrl(location, currentUrl, allowedHosts, allowHttp);
            if (!verdict.allowed || !verdict.url) {
                throw new DownloadError('redirect_disallowed', verdict.reason || 'Redirect host outside allowlist', {
                    httpStatus: res.status,
                    retryable: false,
                });
            }
            currentUrl = verdict.url;
            continue;
        }

        return { response: res, finalUrl: currentUrl };
    }

    throw new DownloadError('redirect_disallowed', 'Redirect loop exceeded', { retryable: false });
}

async function sendToBackground(payload) {
    return await chrome.runtime.sendMessage({ ...payload, target: 'background' });
}

async function abortIngest(upload, reason) {
    if (!upload || !upload.endpoint || !upload.bearer_token) return;
    try {
        await fetch(`${upload.endpoint}/abort`, {
            method: 'POST',
            headers: {
                Authorization: `Bearer ${upload.bearer_token}`,
                'Content-Type': 'application/json',
            },
            body: JSON.stringify({ reason: String(reason || 'aborted').slice(0, 200) }),
        });
    } catch {
        // Best-effort abort cleanup.
    }
}

async function putChunk(upload, seq, offset, chunkView, signal) {
    const res = await fetch(`${upload.endpoint}/chunks/${seq}`, {
        method: 'PUT',
        signal,
        headers: {
            Authorization: `Bearer ${upload.bearer_token}`,
            'Content-Type': 'application/octet-stream',
            'X-Chunk-Offset': String(offset),
        },
        body: chunkView,
    });

    if (res.status === 204) {
        return;
    }
    if (res.status === 413) {
        throw new DownloadError('max_bytes_exceeded', 'Ingest rejected chunk with 413', {
            httpStatus: 413,
            retryable: false,
        });
    }
    if (res.status === 422) {
        throw new DownloadError('anubis_blocked', 'Ingest 8 KiB Anubis/HTML guard rejected payload', {
            httpStatus: 422,
            retryable: true,
        });
    }
    if (res.status === 401) {
        throw new DownloadError('browser_timeout', 'Ingest Bearer token expired or rejected (401)', {
            httpStatus: 401,
            retryable: true,
        });
    }
    throw new DownloadError('source_unavailable', `Local ingest PUT failed with HTTP ${res.status}`, {
        httpStatus: res.status,
        retryable: true,
        fallbackRecommended: true,
    });
}

async function commitIngest(upload, totalBytes, expectedContentLength, filename, contentType, signal) {
    const res = await fetch(`${upload.endpoint}/commit`, {
        method: 'POST',
        signal,
        headers: {
            Authorization: `Bearer ${upload.bearer_token}`,
            'Content-Type': 'application/json',
        },
        body: JSON.stringify({
            total_bytes: totalBytes,
            expected_content_length: expectedContentLength,
            filename,
            content_type: contentType,
        }),
    });

    if (!res.ok) {
        throw new DownloadError('source_unavailable', `Local ingest commit failed with HTTP ${res.status}`, {
            httpStatus: res.status,
            retryable: true,
        });
    }
    return await res.json();
}

async function runTier1Download(job) {
    const jobId = job.job_id;
    const upload = job.upload;
    if (!jobId || !job.target_url || !upload?.endpoint || !upload?.bearer_token) {
        await sendToBackground({
            type: 'DOWNLOAD_FAILED',
            job_id: jobId || '',
            error_code: 'source_unavailable',
            detail: 'Invalid JOB_START descriptor for mv3_loopback',
            http_status: null,
            retryable: false,
            fallback_to_downloads_recommended: false,
        });
        return;
    }

    const controller = new AbortController();
    activeControllers.set(jobId, controller);
    const { signal } = controller;

    let committedBytes = 0;
    let seq = 0;
    let ingestAborted = false;
    let skipAbortOnExit = false;
    const startedAt = Date.now();

    const heartbeatTimer = setInterval(() => {
        sendToBackground({
            type: 'DOWNLOAD_PROGRESS',
            job_id: jobId,
            bytes_sent: committedBytes,
            chunk_seq: seq,
        })
            .then(reply => {
                if (reply?.abort) {
                    controller.abort();
                }
            })
            .catch(() => {});
    }, HEARTBEAT_INTERVAL_MS);

    try {
        const chunkLimit = Math.min(upload.chunk_bytes || MAX_CHUNK_BYTES, MAX_CHUNK_BYTES);
        const maxBytes = Number(job.max_bytes) || 268_435_456;
        const chunkBuf = new Uint8Array(chunkLimit);
        let filled = 0;

        let { response, finalUrl } = await fetchWithManualRedirects(
            job.target_url,
            job.allowed_redirect_hosts,
            signal,
        );

        if (response.status === 404) {
            throw new DownloadError('http_404', 'Source returned HTTP 404', {
                httpStatus: 404,
                retryable: false,
            });
        }
        if (response.status === 403) {
            throw new DownloadError('http_403', 'Source returned HTTP 403', {
                httpStatus: 403,
                retryable: true,
            });
        }
        if (response.status !== 200) {
            throw new DownloadError('source_unavailable', `Source returned HTTP ${response.status}`, {
                httpStatus: response.status,
                retryable: true,
                fallbackRecommended: response.status >= 500 ? false : true,
            });
        }

        const contentType = response.headers.get('content-type') || 'application/octet-stream';
        const rawLen = response.headers.get('content-length');
        const contentLength = rawLen && /^\d+$/.test(rawLen.trim()) ? Number(rawLen.trim()) : null;
        if (contentLength === 0) {
            throw new DownloadError('varnish_empty', 'Source returned 0-byte Content-Length', {
                httpStatus: 200,
                retryable: true,
            });
        }
        if (contentLength !== null && contentLength > maxBytes) {
            throw new DownloadError('max_bytes_exceeded', `Content-Length ${contentLength} exceeds max_bytes ${maxBytes}`, {
                httpStatus: 200,
                retryable: false,
            });
        }

        const etag = response.headers.get('etag');
        const acceptRanges = response.headers.get('accept-ranges') || 'none';
        const filename = parseContentDispositionFilename(response.headers.get('content-disposition'));

        if (!response.body) {
            throw new DownloadError('varnish_empty', 'Response body stream is null', {
                httpStatus: 200,
                retryable: true,
            });
        }

        let reader = response.body.getReader();
        let headersSent = false;
        let rangeRetries = 0;

        const verifyPrefixAndAnnounce = async () => {
            if (headersSent) return;
            const verdict = inspectInitialBytes(chunkBuf.subarray(0, filled), contentType);
            if (verdict.kind === 'anubis') {
                // Keep ingest token alive so background.js can open visible PoW tab and retry once.
                skipAbortOnExit = true;
                try {
                    await reader.cancel();
                } catch {}
                await sendToBackground({
                    type: 'DOWNLOAD_NEED_CHALLENGE',
                    job_id: jobId,
                    http_status: 200,
                    reason: verdict.reason,
                });
                return 'challenge';
            }
            if (verdict.kind === 'html_error') {
                throw new DownloadError('source_unavailable', verdict.reason || 'HTML error payload received', {
                    httpStatus: 200,
                    retryable: true,
                });
            }
            const hdrReply = await sendToBackground({
                type: 'DOWNLOAD_HEADERS',
                job_id: jobId,
                http_status: 200,
                content_type: contentType,
                content_length: contentLength,
                filename,
                accept_ranges: acceptRanges,
            });
            if (hdrReply?.abort) {
                throw new DownloadError('browser_timeout', 'Lease lost during download_headers', {
                    retryable: false,
                });
            }
            headersSent = true;
            return 'ok';
        };

        const flushBuffer = async () => {
            if (filled === 0) return;
            await putChunk(upload, seq, committedBytes, chunkBuf.subarray(0, filled), signal);
            committedBytes += filled;
            seq += 1;
            filled = 0;

            // Check sustained low throughput (< 0.85 MiB/s) for Tier-2 escalation
            const elapsedSec = (Date.now() - startedAt) / 1000;
            if (elapsedSec >= 15 && committedBytes > 0) {
                const speed = committedBytes / elapsedSec;
                const remainingBytes = contentLength !== null ? Math.max(0, contentLength - committedBytes) : 0;
                const estRemainingSec = speed > 0 ? remainingBytes / speed : Infinity;
                if (speed < MIN_TIER1_SPEED_BYTES_PER_SEC && (contentLength === null || estRemainingSec > 200)) {
                    throw new DownloadError(
                        'browser_timeout',
                        `Sustained Tier-1 speed ${Math.round(speed)} B/s below 0.85 MiB/s threshold`,
                        { retryable: true, fallbackRecommended: true },
                    );
                }
            }
        };

        // Main streaming loop with Probe-and-Adapt Range resume on mid-stream drop
        while (true) {
            let chunkRead;
            try {
                chunkRead = await reader.read();
            } catch (readErr) {
                if (signal.aborted) {
                    throw new DownloadError('browser_timeout', 'Download aborted by signal', { retryable: false });
                }
                if (committedBytes > 0 && rangeRetries < 2) {
                    rangeRetries += 1;
                    filled = 0; // Resume strictly from last ingest-committed offset
                    const rangeHeaders = { Range: `bytes=${committedBytes}-` };
                    if (etag) {
                        rangeHeaders['If-Range'] = etag;
                    }
                    const resumed = await fetchWithManualRedirects(
                        finalUrl,
                        job.allowed_redirect_hosts,
                        signal,
                        rangeHeaders,
                    );
                    if (
                        resumed.response.status === 206
                        && validateContentRange(resumed.response.headers.get('content-range'), committedBytes)
                        && resumed.response.body
                    ) {
                        reader = resumed.response.body.getReader();
                        continue;
                    }
                    if (resumed.response.status === 200) {
                        // Server ignored Range or ETag changed -> abort ingest and request clean restart from offset 0
                        await abortIngest(upload, 'range_resume_returned_200');
                        ingestAborted = true;
                        throw new DownloadError('source_unavailable', 'Range resume returned 200; restart from offset 0 required', {
                            httpStatus: 200,
                            retryable: true,
                            fallbackRecommended: rangeRetries >= 2,
                        });
                    }
                }
                throw new DownloadError('source_unavailable', String(readErr?.message || readErr), {
                    retryable: true,
                    fallbackRecommended: true,
                });
            }

            if (chunkRead.done) {
                if (!headersSent) {
                    if (filled === 0) {
                        throw new DownloadError('varnish_empty', 'Source returned empty 0-byte body', {
                            httpStatus: 200,
                            retryable: true,
                        });
                    }
                    const status = await verifyPrefixAndAnnounce();
                    if (status === 'challenge') return;
                }
                await flushBuffer();
                break;
            }

            const value = chunkRead.value;
            let cursor = 0;
            while (cursor < value.byteLength) {
                if (committedBytes + filled + (value.byteLength - cursor) > maxBytes) {
                    throw new DownloadError('max_bytes_exceeded', `Stream exceeded max_bytes ${maxBytes}`, {
                        retryable: false,
                    });
                }
                const space = chunkLimit - filled;
                const take = Math.min(space, value.byteLength - cursor);
                chunkBuf.set(value.subarray(cursor, cursor + take), filled);
                filled += take;
                cursor += take;

                if (!headersSent && filled >= ANUBIS_PREFIX_BYTES) {
                    const status = await verifyPrefixAndAnnounce();
                    if (status === 'challenge') return;
                }

                if (filled === chunkLimit) {
                    if (!headersSent) {
                        const status = await verifyPrefixAndAnnounce();
                        if (status === 'challenge') return;
                    }
                    await flushBuffer();
                }
            }
        }

        const committed = await commitIngest(upload, committedBytes, contentLength, filename, contentType, signal);
        skipAbortOnExit = true;
        await sendToBackground({
            type: 'DOWNLOAD_DONE',
            job_id: jobId,
            mode: 'mv3_loopback',
            bytes_transferred: committed.bytes,
            sha256: committed.sha256,
            filename,
            content_type: contentType,
        });
    } catch (err) {
        if (!ingestAborted && !skipAbortOnExit) {
            await abortIngest(upload, err?.errorCode || err?.message || 'download_failed');
            ingestAborted = true;
        }
        const errorCode = err instanceof DownloadError ? err.errorCode : 'source_unavailable';
        const httpStatus = err instanceof DownloadError ? err.httpStatus : null;
        const retryable = err instanceof DownloadError ? err.retryable : true;
        const fallbackRecommended = err instanceof DownloadError
            ? err.fallbackRecommended
            : err?.name === 'TypeError';
        await sendToBackground({
            type: 'DOWNLOAD_FAILED',
            job_id: jobId,
            error_code: errorCode,
            detail: String(err?.message || err).slice(0, 500),
            http_status: httpStatus,
            retryable,
            fallback_to_downloads_recommended: fallbackRecommended,
        });
    } finally {
        clearInterval(heartbeatTimer);
        activeControllers.delete(jobId);
        if (upload && typeof upload === 'object') {
            upload.bearer_token = '';
        }
    }
}

if (typeof document !== 'undefined' && typeof chrome !== 'undefined' && chrome.runtime?.onMessage) {
    chrome.runtime.onMessage.addListener((message, _sender, sendResponse) => {
        if (!message || message.target !== 'offscreen') return false;
        if (message.type === 'START_DOWNLOAD' && message.job) {
            runTier1Download(message.job).catch(() => {});
            sendResponse({ ok: true });
            return false;
        }
        if (message.type === 'ABORT_DOWNLOAD' && message.job_id) {
            const ctrl = activeControllers.get(message.job_id);
            if (ctrl) ctrl.abort();
            sendResponse({ ok: true });
            return false;
        }
        return false;
    });
}
