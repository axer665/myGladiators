/**
 * Minimal virtual DOM for the game's DOM interface (menus, lists, cards, panels).
 * It is never used for the Canvas battle scene.
 *
 * Supported:
 *  - element and text nodes, nested children (arrays are flattened)
 *  - attributes, `class` (string | array | object), `style` (object), DOM properties
 *    (value, checked, selected, disabled), and `on<Event>` handlers
 *  - keyed children (when every child in a list has a `key`), else index-based diffing
 *  - listener cleanup when nodes are removed or replaced
 *
 * Text is always inserted as text nodes. `innerHTML` is rejected to prevent XSS.
 */

const TEXT = Symbol('text');
const PROPERTY_NAMES = new Set(['value', 'checked', 'selected', 'disabled']);
const LISTENERS = Symbol('listeners');

/**
 * @typedef {object} VNode
 * @property {string|symbol} type  tag name or TEXT
 * @property {Record<string, any>} props
 * @property {VNode[]} children
 * @property {string|number|undefined} key
 * @property {string} [text]
 * @property {Node|null} el
 */

/**
 * Creates a virtual element node.
 * @param {string} tag
 * @param {Record<string, any>|null} [props]
 * @param {...any} children strings, numbers, vnodes, arrays; null/undefined/boolean are skipped
 * @returns {VNode}
 */
export function h(tag, props, ...children) {
  const safeProps = props ?? {};
  return {
    type: tag,
    props: safeProps,
    children: normalizeChildren(children),
    key: safeProps.key,
    el: null,
  };
}

/** @returns {VNode} */
export function text(value) {
  return { type: TEXT, props: {}, children: [], key: undefined, text: String(value), el: null };
}

function normalizeChildren(children) {
  const result = [];
  for (const child of children.flat(Infinity)) {
    if (child === null || child === undefined || typeof child === 'boolean') {
      continue;
    }
    result.push(typeof child === 'object' ? child : text(child));
  }
  return result;
}

/**
 * Creates a real DOM node for a vnode (and its subtree).
 * @param {VNode} vnode
 * @returns {Node}
 */
export function createElement(vnode) {
  if (vnode.type === TEXT) {
    vnode.el = document.createTextNode(vnode.text);
    return vnode.el;
  }

  const el = document.createElement(vnode.type);
  updateProps(el, {}, vnode.props);
  for (const child of vnode.children) {
    el.appendChild(createElement(child));
  }
  vnode.el = el;
  return el;
}

/**
 * Renders a vnode into a container, patching against the previous render.
 * @param {Element} container
 * @param {VNode} vnode
 */
export function render(container, vnode) {
  const previous = container.__vnode;
  if (!previous) {
    container.textContent = '';
    container.appendChild(createElement(vnode));
  } else {
    patch(previous, vnode);
  }
  container.__vnode = vnode;
}

/**
 * Updates the DOM of oldVNode so it matches newVNode. Returns newVNode (with `el` set).
 * @param {VNode} oldVNode
 * @param {VNode} newVNode
 * @returns {VNode}
 */
export function patch(oldVNode, newVNode) {
  const el = oldVNode.el;

  if (oldVNode.type !== newVNode.type || oldVNode.key !== newVNode.key) {
    const replacement = createElement(newVNode);
    el.parentNode?.replaceChild(replacement, el);
    unmount(oldVNode);
    return newVNode;
  }

  newVNode.el = el;

  if (newVNode.type === TEXT) {
    if (oldVNode.text !== newVNode.text) {
      el.nodeValue = newVNode.text;
    }
    return newVNode;
  }

  updateProps(el, oldVNode.props, newVNode.props);
  patchChildren(el, oldVNode.children, newVNode.children);
  return newVNode;
}

/**
 * Removes the event listeners of a vnode subtree. Call after removing it from the DOM.
 * @param {VNode} vnode
 */
export function unmount(vnode) {
  const el = vnode.el;
  if (el && el[LISTENERS]) {
    for (const [type, entry] of Object.entries(el[LISTENERS])) {
      el.removeEventListener(type, entry.proxy);
    }
    el[LISTENERS] = undefined;
  }
  for (const child of vnode.children) {
    unmount(child);
  }
}

function patchChildren(parent, oldChildren, newChildren) {
  if (isKeyed(oldChildren) && isKeyed(newChildren)) {
    patchKeyedChildren(parent, oldChildren, newChildren);
    return;
  }

  const common = Math.min(oldChildren.length, newChildren.length);
  for (let i = 0; i < common; i++) {
    patch(oldChildren[i], newChildren[i]);
  }
  for (let i = common; i < newChildren.length; i++) {
    parent.appendChild(createElement(newChildren[i]));
  }
  for (let i = common; i < oldChildren.length; i++) {
    removeNode(parent, oldChildren[i]);
  }
}

