import assert from 'node:assert/strict';
import { createServer } from 'node:http';
import { once } from 'node:events';
import { show } from '../browser/check-route.mjs';

// Verify the actual browser's proxy handshake. The fixture never forwards traffic.
const server = createServer((_, response) => response.writeHead(403).end());
const expected = 'Basic ' + Buffer.from('operator:fixture-only').toString('base64');
const requests = [];
server.on('clientError', (_, socket) => socket.destroy());
server.on('connect', (request, socket) => {
    socket.on('error', () => {});
    const authorized = request.headers['proxy-authorization'] === expected;
    if (request.url === 'whatismyip.ru:443') requests.push(authorized);
    const status = authorized ? '403 Forbidden' : '407 Proxy Authentication Required';
    socket.end(`HTTP/1.1 ${status}\r\nProxy-Authenticate: Basic realm="Agelto test"\r\nContent-Length: 0\r\nConnection: close\r\n\r\n`);
});
server.listen(0, '127.0.0.1');
await once(server, 'listening');
let result;
try {
    result = await show('proxy', {
        server:`http://127.0.0.1:${server.address().port}`, username:'operator', password:'fixture-only'
    });
    assert.ok(requests.includes(true), 'authenticated CONNECT required');
    assert.equal(result.ok, false, 'a rejected connection must not be reported as a successful exit');
    console.log('PASS: Yandex Browser sent the expected proxy authorization and reported the rejected tunnel.');
} finally {
    await result?.browser.close();
    server.close();
}
