// node tests/website/webchat_lines.cjs: 7.8.0. The script of the page wraps a message of the website's chat into the
// lines of the game while the player writes (assets/app.js webchatClean, webchatWrap); the website checks the same
// lines when the message comes (lib/webchat.php, tests/website/webchat_lines.php). Both run the cases of
// webchat_wrap_cases.json, so what the page shows is what the server takes.
const assert = require('node:assert/strict');
const { readFileSync } = require('node:fs');
const { join } = require('node:path');
const test = require('node:test');
const vm = require('node:vm');

const app = readFileSync(join(__dirname, '../../website/assets/app.js'), 'utf8');
// a function of app.js, taken whole (its braces counted)
function part(head) {
  const start = app.indexOf(head);
  assert.ok(start >= 0, head + ' is in app.js');
  let depth = 0;
  for (let i = start; i < app.length; i++) {
    if (app[i] === '{') depth++;
    else if (app[i] === '}' && --depth === 0) return app.slice(start, i + 1);
  }
  throw new Error('unbalanced ' + head);
}
const context = {};
vm.runInNewContext(part('function webchatClean(') + '\n' + part('function webchatWrap(') +
  '\nthis.clean = webchatClean; this.wrap = webchatWrap;', context);
const cases = JSON.parse(readFileSync(join(__dirname, 'webchat_wrap_cases.json'), 'utf8'));

test('the lines of the game: the cases of the website', () => {
  for (const [text, room, lines] of cases.wrap) {
    assert.deepEqual(Array.from(context.wrap(text, room)), lines, 'wrapped in ' + room + ': ' + JSON.stringify(text));
  }
});

test('the cleaning of a message: the cases of the website', () => {
  for (const [typed, taken] of cases.clean) {
    assert.equal(context.clean(typed), taken, 'cleaned: ' + JSON.stringify(typed));
  }
});

test('the example of the request: a word is never cut at the end of a line', () => {
  const lines = Array.from(context.wrap('Ala ma kota w dużym lesie', 18));
  assert.deepEqual(lines, ['Ala ma kota w', 'dużym lesie']);
  for (const l of lines) assert.ok(Array.from(l).length <= 18);
});
