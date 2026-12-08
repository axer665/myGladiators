/** Tiny queries over the fake DOM. */

export function findAll(root, predicate) {
  const found = [];
  const visit = (node) => {
    if (predicate(node)) {
      found.push(node);
    }
    for (const child of node.childNodes ?? []) {
      visit(child);
    }
  };
  visit(root);
  return found;
}

export function byTag(root, tag) {
  return findAll(root, (node) => node.tagName === tag.toUpperCase());
}

export function byText(root, tag, text) {
  return byTag(root, tag).filter((node) => node.textContent.includes(text));
}
