/*
 * Lyn runtime module: blocks. Markup the browser builds (a {$cond ? <p>...</p> : null}, a list from foreach or
 * array_map): __pe.h / __pe.frag, and filling each block between its <!--pe:b:N--> markers. A page brings it
 * with its components when one of them has such markup (see Lyn\Runtime\BrowserRuntime).
 */
__lyn.extend('blocks', ({ global, lyn, php, report, runHandler, applyAttr, isPlainObject }) => {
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

  const h = function (tag, attrs, ...children) {
    const el = document.createElement(tag);
    const ctx = activeContext;

    if (attrs) {
      for (const [key, val] of Object.entries(attrs)) {
        if (key.length > 2 && key.startsWith('on') && key[2] === key[2].toUpperCase() && typeof val === 'function') {
          const evName = eventName(key);
          el.addEventListener(evName, (e) => {
            if (ctx) {
              return runHandler(val, [ctx.state, ctx.props, e], ctx.component, evName + ' handler');
            }
            return runHandler(val, [{}, {}, e], null, evName + ' handler');
          });
        } else {
          applyAttr(el, key, val);
        }
      }
    }

    if (!VOID_TAGS.has(tag.toLowerCase())) {
      el.appendChild(toNodes(children));
    }
    return el;
  };

  const frag = function (...children) {
    return toNodes(children);
  };

  /** Renders an island's blocks again: each block's content is replaced by what its function returns now. */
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
        let curr = slot.start.nextSibling;
        while (curr && curr !== slot.end) {
          const next = curr.nextSibling;
          curr.parentNode.removeChild(curr);
          curr = next;
        }
        slot.end.parentNode.insertBefore(fragNodes, slot.end);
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
