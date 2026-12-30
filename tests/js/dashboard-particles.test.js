import assert from 'node:assert/strict';
import { afterEach, beforeEach, mock, test } from 'node:test';
import { loadComponent } from './load.js';

const KEY = 'kantine.particles.level.Halloween';
const DAY = 24 * 60 * 60 * 1000;

let storage;
let frame;
let listeners;

function device(properties) {
    Object.defineProperty(globalThis, 'navigator', { value: { hardwareConcurrency: 8, deviceMemory: 8, ...properties }, configurable: true });
}

beforeEach(() => {
    storage = {};
    frame = null;
    listeners = {};
    globalThis.localStorage = { getItem: (key) => storage[key] ?? null, setItem: (key, value) => { storage[key] = value; } };
    globalThis.requestAnimationFrame = (callback) => { frame = callback; };
    globalThis.document = {
        hidden: false,
        addEventListener: (name, listener) => { listeners[name] = listener; },
        removeEventListener: (name) => { delete listeners[name]; },
    };
    mock.method(performance, 'now', () => 0);
    mock.method(console, 'warn', () => {});
    device({});
});
afterEach(() => mock.restoreAll());

const theme = () => ({
    name: 'Halloween',
    particles: { number: { value: 5 }, move: { gravity: { enable: true, acceleration: 4 } }, groups: { bats: { number: { value: 1 } } } },
    emitters: [{ rate: { delay: 1 } }, { rate: { delay: { min: 1, max: 3 } } }, {}],
});
const particles = (props = {}) => loadComponent('DashboardParticles', { options: theme(), preview: false, ...props });
const stored = (level, age = 0) => { storage[KEY] = JSON.stringify({ level, at: Date.now() - age }); };

/** Plays seconds of animation, at the given number of frames per second. */
function play(seconds, fps, from = 0) {
    for (let index = 1; index <= seconds * fps && frame; index++) {
        const next = frame;
        frame = null;
        next(from + (index * 1000) / fps);
    }

    return from + seconds * 1000;
}

test('a normal screen shows the whole theme', async () => {
    const component = await particles();

    assert.equal(component.level, 0);
    assert.deepEqual(component.currentOptions, theme());
});

test('a weak device starts with half of the particles', async () => {
    for (const properties of [{ hardwareConcurrency: 2 }, { deviceMemory: 2 }]) {
        device(properties);
        assert.equal((await particles()).level, 1);
    }

    const { particles: drawn, emitters, resolution } = (await particles()).currentOptions;
    assert.deepEqual([drawn.number.value, drawn.groups.bats.number.value], [3, 1]);
    assert.deepEqual(emitters.map((emitter) => emitter.rate.delay), [2, { min: 2, max: 6 }, 0.2]);
    assert.equal(resolution, 0.5);
    assert.equal(drawn.move.gravity.acceleration, 2);
});

test('the level is kept for a day, for this style only', async () => {
    stored(2);
    assert.equal((await particles()).currentOptions, null);
    assert.equal((await particles({ options: { ...theme(), name: 'Noël' } })).level, 0);

    stored(2, DAY + 1000);
    assert.equal((await particles()).level, 0);

    storage[KEY] = 'pas du JSON';
    assert.equal((await particles()).level, 0);
});

test('a preview always shows the whole theme', async () => {
    stored(2);
    device({ hardwareConcurrency: 1 });

    assert.equal((await particles({ preview: true })).level, 0);
});

test('a slow screen loses half of the particles, then all of them', async () => {
    const component = await particles();
    component.watchFrameRate();

    let now = play(9, 10);
    assert.equal(component.level, 0);
    now = play(1, 10, now);
    assert.equal(component.level, 1);
    assert.equal(JSON.parse(storage[KEY]).level, 1);

    now = play(10, 10, now);
    assert.equal(component.level, 2);
    assert.equal(JSON.parse(storage[KEY]).level, 2);

    play(1, 10, now);
    assert.equal(frame, null, 'nothing is left to watch');
});

test('a smooth second clears the slow ones before it', async () => {
    const component = await particles();
    component.watchFrameRate();

    let now = play(9, 10);
    now = play(1, 60, now);
    play(9, 10, now);

    assert.equal(component.level, 0);
});

test('a hidden tab is not a slow screen', async () => {
    const component = await particles();
    component.watchFrameRate();

    // The browser stops the animation for an hour
    listeners.visibilitychange();
    frame(3600 * 1000);

    assert.equal(component.level, 0);
});

test('the level lasts the page when the storage is disabled', async () => {
    globalThis.localStorage = { getItem() { throw new Error('denied'); }, setItem() { throw new Error('denied'); } };
    const component = await particles();

    component.degrade();

    assert.equal(component.level, 1);
});
