import { chromium } from '@playwright/test';
import { execFile, spawnSync } from 'node:child_process';
import { mkdir } from 'node:fs/promises';
import path from 'node:path';
import { pathToFileURL } from 'node:url';
import { setTimeout as sleep } from 'node:timers/promises';
import { readCommonInfo, sourceProblem } from '../extension/card.mjs';

export function journal(binary, db) {
    return msg => {
        const run = spawnSync(binary, ['--db', db, 'browser-request'], {
            input: JSON.stringify(msg), encoding: 'utf8', timeout: 20000, maxBuffer: 1024 * 1024
        });
        if (run.error || run.status !== 0) throw run.error || new Error(run.stderr.trim());
        return JSON.parse(run.stdout);
    };
}

function isExpected(url, job) {
    const current = new URL(url);
    const wanted = new URL(job.url);
    return current.origin === wanted.origin && current.pathname === wanted.pathname &&
        current.searchParams.getAll('regNumber').length === 1 &&
        current.searchParams.get('regNumber') === job.regNumber;
}

export async function collect(context, request, work, notify, stopped = () => false) {
    const send = (method, extra = {}) => request({work, method, ...extra});
    const {job, kind, revision} = send('describe');
    if (job.profile) throw new Error('Задание назначено расширению профиля ' + job.profile);
    const url = new URL(job.url);
    if (!/^\d{19}$/.test(job.regNumber) || url.origin !== 'https://zakupki.gov.ru' ||
        !/^\/epz\/order\/notice\/[a-z\d]+\/view\/common-info\.html$/.test(url.pathname) ||
        url.href !== url.origin + url.pathname + '?regNumber=' + job.regNumber) {
        throw new Error('В журнале некорректный адрес карточки ЕИС.');
    }
    const inactive = ['finished','cancelled','source_unavailable','verification_failed'];
    if (inactive.includes(kind)) return;
    if (request({method:'maintenance'}).work) return;
    let page = context.pages().find(p => isExpected(p.url(), job));
    if (kind === 'started') send('dispatch', {revision});
    if (!page) {
        page = context.pages().find(p => p.url() === 'about:blank') ?? await context.newPage();
        await page.bringToFront();
        // A timeout may happen after a request has reached the source. Keep the same tab.
        const response = await page.goto(url.href, {waitUntil:'domcontentloaded',timeout:15000}).catch(error => {
            console.error(`ЕИС № ${job.regNumber}: ${error.message.match(/net::ERR_[A-Z_]+/)?.[0] ?? error.name}`);
            return null;
        });
        if (response) console.error(`ЕИС № ${job.regNumber}: HTTP ${response.status()}`);
    }
    await page.bringToFront();
    let notified = false;
    let paused = kind === 'operator_action_required';
    for (;;) {
        if (stopped()) return;
        const current = send('describe');
        if (inactive.includes(current.kind)) return;
        if (!page || page.isClosed()) {
            page = context.pages().find(p => isExpected(p.url(), job));
            if (!page) {
                await sleep(2000);
                continue;
            }
        }
        const observed = page.url();
        const problem = await page.evaluate(sourceProblem).catch(() => null);
        if (problem && observed === page.url()) {
            send('source_error', {revision:current.revision, reason:problem});
            console.error(`ЕИС № ${job.regNumber}: ${problem}.`);
            await page.close();
            return;
        }
        const card = isExpected(observed, job) && await page.evaluate(readCommonInfo, url.href).catch(() => null);
        if (card?.schema === job.schema && card.regNumber === job.regNumber &&
            Buffer.byteLength(JSON.stringify({work,method:'complete',card})) <= 8 * 1024 * 1024) {
            for (;;) {
                try {
                    send('complete', {card});
                    break;
                } catch (error) {
                    console.error('Ошибка сохранения результата:', error.message);
                    await sleep(2000);
                    if (stopped() || send('describe').kind === 'cancelled') return;
                }
            }
            if (!page.isClosed() && page.url() === observed) await page.close();
            return;
        }
        if (!paused) {
            send('pause');
            paused = true;
        }
        if (!notified) {
            await page.bringToFront();
            let summary = observed;
            try {
                const parsed = new URL(observed);
                summary = parsed.origin + parsed.pathname;
            } catch {}
            console.error('Открытая страница:', summary,
                (await page.title().catch(() => '')).slice(0, 120));
            await notify(work, job.regNumber);
            notified = true;
        }
        await sleep(2000);
    }
}

async function run([binary, db, executablePath, profile, workId]) {
    const downloadsPath = path.join(path.dirname(db), 'downloads');
    await mkdir(downloadsPath, {recursive:true, mode:0o700});
    await mkdir(profile, {recursive:true, mode:0o700});
    const request = journal(binary, db);
    const notify = async (work, number) => {
        const message = `Проверьте вкладку закупки № ${number}. Задание ${work}.`;
        console.error(message);
        execFile('notify-send', ['Agelto ждёт оператора', message], {timeout:5000}, error => {
            if (error) console.error('Уведомление доступно в журнале задания:', error.message);
        });
    };
    let stopping = false;
    let context;
    const stop = () => {
        stopping = true;
        context?.close().catch(() => {});
    };
    process.once('SIGINT', stop);
    process.once('SIGTERM', stop);
    let retryMs = 1000;
    while (!stopping) {
        let closed = false;
        try {
            if (workId) {
                const state = request({work:workId, method:'describe'});
                if (state.job.profile) throw new Error('Задание назначено расширению профиля ' + state.job.profile);
                if (state.kind === 'finished') {
                    // Recreate a missing export following a prior interrupted write.
                    request({work:workId, method:'export'});
                    return;
                }
                if (['cancelled','source_unavailable','verification_failed'].includes(state.kind) ||
                    request({method:'maintenance'}).work) {
                    console.error(`Задание ${workId} остановлено: ${state.kind}.`);
                    process.exitCode = 1;
                    return;
                }
            }
            context = await chromium.launchPersistentContext(profile, {
                executablePath, headless:false, chromiumSandbox:true, downloadsPath,
                acceptDownloads:false, ignoreHTTPSErrors:false, handleSIGINT:false, handleSIGTERM:false
            });
            context.once('close', () => { closed = true; });
            if (workId) {
                await collect(context, request, workId, notify, () => stopping || closed);
                if (request({work:workId, method:'describe'}).kind !== 'finished') process.exitCode = 1;
                return;
            }
            while (!stopping && !closed) {
                try {
                    const {work} = request({method:'pending'});
                    if (work && !request({method:'maintenance'}).work) await collect(context, request, work, notify, () => stopping || closed);
                    else await sleep(2000);
                    retryMs = 1000;
                } catch (error) {
                    if (!closed && !stopping) {
                        console.error(error.message);
                        await sleep(5000);
                    }
                }
            }
        } catch (error) {
            if (workId) throw error;
            if (!stopping) console.error(error.message);
        } finally {
            await context?.close().catch(() => {});
            context = undefined;
        }
        if (!stopping) {
            console.error(`Перезапуск браузера через ${retryMs / 1000} с.`);
            await sleep(retryMs);
            retryMs = Math.min(30000, retryMs * 2);
        }
    }
}

if (process.argv[1] && import.meta.url === pathToFileURL(process.argv[1]).href) {
    run(process.argv.slice(2)).catch(error => { console.error(error.message); process.exitCode = 1; });
}
