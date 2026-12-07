import { spawn } from 'node:child_process';
import { once } from 'node:events';
import { readFile, mkdtemp, rm } from 'node:fs/promises';
import { isIP } from 'node:net';
import { tmpdir } from 'node:os';
import path from 'node:path';
import { setTimeout as sleep } from 'node:timers/promises';

// Keep native proxy authentication in the browser. Observe only this test document.
export async function nativeRoute({proxy, executablePath, target, signal}) {
    const profile = await mkdtemp(path.join(tmpdir(), 'agelto-route-view-'));
    const args = ['--user-data-dir='+profile, '--no-first-run', '--no-default-browser-check',
        '--disable-background-networking', '--remote-debugging-address=127.0.0.1',
        '--remote-debugging-port=0', proxy ? '--proxy-server='+proxy : '--no-proxy-server', 'about:blank'];
    const child = spawn(executablePath, args, {stdio:'ignore'});
    const done = once(child, 'close').catch(() => {});
    let ws;
    const closed = () => child.exitCode !== null || child.signalCode !== null;
    try {
        let tab;
        for (let i=0; i<80 && !closed() && !signal.aborted && !tab; i++) {
            try {
                const port = (await readFile(path.join(profile,'DevToolsActivePort'),'utf8')).split('\n')[0];
                const response = await fetch('http://127.0.0.1:'+port+'/json/list',{signal:AbortSignal.timeout(1500)});
                tab = (await response.json()).find(t => t.type === 'page' && t.url === 'about:blank');
            } catch { /* The debugging endpoint is created during startup. */ }
            if (!tab) await sleep(150);
        }
        if (!tab) throw new Error('Вкладка диагностики недоступна.');
        ws = new WebSocket(tab.webSocketDebuggerUrl);
        await once(ws,'open',{signal:AbortSignal.timeout(5000)});
        const send = (id, method, params={}) => ws.send(JSON.stringify({id,method,params}));
        let status, reason, ip;
        ws.onmessage = ({data}) => {
            const m = JSON.parse(data);
            if (m.method === 'Network.responseReceived' && m.params.type === 'Document' && m.params.response.url === target)
                status = m.params.response.status;
            if (m.method === 'Network.loadingFailed' && m.params.type === 'Document') reason=m.params.errorText;
            if (m.id>=100 && isIP(m.result?.result?.value || '')) ip=m.result.result.value;
        };
        send(1,'Network.enable');
        send(2,'Page.bringToFront');
        send(3,'Page.navigate',{url:target});
        const deadline = Date.now() + 30_000;
        for (let id=100; !signal.aborted && !closed() && ws.readyState===1; id++) {
            if (status===200 && ip) {
                console.log(JSON.stringify({mode:proxy?'proxy':'direct',status,ip}));
                await sleep(3500);
                return !signal.aborted && !closed() && ws.readyState===1;
            }
            if (reason || (status && status >= 400)) throw new Error(reason || 'HTTP '+status);
            if (Date.now() > deadline) throw new Error('Timeout waiting for IP response from ' + target);
            send(id,'Runtime.evaluate',{expression:'location.href === '+JSON.stringify(target)+' ? document.body?.innerText.trim() : null', returnByValue:true});
            await sleep(1000);
        }
        return false;
    } finally {
        ws?.close();
        if (!closed()) child.kill('SIGTERM');
        await Promise.race([done,sleep(3000,undefined,{ref:false})]);
        if (!closed() && child.pid) child.kill('SIGKILL');
        await done;
        await rm(profile,{recursive:true,force:true,maxRetries:3});
    }
}
