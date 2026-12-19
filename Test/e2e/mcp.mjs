// The Larder tools against its page and the shopping task. Started by mcp.sh.
import assert from 'node:assert/strict';
import {call, checkTools, denied, seed, web} from './mcp-client.mjs';

const project_id = seed.project;
const read = (as, action, args) => call(as, 'larder_read', action, {project_id, ...args});
const write = (as, action, args) => call(as, 'larder_write', action, {project_id, ...args});
const soup = {title: 'Onion & potato soup', ingredients: '2 onion\n1.5 kg potato', steps: 'Chop\nSimmer'};
await checkTools('larder', 'save_recipe', {project_id, revision: 0, ...soup});

const start = await read('reader', 'week');
assert.deepEqual([start.revision, start.slots, start.items, start.task_id, start.can_write], [0, [], [], null, true]);
const saved = await write('member', 'save_recipe', {revision: start.revision, ...soup});
const recipe = saved.item.id;
assert.deepEqual(saved, {item: {id: recipe, ...soup}, revision: 1});
assert.match((await write('member', 'save_recipe', {revision: 0, ...soup})).error, /Someone updated Larder/);
const planned = await write('member', 'plan_meal', {revision: 1, date: start.week, meal: 'dinner', recipe});
assert.deepEqual(planned.item, {date: start.week, meal: 'dinner', recipe, title: soup.title});
const built = await write('member', 'build_shopping_list', {revision: planned.revision});
assert.deepEqual([built.item.lines, built.item.needs_rebuild], [2, false]);
const {items} = await read('viewer', 'week');
assert.deepEqual(items.map(({title, status}) => [title, status]), [['2 onion', 'todo'], ['1.5 kg potato', 'todo']]);
const checked = await write('member', 'check_item', {item_id: items[0].id, done: true});
assert.equal(checked.item.status, 'done');
console.log('PASS save a recipe, refuse a stale one, plan dinner, build the list, check an item');

const open = await web('member');
const page = panel => open({controller: 'LarderController', action: 'index', plugin: 'Larder', project_id, week: start.week, panel});
assert.ok((await page('plan')).includes(soup.title));
assert.match(await page('shop'), /2 onion.*1\.5 kg potato/);
const task = await open({controller: 'TaskViewController', action: 'show', project_id, task_id: built.item.task_id});
assert.ok(task.includes('Groceries · ' + start.week) && /2 onion.*1\.5 kg potato/.test(task));
assert.deepEqual((await read('reader', 'recipes', {query: 'ONION'})).items, [{id: recipe, title: soup.title, ingredient_lines: 2}]);
assert.deepEqual((await read('reader', 'get', {recipe})).item, saved.item);
console.log('PASS the week, the shopping page and the Kanboard task show the same');

const {revision} = built;
const writes = {save_recipe: {revision, ...soup}, plan_meal: {revision, date: start.week, meal: 'lunch', recipe},
    build_shopping_list: {revision}, check_item: {item_id: items[0].id, done: false}};
for (const as of ['viewer', 'stranger', 'boss']) {
    for (const [action, args] of Object.entries(writes)) assert.deepEqual(await write(as, action, args), denied, as + ' ' + action);
}
for (const as of ['stranger', 'boss']) {
    for (const [action, args] of Object.entries({week: {}, recipes: {}, get: {recipe}})) assert.deepEqual(await read(as, action, args), denied, as + ' ' + action);
}
assert.deepEqual(await read('member', 'week', {project_id: 99999}), denied);
assert.deepEqual(await read('member', 'get', {recipe: 'ffffffffffffffff'}), denied);
assert.ok((await write('member', 'plan_meal', {revision, date: '2026-02-31', meal: 'lunch', recipe})).error);
assert.ok((await write('member', 'plan_meal', {revision, date: start.week, meal: 'brunch', recipe})).error);
assert.equal((await read('member', 'week')).revision, revision);
console.log('PASS a viewer cannot write, a stranger and an app admin are denied, bad values change nothing');
