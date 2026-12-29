// node tests/website/rotation_note.cjs: the page of the map packages tells the answer of the game host by itself (assets/panel.js):
// it reloads while nothing is filled in, else only the note changes and the choices stay; it goes on asking for the ten
// minutes a change may wait for the game. A choice that needs a confirmation makes its box required. No browser.
'use strict';
const assert = require('assert');
const fs = require('fs');
const path = require('path');
const code = fs.readFileSync(path.join(__dirname, '../../website/assets/panel.js'), 'utf8').replace(/\r\n/g, '\n');
const cut = (from, to) => {
  const a = code.indexOf(from);
  const b = code.indexOf(to, a);
  assert(a >= 0 && b > a, 'the part of the script: ' + from);
  return code.slice(a, b);
};

// ---------------- the answer of the game host ----------------
const asking = cut("const jobLink=", 'if (installedNames)');
async function page(answers, edit = null) {
  const seen = { asked: 0, waited: 0, reloads: 0, note: null };
  const timers = [];
  let input = null;
  const link = { href: '/x', parentElement: { replaceChildren: text => { seen.note = text; } } };
  const env = {
    document: { querySelector: () => link, addEventListener: (type, call) => { if (type === 'input') input = call; } },
    window: { fetch: true },
    fetch: async () => {
      const answer = answers[Math.min(seen.asked++, answers.length - 1)];
      if (answer === 'offline') throw new Error('offline');
      return answer === 'busy' ? { ok: false } : { ok: true, json: async () => answer };
    },
    location: { reload: () => { seen.reloads++; } },
    setTimeout: (call, ms) => { timers.push([call, ms]); },
  };
  new Function(...Object.keys(env), asking)(...Object.values(env));
  while (timers.length) {
    const [call, ms] = timers.shift();
    seen.waited += ms;
    if (edit === seen.asked) input();
    await call();
  }
  return seen;
}
const waiting = { status: 'waiting', text: 'Waiting for the game host' };
(async () => {
  let r = await page([waiting, { status: 'taken' }, { status: 'ok', text: 'Done' }]);
  assert.deepStrictEqual([r.asked, r.reloads, r.note], [3, 1, null], 'nothing filled in: the page reloads with the answer');
  r = await page([waiting, waiting, { status: 'error', text: 'Refused: x' }], 1);
  assert.deepStrictEqual([r.asked, r.reloads, r.note], [3, 0, 'Refused: x'], 'choices made for the next package stay, the note tells the answer');
  r = await page([{ status: 'gone', text: '' }]);
  assert.deepStrictEqual([r.asked, r.reloads], [1, 1], 'a request taken back ends the asking');
  r = await page(['busy', 'offline', { status: 'ok' }]);
  assert.deepStrictEqual([r.asked, r.reloads], [3, 1], 'a failed question is asked again');
  r = await page([waiting]);
  assert(r.asked === 50 && r.reloads === 0 && r.waited > 600000, 'it asks longer than a change waits for the game, then stops');

  // ---------------- the confirmations of a package ----------------
  const boxes = cut("document.querySelectorAll('input[data-confirms]')", '\n});\n') + '\n});\n';
  const radio = (checked, ...marks) => ({ type: 'radio', checked, hasAttribute: name => marks.includes(name) });
  const form = { elements: [radio(false, 'data-missing', 'data-update'), radio(true)] };
  const confirm = { missing: { form, dataset: { confirms: 'data-missing' } }, update: { form, dataset: { confirms: 'data-update' } } };
  const changes = [];
  new Function('document', boxes)({ querySelectorAll: () => Object.values(confirm), addEventListener: (type, call) => changes.push(call) });
  assert.deepStrictEqual([confirm.missing.required, confirm.update.required], [false, false], 'a map left out needs no consent');
  form.elements[0] = radio(true, 'data-update');
  form.elements[1] = radio(false);
  changes.forEach(call => call({ target: { form } }));
  assert.deepStrictEqual([confirm.missing.required, confirm.update.required], [false, true], 'a chosen replacement needs its own consent only');
  console.log('Rotation note OK');
})().catch(error => { console.error(error); process.exit(1); });
