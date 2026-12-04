/*
 * Lyn runtime module: context. $cart = context('cart', []) is one value per page, shared by every island that
 * names it. It lives as long as the document, so it survives navigating in place. A page brings it with its
 * components when one of them uses context() (see Lyn\Runtime\BrowserRuntime).
 */
__lyn.extend('context', ({ lyn, reactive }) => {
  const contexts = {
    values: Object.create(null),
    proxies: Object.create(null), // name => { raw, proxy }
    listeners: Object.create(null) // name => list of { el, schedule }
  };

  function contextNotify(name) {
    const list = contexts.listeners[name] || [];
    contexts.listeners[name] = list.filter((l) => l.el.isConnected !== false);
    for (const l of contexts.listeners[name]) l.schedule();
  }

  function contextGet(name) {
    const raw = contexts.values[name];
    if (raw === null || typeof raw !== 'object') return raw;
    const cached = contexts.proxies[name];
    if (cached && cached.raw === raw) return cached.proxy;
    const proxy = reactive(raw, () => contextNotify(name), (map) => contextSet(name, map));
    contexts.proxies[name] = { raw, proxy };
    return proxy;
  }

  function contextSet(name, value) {
    const cached = contexts.proxies[name];
    const raw = cached && cached.proxy === value ? cached.raw : value;
    if (contexts.values[name] === raw) return;
    contexts.values[name] = raw;
    contextNotify(name);
  }

  /** Binds an island's context variables to the page's values (the first island to arrive sets them). */
  function bindContexts(target, names, el, schedule) {
    for (const varName of Object.keys(names || {})) {
      const name = names[varName];
      if (!(name in contexts.values)) {
        contexts.values[name] = target[varName];
      } else if (JSON.stringify(contexts.values[name]) !== JSON.stringify(target[varName])) {
        schedule(); // the server rendered its value; show the page's (changed since it loaded)
      }
      delete target[varName];
      Object.defineProperty(target, varName, {
        enumerable: true,
        configurable: true,
        get: () => contextGet(name),
        set: (value) => contextSet(name, value)
      });
      (contexts.listeners[name] = contexts.listeners[name] || []).push({ el, schedule });
    }
  }

  // The page's context values (read-only view, for debugging)
  lyn.context = contextGet;
  return { bind: bindContexts };
});
