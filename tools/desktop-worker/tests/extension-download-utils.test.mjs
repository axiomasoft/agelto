import test from 'node:test';
import assert from 'node:assert/strict';
import {
    filterProxyBypassList,
    inspectInitialBytes,
    isAllowedRedirectUrl,
    isProxyStatusAllowed,
    parseContentDispositionFilename,
    validateContentRange,
} from '../extension/download-utils.mjs';

test('filterProxyBypassList strips <-loopback> in all forms (DW-5)', () => {
    assert.deepEqual(
        filterProxyBypassList([
            '<-loopback>',
            '  <-LOOPBACK>  ',
            '*.internal,<-loopback>',
            'a.local;<-loopback>',
            '*.corp.local',
            '10.0.0.0/8',
        ]),
        ['*.corp.local', '10.0.0.0/8'],
    );
    assert.deepEqual(filterProxyBypassList(null), []);
});

test('isAllowedRedirectUrl enforces allowlist and HTTPS protocol', () => {
    const allowed = ['zakupki.gov.ru', 'filestore.zakupki.gov.ru'];
    const base = 'https://zakupki.gov.ru/44fz/filestore/public/1.0/download/priz/file.html?uid=1';

    assert.equal(isAllowedRedirectUrl('/44fz/next?x=1', base, allowed).allowed, true);
    assert.equal(
        isAllowedRedirectUrl('https://filestore.zakupki.gov.ru/file.zip', base, allowed).allowed,
        true,
    );
    assert.equal(
        isAllowedRedirectUrl('https://evil.attacker.example/steal', base, allowed).allowed,
        false,
    );
    assert.equal(
        isAllowedRedirectUrl('http://zakupki.gov.ru/downgrade', base, allowed, false).allowed,
        false,
    );
});

test('inspectInitialBytes catches Anubis PoW and HTML while allowing ZIP/PDF/GGE XML', () => {
    const enc = new TextEncoder();

    const anubis = enc.encode(
        '<!DOCTYPE html><html><head><script id="anubis_challenge">{}</script></head><body>Wait</body></html>',
    );
    assert.equal(inspectInitialBytes(anubis, 'text/html').kind, 'anubis');

    const ruRefusal = enc.encode(
        '<html><body>Не удалось подтвердить, что запрос выполнен пользователем</body></html>',
    );
    assert.equal(inspectInitialBytes(ruRefusal, 'application/octet-stream').kind, 'anubis');

    const genericHtml = enc.encode('  <!doctype html><html><body>502 Bad Gateway</body></html>');
    assert.equal(inspectInitialBytes(genericHtml, 'application/octet-stream').kind, 'html_error');

    const zipMagic = new Uint8Array([0x50, 0x4b, 0x03, 0x04, 0x14, 0x00, 0x00, 0x00]);
    assert.equal(inspectInitialBytes(zipMagic, 'application/zip').kind, 'ok');

    const pdfMagic = enc.encode('%PDF-1.7\n%binary content');
    assert.equal(inspectInitialBytes(pdfMagic, 'application/pdf').kind, 'ok');

    const ggeXml = enc.encode('<?xml version="1.0" encoding="UTF-8"?><Construction><Name>ЛСР</Name></Construction>');
    assert.equal(inspectInitialBytes(ggeXml, 'application/xml').kind, 'ok');
});

test('parseContentDispositionFilename decodes RFC 5987 UTF-8 and blocks traversal', () => {
    assert.equal(
        parseContentDispositionFilename("attachment; filename*=UTF-8''%D0%9B%D0%A1%D0%A0_01.zip"),
        'ЛСР_01.zip',
    );
    assert.equal(
        parseContentDispositionFilename('attachment; filename="../../etc/passwd"'),
        'passwd',
    );
    assert.equal(parseContentDispositionFilename('attachment; filename=".."'), null);
});

test('validateContentRange checks exact resume offset', () => {
    assert.equal(validateContentRange('bytes 4194304-8388607/10000000', 4194304), true);
    assert.equal(validateContentRange('bytes 0-100/1000', 4194304), false);
    assert.equal(validateContentRange('invalid', 0), false);
});

test('isProxyStatusAllowed is strictly fail-closed (DW-5)', () => {
    assert.equal(isProxyStatusAllowed({ data: { proxy: { status: 'applied' } } }), true);
    assert.equal(isProxyStatusAllowed({ data: { proxy: { status: 'unmanaged' } } }), true);
    assert.equal(isProxyStatusAllowed({ data: { proxy: { status: 'pending_drain' } } }), true);
    assert.equal(isProxyStatusAllowed({ data: { proxy: { status: 'blocked' } } }), false);
    assert.equal(isProxyStatusAllowed({ data: { proxy: { status: 'proxy_auth_failed' } } }), false);
    assert.equal(isProxyStatusAllowed({ data: { proxy: {} } }), false);
    assert.equal(isProxyStatusAllowed({ data: {} }), false);
    assert.equal(isProxyStatusAllowed({ error: 'disconnected', data: { proxy: { status: 'applied' } } }), false);
    assert.equal(isProxyStatusAllowed(null), false);
});
