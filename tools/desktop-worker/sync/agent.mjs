import { execFile } from 'node:child_process';
import { appendFileSync, chmodSync, closeSync, existsSync, mkdirSync, openSync, readFileSync, unlinkSync, writeSync } from 'node:fs';
import { createServer } from 'node:net';
import path from 'node:path';
import { pathToFileURL } from 'node:url';

function validateServerUrl(rawUrl, allowInsecureHttp) {
    let parsed;
    try {
        parsed = new URL(rawUrl);
    } catch {
        throw new Error('Invalid AGELTO_SYNC_URL: expected a valid http(s) URL.');
    }
    if (parsed.username || parsed.password) {
        throw new Error('AGELTO_SYNC_URL must not contain embedded credentials.');
    }
    const isLoopback = ['127.0.0.1', '::1', '[::1]', 'localhost'].includes(parsed.hostname.toLowerCase());
    if (parsed.protocol !== 'https:' && !(parsed.protocol === 'http:' && (isLoopback || allowInsecureHttp))) {
        throw new Error(`AGELTO_SYNC_URL must use https:// for non-loopback host '${parsed.hostname}'.`);
    }
    return parsed.origin + parsed.pathname.replace(/\/+$/, '');
}

function formatError(error) {
    const cause = error?.cause;
    const detail = cause?.code || cause?.message || error?.message || String(error);
    return String(detail).replace(/(Bearer\s+)\S+/gi, '$1[redacted]').replace(/\/\/[^/\s@]+@/g, '//[redacted]@');
}

const activeLocks = new Set();

function acquireLock(lockPath) {
    if (activeLocks.has(lockPath)) {
        throw new Error(`Another sync-agent instance is already running in this process (pid=${process.pid}, lock=${lockPath}).`);
    }
    mkdirSync(path.dirname(lockPath), { recursive: true, mode: 0o700 });
    for (let attempt = 0; attempt < 2; attempt++) {
        try {
            const fd = openSync(lockPath, 'wx', 0o600);
            writeSync(fd, `${process.pid}\n`);
            closeSync(fd);
            activeLocks.add(lockPath);
            return;
        } catch (err) {
            if (err?.code !== 'EEXIST') throw err;
            let holderPid = null;
            try {
                holderPid = Number.parseInt(readFileSync(lockPath, 'utf8').trim(), 10);
            } catch {}
            if (Number.isInteger(holderPid) && holderPid > 0 && holderPid !== process.pid) {
                try {
                    process.kill(holderPid, 0);
                    throw new Error(`Another sync-agent process is already running (pid=${holderPid}, lock=${lockPath}).`);
                } catch (killErr) {
                    if (killErr?.code !== 'ESRCH') {
                        throw killErr?.code === 'EPERM'
                            ? new Error(`Another sync-agent process is already running (pid=${holderPid}, lock=${lockPath}).`)
                            : killErr;
                    }
                }
            }
            try { unlinkSync(lockPath); } catch {}
        }
    }
    throw new Error(`Could not acquire sync-agent lock at ${lockPath}.`);
}

function parseRetryAfterMs(res) {
    const raw = res.headers?.get?.('retry-after');
    if (!raw) return null;
    const secs = Number(raw);
    if (Number.isFinite(secs) && secs > 0) {
        return Math.min(60000, Math.ceil(secs * 1000));
    }
    return null;
}

const MAX_SOCKETS = 32;

async function readSafeErrorHint(res) {
    try {
        const text = (await res.text()).slice(0, 200);
        try {
            const parsed = JSON.parse(text);
            if (typeof parsed?.error === 'string') return parsed.error.slice(0, 160);
            if (typeof parsed?.message === 'string') return parsed.message.slice(0, 160);
        } catch {}
        return text.replace(/(Bearer\s+)\S+/gi, '$1[redacted]');
    } catch {
        return '';
    }
}

/**
 * Workstation sync agent:
 * - Pulls desired proxy configs from Agelto (/api/desktop/v1/config)
 * - Auto-creates missing local browser profiles via `profile-create`
 * - Stores ONLY non-secret metadata in SQLite atomically (`proxy-desired-sync`)
 * - Serves in-memory proxy credentials over a 0600 Unix domain socket to local native-host processes
 * - Retries profile apply ACKs (/api/desktop/v1/ack) until confirmed by server
 * - Delivers finished/problem card events (/api/desktop/v1/captures) idempotently before calling `ack`
 */
