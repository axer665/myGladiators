import { test, beforeEach } from 'node:test';
import assert from 'node:assert/strict';
import { installFakeDocument } from './helpers/fake-dom.js';
import { h, render, createElement, patch, classNames } from '../src/core/vdom/vdom.js';

let document;
let container;

beforeEach(() => {
  document = installFakeDocument();
  container = document.createElement('div');
});

test('creates elements with attributes, classes, and text children', () => {
  const el = createElement(h('a', { href: '/school', class: ['nav', { active: true, hidden: false }] }, 'School', 1));

  assert.equal(el.tagName, 'A');
  assert.equal(el.getAttribute('href'), '/school');
  assert.equal(el.className, 'nav active');
  assert.equal(el.textContent, 'School1');
});

test('skips null, undefined, and boolean children and flattens arrays', () => {
  const el = createElement(h('ul', null, null, false, [h('li', null, 'a'), [h('li', null, 'b')]], undefined, true));

  assert.equal(el.childNodes.length, 2);
  assert.equal(el.textContent, 'ab');
});

test('boolean attributes: true sets an empty attribute, false removes it', () => {
  render(container, h('a', { 'data-link': true, title: 'x' }));
  const el = container.firstChild;
  assert.equal(el.getAttribute('data-link'), '');

  render(container, h('a', { 'data-link': false }));
  assert.equal(el.hasAttribute('data-link'), false);
  assert.equal(el.hasAttribute('title'), false, 'attributes missing from the new props are removed');
});

test('text is inserted as text, never parsed as HTML', () => {
  const el = createElement(h('p', null, '<img src=x onerror=alert(1)>'));

  assert.equal(el.childNodes.length, 1);
  assert.equal(el.childNodes[0].nodeType, 3);
});

test('innerHTML prop is rejected', () => {
  assert.throws(() => createElement(h('div', { innerHTML: '<b>x</b>' })), /not allowed/);
});

test('patch reuses the same DOM element and updates only what changed', () => {
  render(container, h('p', { class: 'a' }, 'old'));
  const el = container.firstChild;
  const textNode = el.firstChild;

  render(container, h('p', { class: 'b' }, 'new'));

  assert.equal(container.firstChild, el);
  assert.equal(el.firstChild, textNode, 'text node is updated in place');
  assert.equal(el.className, 'b');
  assert.equal(el.textContent, 'new');
});

test('patch replaces the element when the tag changes', () => {
  render(container, h('p', null, 'x'));
  const before = container.firstChild;

  render(container, h('div', null, 'x'));

  assert.notEqual(container.firstChild, before);
  assert.equal(container.firstChild.tagName, 'DIV');
  assert.equal(container.childNodes.length, 1);
});

test('unkeyed children are added and removed at the end', () => {
  render(container, h('ul', null, h('li', null, 'a')));
  render(container, h('ul', null, h('li', null, 'a'), h('li', null, 'b'), h('li', null, 'c')));
  assert.equal(container.firstChild.textContent, 'abc');

  render(container, h('ul', null, h('li', null, 'a')));
  assert.equal(container.firstChild.textContent, 'a');
  assert.equal(container.firstChild.childNodes.length, 1);
});

test('keyed children keep their DOM nodes when reordered', () => {
  const list = (keys) => h('ul', null, keys.map((k) => h('li', { key: k }, k)));
  render(container, list(['a', 'b', 'c']));
  const ul = container.firstChild;
  const [a, b, c] = ul.childNodes;

  render(container, list(['c', 'a', 'd', 'b']));

  assert.deepEqual(ul.childNodes.map((n) => n.textContent), ['c', 'a', 'd', 'b']);
  assert.equal(ul.childNodes[0], c);
  assert.equal(ul.childNodes[1], a);
  assert.equal(ul.childNodes[3], b);

  render(container, list(['b']));
  assert.deepEqual(ul.childNodes.map((n) => n.textContent), ['b']);
  assert.equal(ul.childNodes[0], b);
});

test('duplicate keys are reported when patching a keyed list', () => {
  render(container, h('ul', null, h('li', { key: 1 }), h('li', { key: 2 })));

  assert.throws(
    () => render(container, h('ul', null, h('li', { key: 1 }), h('li', { key: 1 }))),
    /Duplicate key/,
  );
});

test('event handlers are attached once and swapped on re-render', () => {
  const calls = [];
  render(container, h('button', { onClick: () => calls.push('first') }));
  const button = container.firstChild;

  render(container, h('button', { onClick: () => calls.push('second') }));
  button.dispatch('click');

  assert.equal(button.listenerCount('click'), 1);
  assert.deepEqual(calls, ['second']);
});

test('removing an event prop removes the listener', () => {
  render(container, h('button', { onClick: () => {} }));
  const button = container.firstChild;

  render(container, h('button', null));

  assert.equal(button.listenerCount('click'), 0);
});

test('listeners are removed from nodes that are removed or replaced', () => {
  render(container, h('div', null,
    h('button', { onClick: () => {} }, h('span', { onMouseover: () => {} })),
    h('button', { onClick: () => {} }),
  ));
  const div = container.firstChild;
  const [first, second] = div.childNodes;
  const span = first.firstChild;

  render(container, h('div', null, h('p', null, 'replaced')));

  assert.equal(first.listenerCount('click'), 0, 'replaced node');
  assert.equal(span.listenerCount('mouseover'), 0, 'descendant of replaced node');
  assert.equal(second.listenerCount('click'), 0, 'removed node');
});

test('value, checked, and disabled are set as DOM properties', () => {
  render(container, h('input', { value: 'abc', checked: true, disabled: true }));
  const input = container.firstChild;
  assert.equal(input.value, 'abc');
  assert.equal(input.checked, true);
  assert.equal(input.disabled, true);
  assert.equal(input.hasAttribute('value'), false);

  input.value = 'typed by user';
  render(container, h('input', { value: 'abc' }));
  assert.equal(input.value, 'abc', 'property is re-synced even if the prop did not change');
  assert.equal(input.checked, false);
  assert.equal(input.disabled, false);
});

test('style objects are applied and stale keys cleared', () => {
  render(container, h('div', { style: { width: '10px', color: 'red' } }));
  const div = container.firstChild;

  render(container, h('div', { style: { width: '20px' } }));

  assert.equal(div.style.width, '20px');
  assert.equal(div.style.color, '');
});

test('patch returns the new vnode bound to the element', () => {
  const oldVNode = h('span', null, 'a');
  const el = createElement(oldVNode);
  container.appendChild(el);

  const newVNode = patch(oldVNode, h('span', null, 'b'));

  assert.equal(newVNode.el, el);
});

test('classNames handles strings, arrays, and objects', () => {
  assert.equal(classNames('a b'), 'a b');
  assert.equal(classNames(['a', null, { b: true, c: false }]), 'a b');
  assert.equal(classNames(undefined), '');
});
