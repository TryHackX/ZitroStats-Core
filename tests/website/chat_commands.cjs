// node tests/website/chat_commands.cjs: 7.31.0. The commands of the game typed in the chat of the website, the part of the
// browser (assets/chat.js): what is a command, whose it is and who will see its answer, what the list over the field offers,
// the words behind the name of a command, which answer still has its pages, and when an answer fits in the chat. The rules are
// the ones of the website (lib/webcmd.php, tests/website/webcmd.php): both read the cases below as they are there.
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
  piece('function typedWords(text)'), line('const wordsOf = '), line('const metrics = '), piece('function nextSlots(slots, done, sets)'), piece('function offerWords(slots, typed, sets, look)'),
  'this.parse = parse; this.asOf = asOf; this.isPublic = isPublic; this.matches = matches; this.room = room; this.last = (list, item) => { items = list; return lastList(item); };',
  'this.typedWords = typedWords; this.nextSlots = nextSlots; this.offerWords = offerWords;'].join('\n'), context);
const plain = value => JSON.parse(JSON.stringify(value));

const rows = [{n: ['top', 'toplist'], u: '[page]', w: 'The best players', k: 'p'}, {n: ['topby'], u: '<by>', w: 'The best by one column', k: 'p'}, {n: ['stats'], u: '[player]', w: 'Statistics', k: 'p'},
  {n: ['bal'], u: '', w: 'The teams', k: 'p'}, {n: ['bal'], u: '', w: 'Even the teams out', k: 'a'}, {n: ['v'], u: '', w: 'The clock', k: 'g'}, {n: ['visits'], u: '', w: 'Your visits', k: 'q'},
  {n: ['kick'], u: '<player>', w: 'Throw a player out', k: 's'}, {n: ['players'], u: '', w: 'Who is here', k: 's'}, {n: ['removeplayer'], u: '<player>', w: 'Delete a player', k: 'x'}];
const ui = (admin, more = {}) => ({form: {dataset: admin ? {cmdAdmin: admin === true ? '1' : admin} : {}}, rows, chosen: null, ...more});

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
  assert.deepEqual([as(true, '/kick Frog'), as(true, '/bal'), as(true, '/visits'), as(true, '!bal')], ['admin', 'admin', 'admin', 'player'], 'an admin is one with "/", as in the game');
  assert.deepEqual([as('mod', '/kick Frog'), as('mod', '/top')], ['admin', 'player'], 'a moderator only for the commands of the rights');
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
  assert.deepEqual(names(true, '/bal'), ['bal:a'], 'of two with one name the one that would run');
  assert.deepEqual(names(true, '/bal', {chosen: 'player'}), ['bal:p']);
  assert.deepEqual(names(true, '/to'), ['top:p', 'topby:p'], 'an admin may run those of the players too');
  assert.deepEqual(names('mod', '/bal'), ['bal:a', 'bal:p'], 'a moderator sees every command the website offers them');
  assert.deepEqual(names(true, '!kick'), [], '"!" is a player\'s for an admin too');
  assert.deepEqual(names(true, '/player'), ['players:s', 'removeplayer:x', 'kick:s', 'top:p'], 'its words last');
  assert.deepEqual(names(true, '/').slice(0, 5), ['-popular', 'players:s', 'kick:s', '-others', 'bal:a'], 'an admin\'s first');
});

// the arguments as lib/webcmd_offer.php gives them
const sets = {'zs.players': ['points', 'kills', 'deaths', 'kd', 'headshots', 'teamkills'], 'zs.maps': ['name', 'kills'], 'zs.w': ['ak74', 'barrett'], 'af.range': ['7d', '30d', 'all'], 'af.sort': ['visits', 'last'],
  'site.which': [['n', 'nick'], ['h', 'computer']]};
const args = {topby: [{g: 0, r: 1, s: ['zs.players'], m: 5}, {g: 1, n: 1}], weapon: [{g: 0, f: 'map'}, {g: 1, s: ['zs.maps'], m: 2}, {g: 2, n: 1}, {g: 3, f: 'player'}],
  checkp: [{g: 0, r: 1, s: ['site.which']}, {g: 1, r: 1, f: 'player'}, {g: 2, s: ['af.sort']}], visits: [{g: 0, f: 'player'}, {g: 1, s: ['af.range']}], ban: [{g: 0, r: 1, f: 'online'}, {g: 1, r: 1, s: ['site.time']}, {g: 2, x: 1}],
  onoff: [{g: 0, w: ['on', 'off']}]};
