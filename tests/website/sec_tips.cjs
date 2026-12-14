// node tests/website/sec_tips.cjs: 7.9.0. A time of a run on the website (5:00.322, 1:02:03.456, a difference
// +0:01.234 or −0:01.234) gets its seconds in a tooltip (300.322 s): assets/app.js secTipParts finds the times in a
// text. What only looks like one (a longer number, a clock with seconds, more than three decimals, 61 seconds) is left
// alone, and a sentence that ends after the time still has it.
const assert = require('node:assert/strict');
const { readFileSync } = require('node:fs');
const { join } = require('node:path');
const test = require('node:test');

// the function of app.js, taken whole (its braces counted)
const app = readFileSync(join(__dirname, '../../website/assets/app.js'), 'utf8');
const head = 'function secTipParts(text) {';
const start = app.indexOf(head);
assert.ok(start > 0, 'secTipParts is in app.js');
let depth = 0, end = start;
for (let i = start; i < app.length; i++) {
  if (app[i] === '{') depth++;
  else if (app[i] === '}' && --depth === 0) { end = i + 1; break; }
}
const secTipParts = new Function(app.slice(start, end) + '\nreturn secTipParts;')();
const tips = text => secTipParts(text).map(p => [text.slice(p[0], p[1]), p[2]]);

test('the forms of fmt_ms, fmt_ticks and fmt_gap', () => {
  assert.deepEqual(tips('5:00.322'), [['5:00.322', '300.322 s']]);
  assert.deepEqual(tips('0:00.000'), [['0:00.000', '0.000 s']]);
  assert.deepEqual(tips('0:12.345'), [['0:12.345', '12.345 s']]);
  assert.deepEqual(tips('59:59.999'), [['59:59.999', '3599.999 s']]);
  assert.deepEqual(tips('1:02:03.456'), [['1:02:03.456', '3723.456 s']]);
  // fmt_gap counts minutes past an hour without hours
  assert.deepEqual(tips('+75:00.000'), [['+75:00.000', '+4500.000 s']]);
  assert.deepEqual(tips('+0:01.234'), [['+0:01.234', '+1.234 s']]);
  assert.deepEqual(tips('−0:01.234'), [['−0:01.234', '−1.234 s']]);
});

test('times inside other words', () => {
  assert.deepEqual(tips('Twój czas 5:00.322 pobił 5:01.000.'), [['5:00.322', '300.322 s'], ['5:01.000', '301.000 s']]);
  assert.deepEqual(tips('5:00.000 – 5:10.000'), [['5:00.000', '300.000 s'], ['5:10.000', '310.000 s']]);
  assert.deepEqual(tips('≥ 5:00.000'), [['5:00.000', '300.000 s']]);
  assert.deepEqual(tips('WR 1:23.456 (+0:00.100)'), [['1:23.456', '83.456 s'], ['+0:00.100', '+0.100 s']]);
  assert.deepEqual(tips('(-1:00.000)'), [['-1:00.000', '-60.000 s']]);
  assert.deepEqual(tips('#12 Ala 1:00.500'), [['1:00.500', '60.500 s']]);
  // a hyphen inside a word is no minus
  assert.deepEqual(tips('a-1:00.000'), [['1:00.000', '60.000 s']]);
});

test('what only looks like a time', () => {
  for (const text of ['5:00.3221', '12:61.000', '1:60:00.000', '1:02:60.000', '2026-12-14 18:04', 'v7.8.1', '10.5:00.000',
    '3,1:00.000', '12:34', '1:2.345', '18:04:46', '']) {
    assert.deepEqual(tips(text), [], text);
  }
});
