import assert from 'node:assert/strict';
import test from 'node:test';
import { lastSpaceFolder, rememberSpaceFolder } from '../../resources/js/Components/sidebar/spaces.js';

test('pinned spaces remember their latest front independently', (t) => {
    const storage = new Map();
    const originalWindow = globalThis.window;
    globalThis.window = { localStorage: {
        getItem: (key) => storage.get(key) ?? null,
        setItem: (key, value) => storage.set(key, value),
    } };
    t.after(() => { globalThis.window = originalWindow; });

    const front = { id: 2 };
    const space = { id: 1, instances: [front] };
    const otherFront = { id: 4 };
    const otherSpace = { id: 3, members: [{ id: 5, instances: [otherFront] }] };

    assert.equal(lastSpaceFolder(space), space);
    rememberSpaceFolder(space.id, front.id);
    rememberSpaceFolder(otherSpace.id, otherFront.id);
    assert.equal(lastSpaceFolder(space), front);
    assert.equal(lastSpaceFolder(otherSpace), otherFront);

    const closed = { ...space, instances: [] };
    assert.equal(lastSpaceFolder(closed), closed);

    rememberSpaceFolder(space.id, space.id);
    assert.equal(lastSpaceFolder(space), space);
    assert.equal(lastSpaceFolder(otherSpace), otherFront);
});
