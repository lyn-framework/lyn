/*
 * Lyn runtime module: blocks. Markup the browser builds (a {$cond ? <p>...</p> : null}, a list from foreach or
 * array_map). __pe.h / __pe.frag describe it (VNode); each render is compared with the last one and only what
 * changed touches the DOM. The first render adopts the server's HTML between the block's <!--pe:b:N-->
 * markers. A page brings this module with its components when one of them has such markup (see
 * Lyn\Runtime\BrowserRuntime).
 */
__lyn.extend('blocks', ({ global, lyn, php, report, runHandler, applyAttr, isPlainObject, mount, unmount }) => {
  const VOID_TAGS = new Set([
    'area', 'base', 'br', 'col', 'embed', 'hr', 'img', 'input',
    'link', 'meta', 'param', 'source', 'track', 'wbr'
  ]);

  const EVENT_ALIASES = { doubleclick: 'dblclick' };

  // The island whose block is rendering: elements described now call their handlers with its state
  let activeContext = null;

  /** An element (tag), a text (tag null, text) or an existing DOM node (tag '#node', el). */
  function VNode(tag, attrs, children, key, text, ctx) {
    this.tag = tag;
    this.attrs = attrs;
    this.children = children;
    this.key = key;
    this.text = text;
    this.ctx = ctx;
    this.el = null;
    this.tpl = null; // tag '#tpl': its Template, values, the elements and holes its parts point at, and the holes' markup
    this.vals = null;
    this.nodes = null;
    this.holes = null;
  }

  /** Flattens what markup produced (lists, PHP arrays, scalars) into VNodes. */
  function add(out, value) {
    if (value === null || value === undefined || typeof value === 'boolean') return;
    if (value instanceof VNode) {
      out.push(value);
    } else if (Array.isArray(value)) {
      for (let i = 0; i < value.length; i++) add(out, value[i]);
    } else if (typeof Node !== 'undefined' && value instanceof Node) {
      const v = new VNode('#node', null, null, undefined, null, null);
      v.el = value;
      out.push(v);
    } else if (isPlainObject(value)) {
      for (const k of Object.keys(value)) add(out, value[k]);
    } else {
      out.push(new VNode(null, null, null, undefined, php.strval(value), null));
    }
  }

  const h = function (tag, attrs) {
    const children = [];
    for (let i = 2; i < arguments.length; i++) add(children, arguments[i]);
    const key = attrs && attrs.key !== undefined && attrs.key !== null ? attrs.key : undefined;
    return new VNode(tag, attrs, children, key, null, activeContext);
  };

  const frag = function () {
    const out = [];
    for (let i = 0; i < arguments.length; i++) add(out, arguments[i]);
    return out;
  };

  // ---------------------------------------------------------------------------------------------
  // Templates: markup of a fixed shape, built once and cloned; a re-render compares only its values

  const templates = new Map();

  function Template(src) {
    const d = JSON.parse(src);
    this.root = build(d.tree);
    this.parts = d.parts; // [path, kind (0 attribute, 1 handler, 2 hole), name]
    this.holes = d.parts.some((p) => p[1] === 2);
  }

  function build(node) {
    if (typeof node === 'string') return document.createTextNode(node);
    if (node === 0) return document.createTextNode(''); // a hole
    const el = document.createElement(node[0]);
    const attrs = node[1];
    for (const name in attrs) applyAttr(el, name, attrs[name]);
    for (let i = 2; i < node.length; i++) el.appendChild(build(node[i]));
    return el;
  }

  const t = function (src, key, vals) {
    let tpl = templates.get(src);
    if (tpl === undefined) templates.set(src, (tpl = new Template(src)));
    const v = new VNode('#tpl', null, null, key !== undefined && key !== null ? key : undefined, null, activeContext);
    v.tpl = tpl;
    v.vals = vals;
    return v;
  };

  function locate(root, path) {
    let node = root;
    for (let i = 0; i < path.length; i++) {
      node = node.firstChild;
      for (let j = path[i]; j > 0; j--) node = node.nextSibling;
    }
    return node;
  }

  /** What a hole shows as text, or null when it holds markup (elements, lists). */
  function holeText(val) {
    if (val === null || val === undefined || typeof val === 'boolean') return '';
    if (typeof val === 'string') return val;
    if (typeof val === 'object' || typeof val === 'function') return null;
    return php.strval(val);
  }

  function createTpl(v, mounts) {
    const tpl = v.tpl;
    const el = (v.el = tpl.root.cloneNode(true));
    const parts = tpl.parts;
    const vals = v.vals;
    const nodes = (v.nodes = new Array(parts.length));
    const holes = (v.holes = tpl.holes ? new Array(parts.length) : null);
    for (let i = 0; i < parts.length; i++) {
      const part = parts[i];
      const node = (nodes[i] = locate(el, part[0]));
      const val = vals[i];
      if (part[1] === 0) {
        // A new element has none of these attributes yet
        if (val === null || val === undefined || val === false || (val === '' && part[2] === 'class')) continue;
        applyAttr(node, part[2], val);
      } else if (part[1] === 1) {
        if (typeof val === 'function') setHandler(node, part[2], val, v.ctx);
      } else {
        const text = holeText(val);
        if (text !== null) {
          node.nodeValue = text;
          holes[i] = null;
        } else {
          const list = [];
          add(list, val);
          insertAll(node.parentNode, list, node, mounts);
          holes[i] = list;
        }
      }
    }
    return el;
  }

  function patchTpl(old, v, mounts) {
    v.el = old.el;
    const parts = v.tpl.parts;
    const nodes = (v.nodes = old.nodes);
    const holes = (v.holes = old.holes);
    const a = old.vals;
    const b = v.vals;
    for (let i = 0; i < parts.length; i++) {
      const val = b[i];
      const prev = a[i];
      const part = parts[i];
      if (part[1] === 0) {
        if (val !== prev || (val !== null && typeof val === 'object')) applyAttr(nodes[i], part[2], val);
      } else if (part[1] === 1) {
        if (typeof val === 'function') setHandler(nodes[i], part[2], val, v.ctx);
        else if (typeof prev === 'function') dropHandler(nodes[i], part[2]);
      } else if (val !== prev || (val !== null && typeof val === 'object')) {
        const node = nodes[i];
        const text = holeText(val);
        const list = holes[i];
        if (text !== null) {
          if (list) {
            for (let j = 0; j < list.length; j++) remove(node.parentNode, list[j]);
            holes[i] = null;
          }
          if (node.nodeValue !== text) node.nodeValue = text;
        } else {
          const next = [];
          add(next, val);
          if (list) {
            patchChildren(node.parentNode, list, next, node, node, mounts);
          } else {
            node.nodeValue = '';
            insertAll(node.parentNode, next, node, mounts);
          }
          holes[i] = next;
        }
      }
    }
  }

  // ---------------------------------------------------------------------------------------------
  // Handlers live in el.__lynOn, called by one listener per event, so patching an element swaps them

  function isEvent(name, val) {
    return typeof val === 'function' && name.length > 2 && name[0] === 'o' && name[1] === 'n' && name[2] >= 'A' && name[2] <= 'Z';
  }

  const eventNames = new Map(); // onClick => click
  function eventName(name) {
    let ev = eventNames.get(name);
    if (ev === undefined) {
      ev = name.slice(2).toLowerCase();
      ev = EVENT_ALIASES[ev] || ev;
      eventNames.set(name, ev);
    }
    return ev;
  }

  function call(el, fn, arg, where) {
    const ctx = el.__lynCtx;
    return ctx
      ? runHandler(fn, [ctx.state, ctx.props, arg], ctx.component, where)
      : runHandler(fn, [{}, {}, arg], null, where);
  }

  function dispatch(e) {
    const el = e.currentTarget;
    const fn = el && el.__lynOn && el.__lynOn[e.type];
    return fn ? call(el, fn, e, e.type + ' handler') : undefined;
  }

  function setHandler(el, name, fn, ctx) {
    el.__lynCtx = ctx;
    if (name === 'onMount') {
      el.__lynMount = fn; // run once the element is in the page
      return;
    }
    const ev = eventName(name);
    const on = el.__lynOn || (el.__lynOn = {});
    if (!(ev in on)) el.addEventListener(ev, dispatch);
    on[ev] = fn;
  }

  function dropHandler(el, name) {
    if (name === 'onMount') return;
    if (el.__lynOn) el.__lynOn[eventName(name)] = null;
  }

  function runMounts(mounts) {
    for (let i = 0; i < mounts.length; i++) {
      const el = mounts[i];
      mount(el, (target) => call(el, el.__lynMount, target, 'onMount'));
    }
  }

  // ---------------------------------------------------------------------------------------------
  // Building, adopting and patching elements

  function isSelect(v) {
    return v.tag === 'select' || v.tag === 'SELECT';
  }

  function create(v, mounts) {
    if (v.tag === null) return (v.el = document.createTextNode(v.text));
    if (v.tag === '#tpl') return createTpl(v, mounts);
    if (v.tag === '#node') return v.el;
    const el = (v.el = document.createElement(v.tag));
    const attrs = v.attrs;
    let selectValue;
    if (attrs) {
      for (const name in attrs) {
        const val = attrs[name];
        if (name === 'key') continue;
        if (isEvent(name, val)) setHandler(el, name, val, v.ctx);
        else if (name === 'value' && isSelect(v)) selectValue = val; // once its options are there
        else applyAttr(el, name, val);
      }
    }
    const children = v.children;
    if (children.length > 0 && !VOID_TAGS.has(v.tag.toLowerCase())) {
      for (let i = 0; i < children.length; i++) el.appendChild(create(children[i], mounts));
    }
    if (selectValue !== undefined) applyAttr(el, 'value', selectValue);
    if (el.__lynMount) mounts.push(el);
    return el;
  }

  function canAdopt(node, v) {
    if (v.tag === null) return node.nodeType === 3;
    if (v.tag === '#node' || node.nodeType !== 1) return false;
    if (node.tagName.toUpperCase() !== v.tag.toUpperCase()) return false;
    const type = v.attrs && v.attrs.type !== undefined && v.attrs.type !== null ? php.strval(v.attrs.type) : '';
    return (node.getAttribute('type') || '') === type;
  }

  /** Where the focused element is inside node (child element positions), or null if it isn't in there. */
  function focusPath(node) {
    const active = node.nodeType === 1 && typeof document !== 'undefined' ? document.activeElement : null;
    if (!active || active === document.body || !node.contains(active)) return null;
    const path = [];
    for (let el = active; el !== node; el = el.parentElement) {
      let i = 0;
      for (let sib = el.previousElementSibling; sib; sib = sib.previousElementSibling) i++;
      path.unshift(i);
    }
    return path;
  }

  /** Focuses the element at path in node, the one that took the place of the focused one. */
  function refocus(node, path) {
    let el = node;
    for (let i = 0; i < path.length && el; i++) el = el.children[path[i]];
    if (el && typeof el.focus === 'function') el.focus();
  }

  /** The first render: makes a server-rendered node match v, keeping it (and its focus, caret, scroll). */
  function adopt(node, v, mounts) {
    v.el = node;
    if (v.tag === null) {
      if (node.nodeValue !== v.text) node.nodeValue = v.text;
      return;
    }
    const attrs = v.attrs || {};
    for (const { name } of Array.from(node.attributes)) {
      if (!(name in attrs)) node.removeAttribute(name);
    }
    let selectValue;
    for (const name in attrs) {
      const val = attrs[name];
      if (name === 'key') continue;
      if (isEvent(name, val)) {
        setHandler(node, name, val, v.ctx);
      } else if (name === 'value' && isSelect(v)) {
        selectValue = val;
      } else if (name === 'html') {
        node.__lynHtml = val === null || val === undefined || val === false ? '' : php.strval(val); // the server put it in
      } else {
        // The server writes value and checked as attributes: keep those in step on later patches too
        if ((name === 'value' || name === 'checked') && node.hasAttribute(name)) node['__lynAttr_' + name] = true;
        applyAttr(node, name, val);
      }
    }
    if (attrs.html === undefined && !VOID_TAGS.has(v.tag.toLowerCase())) {
      adoptChildren(node, null, null, v.children, mounts);
    }
    if (selectValue !== undefined) applyAttr(node, 'value', selectValue);
    if (node.__lynMount) mounts.push(node);
  }

  /** Matches the nodes of parent between after and end (exclusive) with vnodes, by position. */
  function adoptChildren(parent, after, end, vnodes, mounts) {
    let cur = after ? after.nextSibling : parent.firstChild;
    for (let i = 0; i < vnodes.length; i++) {
      const v = vnodes[i];
      if (cur && cur !== end && canAdopt(cur, v)) {
        adopt(cur, v, mounts);
        cur = cur.nextSibling;
      } else if (cur && cur !== end) {
        const next = cur.nextSibling;
        const focus = focusPath(cur);
        const el = create(v, mounts);
        parent.replaceChild(el, cur);
        unmount(cur);
        if (focus) refocus(el, focus);
        cur = next;
      } else {
        parent.insertBefore(create(v, mounts), end);
      }
    }
    while (cur && cur !== end) {
      const next = cur.nextSibling;
      parent.removeChild(cur);
      unmount(cur);
      cur = next;
    }
  }

  function same(a, b) {
    if (a.tag !== b.tag || a.key !== b.key) return false;
    if (a.tag === null) return true;
    if (a.tag === '#node') return a.el === b.el;
    if (a.tag === '#tpl') return a.tpl === b.tpl;
    const ta = a.attrs && a.attrs.type !== undefined ? a.attrs.type : undefined;
    const tb = b.attrs && b.attrs.type !== undefined ? b.attrs.type : undefined;
    return ta === tb;
  }

  /** Makes old's element look like v describes, touching only what changed since old. */
  function patch(old, v, mounts) {
    const el = (v.el = old.el);
    if (v.tag === null) {
      if (old.text !== v.text) el.nodeValue = v.text;
      return;
    }
    if (v.tag === '#node') return;
    if (v.tag === '#tpl') {
      patchTpl(old, v, mounts);
      return;
    }
    const a = old.attrs;
    const b = v.attrs;
    let selectValue;
    let props = false;
    if (b) {
      for (const name in b) {
        const val = b[name];
        if (name === 'key') continue;
        if (isEvent(name, val)) {
          setHandler(el, name, val, v.ctx);
        } else if (name === 'value' || name === 'checked') {
          props = true; // after the children, and compared with the DOM, so typing isn't disturbed
          if (name === 'value' && isSelect(v)) selectValue = val;
        } else if (val !== null && typeof val === 'object') {
          applyAttr(el, name, val); // a style or class map: a new object each render
        } else if (!a || a[name] !== val) {
          applyAttr(el, name, val);
        }
      }
    }
    if (a) {
      for (const name in a) {
        if (name === 'key' || (b && name in b)) continue;
        if (isEvent(name, a[name])) dropHandler(el, name);
        else applyAttr(el, name, null);
      }
    }
    // With html={...} the string is the content; without it (again), the children are
    if (!(b && b.html !== undefined)) patchChildren(el, old.children, v.children, null, null, mounts);
    if (props) {
      if (selectValue !== undefined) {
        applyAttr(el, 'value', selectValue);
      } else if ('value' in b) {
        applyAttr(el, 'value', b.value);
        if (el.__lynAttr_value) {
          const next = b.value === null || b.value === undefined || b.value === false ? '' : php.strval(b.value);
          if (el.getAttribute('value') !== next) el.setAttribute('value', next);
        }
      }
      if ('checked' in b) {
        applyAttr(el, 'checked', b.checked);
        if (el.__lynAttr_checked && !php.bool(b.checked)) el.removeAttribute('checked');
      }
    }
  }

  function remove(parent, v) {
    parent.removeChild(v.el);
    unmount(v.el);
  }

  /**
   * Updates the children of parent from oldCh to newCh. A block's list sits between two markers (start and
   * before); an element's children fill it (start and before null).
   */
  function patchChildren(parent, oldCh, newCh, start, before, mounts) {
    if (newCh.length === 0) {
      clear(parent, oldCh, start, before);
      return;
    }
    if (oldCh.length === 0) {
      insertAll(parent, newCh, before, mounts);
      return;
    }
    if (hasKeys(oldCh) || hasKeys(newCh)) {
      if (patchKeyed(parent, oldCh, newCh, start, before, mounts)) return;
    }
    // By position
    const common = Math.min(oldCh.length, newCh.length);
    for (let i = 0; i < common; i++) {
      const o = oldCh[i];
      const n = newCh[i];
      if (same(o, n)) {
        patch(o, n, mounts);
      } else {
        parent.replaceChild(create(n, mounts), o.el);
        unmount(o.el);
      }
    }
    for (let i = common; i < newCh.length; i++) parent.insertBefore(create(newCh[i], mounts), before);
    for (let i = common; i < oldCh.length; i++) remove(parent, oldCh[i]);
  }

  /** Removes all of oldCh: one DOM operation when the list fills its parent. */
  function clear(parent, oldCh, start, before) {
    if (oldCh.length === 0) return;
    const fills = start ? (parent.firstChild === start && parent.lastChild === before) : true;
    if (fills && oldCh.length > 8) {
      for (let i = 0; i < oldCh.length; i++) unmount(oldCh[i].el);
      parent.textContent = '';
      if (start) {
        parent.appendChild(start);
        parent.appendChild(before);
      }
      return;
    }
    for (let i = 0; i < oldCh.length; i++) remove(parent, oldCh[i]);
  }

  /** Builds newCh off the page and puts it before before (null: at the end). */
  function insertAll(parent, newCh, before, mounts) {
    if (newCh.length > 1 && typeof document.createDocumentFragment === 'function') {
      const f = document.createDocumentFragment();
      for (let i = 0; i < newCh.length; i++) f.appendChild(create(newCh[i], mounts));
      parent.insertBefore(f, before);
    } else {
      for (let i = 0; i < newCh.length; i++) parent.insertBefore(create(newCh[i], mounts), before);
    }
  }

  function hasKeys(list) {
    for (let i = 0; i < list.length; i++) {
      if (list[i].key !== undefined) return true;
    }
    return false;
  }

  /** key={...} lists: rows keep their elements and move with their data. False if keys repeat. */
  function patchKeyed(parent, oldCh, newCh, start, before, mounts) {
    // Children without a key are matched by their position among the others
    const keyOf = (v, i) => (v.key !== undefined ? v.key : '\u0000' + i);
    let os = 0;
    let ns = 0;
    let oe = oldCh.length - 1;
    let ne = newCh.length - 1;
    while (os <= oe && ns <= ne && keyOf(oldCh[os], os) === keyOf(newCh[ns], ns) && same(oldCh[os], newCh[ns])) {
      patch(oldCh[os++], newCh[ns++], mounts);
    }
    while (os <= oe && ns <= ne && keyOf(oldCh[oe], oe) === keyOf(newCh[ne], ne) && same(oldCh[oe], newCh[ne])) {
      patch(oldCh[oe--], newCh[ne--], mounts);
    }
    const refAfter = (j) => (j + 1 < newCh.length ? newCh[j + 1].el : before);
    if (os > oe) {
      const ref = refAfter(ne);
      for (let i = ns; i <= ne; i++) parent.insertBefore(create(newCh[i], mounts), ref);
      return true;
    }
    if (ns > ne) {
      for (let i = os; i <= oe; i++) remove(parent, oldCh[i]);
      return true;
    }

    const keyToNew = new Map();
    for (let i = ns; i <= ne; i++) {
      const k = keyOf(newCh[i], i);
      if (keyToNew.has(k)) return false;
      keyToNew.set(k, i);
    }
    if (os === 0 && oe === oldCh.length - 1) {
      let kept = false;
      for (let i = os; i <= oe && !kept; i++) kept = keyToNew.has(keyOf(oldCh[i], i));
      if (!kept) {
        // Every row is new: drop the old ones at once and build the new ones off the page
        clear(parent, oldCh, start, before);
        insertAll(parent, newCh, before, mounts);
        return true;
      }
    }
    const count = ne - ns + 1;
    const newToOld = new Int32Array(count).fill(-1);
    let moved = false;
    let last = 0;
    for (let i = os; i <= oe; i++) {
      const o = oldCh[i];
      const j = keyToNew.get(keyOf(o, i));
      if (j === undefined || newToOld[j - ns] !== -1 || !same(o, newCh[j])) {
        remove(parent, o);
        continue;
      }
      newToOld[j - ns] = i;
      if (j < last) moved = true;
      else last = j;
      patch(o, newCh[j], mounts);
    }
    const stay = moved ? increasing(newToOld) : null;
    let s = stay ? stay.length - 1 : -1;
    for (let i = count - 1; i >= 0; i--) {
      const j = i + ns;
      const v = newCh[j];
      if (newToOld[i] === -1) {
        parent.insertBefore(create(v, mounts), refAfter(j));
      } else if (moved) {
        if (s >= 0 && stay[s] === i) s--;
        else parent.insertBefore(v.el, refAfter(j));
      }
    }
    return true;
  }

  /** Positions of a longest increasing run of a (entries of -1 skipped): the rows that don't have to move. */
  function increasing(a) {
    const prev = new Int32Array(a.length);
    const tails = [];
    for (let i = 0; i < a.length; i++) {
      const x = a[i];
      if (x === -1) continue;
      let lo = 0;
      let hi = tails.length;
      while (lo < hi) {
        const mid = (lo + hi) >> 1;
        if (a[tails[mid]] < x) lo = mid + 1;
        else hi = mid;
      }
      prev[i] = lo > 0 ? tails[lo - 1] : -1;
      tails[lo] = i;
    }
    const out = new Array(tails.length);
    let k = tails.length ? tails[tails.length - 1] : -1;
    for (let i = tails.length - 1; i >= 0; i--) {
      out[i] = k;
      k = prev[k];
    }
    return out;
  }

  /**
   * Renders an island's blocks again. state is what handlers get (it records changes); view, the same values
   * read without that bookkeeping, is what the markup reads.
   */
  function update(defs, slots, state, props, compName, view) {
    const prevCtx = activeContext;
    activeContext = { state, props, component: compName };
    try {
      for (const slotId in defs) {
        const slot = slots.get(slotId);
        if (!slot || !slot.end.parentNode) continue;
        const vnodes = [];
        try {
          add(vnodes, defs[slotId](view || state, props));
        } catch (err) {
          report(err, compName, 'rendering block ' + slotId);
          continue; // keep the previous content
        }
        const parent = slot.end.parentNode;
        const mounts = [];
        if (slot.vnodes === undefined) {
          adoptChildren(parent, slot.start, slot.end, vnodes, mounts);
        } else {
          patchChildren(parent, slot.vnodes, vnodes, slot.start, slot.end, mounts);
        }
        slot.vnodes = vnodes;
        runMounts(mounts);
      }
    } finally {
      activeContext = prevCtx;
    }
  }

  lyn.h = h;
  lyn.frag = frag;
  lyn.t = t;
  global.__pe.h = h;
  global.__pe.frag = frag;
  global.__pe.t = t;
  return { update };
});
