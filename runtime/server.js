/*
 * Lyn runtime module: server. __lyn.callServer(), which compiled handlers use to call server functions. A page
 * brings it with its components when one of them calls one (see Lyn\Runtime\BrowserRuntime).
 */
__lyn.extend('server', ({ lyn, rpcUrl }) => {
  function serverError(message, status, fn, cause, data) {
    const err = new Error(message);
    err.name = 'LynServerError';
    err.status = status;
    err.fn = fn;
    err.data = data === undefined ? null : data;
    if (cause) err.cause = cause;
    return err;
  }

  // CSRF tokens in the conventions frameworks use: <meta name="csrf-token"> (Laravel, Rails), or an
  // XSRF-TOKEN cookie echoed back as X-XSRF-TOKEN (Laravel, Angular, axios)
  function csrfHeaders() {
    if (typeof document === 'undefined') return {};
    if (typeof document.querySelector === 'function') {
      const meta = document.querySelector('meta[name="csrf-token"]');
      const token = meta && meta.getAttribute('content');
      if (token) return { 'X-CSRF-TOKEN': token };
    }
    const cookies = typeof document.cookie === 'string' ? document.cookie : '';
    const match = cookies.match(/(?:^|;\s*)XSRF-TOKEN=([^;]*)/);
    if (match) {
      try {
        return { 'X-XSRF-TOKEN': decodeURIComponent(match[1]) };
      } catch (_) {
        return {};
      }
    }
    return {};
  }

  lyn.callServer = async function (name, args) {
    let res;
    try {
      res = await fetch(rpcUrl(), {
        method: 'POST',
        credentials: 'same-origin',
        headers: Object.assign({
          'Content-Type': 'application/json',
          'Accept': 'application/json',
          'X-Lyn-Rpc': '1'
        }, csrfHeaders()),
        body: JSON.stringify({ fn: name, args: args === undefined ? [] : args })
      });
    } catch (err) {
      throw serverError('Could not reach the server to call ' + name + '()', 0, name, err);
    }
    let data = null;
    try {
      const text = await res.text();
      data = text ? JSON.parse(text) : null;
    } catch (_) {
      data = null;
    }
    if (!res.ok || !data || data.ok !== true) {
      let message;
      if (data && typeof data.error === 'string') {
        message = data.error;
      } else if (res.status === 419) {
        // Laravel's CSRF check: the session (and its token) expired while the page was open.
        message = 'Your session has expired. Reload the page and try again.';
      } else if (res.status >= 400 && res.status < 500 && data && typeof data.message === 'string') {
        // A framework's own JSON error, such as Laravel's rate limiter ("Too Many Attempts.").
        message = data.message;
      } else {
        message = name + '() failed (HTTP ' + res.status + ')';
      }
      throw serverError(message, res.status, name, undefined, data ? data.data : undefined);
    }
    return data.result === undefined ? null : data.result;
  };
});
