// node tests/website/guard_token.cjs: the window that confirms an operation of the panel (assets/panel.js guardConfirm) puts the
// answer of the captcha into the form under the name the website reads (lib/captcha.php CAPTCHA_PROVIDERS), whatever other
// fields the provider writes beside it: hCaptcha fills the one of reCAPTCHA too. The code runs on a small page of its own.
const assert = require('node:assert/strict');
const { readFileSync } = require('node:fs');
const { join } = require('node:path');
const test = require('node:test');
const vm = require('node:vm');

const source = name => readFileSync(join(__dirname, '../../website', name), 'utf8').replace(/\r\n/g, '\n');
const panel = source('assets/panel.js');
const functions = panel.slice(panel.indexOf('var guardTemplate = null'), panel.indexOf("document.addEventListener('DOMContentLoaded'"));
// the class and the field of each provider
const providers = Object.fromEntries([...source('lib/captcha.php').matchAll(/^    '(\w+)'=>\['[^']+','([\w-]+)','([\w-]+)'/gm)].map(m => [m[1], [m[2], m[3]]]));

class Element {
  constructor(tag = 'div', attributes = {}) {
    Object.assign(this, { tag, attributes: { ...attributes }, children: [], dataset: {}, value: '', listeners: {}, className: attributes.class || '' });
    this.classList = { contains: c => this.className.split(' ').includes(c) };
  }
  get firstChild() { return this.children[0] || null; }
  get name() { return this.attributes.name; }
  set name(value) { this.attributes.name = value; }
  append(...list) { this.children.push(...list); }
  replaceChildren(...list) { this.children = list; }
  before() {}
  replaceWith() {}
  focus() {}
  setAttribute(name, value) { this.attributes[name] = value; }
  addEventListener(type, does) { this.listeners[type] = does; }
  removeEventListener(type) { delete this.listeners[type]; }
  showModal() {}
  close() { this.listeners.close(); }
  cloneNode() {
    const copy = new Element(this.tag, { ...this.attributes, class: this.className });
    Object.assign(copy.dataset, this.dataset);
    copy.children = this.children.map(c => c.cloneNode());
    return copy;
  }
  querySelectorAll(selector) {
    const [, name, how, value] = /^(?:input)?\[([\w-]+)(?:(\$?=)"([^"]*)")?\]$/.exec(selector) || [];
    const fits = e => name in e.attributes && (!how || (how === '=' ? e.attributes[name] === value : e.attributes[name].endsWith(value)));
    return name ? this.children.flatMap(c => [...(fits(c) ? [c] : []), ...c.querySelectorAll(selector)]) : [];
  }
  querySelector(selector) { return this.querySelectorAll(selector)[0] || null; }
}

// the answer of a provider that writes these fields, sent with the form: [its name, its value]
async function sent(provider, written) {
  const [kind, field] = providers[provider];
  const body = new Element('body'), form = new Element('form'), guard = new Element();
  guard.dataset.captcha = '1';
  const template = new Element('div', { class: 'captcha-box' });
  template.dataset.field = field;
  template.append(new Element('div', { class: kind, 'data-sitekey': 'key' }));
  const api = { render: widget => { for (const name of written) { const e = new Element('textarea', { name }); e.value = 'answer in ' + name; widget.append(e); } } };
  const window = { turnstile: api, hcaptcha: api, grecaptcha: api };
  const context = vm.createContext({ window, document: { body, createElement: tag => new Element(tag), createComment: () => new Element(), querySelectorAll: () => [] },
    captchaLook() {}, loadCaptcha() {}, outsideClose() {}, HTMLInputElement: Element, HTMLDialogElement: Element });
  vm.runInContext(functions, context);
  context.guardTemplate = template;
  const answered = context.guardConfirm(form, guard, {});
  context.guardBox.yes.listeners.click();
  if (!context.guardBox.error.hidden) return null;
  assert.equal(await answered, true);
  return [form.children[0].name, form.children[0].value];
}

test('the answer goes under the name of its provider', async () => {
  assert.deepEqual(Object.keys(providers), ['turnstile', 'hcaptcha', 'recaptcha']);
  const both = ['g-recaptcha-response', 'h-captcha-response'];
  assert.deepEqual(await sent('hcaptcha', both), ['h-captcha-response', 'answer in h-captcha-response']);
  assert.deepEqual(await sent('recaptcha', [...both].reverse()), ['g-recaptcha-response', 'answer in g-recaptcha-response']);
  assert.deepEqual(await sent('turnstile', ['cf-turnstile-response']), ['cf-turnstile-response', 'answer in cf-turnstile-response']);
});

test('without an answer of its own the window stays', async () => {
  assert.equal(await sent('hcaptcha', ['g-recaptcha-response']), null);
});