function isKeyed(children) {
  return children.length > 0 && children.every((child) => child.key !== undefined && child.key !== null);
}

function patchKeyedChildren(parent, oldChildren, newChildren) {
  const oldByKey = new Map();
  for (const child of oldChildren) {
    if (oldByKey.has(child.key)) {
      throw new Error(`Duplicate key "${String(child.key)}" among siblings.`);
    }
    oldByKey.set(child.key, child);
  }

  const seenNewKeys = new Set();
  newChildren.forEach((newChild, index) => {
    if (seenNewKeys.has(newChild.key)) {
      throw new Error(`Duplicate key "${String(newChild.key)}" among siblings.`);
    }
    seenNewKeys.add(newChild.key);

    const oldChild = oldByKey.get(newChild.key);
    if (oldChild) {
      oldByKey.delete(newChild.key);
      patch(oldChild, newChild);
    } else {
      createElement(newChild);
    }

    const expected = parent.childNodes[index] ?? null;
    if (expected !== newChild.el) {
      parent.insertBefore(newChild.el, expected);
    }
  });

  for (const leftover of oldByKey.values()) {
    removeNode(parent, leftover);
  }
}

function removeNode(parent, vnode) {
  if (vnode.el && vnode.el.parentNode === parent) {
    parent.removeChild(vnode.el);
  }
  unmount(vnode);
}

function updateProps(el, oldProps, newProps) {
  for (const name of Object.keys(oldProps)) {
    if (!(name in newProps)) {
      removeProp(el, name, oldProps[name]);
    }
  }
  for (const [name, value] of Object.entries(newProps)) {
    if (oldProps[name] !== value || PROPERTY_NAMES.has(name)) {
      setProp(el, name, value, oldProps[name]);
    }
  }
}

function setProp(el, name, value, oldValue) {
  if (name === 'key') {
    return;
  }
  if (name === 'innerHTML' || name === 'outerHTML') {
    throw new Error(`The "${name}" prop is not allowed. Render children instead.`);
  }
  if (isEventProp(name)) {
    setListener(el, eventType(name), value);
    return;
  }
  if (name === 'class' || name === 'className') {
    el.className = classNames(value);
    return;
  }
  if (name === 'style') {
    setStyle(el, value ?? {}, oldValue ?? {});
    return;
  }
  if (PROPERTY_NAMES.has(name)) {
    if (el[name] !== value) {
      el[name] = name === 'value' ? (value ?? '') : Boolean(value);
    }
    return;
  }
  if (value === false || value === null || value === undefined) {
    el.removeAttribute(name);
  } else {
    el.setAttribute(name, value === true ? '' : String(value));
  }
}

function removeProp(el, name, oldValue) {
  if (name === 'key') {
    return;
  }
  if (isEventProp(name)) {
    setListener(el, eventType(name), null);
    return;
  }
  if (name === 'class' || name === 'className') {
    el.className = '';
    return;
  }
  if (name === 'style') {
    setStyle(el, {}, oldValue ?? {});
    return;
  }
  if (PROPERTY_NAMES.has(name)) {
    el[name] = name === 'value' ? '' : false;
    return;
  }
  el.removeAttribute(name);
}

function isEventProp(name) {
  return /^on[A-Z]/.test(name);
}

function eventType(name) {
  return name.slice(2).toLowerCase();
}

/**
 * One real listener per event type; the current handler is swapped in place
 * so re-renders never stack duplicate listeners.
 */
function setListener(el, type, handler) {
  const listeners = (el[LISTENERS] ??= {});
  const entry = listeners[type];

  if (typeof handler !== 'function') {
    if (entry) {
      el.removeEventListener(type, entry.proxy);
      delete listeners[type];
    }
    return;
  }

  if (entry) {
    entry.handler = handler;
    return;
  }

  const newEntry = { handler, proxy: (event) => newEntry.handler(event) };
  listeners[type] = newEntry;
  el.addEventListener(type, newEntry.proxy);
}

function setStyle(el, style, oldStyle) {
  for (const key of Object.keys(oldStyle)) {
    if (!(key in style)) {
      el.style[key] = '';
    }
  }
  for (const [key, value] of Object.entries(style)) {
    el.style[key] = value ?? '';
  }
}

/**
 * @param {string|Array<any>|Record<string, boolean>|null|undefined} value
 * @returns {string}
 */
export function classNames(value) {
  if (!value) {
    return '';
  }
  if (typeof value === 'string') {
    return value;
  }
  if (Array.isArray(value)) {
    return value.map(classNames).filter(Boolean).join(' ');
  }
  return Object.entries(value)
    .filter(([, enabled]) => enabled)
    .map(([name]) => name)
    .join(' ');
}
