import assert from 'node:assert/strict';
import { test } from 'node:test';
import { loadComponent } from './load.js';

const halal = { value: 'halal', label: 'Halal' };
const gluten = { value: 'gluten', label: 'Gluten' };

const input = (props = {}) => loadComponent('AdminDishesInput', {
    dishes: ['Poulet', 'Saumon'],
    dishesTags: [['halal'], []],
    dishesAllergens: [[], ['gluten', 'inconnu']],
    autocompleteDishes: [],
    autocompleteDishesTags: [halal],
    autocompleteDishesAllergens: [gluten],
    ...props,
});

test('the tags and the allergens are shown with their label, then saved by value', async () => {
    const component = await input();

    assert.deepEqual(component.inputDishesTags, [[halal], []]);
    assert.deepEqual(component.inputDishesAllergens, [[], [gluten]], 'an unknown allergen is dropped');
    assert.deepEqual(component.reduce(component.inputDishesAllergens), [[], ['gluten']]);
});

test('the tags and the allergens follow their dish', async () => {
    const component = await input();

    component.addDish(1);
    assert.deepEqual(component.inputDishes, ['Poulet', '', 'Saumon']);
    assert.deepEqual(component.inputDishesTags, [[halal], [], []]);
    assert.deepEqual(component.inputDishesAllergens, [[], [], [gluten]]);

    component.removeDish(0);
    assert.deepEqual(component.inputDishes, ['', 'Saumon']);
    assert.deepEqual(component.inputDishesTags, [[], []]);
    assert.deepEqual(component.inputDishesAllergens, [[], [gluten]]);
});

test('an empty category starts with one empty dish', async () => {
    const component = await input({ dishes: [], dishesTags: [], dishesAllergens: [] });
    assert.deepEqual(component.inputDishes, ['']);

    component.addDish(1);
    assert.deepEqual([component.inputDishesTags, component.inputDishesAllergens], [[[], []], [[], []]]);
});
