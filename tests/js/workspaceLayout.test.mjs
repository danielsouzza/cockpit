import assert from 'node:assert/strict';
import test from 'node:test';
import { expandPanes, isValidPlacement, splitPane } from '../../resources/js/Components/workspace/gridLayout.js';

const full = { id: 1, x: 0, y: 0, w: 12, h: 4 };

test('splits a full workspace into columns or rows', () => {
    assert.deepEqual(splitPane(full, 2, 'x'), [
        { ...full, w: 6 },
        { ...full, id: 2, x: 6, w: 6 },
    ]);
    assert.deepEqual(splitPane(full, 2, 'y'), [
        { ...full, h: 2 },
        { ...full, id: 2, y: 2, h: 2 },
    ]);
});

test('splits only the target pane and expands it when its neighbor closes', () => {
    const [left, right] = splitPane(full, 2, 'x');
    const [bottom, top] = splitPane(right, 3, 'y', true);
    assert.equal(isValidPlacement([left, bottom, top]), true);
    assert.equal(top.y, 0);
    assert.equal(bottom.y, 2);
    assert.deepEqual(expandPanes([left, bottom]), [left, right]);
    assert.equal(splitPane({ ...left, w: 5 }, 3, 'x'), null);
});
