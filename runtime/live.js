/*
 * Lyn runtime module: live. $items = live('orders', list_orders()) subscribes to `/_lyn/live` and updates the
 * reactive state whenever an event arrives on its channel. All live bindings on a page share a single multiplexed
 * cursor poll so PHP-FPM workers are never blocked. Bundled only on pages that use live() (BrowserRuntime).
 */
__lyn.extend('live', ({ lyn, report }) => {
  const subs = []; // { state, varName, channel, rpc, args, el, inflight }
  let cursor = 0;
  let timer = null;
  let intervalMs = 1500;
  let polling = false;
  let visBound = false;

  async function callRpc(fn, args) {
    if (typeof lyn.callServer === 'function') {
      return lyn.callServer(fn, args || []);
    }
    const res = await fetch('/_lyn/rpc', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json', 'X-Lyn-Rpc': '1' },
      body: JSON.stringify({ fn, args: args || [] }),
    });
    const data = await res.json();
    if (!res.ok || (data && data.error)) {
      throw new Error((data && data.error) || ('RPC failed (' + res.status + ')'));
    }
    return data && 'result' in data ? data.result : data;
  }

  function pruneDisconnected() {
    for (let i = subs.length - 1; i >= 0; i--) {
      if (subs[i].el && subs[i].el.isConnected === false) {
        subs.splice(i, 1);
      }
    }
    if (subs.length === 0 && timer !== null) {
      clearTimeout(timer);
      timer = null;
    }
  }

  async function applyChannel(channel, latestEvent) {
    const matching = subs.filter((s) => s.channel === channel && (!s.el || s.el.isConnected !== false));
    for (const sub of matching) {
      if (sub.rpc) {
        if (sub.inflight) continue;
        sub.inflight = true;
        try {
          const fresh = await callRpc(sub.rpc, sub.args);
          sub.state[sub.varName] = fresh;
        } catch (err) {
          report(err, null, 'live refresh ' + sub.rpc);
        } finally {
          sub.inflight = false;
        }
      } else if (latestEvent && latestEvent.payload !== null && latestEvent.payload !== undefined) {
        sub.state[sub.varName] = latestEvent.payload;
      }
    }
  }

  async function pollOnce() {
    pruneDisconnected();
    if (subs.length === 0 || polling) return;
    if (typeof document !== 'undefined' && document.hidden) return;
    polling = true;
    try {
      const channels = Array.from(new Set(subs.map((s) => s.channel)));
      const url = '/_lyn/live?channels=' + encodeURIComponent(channels.join(',')) + '&since=' + encodeURIComponent(String(cursor));
      const res = await fetch(url, { headers: { Accept: 'application/json' }, cache: 'no-store' });
      if (!res.ok) return;
      const data = await res.json();
      if (data && typeof data.cursor === 'number' && data.cursor > cursor) {
        cursor = data.cursor;
      }
      const events = (data && Array.isArray(data.events)) ? data.events : [];
      if (events.length > 0) {
        const latestByChannel = Object.create(null);
        for (const ev of events) {
          if (ev && ev.channel) latestByChannel[ev.channel] = ev;
        }
        for (const ch of Object.keys(latestByChannel)) {
          await applyChannel(ch, latestByChannel[ch]);
        }
      }
    } catch (_) {
      // transient network error; retry on next tick
    } finally {
      polling = false;
      scheduleNext();
    }
  }

  function scheduleNext() {
    if (timer !== null) clearTimeout(timer);
    if (subs.length === 0) {
      timer = null;
      return;
    }
    timer = setTimeout(pollOnce, intervalMs);
  }

  function bindLive(state, spec, el) {
    if (!spec || typeof spec !== 'object') return;
    for (const varName of Object.keys(spec)) {
      const cfg = spec[varName];
      if (!cfg || !cfg.channel) continue;
      if (typeof cfg.cursor === 'number' && cfg.cursor > cursor) {
        cursor = cfg.cursor;
      }
      subs.push({
        state,
        varName,
        channel: String(cfg.channel),
        rpc: cfg.rpc ? String(cfg.rpc) : null,
        args: Array.isArray(cfg.args) ? cfg.args : [],
        el,
        inflight: false,
      });
    }
    if (!visBound && typeof document !== 'undefined' && typeof document.addEventListener === 'function') {
      visBound = true;
      document.addEventListener('visibilitychange', () => {
        if (!document.hidden && subs.length > 0) pollOnce();
      });
    }
    if (subs.length > 0 && timer === null && !polling) {
      scheduleNext();
    }
  }

  lyn.live = {
    refresh: pollOnce,
    setIntervalMs(ms) {
      intervalMs = Math.max(200, Number(ms) || 1500);
    },
  };

  return { bind: bindLive };
});
