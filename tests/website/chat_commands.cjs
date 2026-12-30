// node tests/website/chat_commands.cjs: 7.30.0. The commands of the game typed in the chat of the website, the part of the
// browser (assets/chat.js): what is a command, whose it is and who will see its answer, what the list over the field offers,
// which answer still has its pages, and when an answer fits in the chat. The rules are the ones of the website
// (lib/webcmd.php, tests/website/webcmd.php): both read the cases below as they are there.
const assert = require('node:assert/strict');
const { readFileSync } = require('node:fs');
const { join } = require('node:path');
const test = require('node:test');
const vm = require('node:vm');

const chat = readFileSync(join(__dirname, '../../website/assets/chat.js'), 'utf8').replace(/\r\n/g, '\n');
// a piece of the script from its first words to the brace that closes it, or a line of it
function piece(head) {
  const start = chat.indexOf(head);
  assert.ok(start >= 0, 'chat.js has: ' + head);
  let depth = 0;
  for (let i = chat.indexOf(') {', start) + 2; i < chat.length; i++) {
    if (chat[i] === '{') depth++;
    else if (chat[i] === '}' && --depth === 0) return chat.slice(start, i + 1);
  }
  throw new Error('no end of: ' + head);
}
function line(head) {
  const start = chat.indexOf(head);
  assert.ok(start >= 0, 'chat.js has: ' + head);
  return chat.slice(start, chat.indexOf(';\n', start) + 1);
}
const context = {};
vm.runInNewContext(['let items = []; const W = {popular: "popular", others: "others"}; const letterWidth = () => .6;',
  piece('function parse(text)'), line('const ADMIN = '), line('const FIRST = '), 'const rowOf = (ui, name, admin) => {' + piece('const rowOf = (ui, name, admin) => {\n').split('=> {').slice(1).join('=> {') + ';',
  piece('function asOf(ui, c)'), piece('function isPublic(ui, c)'), piece('function matches(ui, c, as)'), piece('function lastList(item)'), line('const columns = '), line('const SMALL = '), piece('function room(item, width)'),
  'this.parse = parse; this.asOf = asOf; this.isPublic = isPublic; this.matches = matches; this.room = room; this.last = (list, item) => { items = list; return lastList(item); };'].join('\n'), context);
const plain = value => JSON.parse(JSON.stringify(value));

const rows = [{n: ['top', 'toplist'], u: '[page]', w: 'The best players', k: 'p'}, {n: ['topby'], u: '<by>', w: 'The best by one column', k: 'p'}, {n: ['stats'], u: '[player]', w: 'Statistics', k: 'p'},
  {n: ['bal'], u: '', w: 'The teams', k: 'p'}, {n: ['bal'], u: '', w: 'Even the teams out', k: 'a'}, {n: ['v'], u: '', w: 'The clock', k: 'g'}, {n: ['visits'], u: '', w: 'Your visits', k: 'q'},
  {n: ['kick'], u: '<player>', w: 'Throw a player out', k: 's'}, {n: ['players'], u: '', w: 'Who is here', k: 's'}, {n: ['removeplayer'], u: '<player>', w: 'Delete a player', k: 'x'}];
const ui = (admin, more = {}) => ({form: {dataset: admin ? {cmdAdmin: '1'} : {}}, rows, chosen: null, ...more});

test('a text is a command as the website reads it', () => {
  for (const [text, parts] of [['!top', ['!', 'top', '']], ['/Stats  Major ', ['/', 'stats', 'Major']], ['! top 2', ['!', 'top', '2']], ['//login x y', ['/', 'login', 'x y']], ['!mapa_2 a b', ['!', 'mapa_2', 'a b']],
    ['top', null], ['a !top', null], ['', null]]) {
    const c = context.parse(text);
    assert.deepEqual(c && [c.sign, c.name, c.rest], parts, text);
  }
  // the sign alone opens the list of the commands
  assert.deepEqual(plain(context.parse('!')), {sign: '!', name: '', rest: '', ended: false});
  assert.equal(context.parse('/top').ended, false);
  assert.equal(context.parse('/top ').ended, true, 'the usage of the command, once its name is finished');
});

