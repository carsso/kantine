import assert from 'node:assert/strict';
import { beforeEach, test } from 'node:test';
import { loadComponent } from './load.js';

const themes = {
    halloween: { name: 'Halloween', category: 'Fêtes', keywords: ['halloween', 'citrouille'] },
    crepes: { name: 'Crêpes', category: 'Fêtes', keywords: ['crepe', 'chandeleur'] },
    mothers_day: { name: 'Fête des mères', category: 'Fêtes', keywords: ['fete des meres'] },
    party: { name: 'Fête', category: 'Fêtes', keywords: ['fete'] },
    tea: { name: 'Thé', keywords: ['the'] },
};

let storage;

beforeEach(() => {
    storage = {};
    globalThis.document = { getElementById: (id) => (id === 'particle-themes' ? { textContent: JSON.stringify(themes) } : null) };
    globalThis.localStorage = { getItem: (key) => storage[key] ?? null, setItem: (key, value) => { storage[key] = value; } };
});

const picker = (props = {}) => loadComponent('StylePicker', { value: '', calendarStyle: '', name: 'style[2026-03-02]', previewUrl: 'https://kantine.test/lille/dashboard?preview=0', ...props });

test('the event name suggests the style with the longest keyword', async () => {
    const component = await picker();
    const suggestions = {
        'Soirée HALLOWEEN !': 'halloween',
        'Crêpes party': 'crepes',
        'Fête des Mères': 'mothers_day',
        'La fête du sport': 'party',
        'Pause thé': 'tea',
        'Théâtre': null,
        '': null,
    };

    for (const [eventName, style] of Object.entries(suggestions)) {
        component.eventName = eventName;
        assert.equal(component.suggestedStyle, style, eventName);
    }
});

test('the event name comes before the calendar', async () => {
    const component = await picker({ calendarStyle: 'crepes' });

    assert.equal(component.automaticStyle, 'crepes');
    component.eventName = 'Halloween';
    assert.equal(component.automaticStyle, 'halloween');
});

test('the search needs every word, in the name or the keywords', async () => {
    const component = await picker();
    const found = (search) => {
        component.search = search;

        return component.filteredCategories.flatMap((category) => category.themes.map((theme) => theme.key));
    };

    assert.deepEqual(found(''), Object.keys(themes));
    assert.deepEqual(component.filteredCategories.map((category) => category.name), ['Fêtes', 'Autres']);
    assert.deepEqual(found('CITROU'), ['halloween']);
    assert.deepEqual(found('fête mères'), ['mothers_day']);
    assert.deepEqual(found('halloween crêpe'), []);
});

test('the display preferences are kept in the browser', async () => {
    (await picker()).setPreference('zoom', 3);
    const component = await picker();
    assert.deepEqual([component.zoom, component.largePreviews], [3, false]);

    storage['style-picker-preferences'] = 'pas du JSON';
    assert.equal((await picker()).zoom, 1);
});

test('the preview asks the dashboard for the style', async () => {
    const component = await picker();

    assert.equal(component.dashboardUrl('crepes'), 'https://kantine.test/lille/dashboard?preview=1&style=crepes');
    assert.equal(component.previewId('crepes'), 'preview-style-2026-03-02--crepes');
    assert.deepEqual([component.themeName('crepes'), component.themeName('inconnu')], ['Crêpes', 'inconnu']);
});
