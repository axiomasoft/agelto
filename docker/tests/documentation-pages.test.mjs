import { test } from 'node:test';
import assert from 'node:assert/strict';
import { visitDiagramPages } from '../../e2e/documentation-pages.ts';

function session() {
    const open = new Set();
    const context = {
        newPage() {
            const tab = { context: () => context, close: () => open.delete(tab) };
            open.add(tab);
            return tab;
        },
    };
    return { page: context.newPage(), open };
}

test('visits each path once, with observers on at most three tabs in the same session', async () => {
    const { page, open } = session();
    const observed = new Set([page]);
    const paths = ['a', 'b', 'c', 'd', 'e', 'f', 'g'];
    const seen = [];
    await visitDiagramPages(page, paths, (tab) => observed.add(tab), async (tab, path) => {
        assert(observed.has(tab) && open.has(tab));
        assert.equal(tab.context(), page.context());
        assert(open.size <= 3);
        seen.push(path);
    });
    assert.equal(observed.size, 3);
    assert.deepEqual(seen.sort(), paths);
    assert.deepEqual(open, new Set([page]));
});

test('propagates failures after all visits settle and closes only the additional tabs', async () => {
    const { page, open } = session();
    let finished = false;
    await assert.rejects(visitDiagramPages(page, ['a', 'b', 'c'], () => {}, async (tab, path) => {
        if (path === 'b') throw new Error('bad response');
        await new Promise((resolve) => setImmediate(resolve));
        assert(open.has(tab));
        finished = true;
    }), /bad response/);
    assert(finished);
    assert.deepEqual(open, new Set([page]));
});
