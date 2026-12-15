// node tests/website/antifake_ui.cjs: 7.10.0 (TEST-07). The script of the AntiFake pages of the panel
// (website/assets/antifake.js): the countdown of the full view counts down from the seconds the page gives, shows them
// in the translated template and loads the page again (masked) at the end; the filter of a list of settings keeps the
// rows holding every word of the query, with the case and the Polish letters folded. A small stand-in of the DOM.
const assert = require('node:assert/strict');
const { readFileSync } = require('node:fs');
const { join } = require('node:path');
const test = require('node:test');

const src = readFileSync(join(__dirname, '../../website/assets/antifake.js'), 'utf8');
assert.ok(!/\binnerHTML\b|\beval\(/.test(src), 'antifake.js writes no HTML and evaluates nothing');

// the script run with the given stand-ins; returns its functions
function load(env = {}) {
  const fn = new Function('document', 'location', 'setInterval', 'clearInterval', 'Date',
    src + '\nreturn { afClock, afLeftText, afFilterMatch };');
  return fn(env.document, env.location, env.setInterval || (() => 0), env.clearInterval || (() => {}), env.Date || Date);
}

test('the clock and the template of the countdown', () => {
  const { afClock, afLeftText } = load();
  assert.equal(afClock(0), '0:00');
  assert.equal(afClock(59), '0:59');
  assert.equal(afClock(61), '1:01');
  assert.equal(afClock(30 * 60), '30:00');
  assert.equal(afClock(3600 + 62), '1:01:02');
  assert.equal(afClock(-5), '0:00');
  assert.equal(afClock('x'), '0:00');
  assert.equal(afClock(12.9), '0:12');
  assert.equal(afLeftText('%s left', 75), '1:15 left');
  assert.equal(afLeftText('zostało %s', 75), 'zostało 1:15');
  assert.equal(afLeftText('', 5), '0:05');
  assert.equal(afLeftText('no placeholder', 5), '0:05');
});

test('the filter of the settings', () => {
  const { afFilterMatch } = load();
  assert.equal(afFilterMatch('MaxShared Wspólne adresy', ''), true);
  assert.equal(afFilterMatch('MaxShared Wspólne adresy', '   '), true);
  assert.equal(afFilterMatch('MaxShared Wspólne adresy', 'maxshared'), true);
  assert.equal(afFilterMatch('MaxShared Wspólne adresy', 'wspolne'), true);
  assert.equal(afFilterMatch('MaxShared Wspólne adresy', 'WSPÓLNE adr'), true);
  assert.equal(afFilterMatch('Ostatnia łączność', 'lacznosc'), true);
  assert.equal(afFilterMatch('MaxShared Wspólne adresy', 'adresy komputery'), false);
  assert.equal(afFilterMatch('', 'x'), false);
  assert.equal(afFilterMatch(null, ''), true);
});

test('the countdown runs on the page and loads it again at the end', () => {
  let now = 1_000_000;
  let tick = null;
  let cleared = false;
  let reloads = 0;
  const out = { textContent: '' };
  const bar = {
    getAttribute: n => ({ 'data-af-secs': '3', 'data-af-left': '%s left' })[n] ?? null,
    querySelector: s => (s === '.af-countdown' ? out : null),
  };
  const document = {
    querySelector: s => (s === '.af-reveal-bar[data-af-secs]' ? bar : null),
    querySelectorAll: () => [],
  };
  load({ document, location: { reload: () => reloads++ }, setInterval: f => { tick = f; return 7; }, clearInterval: () => { cleared = true; },
    Date: { now: () => now } });
  assert.equal(out.textContent, '(0:03 left)', 'shown at once');
  now += 1000; tick();
  assert.equal(out.textContent, '(0:02 left)');
  now += 1500; tick();
  assert.equal(reloads, 0, 'not before the end');
  now += 1000; tick();
  assert.equal(out.textContent, '(0:00 left)');
  assert.equal(reloads, 1, 'the page loads again, masked');
  assert.equal(cleared, true, 'and the timer stops');
});

test('a page without the bar and a bar with broken seconds', () => {
  let reloads = 0;
  const document = { querySelector: () => null, querySelectorAll: () => [] };
  load({ document, location: { reload: () => reloads++ } });
  assert.equal(reloads, 0);
  const out = { textContent: '' };
  const bar = { getAttribute: n => (n === 'data-af-secs' ? 'abc' : null), querySelector: () => out };
  load({ document: { querySelector: () => bar, querySelectorAll: () => [] }, location: { reload: () => reloads++ } });
  assert.equal(out.textContent, '(0:00)', 'no template: the clock alone');
  assert.equal(reloads, 1, 'nothing left: masked at once');
});

test('the filter hides the rows that do not match, as the query is typed', () => {
  const rows = [
    { getAttribute: () => 'MaxShared', textContent: 'Wspólne adresy 20', hidden: false },
    { getAttribute: () => 'MaxLinks', textContent: 'Powiązania 25', hidden: false },
    { getAttribute: () => 'PlayerLastVisitors', textContent: 'Ostatnio odwiedzający all', hidden: false },
  ];
  const list = { querySelectorAll: s => (s === '[data-af-row]' ? rows : []) };
  let onInput = null;
  const input = { value: '', getAttribute: () => '#af-settings', addEventListener: (type, f) => { if (type === 'input') onInput = f; } };
  const document = {
    querySelector: s => (s === '#af-settings' ? list : null),
    querySelectorAll: s => (s === 'input[data-af-filter]' ? [input] : []),
  };
  load({ document, location: { reload: () => {} } });
  assert.deepEqual(rows.map(r => r.hidden), [false, false, false], 'all shown before a query');
  input.value = 'max';
  onInput();
  assert.deepEqual(rows.map(r => r.hidden), [false, false, true]);
  input.value = 'powiazania';
  onInput();
  assert.deepEqual(rows.map(r => r.hidden), [true, false, true]);
  input.value = '';
  onInput();
  assert.deepEqual(rows.map(r => r.hidden), [false, false, false]);
});
