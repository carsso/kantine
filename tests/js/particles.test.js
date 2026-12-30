import assert from 'node:assert/strict';
import fs from 'node:fs';
import { test } from 'node:test';
import particleIcons from '../../resources/js/particles/vite-icons.js';
import { loadResolutionPlugin, scaleGravity } from '../../resources/js/particles/resolution.js';
import { load } from './load.js';

const { resolveParticleIcons } = await load('particles/icons.js');

test('the icon sources become the bundled SVGs with their size', () => {
    const options = { particles: { shape: { options: { image: [{ src: 'icon:acorn', replaceColor: true }] } } } };

    const [image] = resolveParticleIcons(options).particles.shape.options.image;

    assert.equal(image.src, '/node_modules/@fortawesome/fontawesome-pro/svgs/solid/acorn.svg');
    assert.deepEqual([image.width, image.height, image.replaceColor], [448, 512, true]);
    assert.equal(options.particles.shape.options.image[0].src, 'icon:acorn', 'the theme itself is left alone');
});

test('the other sources are left as they are', (t) => {
    const warn = t.mock.method(console, 'warn', () => {});

    assert.deepEqual(resolveParticleIcons({ src: '/images/logo.png' }), { src: '/images/logo.png' });
    assert.equal(resolveParticleIcons(null), null);
    assert.equal(warn.mock.callCount(), 0);

    assert.deepEqual(resolveParticleIcons({ image: { src: 'icon:licorne' } }), { image: { src: 'icon:licorne' } });
    assert.deepEqual(warn.mock.calls[0].arguments, ['Unknown particle icon icon:licorne']);
});

test('the Vite plugin only answers for its own module, with every icon', () => {
    const plugin = particleIcons();
    const id = plugin.resolveId('virtual:particle-icons');
    const watched = [];

    assert.equal(plugin.resolveId('vue'), null);
    assert.equal(plugin.load('vue'), null);

    const code = plugin.load.call({ addWatchFile: (file) => watched.push(file) }, id);
    const icons = Object.keys(JSON.parse(fs.readFileSync(watched[0], 'utf8')));
    assert.ok(icons.length > 0);
    for (const icon of icons) {
        assert.ok(code.includes(`/solid/${icon}.svg?no-inline`), icon);
    }
});

test('the gravity follows the resolution wherever it is enabled', () => {
    const options = {
        particles: { move: { gravity: { enable: true, acceleration: 4 } } },
        emitters: [{ particles: { move: { gravity: { enable: true } } } }, { particles: { move: { gravity: { enable: false, acceleration: 4 } } } }],
    };

    scaleGravity(options, 0.5);

    assert.equal(options.particles.move.gravity.acceleration, 2);
    assert.equal(options.emitters[0].particles.move.gravity.acceleration, 9.81 / 2, 'the default of tsparticles');
    assert.equal(options.emitters[1].particles.move.gravity.acceleration, 4);
});

async function resolutionPlugin() {
    let plugin;
    await loadResolutionPlugin({ pluginManager: { register: (callback) => callback({ pluginManager: { addPlugin: (added) => { plugin = added; } } }) } });

    return plugin;
}

function container(resolution) {
    return {
        actualOptions: { resolution },
        canvas: { domElement: { offsetWidth: 1920, offsetHeight: 1080 }, size: { width: 1920, height: 1080 } },
        retina: { inits: 0, init() { this.inits++; this.pixelRatio = 1; } },
    };
}

test('the canvas is drawn at a fraction of its size', async () => {
    const plugin = await resolutionPlugin();
    const slow = container(0.5);
    await plugin.getPlugin(slow);
    await plugin.getPlugin(slow);
    slow.retina.init();

    assert.equal(slow.retina.inits, 1, 'a second init of the container does not wrap it again');
    assert.equal(slow.retina.pixelRatio, 0.5);
    assert.deepEqual(slow.canvas.size, { width: 960, height: 540 });

    for (const resolution of [undefined, 1]) {
        const normal = container(resolution);
        await plugin.getPlugin(normal);
        normal.retina.init();
        assert.equal(normal.retina.pixelRatio, 1);
        assert.deepEqual(normal.canvas.size, { width: 1920, height: 1080 });
    }
});

test('the resolution is read from the options of the theme', async () => {
    const plugin = await resolutionPlugin();
    const options = {};

    plugin.loadOptions(null, options, undefined);
    assert.deepEqual(options, {});
    plugin.loadOptions(null, options, { resolution: 0.5 });
    assert.deepEqual(options, { resolution: 0.5 });
    assert.equal(plugin.needsPlugin(), false);
});
