import assert from 'node:assert/strict';
import {execFileSync} from 'node:child_process';
import {mkdtemp, readFile, rm} from 'node:fs/promises';
import {randomUUID} from 'node:crypto';
import {tmpdir} from 'node:os';
import path from 'node:path';
import {setTimeout as delay} from 'node:timers/promises';
import {fileURLToPath} from 'node:url';
import {chromium} from '@playwright/test';
import {readCommonInfo, sourceProblem} from '../extension/card.mjs';

const root = fileURLToPath(new URL('../',import.meta.url));
const temp = await mkdtemp(path.join(tmpdir(), 'agelto-profiles-'));
const db = path.join(temp,'jobs.sqlite');
const binary = path.join(root,'target/release/agelto-desktop-worker');
const cli = (...args) => JSON.parse(execFileSync(binary,['--db',db,...args],{encoding:'utf8'}));
const id = 'decojboedmjojiohafogfjiginklijdh';
const browsers = [];
try {
    const profiles = ['first','second','third','fourth','fifth'].map(name => cli('profile-create',name));
    assert.deepEqual(cli('profile-create','first'),profiles[0]);
    assert.equal(cli('profiles').length,5);
    const work = randomUUID();
    const number = '0338200009125000001';
    const job = cli('queue-card',work,'ea20',number,'--profile','first').payload;
    for (const profile of profiles.slice(0,2)) {
        const browser = await chromium.launchPersistentContext(profile.directory,{
            executablePath:'/usr/bin/yandex-browser',headless:false,chromiumSandbox:true,timeout:15000,
            ignoreDefaultArgs:['--disable-extensions'],
            env:{...process.env,XDG_CONFIG_HOME:path.dirname(profile.directory),GDK_BACKEND:'x11',GTK_USE_PORTAL:'0',DBUS_SESSION_BUS_ADDRESS:'unix:path='+path.join(temp,'isolated-bus')},
            args:['--ozone-platform=x11','--disable-background-networking','--host-resolver-rules=MAP * ~NOTFOUND',
                '--enable-unsafe-extension-debugging'] // Only the disposable test browser exposes the extension test API.
        });
        browsers.push(browser);
        const cdp = await browser.browser().newBrowserCDPSession();
        assert.equal((await cdp.send('Extensions.loadUnpacked',{path:profile.extension})).id,id);
        await cdp.detach();
    }
    const pages = [];
    for (const [index,browser] of browsers.entries()) {
        const panel = await browser.newPage();
        await panel.goto('chrome-extension://'+id+'/popup.html');
        await panel.getByRole('status').filter({hasText:'Профиль '+profiles[index].profile}).waitFor({timeout:10000})
            .catch(async () => { throw new Error(await panel.getByRole('status').innerText()); });
        pages.push(panel);
    }
    const request = (page,msg) => page.evaluate(m=>chrome.runtime.sendMessage(m),msg);
    assert.equal((await request(pages[0],{method:'status'})).data.work.id,work);
    assert.equal((await request(pages[1],{method:'status'})).data.work,null);

    // Exercise the real popup click guard when active tab is not the assigned card.
    await pages[0].locator('#capture').click();
    await pages[0].getByRole('status').filter({hasText:'Откройте карточку назначенной закупки.'}).waitFor({timeout:5000});

    // Exercise DOM extraction & problem classification on a local routed EIS card page in profile 1.
    const fixture = await readFile(path.resolve(root,'../../tests/Fixtures/Platforms/Eis/Card/common-info.html'),'utf8');
    const cardPage = await browsers[0].newPage();
    let servedHtml = '';
    await browsers[0].route('**/*', route => route.request().url() === job.url
        ? route.fulfill({contentType:'text/html; charset=utf-8', body:servedHtml})
        : route.abort());

    // 1. Wrong registry number in DOM
    servedHtml = fixture.replace('<body>', '<body><span class="cardMainInfo__purchaseLink">№ 9999999999999999999</span>');
    await cardPage.goto(job.url, {waitUntil:'domcontentloaded'});
    assert.match((await cardPage.evaluate(readCommonInfo, job.url)).error, /однозначный номер/);

    // 2. Multiple purchaseLink nodes in DOM
    servedHtml = fixture.replace('<body>', '<body><span class="cardMainInfo__purchaseLink">№ '+number+'</span><span class="cardMainInfo__purchaseLink">№ '+number+'</span>');
    await cardPage.goto(job.url, {waitUntil:'domcontentloaded'});
    assert.match((await cardPage.evaluate(readCommonInfo, job.url)).error, /однозначный номер/);

    // 3. Missing IKZ
    servedHtml = '<!doctype html><html><body><span class="cardMainInfo__purchaseLink">№ '+number+'</span><section class="blockInfo__section"><span class="section__title">Поле</span><span class="section__info">Значение</span></section></body></html>';
    await cardPage.goto(job.url, {waitUntil:'domcontentloaded'});
    assert.match((await cardPage.evaluate(readCommonInfo, job.url)).error, /ИКЗ/);

    // 4. Valid card DOM extraction -> Native Messaging capture -> durable JSON
    servedHtml = fixture.replace('<body>', '<body><span class="cardMainInfo__purchaseLink">№ '+number+'</span>');
    await cardPage.goto(job.url, {waitUntil:'domcontentloaded'});
    assert.equal(await cardPage.evaluate(sourceProblem), null);
    const card = await cardPage.evaluate(readCommonInfo, job.url);
    assert.equal(card.schema, job.schema);
    assert.equal(card.regNumber, number);
    const save = {method:'capture',work,url:job.url,card};
    assert.match((await request(pages[1],save)).error,/different profile/);
    assert.equal((await request(pages[0],save)).data.revision,2);
    assert.equal((await request(pages[0],save)).data.revision,2);
    assert.deepEqual(JSON.parse(await readFile(path.join(temp,'jobs.results',work+'.json'))),card);

    // 5. Combined verification_failed + internal server error -> verification_failed
    const refusedWork = randomUUID();
    cli('queue-card',refusedWork,'ea20',number,'--profile','first');
    servedHtml = '<title>Произошла ошибка</title><p>Не удалось подтвердить, что запрос выполнен пользователем.</p><p>Произошла внутренняя ошибка сервера.</p>';
    await cardPage.goto(job.url, {waitUntil:'domcontentloaded'});
    const refusedReason = await cardPage.evaluate(sourceProblem);
    assert.equal(refusedReason, 'verification_failed');
    assert.equal((await request(pages[0],{method:'problem',work:refusedWork,url:job.url,reason:refusedReason})).data.kind,'verification_failed');

    // 6. Maintenance page pauses local queue across all profiles
    const maintWork = randomUUID();
    const secondWork = randomUUID();
    cli('queue-card',maintWork,'ea20',number,'--profile','first');
    cli('queue-card',secondWork,'ea20',number,'--profile','second');
    servedHtml = '<main>Сайт находится на реконструкции.</main>';
    await cardPage.goto(job.url, {waitUntil:'domcontentloaded'});
    const maintReason = await cardPage.evaluate(sourceProblem);
    assert.equal(maintReason, 'maintenance');
    assert.equal((await request(pages[0],{method:'problem',work:maintWork,url:job.url,reason:maintReason})).data.kind,'source_unavailable');
    const secondStatus = (await request(pages[1],{method:'status'})).data;
    assert.equal(secondStatus.maintenance, true);
    assert.equal(secondStatus.work, null);

    await cardPage.close();
    await browsers.shift().close();
    for (let i=0;i<20 && cli('profiles').find(p=>p.name==='first').connected;i++) await delay(100);
    assert.equal(cli('profiles').find(p=>p.name==='first').connected,false);
    assert.equal(cli('profiles').find(p=>p.name==='second').connected,true);
    console.log('PASS: two simultaneous Yandex native ports, profile isolation, durable capture, replay and disconnect');
} finally {
    await Promise.all(browsers.map(browser=>browser.close()));
    await rm(temp,{recursive:true,force:true});
}
