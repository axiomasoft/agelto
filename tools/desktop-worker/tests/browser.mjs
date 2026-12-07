import assert from 'node:assert/strict';
import {execFileSync} from 'node:child_process';
import {randomUUID} from 'node:crypto';
import {mkdtemp, readFile, rm, writeFile} from 'node:fs/promises';
import {tmpdir} from 'node:os';
import path from 'node:path';
import {fileURLToPath} from 'node:url';
import {setTimeout as delay} from 'node:timers/promises';
import {chromium} from '@playwright/test';
import {collect, journal} from '../browser/run.mjs';

const root = fileURLToPath(new URL('../', import.meta.url));
const temp = await mkdtemp(path.join(tmpdir(), 'agelto-card-'));
const db = path.join(temp, 'jobs.sqlite');
const binary = path.join(root, 'target/debug/agelto-desktop-worker');
const request = journal(binary, db);
const work = randomUUID();
const number = '0338200009125000001';
let context;
try {
    execFileSync(binary, ['--db',db,'queue-card',work,'ea20',number]);
    context = await chromium.launchPersistentContext(path.join(temp,'profile'), {
        executablePath:process.env.AGELTO_TEST_BROWSER || '/usr/bin/yandex-browser',
        env:{...process.env, XDG_SESSION_TYPE:'x11', WAYLAND_DISPLAY:''},
        headless:false, chromiumSandbox:true, acceptDownloads:false,
        args:['--ozone-platform=x11','--disable-background-networking','--host-resolver-rules=MAP * ~NOTFOUND']
    });
    const url = request({work,method:'describe'}).job.url;
    let visits = 0;
    await context.route('**/*', async route => {
        if (route.request().url() !== url) return route.abort();
        visits++;
        await route.fulfill({contentType:'text/html; charset=utf-8',
            body:'<!doctype html><meta charset="utf-8"><title>Тест Agelto</title><p>Локальная тестовая карточка</p><button>Подтвердить</button>'});
    });
    const notes = [];
    const notify = async (id, regNumber) => { notes.push({id, regNumber}); };
    // Interrupt after the durable pause, then reattach to the same visible tab.
    await collect(context, request, work, notify, () => notes.length > 0);
    assert.deepEqual(notes,[{id:work,regNumber:number}]);
    assert.equal(request({work,method:'describe'}).kind,'operator_action_required');
    const tab = context.pages().find(p => p.url() === url);
    assert.ok(tab);
    assert.equal(await tab.getByRole('button').innerText(),'Подтвердить');
    const fixture = await readFile(path.resolve(root,'../../tests/Fixtures/Platforms/Eis/Card/common-info.html'),'utf8');
    const cardFixture = fixture.replace('<body>', '<body><span class="cardMainInfo__purchaseLink">№ '+number+'</span>');
    await tab.evaluate(html => document.querySelector('button').addEventListener('click', () => {
        document.body.innerHTML = new DOMParser().parseFromString(html, 'text/html').body.innerHTML;
    }),cardFixture);
    const collection = collect(context, request, work, notify);
    await tab.getByRole('button',{name:'Подтвердить'}).click();
    await Promise.race([collection, delay(12000, null, {ref:false}).then(() => { throw new Error('result timeout'); })]);
    assert.ok(tab.isClosed());
    const result = JSON.parse(execFileSync(binary,['--db',db,'show',work],{encoding:'utf8'}));
    assert.equal(result.kind,'finished');
    assert.ok(result.payload.fields.some(f => f.value === '252410001365041010100100020011811244'));
    assert.equal(result.payload.regNumber,number);
    const saved = await readFile(path.join(temp,'jobs.results',work+'.json'),'utf8');
    assert.deepEqual(JSON.parse(saved),result.payload);
    assert.equal(visits,1);
    assert.equal(request({method:'pending'}).work,null);
    // A card already visible at DOMContentLoaded should finish without operator intervention.
    const direct = randomUUID();
    execFileSync(binary, ['--db',db,'queue-card',direct,'ea20',number]);
    await context.route(url, route => route.fulfill({contentType:'text/html; charset=utf-8',body:cardFixture}));
    await collect(context, request, direct, async () => { throw new Error('unexpected pause'); });
    assert.equal(request({work:direct,method:'describe'}).kind,'finished');
    // A page whose DOM purchaseLink shows another procurement number must not be saved.
    const wrongDom = randomUUID();
    execFileSync(binary, ['--db',db,'queue-card',wrongDom,'ea20',number]);
    const wrongHtml = fixture.replace('<body>', '<body><span class="cardMainInfo__purchaseLink">№ 9999999999999999999</span>');
    await context.route(url, route => route.fulfill({contentType:'text/html; charset=utf-8',body:wrongHtml}));
    let wrongPaused = false;
    await collect(context, request, wrongDom, async () => { wrongPaused = true; }, () => wrongPaused);
    assert.equal(wrongPaused, true);
    assert.equal(request({work:wrongDom,method:'describe'}).kind,'operator_action_required');
    execFileSync(binary, ['--db',db,'cancel',wrongDom,String(request({work:wrongDom,method:'describe'}).revision)]);
    for (const p of context.pages()) if (p.url() === url) await p.close();
    const interrupted = randomUUID();
    execFileSync(binary, ['--db',db,'queue-card',interrupted,'ea20',number]);
    request({work:interrupted,method:'dispatch',revision:1});
    request({work:interrupted,method:'pause'});
    const blankTab = await context.newPage();
    let errorVisits = 0;
    await context.route(url, async route => {
        errorVisits++;
        await route.fulfill({contentType:'text/html; charset=utf-8',body:'<title>Произошла ошибка</title>'});
    });
    const noNotification = async () => { throw new Error('unexpected operator notification'); };
    await collect(context, request, interrupted, noNotification);
    const unavailable = request({work:interrupted,method:'describe'});
    assert.equal(unavailable.kind,'source_unavailable');
    assert.equal(request({method:'pending'}).work,null);
    assert.ok(blankTab.isClosed());
    await collect(context, request, interrupted, noNotification);
    assert.equal(errorVisits,1);
    execFileSync(binary, ['--db',db,'resume',interrupted,String(unavailable.revision)]);
    await context.route(url, route => route.fulfill({contentType:'text/html; charset=utf-8',body:cardFixture}));
    await collect(context, request, interrupted, noNotification);
    assert.equal(request({work:interrupted,method:'describe'}).kind,'finished');
    const maintenance = randomUUID();
    const denied = randomUUID();
    for (const id of [maintenance,denied]) execFileSync(binary, ['--db',db,'queue-card',id,'ea20',number]);
    await context.route(url, route => route.fulfill({contentType:'text/html; charset=utf-8',body:'<main>Сайт находится на реконструкции.</main>'}));
    await collect(context, request, maintenance, noNotification);
    assert.equal(request({method:'maintenance'}).work,maintenance);
    await collect(context, request, denied, noNotification);
    assert.equal(request({work:denied,method:'describe'}).kind,'started');
    const revision = request({work:maintenance,method:'describe'}).revision;
    execFileSync(binary, ['--db',db,'resume',maintenance,String(revision)]);
    assert.equal(request({method:'maintenance'}).work,null);
    await context.route(url, route => route.fulfill({contentType:'text/html; charset=utf-8',body:
        '<title>Произошла ошибка</title><p>Не удалось подтвердить, что запрос выполнен пользователем.</p><p>Произошла внутренняя ошибка сервера.</p>'}));
    await collect(context, request, denied, noNotification);
    assert.equal(request({work:denied,method:'describe'}).kind,'verification_failed');
    const file = path.join(temp,'saved.html');
    const save = id => writeFile(file, fixture.replace('<body>', '<body><span class="cardMainInfo__purchaseLink">№ '+id+'</span>'));
    const importCard = () => execFileSync(binary, ['--db',db,'import-card',denied,file], {stdio:'pipe'});
    await save('9999999999999999999');
    assert.throws(importCard,/unexpected registry number/);
    await save(number);
    importCard();
    importCard();
    assert.equal(request({work:denied,method:'describe'}).kind,'finished');
    const imported = JSON.parse(await readFile(path.join(temp,'jobs.results',denied+'.json'),'utf8'));
    assert.equal(imported.regNumber,number);
    assert.ok(imported.fields.some(f => f.value === '252410001365041010100100020011811244'));
    console.log('PASS: recovery, pause, maintenance, verification refusal and offline import');
} finally {
    await context?.close();
    await rm(temp,{recursive:true,force:true});
}