test('whose command it is', () => {
  const as = (admin, text, more) => context.asOf(ui(admin, more), context.parse(text));
  assert.deepEqual(['/kick Frog', '/bal', '/top', '!kick'].map(text => as(false, text)), ['player', 'player', 'player', 'player'], 'a player is one always');
  assert.deepEqual([as(true, '/kick Frog'), as(true, '/bal'), as(true, '/top'), as(true, '/nothing')], ['admin', 'player', 'player', 'player'], 'a name only an admin\'s command has is an admin\'s');
  assert.deepEqual([as(true, '/bal', {chosen: 'admin'}), as(true, '/kick x', {chosen: 'player'}), as(true, '!bal', {chosen: 'admin'})], ['admin', 'player', 'player'], 'what was chosen counts, for "/" alone');
});

test('who will see the answer', () => {
  const all = (text, data = {}) => context.isPublic({form: {dataset: data}, rows}, context.parse(text));
  assert.deepEqual([all('!top'), all('/top'), all('!visits'), all('!top', {cmdPrivate: '1'})], [true, false, false, false], 'everybody: "!" alone, never one of AntiFake, nor of a panel account');
});

test('what the list over the field offers', () => {
  const names = (admin, text, more) => { const u = ui(admin, more), c = context.parse(text); return plain(context.matches(u, c, context.asOf(u, c))).map(r => typeof r === 'string' ? '-' + r : r.n[0] + ':' + r.k); };
  assert.deepEqual(names(false, '!'), ['-popular', 'top:p', 'stats:p', '-others', 'topby:p', 'bal:p', 'visits:q'], 'the most used first, nothing one cannot run');
  assert.deepEqual(names(false, '!to'), ['top:p', 'topby:p'], 'the beginning of a name');
  assert.deepEqual(names(false, '/topl'), ['top:p'], 'another name of it');
  assert.deepEqual(names(false, '!v'), ['v:g', 'visits:q'], 'the exact name first, also of one only the game runs');
  assert.deepEqual(names(false, '/kic'), [], 'a player is not shown what is an admin\'s');
  assert.deepEqual(names(true, '/bal'), ['bal:p', 'bal:a'], 'an admin sees both');
  assert.deepEqual(names(true, '/bal', {chosen: 'admin'}), ['bal:a']);
  assert.deepEqual(names(true, '!kick'), [], '"!" is a player\'s for an admin too');
  assert.deepEqual(names(true, '/player'), ['players:s', 'removeplayer:x', 'top:p', 'kick:s'], 'its words last');
  assert.deepEqual(names(true, '/', {chosen: 'admin'}).slice(0, 4), ['-popular', 'players:s', 'kick:s', '-others']);
});

test('the pages belong to the last list of the script, the player and the server', () => {
  const list = (seq, more = {}) => ({sid: 1, to: 'zs', admin: false, pages: 5, seq, ...more});
  const first = list(1), second = list(2), one = list(3, {pages: 0}), visits = list(4, {to: 'af'}), theirs = list(5, {admin: true}), other = list(6, {sid: 2});
  const all = [first, second, one, visits, theirs, other];
  assert.deepEqual(all.map(item => context.last(all, item)), [false, true, false, true, true, true]);
});

test('an answer goes into the chat when its columns stay readable', () => {
  const table = (width, n = 10) => ({lines: Array.from({length: n}, () => ['ffffff', 'x'.repeat(width)])});
  assert.deepEqual(plain(context.room({lines: [['ffffff', 'a few plain words']]}, 300)), {inside: true, wrap: true, font: 12.5}, 'a few lines wrap');
  assert.deepEqual([context.room(table(70), 640).inside, context.room(table(70), 320).inside], [true, false]);
  assert.equal(context.room(table(20), 900).font, 13, 'never larger than the text of the chat');
  assert.equal(context.room({lines: [['ffffff', 'x'.repeat(230)]]}, 900).inside, false, 'one line longer than the game has');
});