export function startSyncAgent({
    binary,
    db,
    serverUrl,
    token,
    intervalMs = 3000,
    fetchTimeoutMs = 10000,
    bypassList = [],
    allowInsecureHttp = false,
}) {
    if (!token) throw new Error('Sync token is required (pass via AGELTO_SYNC_TOKEN, never argv).');
    const base = validateServerUrl(serverUrl, allowInsecureHttp);
    const sockPath = db.replace(/\.[^.\/]+$/, '') + '.sync.sock';
    const lockPath = db.replace(/\.[^.\/]+$/, '') + '.sync.lock';
    const deadLetterPath = db.replace(/\.[^.\/]+$/, '') + '.deadletter.jsonl';
    acquireLock(lockPath);

    const liveConfigs = new Map();
    const sentAcks = new Map();
    const lastLoggedState = new Map();
    const createdProfiles = new Set();
    const activeSockets = new Set();
    const stopController = new AbortController();

    const cli = (args, stdinObj = null) => new Promise((resolve, reject) => {
        const child = execFile(
            binary,
            ['--db', db, ...args],
            {
                encoding: 'utf8',
                timeout: 15000,
                maxBuffer: 8 * 1024 * 1024,
            },
            (err, stdout, stderr) => {
                if (err) {
                    const detail = (stderr || '').trim() || err.message;
                    reject(new Error(`agelto-desktop-worker ${args[0]} failed: ${detail}`));
                    return;
                }
                try {
                    resolve(JSON.parse(stdout));
                } catch (parseErr) {
                    reject(new Error(`Invalid JSON from agelto-desktop-worker ${args[0]}: ${parseErr.message}`));
                }
            },
        );
        if (stdinObj !== null) {
            child.stdin?.end(JSON.stringify(stdinObj));
        } else {
            child.stdin?.end();
        }
    });

    const fetchWithTimeout = (url, init = {}) => {
        const signal = AbortSignal.any([
            stopController.signal,
            AbortSignal.timeout(fetchTimeoutMs),
        ]);
        return fetch(url, { ...init, signal });
    };

    if (existsSync(sockPath)) unlinkSync(sockPath);
    const socketServer = createServer(conn => {
        if (activeSockets.size >= MAX_SOCKETS) {
            conn.destroy();
            return;
        }
        activeSockets.add(conn);
        conn.on('close', () => activeSockets.delete(conn));
        conn.setTimeout(2000, () => conn.destroy());
        conn.on('error', () => {});
        let buf = '';
        conn.on('data', chunk => {
            buf += chunk.toString('utf8');
            if (buf.length > 4096) {
                conn.destroy();
                return;
            }
            const nl = buf.indexOf('\n');
            if (nl === -1) return;
            const line = buf.slice(0, nl);
            buf = '';
            try {
                const req = JSON.parse(line);
                if (req?.ping) {
                    conn.end('{"ok":true}\n');
                    return;
                }
                const entry = typeof req?.profile === 'string' ? (liveConfigs.get(req.profile) ?? null) : null;
                conn.end(JSON.stringify(entry) + '\n');
            } catch {
                conn.end('null\n');
            }
        });
    });

    const headers = () => ({
        Authorization: 'Bearer ' + token,
        Accept: 'application/json',
        'Content-Type': 'application/json',
    });

    async function syncOnce() {
        // 1. Pull desired proxy configurations from server
        const cfgRes = await fetchWithTimeout(base + '/api/desktop/v1/config', { headers: headers() });
        if (cfgRes.status === 401 || cfgRes.status === 403) {
            // Fail-closed immediately: wipe RAM credentials and block all managed profiles.
            liveConfigs.clear();
            sentAcks.clear();
            try {
                await cli(['proxy-desired-sync'], {
                    revoke_all: true,
                    block_reason: 'workstation_unauthorized',
                });
            } catch (revokeErr) {
                console.error('[sync-agent] Не удалось перевести профили в fail-closed после HTTP ' + cfgRes.status + ':', formatError(revokeErr));
            }
            const err = new Error(`Сервер отклонил рабочую станцию (HTTP ${cfgRes.status}): проверьте AGELTO_SYNC_TOKEN и статус enabled в desktop:workstation.`);
            err.retryAfterMs = parseRetryAfterMs(cfgRes);
            throw err;
        }
        if (!cfgRes.ok) {
            const hint = await readSafeErrorHint(cfgRes);
            const err = new Error(`config fetch failed: HTTP ${cfgRes.status}${hint ? ` (${hint})` : ''}`);
            err.retryAfterMs = parseRetryAfterMs(cfgRes);
            throw err;
        }
        const cfg = await cfgRes.json();
        const incomingProfiles = Array.isArray(cfg.profiles) ? cfg.profiles : [];

        const existingProfiles = new Set((await cli(['profiles'])).map(p => p.name));
        for (const p of existingProfiles) createdProfiles.add(p);

        const desiredBatch = [];
        const incomingNames = new Set();
        for (const item of incomingProfiles) {
            incomingNames.add(item.profile);
            if (!createdProfiles.has(item.profile)) {
                await cli(['profile-create', item.profile]);
                createdProfiles.add(item.profile);
            }
            desiredBatch.push({
                profile: item.profile,
                workstation_id: cfg.workstation_id,
                route_id: item.route_id ?? null,
                generation: item.generation,
                mode: item.mode,
                scheme: item.proxy?.scheme ?? null,
                host: item.proxy?.host ?? null,
                port: item.proxy?.port ?? null,
                credential_version: item.proxy?.credential_version ?? null,
                force_revoke: Boolean(item.force_revoke),
                block_reason: item.block_reason ?? null,
            });
        }

        // Persist ONLY non-secret metadata atomically so route swaps (A <-> B) and deleted bindings cannot deadlock.
        await cli(['proxy-desired-sync'], {
            workstation_id: cfg.workstation_id,
            profiles: desiredBatch,
            prune_missing: true,
            block_reason: 'binding_deleted',
        });

        // Update RAM credentials and prune profiles removed from server bindings.
        for (const existingName of [...liveConfigs.keys()]) {
            if (!incomingNames.has(existingName)) {
                liveConfigs.delete(existingName);
                sentAcks.delete(existingName);
            }
        }
        for (const item of incomingProfiles) {
            liveConfigs.set(item.profile, {
                ...item,
                bypassList,
            });
        }

        // 2. Push unacknowledged proxy apply states (and browser_disconnected state) back to server
        const profileStates = new Map((await cli(['profiles'])).map(p => [p.name, p]));
        const statuses = await cli(['proxy-status']);
        const statusByProfile = new Map(statuses.map(s => [s.profile, s]));
        for (const st of statuses) {
            if (!incomingNames.has(st.profile)) continue;
            const liveProfile = profileStates.get(st.profile);
            const connected = Boolean(liveProfile?.connected);
            const effectiveStatus = !connected ? 'browser_disconnected' : st.apply_status;
            const effectiveError = !connected
                ? 'Браузер закрыт или расширение не подключено (connected=false)'
                : st.apply_error;

            const logKey = `${effectiveStatus}:${st.desired_generation}:${effectiveError ?? ''}`;
            if (!connected && lastLoggedState.get(st.profile) !== logKey) {
                console.error(`[sync-agent] Профиль ${st.profile}: браузер закрыт или нет соединения с расширением (желаемая ревизия ${st.desired_generation}). Откройте профиль командой profile-open ${st.profile}.`);
                lastLoggedState.set(st.profile, logKey);
            } else if (connected && lastLoggedState.has(st.profile)) {
                lastLoggedState.delete(st.profile);
            }

            const fingerprint = JSON.stringify([st.applied_generation, effectiveStatus, effectiveError]);
            if (sentAcks.get(st.profile) === fingerprint) continue;
            if (effectiveStatus === 'pending_sync' && !st.applied_generation) continue;
            const ackRes = await fetchWithTimeout(base + '/api/desktop/v1/ack', {
                method: 'POST',
                headers: headers(),
                body: JSON.stringify({
                    profile: st.profile,
                    applied_generation: st.applied_generation,
                    status: effectiveStatus,
                    error: effectiveError,
                }),
            });
            if (ackRes.ok) {
                sentAcks.set(st.profile, fingerprint);
            } else {
                const hint = await readSafeErrorHint(ackRes);
                console.error(`[sync-agent] Не удалось отправить ACK для профиля ${st.profile} (status=${effectiveStatus}, HTTP ${ackRes.status}${hint ? `: ${hint}` : ''}).`);
            }
        }

        // 3. Deliver finished/problem events from local journal to server idempotently
        for (let i = 0; i < 16; i++) {
            const ev = await cli(['next']);
            if (!ev) break;
            if (['finished', 'verification_failed', 'source_unavailable'].includes(ev.kind)) {
                const startEv = await cli(['show', ev.work, '1']);
                const profileName = startEv?.payload?.profile;
                const regNumber = startEv?.payload?.regNumber;
                const schemaName = startEv?.payload?.schema || 'eis.common_info_fields.v1';
                if (profileName && regNumber) {
                    const st = statusByProfile.get(profileName);
                    const captureBody = {
                        work_uuid: ev.work,
                        work_revision: ev.revision,
                        profile_name: profileName,
                        route_id: ev.capture_route_id ?? st?.route_id ?? null,
                        applied_generation: ev.capture_applied_generation ?? st?.applied_generation ?? null,
                        schema_name: schemaName,
                        reg_number: regNumber,
                        event_kind: ev.kind,
                        payload: ev.payload,
                    };
                    const capRes = await fetchWithTimeout(base + '/api/desktop/v1/captures', {
                        method: 'POST',
                        headers: headers(),
                        body: JSON.stringify(captureBody),
                    });
                    if (!capRes.ok) {
                        const hint = await readSafeErrorHint(capRes);
                        if (capRes.status === 409 || capRes.status === 422) {
                            try {
                                mkdirSync(path.dirname(deadLetterPath), { recursive: true, mode: 0o700 });
                                appendFileSync(
                                    deadLetterPath,
                                    JSON.stringify({
                                        recorded_at: new Date().toISOString(),
                                        http_status: capRes.status,
                                        hint,
                                        ...captureBody,
                                    }) + '\n',
                                    { mode: 0o600 },
                                );
                                chmodSync(deadLetterPath, 0o600);
                            } catch (dlErr) {
                                console.error(`[sync-agent] Не удалось записать dead-letter для work=${ev.work}:`, formatError(dlErr));
                                break;
                            }
                            console.error(`[sync-agent] Сервер окончательно отклонил событие capture work=${ev.work} rev=${ev.revision} profile=${profileName} (HTTP ${capRes.status}${hint ? `: ${hint}` : ''}); запись сохранена в dead-letter (${deadLetterPath}) и локальная очередь продвинута.`);
                        } else {
                            console.error(`[sync-agent] Временная ошибка отправки capture work=${ev.work} rev=${ev.revision} profile=${profileName} (HTTP ${capRes.status}${hint ? `: ${hint}` : ''}); повтор на следующем тике.`);
                            break;
                        }
                    }
                } else {
                    console.error(`[sync-agent] Событие ${ev.kind} work=${ev.work} rev=${ev.revision} не содержит profile/regNumber (вероятно, создано вне профильного режима); пропускаем загрузку на сервер.`);
                }
            }
            await cli(['ack', ev.work, String(ev.revision)]);
        }
    }

    let timer = null;
    let stopped = false;

    const ready = new Promise((resolve, reject) => {
        const prevUmask = process.umask(0o077);
        const restoreUmask = () => {
            try { process.umask(prevUmask); } catch {}
        };
        socketServer.once('error', err => {
            restoreUmask();
            activeLocks.delete(lockPath);
            try { if (existsSync(lockPath)) unlinkSync(lockPath); } catch {}
            reject(err);
        });
        socketServer.listen(sockPath, () => {
            restoreUmask();
            try { chmodSync(sockPath, 0o600); } catch {}
            resolve();
        });
    });

    let currentDelayMs = Math.max(100, intervalMs);
    const loop = async () => {
        if (stopped) return;
        let nextDelayMs = intervalMs;
        try {
            await syncOnce();
            currentDelayMs = Math.max(100, intervalMs);
            nextDelayMs = intervalMs;
        } catch (error) {
            if (!stopped) {
                console.error('[sync-agent]', formatError(error));
            }
            const doubled = Math.min(60000, Math.max(intervalMs, currentDelayMs * 2));
            currentDelayMs = Number.isFinite(error?.retryAfterMs) && error.retryAfterMs > 0
                ? Math.min(60000, Math.max(doubled, error.retryAfterMs))
                : doubled;
            nextDelayMs = currentDelayMs;
        }
        if (!stopped && intervalMs > 0) {
            timer = setTimeout(loop, nextDelayMs);
        }
    };

    return {
        sockPath,
        lockPath,
        ready,
        syncOnce,
        start() {
            if (!stopped) loop();
        },
        async stop() {
            stopped = true;
            stopController.abort();
            if (timer) clearTimeout(timer);
            for (const conn of activeSockets) {
                conn.destroy();
            }
            activeSockets.clear();
            await new Promise(resolve => socketServer.close(() => resolve()));
            activeLocks.delete(lockPath);
            if (existsSync(sockPath)) unlinkSync(sockPath);
            if (existsSync(lockPath)) unlinkSync(lockPath);
        },
    };
}

