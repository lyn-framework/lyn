/*
 * Lyn runtime module: blocks. Markup the browser builds (a {$cond ? <p>...</p> : null}, a list from foreach or
 * array_map): __pe.h / __pe.frag, and filling each block between its <!--pe:b:N--> markers. A page brings it
 * with its components when one of them has such markup (see Lyn\Runtime\BrowserRuntime).
 */
__lyn.extend('blocks', ({ global, lyn, php, report, runHandler, applyAttr, isPlainObject, mount, unmount }) => {
  const VOID_TAGS = new Set([
    'area', 'base', 'br', 'col', 'embed', 'hr', 'img', 'input',
    'link', 'meta', 'param', 'source', 'track', 'wbr'
  ]);

  const EVENT_ALIASES = { doubleclick: 'dblclick' };

  // The island whose block is rendering: elements built now call their handlers with its state
  let activeContext = null;

  function toNodes(value, fragment) {
    const target = fragment || document.createDocumentFragment();
    if (value === null || value === undefined || typeof value === 'boolean') {
      return target;
    }
    if (Array.isArray(value)) {
      for (const item of value) {
        toNodes(item, target);
      }
      return target;
    }
    if (typeof Node !== 'undefined' && value instanceof Node) {
      target.appendChild(value);
      return target;
    }
    if (isPlainObject(value)) {
      for (const item of Object.values(value)) {
        toNodes(item, target);
      }
      return target;
    }
    target.appendChild(document.createTextNode(php.strval(value)));
    return target;
  }

  function eventName(key) {
    const name = key.slice(2).toLowerCase();
    return EVENT_ALIASES[name] || name;
  }

  // Handlers live in el.__lynOn, called by one listener per event, so patching an element can swap them
  function dispatch(e) {
    const el = e.currentTarget;
    const fn = el && el.__lynOn && el.__lynOn[e.type];
    return fn ? fn(e) : undefined;
  }

  const h = function (tag, attrs, ...children) {
    const el = document.createElement(tag);
    const ctx = activeContext;
    let selectValue;

    if (attrs) {
      for (const [key, val] of Object.entries(attrs)) {
        if (key === 'onMount' && typeof val === 'function') {
          // Run once the element is in the page (see mountTree)
          el.__lynMount = (target) => (ctx
            ? runHandler(val, [ctx.state, ctx.props, target], ctx.component, 'onMount')
            : runHandler(val, [{}, {}, target], null, 'onMount'));
        } else if (key.length > 2 && key.startsWith('on') && key[2] === key[2].toUpperCase() && typeof val === 'function') {
          const evName = eventName(key);
          if (!el.__lynOn) el.__lynOn = {};
          el.__lynOn[evName] = (e) => (ctx
            ? runHandler(val, [ctx.state, ctx.props, e], ctx.component, evName + ' handler')
            : runHandler(val, [{}, {}, e], null, evName + ' handler'));
          el.addEventListener(evName, dispatch);
        } else if (key === 'value' && tag.toLowerCase() === 'select') {
          selectValue = val; // once its options are there
        } else {
          applyAttr(el, key, val);
          if (key === 'value' && 'value' in el) el.__lyn_value = el.value;
          if (key === 'checked' && 'checked' in el) el.__lyn_checked = el.checked;
        }
      }
    }

    if (!VOID_TAGS.has(tag.toLowerCase())) {
      el.appendChild(toNodes(children));
    }
    if (selectValue !== undefined) {
      applyAttr(el, 'value', selectValue);
      el.__lyn_value = el.value;
    }
    el.__lynAttrs = new Set(Array.from(el.attributes, (a) => a.name));
    return el;
  };

  const frag = function (...children) {
    return toNodes(children);
  };

  function sameKind(a, b) {
    if (a.nodeType !== b.nodeType) return false;
    if (a.nodeType !== 1) return true;
    return a.tagName === b.tagName && (a.getAttribute('type') || '') === (b.getAttribute('type') || '');
  }

  /** Makes the old element look like the new one, keeping the old one (and focus, caret, scroll) in place. */
  function patch(old, next) {
    if (old.nodeType !== 1) {
      if (old.nodeValue !== next.nodeValue) old.nodeValue = next.nodeValue;
      return;
    }
    // Only attributes the markup set are removed: ones added by onMount code or other scripts stay. An element
    // from the server's HTML has only markup attributes.
    const managed = old.__lynAttrs;
    for (const { name } of Array.from(old.attributes)) {
      if (next.hasAttribute(name)) continue;
      const prop = next['__lyn_' + name];
      if (prop === undefined) {
        if (!managed || managed.has(name)) old.removeAttribute(name);
      } else if (name === 'value') {
        // value and checked are set as properties (below), but the server's HTML has them as attributes too:
        // keep those in step, or a reused input keeps another branch's default (and its step base)
        if (old.getAttribute('value') !== prop) old.setAttribute('value', prop);
      } else if (name === 'checked' && !prop) {
        old.removeAttribute('checked');
      }
    }
    for (const { name, value } of Array.from(next.attributes)) {
      if (old.getAttribute(name) !== value) old.setAttribute(name, value);
    }
    old.__lynAttrs = next.__lynAttrs;
    const on = next.__lynOn;
    if (on) {
      for (const ev of Object.keys(on)) {
        if (!old.__lynOn || !(ev in old.__lynOn)) old.addEventListener(ev, dispatch);
      }
    }
    if (on || old.__lynOn) old.__lynOn = on || {};
    if (next.__lynMount) old.__lynMount = next.__lynMount;
    if (next.__lynHtml !== undefined) {
      // html={...}: its content is the HTML string, replaced only when the string changes
      if (old.__lynHtml !== next.__lynHtml) {
        old.innerHTML = next.__lynHtml;
        old.__lynHtml = next.__lynHtml;
      }
    } else {
      if (old.__lynHtml !== undefined) old.__lynHtml = undefined;
      morph(old, null, null, next);
    }
    // Properties the markup sets: only when they changed, so typing isn't disturbed
    if (next.__lyn_value !== undefined && old.value !== next.__lyn_value) old.value = next.__lyn_value;
    if (next.__lyn_checked !== undefined && old.checked !== next.__lyn_checked) old.checked = next.__lyn_checked;
  }

  /** Runs onMount for node and the elements inside it that have one and haven't run it yet. */
  function mountTree(node) {
    if (node.nodeType !== 1) return;
    for (const child of Array.from(node.childNodes)) mountTree(child);
    if (node.__lynMount) mount(node, node.__lynMount);
  }

  /** Updates the nodes of parent between after and end (exclusive) to match the children of source. */
  function morph(parent, after, end, source) {
    let cur = after ? after.nextSibling : parent.firstChild;
    let n = source.firstChild;
    const added = [];
    while (n) {
      const nextN = n.nextSibling;
      if (cur && cur !== end && sameKind(cur, n)) {
        patch(cur, n);
        added.push(cur); // kept from the server's HTML, it runs its onMount on the first render
        cur = cur.nextSibling;
      } else if (cur && cur !== end) {
        parent.replaceChild(n, cur);
        unmount(cur);
        added.push(n);
        cur = n.nextSibling;
      } else {
        parent.insertBefore(n, end);
        added.push(n);
      }
      n = nextN;
    }
    while (cur && cur !== end) {
      const next = cur.nextSibling;
      parent.removeChild(cur);
      unmount(cur);
      cur = next;
    }
    if (end !== null) {
      // A whole block (not an element's children, patched below it): run what hasn't been mounted yet
      for (const node of added) mountTree(node);
    }
  }

  /**
   * Renders an island's blocks again. The new content is patched into the old, node by node, so elements that
   * stay (an input being typed in, a list row) are kept and only what changed is touched.
   */
  function update(defs, slots, state, props, compName) {
    const prevCtx = activeContext;
    activeContext = { state, props, component: compName };
    try {
      for (const [slotId, fn] of Object.entries(defs)) {
        const slot = slots.get(slotId);
        if (!slot || !slot.end.parentNode) continue;
        let fragNodes;
        try {
          fragNodes = toNodes(fn(state, props));
        } catch (err) {
          report(err, compName, 'rendering block ' + slotId);
          continue; // keep the previous content
        }
        morph(slot.end.parentNode, slot.start, slot.end, fragNodes);
      }
    } finally {
      activeContext = prevCtx;
    }
  }

  lyn.h = h;
  lyn.frag = frag;
  global.__pe.h = h;
  global.__pe.frag = frag;
  return { update };
});
