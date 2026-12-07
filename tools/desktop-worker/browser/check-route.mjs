import { chromium } from '@playwright/test';
import { isIP } from 'node:net';
import { stdin } from 'node:process';
import { pathToFileURL } from 'node:url';
import { setTimeout as sleep } from 'node:timers/promises';
import { nativeRoute } from './native-route.mjs';

// Credentials are provided by the workstation's secret provider over stdin.
// The diagnostic opens only the IP echo URL and makes no acquisition requests.
const target = 'https://whatismyip.ru/api/ip';
const executablePath = process.env.AGELTO_BROWSER || '/usr/bin/yandex-browser';

export async function show(mode, proxy) {
    const browser = await chromium.launch({
        executablePath, headless: false, chromiumSandbox: true,
        ...(proxy ? {proxy} : {args: ['--no-proxy-server']})
    });
    const context = await browser.newContext({ignoreHTTPSErrors: false, serviceWorkers: 'block'});
    await context.route('**/*', route =>
        route.request().url() === target ? route.continue() : route.abort());
    const page = await context.newPage();
    try {
        const response = await page.goto(target, {waitUntil:'domcontentloaded', timeout:20000});
        const body = (await page.locator('body').innerText()).trim();
        const ip = isIP(body) ? body : null;
        const ok = response?.status() === 200 && ip !== null;
        console.log(JSON.stringify({mode, url:target, status:response?.status(), ip, ok}));
        return {browser, ok};
    } catch (error) {
        const reason = error.message.match(/net::ERR_[A-Z_]+/)?.[0] ?? error.name;
        console.log(JSON.stringify({mode, url:target, reason, ok:false}));
        return {browser, ok:false};
    }
}

async function main() {
    if (process.argv[2] === '--native-proxy') {
        const url = new URL(process.argv[3]);
        if (!['http:','https:'].includes(url.protocol) || url.username || url.password || url.pathname !== '/' || url.search || url.hash)
            throw new Error('Ожидается HTTP(S)-адрес прокси без учётных данных.');
        const stop = new AbortController();
        process.once('SIGINT', () => stop.abort());
        process.once('SIGTERM', () => stop.abort());
        for (const proxy of [url.origin,null]) {
            if (!await nativeRoute({proxy, executablePath,target,signal:stop.signal})) {
                process.exitCode = 1;
                break;
            }
        }
        return;
    }
    if (stdin.isTTY) throw new Error('Передайте параметры одного HTTP-прокси от локального поставщика учётных данных через stdin.');
    let proxy;
    try {
        const chunks = [];
        let length = 0;
        for await (const chunk of stdin) {
            length += chunk.length;
            if (length > 16384) throw new Error();
            chunks.push(chunk);
        }
        const {server, username, password} = JSON.parse(Buffer.concat(chunks).toString('utf8'));
        const address = new URL(server);
        if (!['http:', 'https:'].includes(address.protocol) || address.username || address.password ||
            address.search || address.hash || address.pathname !== '/' ||
            typeof username !== 'string' || !username || typeof password !== 'string' || !password) {
            throw new Error();
        }
        proxy = {server:address.origin, username, password};
    } catch {
        throw new Error('Ожидается JSON с полями server, username, password для одного HTTP(S)-прокси.');
    }
    for (const [mode, route] of [['proxy', proxy], ['direct', null]]) {
        const {browser, ok} = await show(mode, route);
        try {
            if (!ok) process.exitCode = 1;
            await sleep(3500);
            if (!browser.isConnected() || !browser.contexts().some(c => c.pages().length)) break;
        } finally {
            await browser.close();
        }
    }
}

if (process.argv[1] && import.meta.url === pathToFileURL(process.argv[1]).href) {
    main().catch(() => { console.error('Проверка не выполнена. Проверьте конфигурацию HTTP-прокси, запуск браузера и доступность графического сеанса.'); process.exitCode = 1; });
}