if (process.argv[1] && import.meta.url === pathToFileURL(process.argv[1]).href) {
    const args = process.argv.slice(2);
    const getArg = name => {
        const idx = args.indexOf(name);
        return idx >= 0 ? args[idx + 1] : undefined;
    };
    const db = getArg('--db') || path.join(process.env.XDG_STATE_HOME || path.join(process.env.HOME, '.local/state'), 'agelto/desktop/jobs.sqlite');
    const binary = getArg('--binary') || path.resolve(path.dirname(new URL(import.meta.url).pathname), '../target/release/agelto-desktop-worker');
    const serverUrl = getArg('--server') || process.env.AGELTO_SYNC_URL;
    const token = process.env.AGELTO_SYNC_TOKEN;
    const intervalMs = Number(getArg('--interval-ms') || 5000);
    if (!serverUrl || !token) {
        console.error('Set AGELTO_SYNC_URL (or --server) and AGELTO_SYNC_TOKEN in environment.');
        process.exit(1);
    }
    const agent = startSyncAgent({ binary, db, serverUrl, token, intervalMs });
    await agent.ready;
    agent.start();
    const shutdown = () => { agent.stop().then(() => process.exit(0)); };
    process.once('SIGINT', shutdown);
    process.once('SIGTERM', shutdown);
}
