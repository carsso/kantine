import path from 'node:path';
import { after } from 'node:test';
import vue from '@vitejs/plugin-vue';
import { createServer } from 'vite';
import particleIcons from '../../resources/js/particles/vite-icons.js';

const root = path.resolve(import.meta.dirname, '../..');

// Not the project configuration: it would write the hot file and share the cache of "npm run dev"
const server = await createServer({
    root,
    configFile: false,
    envFile: false,
    cacheDir: 'node_modules/.vite-tests',
    logLevel: 'error',
    appType: 'custom',
    plugins: [vue(), particleIcons()],
    server: { middlewareMode: true, hmr: false, ws: false, watch: null },
    optimizeDeps: { noDiscovery: true },
});
after(() => server.close());

/**
 * Loads a file of resources/js, with its .vue and virtual imports.
 */
export const load = (file) => server.ssrLoadModule(`/resources/js/${file}`);

/**
 * The component as plain functions: its data, computed properties and methods, without a DOM.
 */
export async function loadComponent(name, props = {}, options = {}) {
    const { default: component } = await load(`components/${name}.vue`);
    const instance = { ...props };
    for (const [key, method] of Object.entries(component.methods ?? {})) {
        instance[key] = method.bind(instance);
    }
    for (const [key, getter] of Object.entries(component.computed ?? {})) {
        Object.defineProperty(instance, key, { get: () => getter.call(instance) });
    }
    Object.assign(instance, component.data?.call(instance), options);

    return instance;
}