const offered = (command, text, look = () => []) => plain(context.offerWords(args[command], context.typedWords(text), sets, look));
const wordsOf = (command, text, look) => offered(command, text, look).words.map(w => w.v + (w.on ? '*' : ''));

test('the words behind the name of a command', () => {
  assert.equal(context.typedWords('!topby'), null, 'the name is not finished');
  assert.deepEqual(plain(context.typedWords('!topby kills de')), {done: ['kills'], now: 'de', at: 13});
  assert.deepEqual(plain(context.typedWords('!topby ')), {done: [], now: '', at: 7});
  assert.deepEqual(plain(context.typedWords('/checkp n "Zitro G')), {done: ['n'], now: '"Zitro G', at: 10}, 'a name in quotes is one word, also while it is typed');
  assert.deepEqual(plain(context.typedWords('/checkp n "Zitro G" ')), {done: ['n', '"Zitro G"'], now: '', at: 20});
});

test('what Tab puts in: the words of the argument one after the other', () => {
  assert.deepEqual(wordsOf('topby', '!topby '), ['points', 'kills', 'deaths', 'kd', 'headshots', 'teamkills'], 'nothing typed: all of them');
  assert.deepEqual(wordsOf('topby', '!topby k'), ['kills', 'kd'], 'those that begin with it');
  assert.deepEqual(wordsOf('topby', '!topby kill'), ['kills', 'teamkills'], 'then those that hold it');
  assert.deepEqual(wordsOf('topby', '!topby kills'), ['points', 'kills*', 'deaths', 'kd', 'headshots', 'teamkills'], 'a whole word: the next Tab is the word after it (deaths)');
  assert.deepEqual(wordsOf('topby', '!topby kills '), ['points', 'deaths', 'kd', 'headshots', 'teamkills'], 'another column, without the one that is there');
  assert.deepEqual(wordsOf('topby', '!topby kills;de'), ['kills;deaths'], 'joined by a semicolon');
  assert.deepEqual(wordsOf('topby', '!topby kills 2'), [], 'a page has no words');
  assert.deepEqual(wordsOf('topby', '!topby kills 2 '), [], 'and nothing follows it');
  assert.deepEqual(wordsOf('onoff', '/x o'), ['on', 'off']);
});

test('an optional argument may be left out, one that is needed may not', () => {
  const look = (what, q) => ({map: ['ctf_Run'], player: ['Major'], online: ['Frog']})[what].filter(name => name.toLowerCase().includes(q.toLowerCase())).map(name => ({v: name, w: name, d: 'here'}));
  assert.deepEqual(wordsOf('weapon', '!x ', look), ['ctf_Run', 'name', 'kills', 'Major'], 'a map, a column or a player');
  assert.deepEqual(wordsOf('weapon', '!x kills ', look), ['name', 'Major'], 'a column stands there: the map was left out');
  assert.deepEqual(wordsOf('checkp', '/checkp ', look), ['n', 'h'], 'first what to compare');
  assert.deepEqual(offered('checkp', '/checkp ', look).words[0], {v: 'n', w: 'n', d: 'nick', on: false}, 'with the words for the letter');
  assert.deepEqual(wordsOf('checkp', '/checkp n ', look), ['Major'], 'then whose, and nothing after it yet');
  assert.deepEqual(wordsOf('checkp', '/checkp n #125 ', look), ['visits', 'last']);
  assert.deepEqual(wordsOf('visits', '/visits 7d', look), ['7d*', '30d', 'all']);
  assert.deepEqual(wordsOf('ban', '/ban Frog 1d why not', look), [], 'a reason is one\'s own words');
  assert.deepEqual(offered('checkp', '/checkp n Maj', () => null), {words: [], waits: true, now: 1}, 'the players are on their way');
  assert.equal(offered('topby', '!topby kills ').now, 0, 'the usage shows where one is');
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
