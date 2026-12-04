/*
 * Lyn browser runtime.
 *
 *  - __pe.h / __pe.frag     build DOM for markup that re-renders in the browser
 *  - __pe.php.*             PHP functions with PHP semantics, used by compiled browser code
 *  - __pe.fn.*              file functions compiled to JS for markup
 *  - window.__lyn        island registry, hydration and server-function calls
 *
 * Errors in event handlers and bindings are reported with console.error and a "lyn:error" event on
 * window ({ detail: { error, component, where } }); they never stop the rest of the page from working.
 */
(function (global) {
  'use strict';

  const VOID_TAGS = new Set([
    'area', 'base', 'br', 'col', 'embed', 'hr', 'img', 'input',
    'link', 'meta', 'param', 'source', 'track', 'wbr'
  ]);

  const BOOL_ATTRS = new Set([
    'disabled', 'checked', 'selected', 'readonly', 'required',
    'multiple', 'hidden', 'open', 'autofocus', 'novalidate'
  ]);

  const EVENT_ALIASES = { doubleclick: 'dblclick' };

  const registry = new Map();
  let activeContext = null;

  // ---------------------------------------------------------------------------------------------
  // Error reporting

  function report(error, component, where) {
    if (typeof console !== 'undefined' && console.error) {
      console.error('[Lyn] ' + (component ? '<' + component + '> ' : '') + where + ' failed:', error);
    }
    try {
      if (typeof global.dispatchEvent === 'function' && typeof global.CustomEvent === 'function') {
        global.dispatchEvent(new global.CustomEvent('lyn:error', { detail: { error, component, where } }));
      }
    } catch (_) { /* reporting must never throw */ }
  }

  function runHandler(fn, args, component, where) {
    try {
      const result = fn.apply(null, args);
      if (result && typeof result.then === 'function') {
        result.then(null, (err) => report(err, component, where));
      }
      return result;
    } catch (err) {
      report(err, component, where);
      return undefined;
    }
  }

  // ---------------------------------------------------------------------------------------------
  // DOM building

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

  function applyAttr(el, name, val) {
    const attrName = name === 'className' ? 'class' : (name === 'htmlFor' ? 'for' : name);
    const lower = attrName.toLowerCase();

    if (attrName === 'value' && 'value' in el) {
      const next = val === null || val === undefined || val === false ? '' : php.strval(val);
      if (el.value !== next) {
        el.value = next;
      }
      return;
    }

    if (attrName === 'checked' && 'checked' in el) {
      el.checked = php.bool(val);
      return;
    }

    if (BOOL_ATTRS.has(lower)) {
      const boolVal = php.bool(val);
      if (lower in el) {
        el[lower] = boolVal;
      }
      if (boolVal) {
        el.setAttribute(attrName, '');
      } else {
        el.removeAttribute(attrName);
      }
      return;
    }

    if (attrName === 'style') {
      if (val && typeof val === 'object') {
        el.setAttribute('style', Object.entries(val)
          .filter(([, v]) => v !== null && v !== undefined && v !== false)
          .map(([k, v]) => k + ':' + php.strval(v)).join(';'));
      } else if (val === null || val === undefined || val === false) {
        el.removeAttribute('style');
      } else {
        el.setAttribute('style', php.strval(val));
      }
      return;
    }

    if (attrName === 'class') {
      let cls;
      if (Array.isArray(val)) {
        cls = val.filter((v) => php.bool(v)).map(php.strval).join(' ');
      } else if (val && typeof val === 'object') {
        cls = Object.entries(val).filter(([k, v]) => php.bool(v)).map(([k, v]) => (/^\d+$/.test(k) ? php.strval(v) : k)).join(' ');
      } else {
        cls = val === null || val === undefined || val === false ? '' : php.strval(val);
      }
      if (cls === '') {
        el.removeAttribute('class');
      } else {
        el.setAttribute('class', cls);
      }
      return;
    }

    if (val === null || val === undefined || val === false) {
      el.removeAttribute(attrName);
    } else if (val === true) {
      el.setAttribute(attrName, '');
    } else {
      el.setAttribute(attrName, php.strval(val));
    }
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

  // ---------------------------------------------------------------------------------------------
  // PHP semantics

  function isPlainObject(v) {
    if (v === null || typeof v !== 'object' || Array.isArray(v)) return false;
    const proto = Object.getPrototypeOf(v);
    return proto === Object.prototype || proto === null;
  }

  function isArrayLike(v) {
    return Array.isArray(v) || isPlainObject(v);
  }

  function typeName(v) {
    if (v === null || v === undefined) return 'null';
    if (typeof v === 'boolean') return 'bool';
    if (typeof v === 'number') return Number.isInteger(v) ? 'int' : 'float';
    if (typeof v === 'string') return 'string';
    if (isArrayLike(v)) return 'array';
    return typeof v;
  }

  const NUMERIC_RE = /^[ \t\n\r\v\f]*[+-]?(\d+(\.\d*)?|\.\d+)([eE][+-]?\d+)?[ \t\n\r\v\f]*$/;
  const LEADING_NUMERIC_RE = /^[ \t\n\r\v\f]*[+-]?(\d+(\.\d*)?|\.\d+)([eE][+-]?\d+)?/;

  function isNumericString(s) {
    return typeof s === 'string' && NUMERIC_RE.test(s);
  }

  function keysOf(v) {
    if (Array.isArray(v)) {
      const keys = [];
      v.forEach((_, i) => keys.push(i));
      return keys;
    }
    return Object.keys(v).map((k) => (/^(0|-?[1-9]\d*)$/.test(k) ? Number(k) : k));
  }

  function valuesOf(v) {
    if (v === null || v === undefined) return [];
    if (Array.isArray(v)) {
      return v.length === Object.keys(v).length ? v.slice() : Object.values(v);
    }
    if (isPlainObject(v)) return Object.values(v);
    return [];
  }

  function entriesOf(v) {
    if (v === null || v === undefined) return [];
    if (Array.isArray(v)) {
      const out = [];
      v.forEach((item, i) => out.push([i, item]));
      return out;
    }
    if (isPlainObject(v)) {
      return Object.keys(v).map((k) => [/^(0|-?[1-9]\d*)$/.test(k) ? Number(k) : k, v[k]]);
    }
    return [];
  }

  function fromEntries(entries, preserveKeys) {
    if (!preserveKeys) return entries.map(([, v]) => v);
    const isList = entries.every(([k], i) => k === i);
    if (isList) return entries.map(([, v]) => v);
    const out = {};
    for (const [k, v] of entries) out[k] = v;
    return out;
  }

  function formatFloat(v) {
    if (Number.isNaN(v)) return 'NAN';
    if (v === Infinity) return 'INF';
    if (v === -Infinity) return '-INF';
    if (Number.isInteger(v) && Math.abs(v) < 1e15) return String(v);
    let s = String(v);
    if (s.includes('e')) {
      let [mant, exp] = s.split('e');
      if (!mant.includes('.')) mant += '.0';
      s = mant + 'E' + (exp[0] === '-' ? '-' : '+') + exp.replace(/^[+-]/, '');
    }
    return s;
  }

  function utf8Length(s) {
    let n = 0;
    for (const ch of s) {
      const c = ch.codePointAt(0);
      n += c < 0x80 ? 1 : c < 0x800 ? 2 : c < 0x10000 ? 3 : 4;
    }
    return n;
  }

  function toNumber(v, op) {
    if (typeof v === 'number') return v;
    if (v === null || v === undefined || v === false) return 0;
    if (v === true) return 1;
    if (typeof v === 'string') {
      if (NUMERIC_RE.test(v)) return Number(v.trim());
      const m = v.match(LEADING_NUMERIC_RE);
      if (m) return Number(m[0].trim());
      throw new TypeError('Unsupported operand types: non-numeric string "' + v + '"' + (op ? ' ' + op + ' number' : ''));
    }
    throw new TypeError('Unsupported operand types: ' + typeName(v) + (op ? ' ' + op + ' number' : ''));
  }

  function phpRound(value, precision) {
    const p = precision || 0;
    const m = Math.pow(10, p);
    const x = Math.abs(value) * m;
    // Pre-round to 15 significant digits, as PHP does, so 1.005 rounds to 1.01
    const pre = Number(x.toPrecision(15));
    const r = Math.floor(pre + 0.5) / m;
    return value < 0 ? -r : r;
  }

  function sprintf(format, ...args) {
    let argIndex = 0;
    return php.strval(format).replace(/%(?:(\d+)\$)?([-+ 0]|'.)*(\d+)?(?:\.(\d+))?([bcdeEfFgGosuxX%])/g, (match, argnum, _flag, width, precision, conv) => {
      if (conv === '%') return '%';
      const flags = (match.match(/^%(?:\d+\$)?((?:[-+ 0]|'.)*)/) || ['', ''])[1];
      let pad = ' ';
      let left = false;
      let plus = false;
      for (let i = 0; i < flags.length; i++) {
        const f = flags[i];
        if (f === '-') left = true;
        else if (f === '+') plus = true;
        else if (f === '0') pad = '0';
        else if (f === ' ') pad = ' ';
        else if (f === "'") { pad = flags[i + 1]; i++; }
      }
      const value = argnum ? args[Number(argnum) - 1] : args[argIndex++];
      if (value === undefined) throw new Error('sprintf(): too few arguments');
      let s;
      switch (conv) {
        case 'd': {
          const n = Math.trunc(php.intval(value));
          s = (n < 0 ? '-' : (plus ? '+' : '')) + String(Math.abs(n));
          break;
        }
        case 'u': s = String(Math.abs(Math.trunc(php.intval(value)))); break;
        case 'f': case 'F': {
          const n = php.floatval(value);
          s = (plus && n >= 0 ? '+' : '') + phpRound(n, precision === undefined ? 6 : Number(precision)).toFixed(precision === undefined ? 6 : Number(precision));
          break;
        }
        case 'e': case 'E': {
          s = php.floatval(value).toExponential(precision === undefined ? 6 : Number(precision)).replace('e', conv === 'E' ? 'E' : 'e');
          break;
        }
        case 'g': case 'G': s = String(php.floatval(value)); break;
        case 's': {
          s = php.strval(value);
          if (precision !== undefined) s = s.slice(0, Number(precision));
          break;
        }
        case 'x': s = Math.trunc(php.intval(value)).toString(16); break;
        case 'X': s = Math.trunc(php.intval(value)).toString(16).toUpperCase(); break;
        case 'o': s = Math.trunc(php.intval(value)).toString(8); break;
        case 'b': s = Math.trunc(php.intval(value)).toString(2); break;
        case 'c': s = String.fromCharCode(php.intval(value)); break;
        default: s = '';
      }
      if (width !== undefined && s.length < Number(width)) {
        const fill = pad.repeat(Number(width) - s.length);
        if (left) s += pad === '0' ? ' '.repeat(fill.length) : fill;
        else if (pad === '0' && /^[+-]/.test(s)) s = s[0] + fill + s.slice(1);
        else s = fill + s;
      }
      return s;
    });
  }

  const php = {
    // --- conversion and comparison (used by compiled operators)
    bool(v) {
      if (v === null || v === undefined || v === false) return false;
      if (v === true) return true;
      if (typeof v === 'number') return v !== 0;
      if (typeof v === 'string') return v !== '' && v !== '0';
      if (Array.isArray(v)) return Object.keys(v).length > 0;
      if (isPlainObject(v)) return Object.keys(v).length > 0;
      return true;
    },
    strval(v) {
      if (v === null || v === undefined || v === false) return '';
      if (v === true) return '1';
      if (typeof v === 'number') return formatFloat(v);
      if (typeof v === 'string') return v;
      if (isArrayLike(v)) return 'Array';
      return String(v);
    },
    intval(v, base) {
      if (typeof v === 'number') return Number.isFinite(v) ? Math.trunc(v) : 0;
      if (typeof v === 'string') {
        const b = base === undefined ? 10 : base;
        let s = v.trim();
        if (b === 10) {
          const m = s.match(LEADING_NUMERIC_RE);
          return m ? Math.trunc(Number(m[0])) : 0;
        }
        let radix = b;
        if (b === 0 || b === 16) {
          if (/^[+-]?0x/i.test(s)) { s = s.replace(/0x/i, ''); radix = 16; }
          else if (b === 0 && /^[+-]?0b/i.test(s)) { s = s.replace(/0b/i, ''); radix = 2; }
          else if (b === 0 && /^[+-]?0o?[0-7]/i.test(s)) { s = s.replace(/0o?/i, ''); radix = 8; }
          else if (b === 0) radix = 10;
        }
        const n = parseInt(s, radix);
        return Number.isNaN(n) ? 0 : n;
      }
      if (v === true) return 1;
      if (isArrayLike(v)) return php.bool(v) ? 1 : 0;
      return 0;
    },
    floatval(v) {
      if (typeof v === 'number') return v;
      if (typeof v === 'string') {
        const m = v.match(LEADING_NUMERIC_RE);
        return m ? Number(m[0].trim()) : 0;
      }
      return php.intval(v);
    },
    boolval(v) { return php.bool(v); },
    toArray(v) {
      if (v === null || v === undefined) return [];
      if (isArrayLike(v)) return v;
      return [v];
    },
    add(a, b) {
      if (isArrayLike(a) && isArrayLike(b)) {
        const out = Array.isArray(a) && Array.isArray(b) ? a.slice() : Object.assign({}, a);
        for (const [k, v] of entriesOf(b)) {
          if (!(k in out)) out[k] = v;
        }
        return out;
      }
      return toNumber(a, '+') + toNumber(b, '+');
    },
    eq(a, b) {
      if (a === undefined) a = null;
      if (b === undefined) b = null;
      if (a === b) return true;
      const ta = typeName(a);
      const tb = typeName(b);
      if (ta === 'null' && tb === 'string') return b === '';
      if (tb === 'null' && ta === 'string') return a === '';
      if (ta === 'bool' || tb === 'bool' || ta === 'null' || tb === 'null') return php.bool(a) === php.bool(b);
      const na = ta === 'int' || ta === 'float';
      const nb = tb === 'int' || tb === 'float';
      if (na && nb) return a === b;
      if (na && tb === 'string') return isNumericString(b) ? a === Number(b.trim()) : php.strval(a) === b;
      if (nb && ta === 'string') return isNumericString(a) ? b === Number(a.trim()) : php.strval(b) === a;
      if (ta === 'string' && tb === 'string') {
        return isNumericString(a) && isNumericString(b) ? Number(a.trim()) === Number(b.trim()) : false;
      }
      if (ta === 'array' && tb === 'array') {
        const ea = entriesOf(a);
        const eb = new Map(entriesOf(b).map(([k, v]) => [String(k), v]));
        if (ea.length !== eb.size) return false;
        return ea.every(([k, v]) => eb.has(String(k)) && php.eq(v, eb.get(String(k))));
      }
      return false;
    },
    same(a, b) {
      if (a === undefined) a = null;
      if (b === undefined) b = null;
      if (a === b) return true;
      if (isArrayLike(a) && isArrayLike(b)) {
        const ea = entriesOf(a);
        const eb = entriesOf(b);
        if (ea.length !== eb.length) return false;
        return ea.every(([k, v], i) => String(k) === String(eb[i][0]) && php.same(v, eb[i][1]));
      }
      return false;
    },
    cmp(a, b) {
      if (a === undefined) a = null;
      if (b === undefined) b = null;
      const sign = (x) => (x < 0 ? -1 : x > 0 ? 1 : 0);
      const ta = typeName(a);
      const tb = typeName(b);
      if (ta === 'null' && tb === 'string') return b === '' ? 0 : -1;
      if (tb === 'null' && ta === 'string') return a === '' ? 0 : 1;
      if (ta === 'bool' || tb === 'bool' || ta === 'null' || tb === 'null') return sign(Number(php.bool(a)) - Number(php.bool(b)));
      const na = ta === 'int' || ta === 'float';
      const nb = tb === 'int' || tb === 'float';
      if (na && nb) return sign(a - b);
      if (na && tb === 'string') return isNumericString(b) ? sign(a - Number(b.trim())) : (php.strval(a) < b ? -1 : php.strval(a) > b ? 1 : 0);
      if (nb && ta === 'string') return isNumericString(a) ? sign(Number(a.trim()) - b) : (a < php.strval(b) ? -1 : a > php.strval(b) ? 1 : 0);
      if (ta === 'string' && tb === 'string') {
        if (isNumericString(a) && isNumericString(b)) return sign(Number(a.trim()) - Number(b.trim()));
        return a < b ? -1 : a > b ? 1 : 0;
      }
      if (ta === 'array' && tb === 'array') {
        const ea = entriesOf(a);
        const eb = new Map(entriesOf(b).map(([k, v]) => [String(k), v]));
        if (ea.length !== eb.size) return sign(ea.length - eb.size);
        for (const [k, v] of ea) {
          if (!eb.has(String(k))) return 1;
          const c = php.cmp(v, eb.get(String(k)));
          if (c !== 0) return c;
        }
        return 0;
      }
      if (ta === 'array') return 1;
      if (tb === 'array') return -1;
      return 0;
    },
    elvis(a, fallback) { return php.bool(a) ? a : fallback(); },
    append(arr, value) {
      if (arr === null || arr === undefined) return [value];
      if (Array.isArray(arr)) return arr.concat([value]);
      if (isPlainObject(arr)) {
        const ints = Object.keys(arr).filter((k) => /^(0|-?[1-9]\d*)$/.test(k)).map(Number);
        const next = ints.length ? Math.max(...ints) + 1 : 0;
        return Object.assign({}, arr, { [next]: value });
      }
      throw new TypeError('Cannot use [] on a value of type ' + typeName(arr));
    },
    unset(obj, key) {
      if (obj !== null && typeof obj === 'object') delete obj[key];
    },
    entries: entriesOf,
    values: valuesOf,
    raise(error) { throw error; },
    unhandledMatch(v) {
      const err = new Error('Unhandled match case ' + JSON.stringify(v));
      err.name = 'UnhandledMatchError';
      throw err;
    },

    // --- strings
    strlen(s) { return utf8Length(php.strval(s)); },
    mb_strlen(s) { return [...php.strval(s)].length; },
    trim(s, chars) { return php.rtrim(php.ltrim(s, chars), chars); },
    ltrim(s, chars) {
      const set = chars === undefined ? ' \n\r\t\v\0' : php.strval(chars);
      const str = php.strval(s);
      let i = 0;
      while (i < str.length && set.includes(str[i])) i++;
      return str.slice(i);
    },
    rtrim(s, chars) {
      const set = chars === undefined ? ' \n\r\t\v\0' : php.strval(chars);
      const str = php.strval(s);
      let i = str.length;
      while (i > 0 && set.includes(str[i - 1])) i--;
      return str.slice(0, i);
    },
    strtolower(s) { return php.strval(s).replace(/[A-Z]/g, (c) => c.toLowerCase()); },
    strtoupper(s) { return php.strval(s).replace(/[a-z]/g, (c) => c.toUpperCase()); },
    mb_strtolower(s) { return php.strval(s).toLowerCase(); },
    mb_strtoupper(s) { return php.strval(s).toUpperCase(); },
    // PHP's encodings: rawurlencode is RFC 3986; urlencode also turns spaces into + and encodes ~
    rawurlencode(s) {
      return encodeURIComponent(php.strval(s)).replace(/[!'()*]/g, (c) => '%' + c.charCodeAt(0).toString(16).toUpperCase());
    },
    urlencode(s) { return php.rawurlencode(s).replace(/%20/g, '+').replace(/~/g, '%7E'); },
    ucfirst(s) { const str = php.strval(s); return str.charAt(0).replace(/[a-z]/, (c) => c.toUpperCase()) + str.slice(1); },
    lcfirst(s) { const str = php.strval(s); return str.charAt(0).replace(/[A-Z]/, (c) => c.toLowerCase()) + str.slice(1); },
    ucwords(s, delimiters) {
      const delims = delimiters === undefined ? ' \t\r\n\f\v' : php.strval(delimiters);
      const str = php.strval(s);
      let out = '';
      for (let i = 0; i < str.length; i++) {
        out += (i === 0 || delims.includes(str[i - 1])) ? str[i].replace(/[a-z]/, (c) => c.toUpperCase()) : str[i];
      }
      return out;
    },
    str_contains(h, n) { return php.strval(h).includes(php.strval(n)); },
    str_starts_with(h, n) { return php.strval(h).startsWith(php.strval(n)); },
    str_ends_with(h, n) { return php.strval(h).endsWith(php.strval(n)); },
    str_replace(search, replace, subject) {
      if (isArrayLike(subject)) {
        return fromEntries(entriesOf(subject).map(([k, v]) => [k, php.str_replace(search, replace, v)]), true);
      }
      let out = php.strval(subject);
      const searches = isArrayLike(search) ? valuesOf(search) : [search];
      const replaces = isArrayLike(replace) ? valuesOf(replace) : null;
      searches.forEach((s, i) => {
        const needle = php.strval(s);
        if (needle === '') return;
        const r = replaces ? php.strval(replaces[i] === undefined ? '' : replaces[i]) : php.strval(replace);
        out = out.split(needle).join(r);
      });
      return out;
    },
    str_repeat(s, n) { return php.strval(s).repeat(Math.max(0, php.intval(n))); },
    str_pad(s, length, padStr, type) {
      const str = php.strval(s);
      const pad = padStr === undefined ? ' ' : php.strval(padStr);
      const total = php.intval(length) - str.length;
      if (total <= 0 || pad === '') return str;
      const mode = type === undefined ? 1 : type;
      const make = (n) => pad.repeat(Math.ceil(n / pad.length)).slice(0, n);
      if (mode === 0) return make(total) + str;
      if (mode === 2) return make(Math.floor(total / 2)) + str + make(Math.ceil(total / 2));
      return str + make(total);
    },
    str_split(s, n) {
      const str = php.strval(s);
      const size = n === undefined ? 1 : php.intval(n);
      if (size < 1) throw new Error('str_split(): Argument #2 ($length) must be greater than 0');
      if (str === '') return [''];
      const out = [];
      for (let i = 0; i < str.length; i += size) out.push(str.slice(i, i + size));
      return out;
    },
    substr(s, start, length) {
      const str = php.strval(s);
      let st = php.intval(start);
      if (st < 0) st = Math.max(0, str.length + st);
      if (st > str.length) return '';
      if (length === undefined || length === null) return str.slice(st);
      const len = php.intval(length);
      const end = len < 0 ? str.length + len : st + len;
      return end <= st ? '' : str.slice(st, end);
    },
    mb_substr(s, start, length) {
      const chars = [...php.strval(s)];
      let st = php.intval(start);
      if (st < 0) st = Math.max(0, chars.length + st);
      if (length === undefined || length === null) return chars.slice(st).join('');
      const len = php.intval(length);
      const end = len < 0 ? chars.length + len : st + len;
      return end <= st ? '' : chars.slice(st, end).join('');
    },
    strpos(h, n, offset) {
      const str = php.strval(h);
      let off = offset === undefined ? 0 : php.intval(offset);
      if (off < 0) off += str.length;
      const i = str.indexOf(php.strval(n), off);
      return i === -1 ? false : i;
    },
    stripos(h, n, offset) { return php.strpos(php.strtolower(h), php.strtolower(n), offset); },
    strrev(s) { return php.strval(s).split('').reverse().join(''); },
    strcmp(a, b) { const x = php.strval(a); const y = php.strval(b); return x < y ? -1 : x > y ? 1 : 0; },
    strcasecmp(a, b) { return php.strcmp(php.strtolower(a), php.strtolower(b)); },
    substr_count(h, n) {
      const needle = php.strval(n);
      if (needle === '') throw new Error('substr_count(): Argument #2 ($needle) cannot be empty');
      return php.strval(h).split(needle).length - 1;
    },
    implode(sep, arr) {
      if (arr === undefined) { arr = sep; sep = ''; }
      if (isArrayLike(sep) && !isArrayLike(arr)) { const t = sep; sep = arr; arr = t; }
      return valuesOf(arr).map(php.strval).join(php.strval(sep));
    },
    explode(sep, s, limit) {
      const d = php.strval(sep);
      if (d === '') throw new Error('explode(): Argument #1 ($separator) cannot be empty');
      const parts = php.strval(s).split(d);
      if (limit === undefined || limit === null) return parts;
      const l = php.intval(limit);
      if (l > 0) return parts.length > l ? parts.slice(0, l - 1).concat([parts.slice(l - 1).join(d)]) : parts;
      if (l < 0) return parts.slice(0, l);
      return [parts.join(d)];
    },
    sprintf,
    number_format(num, decimals, decPoint, thousandsSep) {
      const d = decimals === undefined ? 0 : php.intval(decimals);
      const n = phpRound(php.floatval(num), d);
      const fixed = Math.abs(n).toFixed(Math.max(0, d));
      let [int, frac] = fixed.split('.');
      const sep = thousandsSep === undefined ? ',' : php.strval(thousandsSep);
      int = int.replace(/\B(?=(\d{3})+(?!\d))/g, sep);
      const point = decPoint === undefined ? '.' : php.strval(decPoint);
      return (n < 0 && Number(fixed) !== 0 ? '-' : '') + int + (frac ? point + frac : '');
    },
    htmlspecialchars(s) {
      return php.strval(s).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;').replace(/'/g, '&#039;');
    },
    nl2br(s) { return php.strval(s).replace(/(\r\n|\n\r|\n|\r)/g, '<br />$1'); },

    // --- types and JSON
    json_encode(v, flags) {
      const f = flags || 0;
      let s = JSON.stringify(v === undefined ? null : v, null, (f & 128) ? 4 : undefined);
      if (s === undefined) return false;
      if (!(f & 64)) s = s.replace(/\//g, '\\/');
      if (!(f & 256)) s = s.replace(/[\u0080-￿]/g, (c) => '\\u' + c.charCodeAt(0).toString(16).padStart(4, '0'));
      return s;
    },
    json_decode(s) {
      try { return JSON.parse(php.strval(s)); } catch (_) { return null; }
    },
    is_numeric(v) { return typeof v === 'number' || isNumericString(v); },
    is_string(v) { return typeof v === 'string'; },
    is_int(v) { return typeof v === 'number' && Number.isInteger(v); },
    is_float(v) { return typeof v === 'number' && !Number.isInteger(v); },
    is_bool(v) { return typeof v === 'boolean'; },
    is_array(v) { return isArrayLike(v); },
    is_null(v) { return v === null || v === undefined; },
    is_scalar(v) { return ['string', 'number', 'boolean'].includes(typeof v); },

    // --- arrays
    count(v, mode) {
      if (!isArrayLike(v)) {
        throw new TypeError('count(): Argument #1 ($value) must be of type Countable|array, ' + typeName(v) + ' given');
      }
      const n = Array.isArray(v) && v.length === Object.keys(v).length ? v.length : Object.keys(v).length;
      if (mode === 1) return valuesOf(v).reduce((acc, item) => acc + (isArrayLike(item) ? php.count(item, 1) : 0), n);
      return n;
    },
    array_map(cb, arr) {
      if (cb === null) return valuesOf(arr);
      if (Array.isArray(arr) && arr.length === Object.keys(arr).length) return arr.map((v) => cb(v));
      return fromEntries(entriesOf(arr).map(([k, v]) => [k, cb(v)]), true);
    },
    array_filter(arr, cb) {
      const test = cb === undefined || cb === null ? php.bool : (v) => php.bool(cb(v));
      const kept = entriesOf(arr).filter(([, v]) => test(v));
      return fromEntries(kept, true);
    },
    array_reduce(arr, cb, initial) {
      return valuesOf(arr).reduce((acc, v) => cb(acc, v), initial === undefined ? null : initial);
    },
    array_values(arr) { return valuesOf(arr); },
    array_keys(arr) { return keysOf(arr); },
    array_merge(...arrays) {
      if (arrays.every((a) => Array.isArray(a))) return [].concat(...arrays.map(valuesOf));
      const out = {};
      let next = 0;
      for (const a of arrays) {
        for (const [k, v] of entriesOf(a)) {
          if (typeof k === 'number') out[next++] = v;
          else out[k] = v;
        }
      }
      return fromEntries(Object.keys(out).map((k) => [/^(0|[1-9]\d*)$/.test(k) ? Number(k) : k, out[k]]), true);
    },
    array_slice(arr, offset, length, preserveKeys) {
      const e = entriesOf(arr);
      let start = php.intval(offset);
      if (start < 0) start = Math.max(0, e.length + start);
      let end = e.length;
      if (length !== undefined && length !== null) {
        const l = php.intval(length);
        end = l < 0 ? e.length + l : start + l;
      }
      const part = e.slice(start, Math.max(start, end));
      const keep = preserveKeys || part.some(([k]) => typeof k === 'string');
      if (!keep) return part.map(([, v]) => v);
      return fromEntries(part.map(([k, v]) => [k, v]), true);
    },
    array_reverse(arr, preserveKeys) {
      const e = entriesOf(arr).reverse();
      if (Array.isArray(arr) && !preserveKeys) return e.map(([, v]) => v);
      return fromEntries(e, true);
    },
    array_sum(arr) { return valuesOf(arr).reduce((a, v) => a + toNumber(v, '+'), 0); },
    array_product(arr) { return valuesOf(arr).reduce((a, v) => a * toNumber(v, '*'), 1); },
    array_unique(arr) {
      const seen = new Set();
      const kept = entriesOf(arr).filter(([, v]) => {
        const key = php.strval(v);
        if (seen.has(key)) return false;
        seen.add(key);
        return true;
      });
      return fromEntries(kept, true);
    },
    array_search(needle, arr, strict) {
      for (const [k, v] of entriesOf(arr)) {
        if (strict ? php.same(v, needle) : php.eq(v, needle)) return k;
      }
      return false;
    },
    in_array(needle, arr, strict) { return php.array_search(needle, arr, strict) !== false; },
    array_key_exists(key, arr) {
      if (Array.isArray(arr)) return Object.prototype.hasOwnProperty.call(arr, String(key));
      return isPlainObject(arr) && Object.prototype.hasOwnProperty.call(arr, String(key));
    },
    array_column(rows, column, indexKey) {
      const out = [];
      const keyed = {};
      const useIndex = indexKey !== undefined && indexKey !== null;
      for (const row of valuesOf(rows)) {
        if (!isArrayLike(row)) continue;
        const value = column === null ? row : row[column];
        if (value === undefined) continue;
        if (useIndex && row[indexKey] !== undefined) keyed[row[indexKey]] = value;
        else out.push(value);
      }
      return useIndex ? keyed : out;
    },
    array_fill(start, count, value) {
      const s = php.intval(start);
      const n = php.intval(count);
      if (s === 0) return new Array(n).fill(value);
      const out = {};
      for (let i = 0; i < n; i++) out[s + i] = value;
      return out;
    },
    array_chunk(arr, size, preserveKeys) {
      const n = php.intval(size);
      if (n < 1) throw new Error('array_chunk(): Argument #2 ($length) must be greater than 0');
      const e = entriesOf(arr);
      const out = [];
      for (let i = 0; i < e.length; i += n) out.push(fromEntries(e.slice(i, i + n), Boolean(preserveKeys)));
      return out;
    },
    array_diff(arr, ...others) {
      const exclude = new Set(others.flatMap((o) => valuesOf(o).map(php.strval)));
      const kept = entriesOf(arr).filter(([, v]) => !exclude.has(php.strval(v)));
      return fromEntries(kept, true);
    },
    array_intersect(arr, ...others) {
      const sets = others.map((o) => new Set(valuesOf(o).map(php.strval)));
      const kept = entriesOf(arr).filter(([, v]) => sets.every((s) => s.has(php.strval(v))));
      return fromEntries(kept, true);
    },
    array_flip(arr) {
      return fromEntries(entriesOf(arr).map(([k, v]) => [/^(0|-?[1-9]\d*)$/.test(String(v)) ? Number(v) : v, k]), true);
    },
    array_combine(keys, values) {
      const k = valuesOf(keys);
      const v = valuesOf(values);
      if (k.length !== v.length) throw new Error('array_combine(): Argument #1 ($keys) and argument #2 ($values) must have the same number of elements');
      return fromEntries(k.map((key, i) => [/^(0|-?[1-9]\d*)$/.test(String(key)) ? Number(key) : php.strval(key), v[i]]), true);
    },
    array_key_first(arr) { const k = keysOf(arr); return k.length ? k[0] : null; },
    array_key_last(arr) { const k = keysOf(arr); return k.length ? k[k.length - 1] : null; },
    array_is_list(arr) { return keysOf(arr).every((k, i) => k === i); },
    range(start, end, step) {
      const st = step === undefined ? 1 : Math.abs(toNumber(step));
      if (st === 0) throw new Error('range(): Argument #3 ($step) cannot be 0');
      if (typeof start === 'string' && typeof end === 'string' && start.length === 1 && end.length === 1 && !/\d/.test(start + end)) {
        const a = start.charCodeAt(0);
        const b = end.charCodeAt(0);
        const out = [];
        for (let c = a; a <= b ? c <= b : c >= b; c += a <= b ? st : -st) out.push(String.fromCharCode(c));
        return out;
      }
      const a = toNumber(start);
      const b = toNumber(end);
      const out = [];
      for (let x = a; a <= b ? x <= b : x >= b; x += a <= b ? st : -st) out.push(x);
      return out;
    },
    array_push(arr, ...values) {
      if (Array.isArray(arr)) return arr.push(...values);
      if (isPlainObject(arr)) {
        for (const v of values) {
          const ints = Object.keys(arr).filter((k) => /^(0|-?[1-9]\d*)$/.test(k)).map(Number);
          arr[ints.length ? Math.max(...ints) + 1 : 0] = v;
        }
        return Object.keys(arr).length;
      }
      throw new TypeError('array_push(): Argument #1 ($array) must be of type array, ' + typeName(arr) + ' given');
    },
    array_pop(arr) {
      if (Array.isArray(arr)) { const v = arr.pop(); return v === undefined ? null : v; }
      if (isPlainObject(arr)) { const keys = Object.keys(arr); if (!keys.length) return null; const k = keys[keys.length - 1]; const v = arr[k]; delete arr[k]; return v; }
      throw new TypeError('array_pop(): Argument #1 ($array) must be of type array, ' + typeName(arr) + ' given');
    },
    array_shift(arr) {
      if (Array.isArray(arr)) { const v = arr.shift(); return v === undefined ? null : v; }
      if (isPlainObject(arr)) { const keys = Object.keys(arr); if (!keys.length) return null; const v = arr[keys[0]]; delete arr[keys[0]]; return v; }
      throw new TypeError('array_shift(): Argument #1 ($array) must be of type array, ' + typeName(arr) + ' given');
    },
    array_unshift(arr, ...values) {
      if (Array.isArray(arr)) return arr.unshift(...values);
      throw new TypeError('array_unshift(): Argument #1 ($array) must be a list in browser code');
    },
    sort(arr) {
      if (!Array.isArray(arr)) throw new TypeError('sort(): Argument #1 ($array) must be a list in browser code');
      const sorted = valuesOf(arr).sort(php.cmp);
      arr.length = 0;
      arr.push(...sorted);
      return true;
    },
    rsort(arr) {
      if (!Array.isArray(arr)) throw new TypeError('rsort(): Argument #1 ($array) must be a list in browser code');
      const sorted = valuesOf(arr).sort((a, b) => php.cmp(b, a));
      arr.length = 0;
      arr.push(...sorted);
      return true;
    },
    usort(arr, cb) {
      if (!Array.isArray(arr)) throw new TypeError('usort(): Argument #1 ($array) must be a list in browser code');
      const sorted = valuesOf(arr).sort((a, b) => php.intval(cb(a, b)));
      arr.length = 0;
      arr.push(...sorted);
      return true;
    },

    // --- math
    min(...args) {
      const list = args.length === 1 && isArrayLike(args[0]) ? valuesOf(args[0]) : args;
      if (!list.length) throw new Error('min(): Argument #1 ($value) must contain at least one element');
      return list.reduce((m, v) => (php.cmp(v, m) < 0 ? v : m));
    },
    max(...args) {
      const list = args.length === 1 && isArrayLike(args[0]) ? valuesOf(args[0]) : args;
      if (!list.length) throw new Error('max(): Argument #1 ($value) must contain at least one element');
      return list.reduce((m, v) => (php.cmp(v, m) > 0 ? v : m));
    },
    abs(v) { return Math.abs(toNumber(v)); },
    round(v, precision) { return phpRound(toNumber(v), precision === undefined ? 0 : php.intval(precision)); },
    floor(v) { return Math.floor(toNumber(v)); },
    ceil(v) { return Math.ceil(toNumber(v)); },
    intdiv(a, b) {
      const d = php.intval(b);
      if (d === 0) { const e = new Error('Division by zero'); e.name = 'DivisionByZeroError'; throw e; }
      return Math.trunc(php.intval(a) / d);
    },
    fmod(a, b) { return toNumber(a) % toNumber(b); },
    sqrt(v) { return Math.sqrt(toNumber(v)); },
    pow(a, b) { return Math.pow(toNumber(a), toNumber(b)); },
    pi() { return Math.PI; },
    rand(min, max) {
      if (min === undefined) return Math.floor(Math.random() * 2147483648);
      const lo = php.intval(min);
      const hi = php.intval(max);
      return lo + Math.floor(Math.random() * (hi - lo + 1));
    },
    random_int(min, max) {
      const lo = php.intval(min);
      const hi = php.intval(max);
      if (lo > hi) throw new Error('random_int(): Argument #1 ($min) must be less than or equal to argument #2 ($max)');
      const range = hi - lo + 1;
      if (global.crypto && typeof global.crypto.getRandomValues === 'function' && range <= 0x100000000) {
        const buf = new Uint32Array(1);
        const limit = Math.floor(0x100000000 / range) * range;
        do { global.crypto.getRandomValues(buf); } while (buf[0] >= limit);
        return lo + (buf[0] % range);
      }
      return lo + Math.floor(Math.random() * range);
    },
    time() { return Math.floor(Date.now() / 1000); }
  };

  // ---------------------------------------------------------------------------------------------
  // Reactive state

  /** Wraps state so any change, however deeply nested, schedules one re-render. */
  // Every proxy reactive() made: another island's (or a context's) proxy is used as it is, so changes made
  // through it notify its owner
  const allProxies = new WeakSet();

  // A PHP array is a list or a map; JSON gives the browser an Array for a list (and for []), so the first
  // non-numeric key turns it into an object, as PHP's $a['name'] = ... on a list would keep both
  const INDEX = /^(0|[1-9][0-9]*)$/;

  /**
   * @param onRoot called with the replacement when target itself turns from a list into an object
   */
  function reactive(target, onChange, onRoot) {
    const proxies = new WeakMap();
    const raws = new WeakMap();
    const parents = new WeakMap(); // raw list => { obj: raw parent, key }
    const wrap = (obj) => {
      if (obj === null || typeof obj !== 'object' || raws.has(obj) || allProxies.has(obj)) return obj;
      if (!Array.isArray(obj) && !isPlainObject(obj)) return obj; // leave DOM nodes, dates and the like alone
      let proxy = proxies.get(obj);
      if (proxy) return proxy;
      proxy = new Proxy(obj, {
        get(t, key, receiver) {
          const value = Reflect.get(t, key, receiver);
          if (Array.isArray(value) && typeof key === 'string') parents.set(value, { obj: t, key });
          return wrap(value);
        },
        set(t, key, value, receiver) {
          const raw = raws.get(value) || value;
          if (Array.isArray(t) && typeof key === 'string' && key !== 'length' && !INDEX.test(key)) {
            const map = Object.assign({}, t);
            map[key] = raw;
            const parent = parents.get(t);
            if (parent) {
              parent.obj[parent.key] = map;
              onChange();
              return true;
            }
            if (t === target && onRoot) {
              onRoot(map);
              return true;
            }
          }
          if (t[key] === raw && key !== 'length') return true;
          const ok = Reflect.set(t, key, raw);
          onChange();
          return ok;
        },
        deleteProperty(t, key) {
          if (!Object.prototype.hasOwnProperty.call(t, key)) return true;
          const ok = Reflect.deleteProperty(t, key);
          onChange();
          return ok;
        }
      });
      proxies.set(obj, proxy);
      raws.set(proxy, obj);
      allProxies.add(proxy);
      return proxy;
    };
    return wrap(target);
  }

  // ---------------------------------------------------------------------------------------------
  // Context: $cart = context('cart', []) is one value per page, shared by every island that names it.
  // It lives as long as the document, so it survives navigating in place.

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

  // ---------------------------------------------------------------------------------------------
  // Islands

  function findStateScript(id) {
    if (typeof document.querySelector !== 'function') return null;
    const sel = 'script[type="application/json"][data-pe-state="' + (global.CSS && CSS.escape ? CSS.escape(id) : id) + '"]';
    return document.querySelector(sel);
  }

  function hydrateIsland(rootEl, def, compName) {
    if (rootEl.__peHydrated) {
      return;
    }
    rootEl.__peHydrated = true;

    const id = rootEl.getAttribute('data-pe-id');
    const stateScript = findStateScript(id);
    let initial = { state: {}, props: {} };
    if (stateScript) {
      try {
        initial = JSON.parse(stateScript.textContent || '{}');
      } catch (err) {
        report(err, compName, 'reading the server state (the island stays static)');
        return;
      }
    }

    const props = Object.assign({}, initial.props || {});
    let scheduled = false;
    const schedule = () => {
      if (scheduled) return;
      scheduled = true;
      queueMicrotask(() => {
        scheduled = false;
        update();
      });
    };
    const target = Object.assign({}, initial.state || {});
    bindContexts(target, def.context, rootEl, schedule);
    const state = reactive(target, schedule);
    rootEl.__peState = state;

    // Elements owned by this island (not by nested islands)
    const elementsById = new Map();
    if (rootEl.hasAttribute('data-pe-e')) {
      elementsById.set(rootEl.getAttribute('data-pe-e'), rootEl);
    }
    rootEl.querySelectorAll('[data-pe-e]').forEach((el) => {
      if (el.closest('[data-pe-id]') === rootEl) {
        elementsById.set(el.getAttribute('data-pe-e'), el);
      }
    });

    for (const ev of def.events || []) {
      const target = elementsById.get(String(ev.el));
      if (target) {
        target.addEventListener(ev.event, (e) => runHandler(ev.fn, [state, props, e], compName, ev.event + ' handler'));
      }
    }

    // Handlers this island passed to child components as props: the children mark the elements they
    // attach to with data-pe-h="<island id>:<handler id>:<event>"
    if (def.handlers) {
      const marked = Array.from(rootEl.querySelectorAll('[data-pe-h]'));
      if (rootEl.hasAttribute('data-pe-h')) marked.push(rootEl);
      for (const el of marked) {
        for (const token of (el.getAttribute('data-pe-h') || '').split(/\s+/)) {
          const parts = token.split(':');
          if (parts.length !== 3 || parts[0] !== id) continue;
          const fn = def.handlers[parts[1]];
          if (typeof fn !== 'function') continue;
          el.addEventListener(parts[2], (e) => runHandler(fn, [state, props, e], compName, parts[2] + ' handler'));
        }
      }
    }

    // Comment markers owned by this island
    const textSlots = new Map();
    const blockStarts = new Map();
    const blockSlots = new Map();

    const walker = document.createTreeWalker(rootEl, NodeFilter.SHOW_COMMENT);
    let comment;
    while ((comment = walker.nextNode())) {
      const parentEl = comment.parentElement;
      if (parentEl && parentEl.closest('[data-pe-id]') !== rootEl) {
        continue;
      }
      const text = comment.nodeValue || '';
      if (text.startsWith('pe:t:')) {
        const slotId = text.slice(5);
        let next = comment.nextSibling;
        if (!next || next.nodeType !== Node.TEXT_NODE) {
          const tn = document.createTextNode('');
          comment.parentNode.insertBefore(tn, next);
          next = tn;
        }
        textSlots.set(slotId, next);
      } else if (text.startsWith('pe:b:')) {
        blockStarts.set(text.slice(5), comment);
      } else if (text.startsWith('/pe:b:')) {
        const slotId = text.slice(6);
        const start = blockStarts.get(slotId);
        if (start) {
          blockSlots.set(slotId, { start, end: comment });
        }
      }
    }

    function updateTexts() {
      for (const [slotId, fn] of Object.entries(def.texts || {})) {
        const node = textSlots.get(slotId);
        if (!node) continue;
        try {
          const str = php.strval(fn(state, props));
          if (node.nodeValue !== str) {
            node.nodeValue = str;
          }
        } catch (err) {
          report(err, compName, 'updating text binding ' + slotId);
        }
      }
    }

    function updateAttrs() {
      for (const item of def.attrs || []) {
        const el = elementsById.get(String(item.el));
        if (!el) continue;
        try {
          applyAttr(el, item.attr, item.fn(state, props));
        } catch (err) {
          report(err, compName, 'updating attribute ' + item.attr);
        }
      }
    }

    function updateBlocks() {
      const prevCtx = activeContext;
      activeContext = { state, props, component: compName };
      try {
        for (const [slotId, fn] of Object.entries(def.blocks || {})) {
          const slot = blockSlots.get(slotId);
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

    function update() {
      updateTexts();
      updateAttrs();
      updateBlocks();
      hydrateAll();
    }

    rootEl.__peUpdate = update;

    // Blocks are rendered by the browser on mount so their elements get event handlers
    if (def.blocks && Object.keys(def.blocks).length > 0) {
      updateBlocks();
    }
  }

  function hydrateAll() {
    const roots = document.querySelectorAll('[data-pe-id]');
    roots.forEach((root) => {
      const compName = root.getAttribute('data-pe-comp');
      if (compName && registry.has(compName)) {
        hydrateIsland(root, registry.get(compName), compName);
      }
    });
  }

  // ---------------------------------------------------------------------------------------------
  // Server functions

  function rpcUrl() {
    if (lyn.rpcUrl) return lyn.rpcUrl;
    if (typeof document !== 'undefined' && typeof document.querySelector === 'function') {
      const meta = document.querySelector('meta[name="lyn-rpc"]');
      if (meta && meta.getAttribute('content')) return meta.getAttribute('content');
    }
    return '/_lyn/rpc';
  }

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

  // ---------------------------------------------------------------------------------------------
  // Navigation between pages
  //
  // Pages are rendered on the server. With <meta name="lyn-navigation" content="spa">, clicking a link
  // to another page of the app fetches that page in the background and swaps in only what is inside the
  // deepest layout both pages share (each layout's children are in <lyn-slot data-pe-slot="Layout">),
  // so that layout and its islands keep their state, then updates the URL, title, scroll and focus. Anything
  // that can't be done in place (another site, a non-Lyn response, a new deploy) is a normal page load.

  const nav = {
    controller: null,
    seq: 0,
    prefetched: new Map(),
    current: null,
    active: new Set(),
    announcer: null
  };
  const PREFETCH_MS = 10000;

  function metaContent(doc, name) {
    const el = doc && typeof doc.querySelector === 'function' ? doc.querySelector('meta[name="' + name + '"]') : null;
    return el ? el.getAttribute('content') : null;
  }

  function spaEnabled() {
    return typeof document !== 'undefined' && metaContent(document, 'lyn-navigation') === 'spa'
      && global.history && typeof global.history.pushState === 'function' && typeof global.fetch === 'function';
  }

  function pageKey(url) {
    return url.pathname + url.search;
  }

  /** The URL a click on this link should navigate to in place, or null to let the browser handle it. */
  function linkTarget(a, event) {
    if (!a || (event && (event.defaultPrevented || event.button > 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey))) return null;
    if (a.hasAttribute('download') || a.hasAttribute('data-reload')) return null;
    const target = a.getAttribute('target');
    if (target && target !== '_self') return null;
    if ((a.getAttribute('rel') || '').split(/\s+/).indexOf('external') >= 0) return null;
    const href = a.getAttribute('href');
    if (!href || href.charAt(0) === '#' || /^(mailto|tel|sms|javascript|data|blob):/i.test(href)) return null;
    let url;
    try {
      url = new URL(href, global.location.href);
    } catch (_) {
      return null;
    }
    if (url.origin !== global.location.origin) return null;
    if (url.pathname === lyn.rpcUrl || url.pathname === rpcUrl()) return null;
    // Same page, different #fragment: the browser scrolls
    if (pageKey(url) === pageKey(new URL(global.location.href)) && url.hash) return null;
    return url;
  }

  async function fetchPage(href, signal) {
    const res = await fetch(href, {
      method: 'GET',
      credentials: 'same-origin',
      headers: { 'Accept': 'text/html', 'X-Lyn-Navigate': '1' },
      signal
    });
    const type = (res.headers && typeof res.headers.get === 'function' ? res.headers.get('content-type') : '') || '';
    return {
      url: res.url || href,
      status: res.status,
      timing: (res.headers && typeof res.headers.get === 'function' ? res.headers.get('server-timing') : null) || '',
      html: type.indexOf('text/html') >= 0 ? await res.text() : null
    };
  }

  function prefetch(url) {
    const key = url.href;
    const hit = nav.prefetched.get(key);
    if (hit && Date.now() - hit.at < PREFETCH_MS) return;
    const promise = fetchPage(key).catch(() => null);
    nav.prefetched.set(key, { at: Date.now(), promise });
  }

  function takePrefetched(href) {
    const hit = nav.prefetched.get(href);
    nav.prefetched.delete(href);
    return hit && Date.now() - hit.at < PREFETCH_MS ? hit.promise : null;
  }

  function fullLoad(href) {
    global.location.assign(href);
  }

  function emit(name, detail, cancelable) {
    if (typeof CustomEvent !== 'function' || typeof document.dispatchEvent !== 'function') return true;
    const ev = new CustomEvent(name, { detail, cancelable: !!cancelable });
    document.dispatchEvent(ev);
    return !ev.defaultPrevented;
  }

  function slotOf(doc, layout) {
    const slots = doc.querySelectorAll('lyn-slot');
    for (let i = 0; i < slots.length; i++) {
      if ((slots[i].getAttribute('data-pe-slot') || '') === layout) return slots[i];
    }
    return null;
  }

  function layoutsOf(doc) {
    return (metaContent(doc, 'lyn-layouts') || '').split(',').filter(Boolean);
  }

  function scriptNonce() {
    const runtime = document.querySelector('script[data-lyn-runtime]');
    return runtime ? (runtime.nonce || runtime.getAttribute('nonce') || '') : '';
  }

  /** Runs a script from a fetched page (component registrations) with this page's CSP nonce. */
  function runScript(code) {
    if (typeof lyn.evalScript === 'function') {
      lyn.evalScript(code);
      return;
    }
    const el = document.createElement('script');
    const nonce = scriptNonce();
    if (nonce) el.setAttribute('nonce', nonce);
    el.textContent = code;
    document.body.appendChild(el);
    el.parentNode.removeChild(el);
  }

  /** Adds the new page's <head> elements this document doesn't have yet (stylesheets, meta tags). */
  function mergeHead(next) {
    const head = document.head;
    if (!head || !next.head) return;
    const have = new Set();
    for (const el of Array.from(head.children || head.childNodes)) {
      if (el.nodeType === 1) have.add(el.outerHTML);
    }
    for (const el of Array.from(next.head.children || next.head.childNodes)) {
      if (el.nodeType !== 1) continue;
      const tag = el.tagName.toLowerCase();
      const name = el.getAttribute('name') || '';
      if (tag === 'title' || name.indexOf('lyn-') === 0 || have.has(el.outerHTML)) continue;
      // <meta name="description">, <meta name="csrf-token">: one per name, so the new page's value wins
      if (tag === 'meta' && name) {
        const current = head.querySelector('meta[name="' + name + '"]');
        if (current) {
          current.setAttribute('content', el.getAttribute('content') || '');
          continue;
        }
      }
      if (tag === 'script') {
        const s = document.createElement('script');
        for (const attr of Array.from(el.attributes || [])) s.setAttribute(attr.name, attr.value);
        const nonce = scriptNonce();
        if (nonce) s.setAttribute('nonce', nonce);
        s.textContent = el.textContent;
        head.appendChild(s);
      } else {
        head.appendChild(el.cloneNode ? el.cloneNode(true) : el);
      }
    }
  }

  function setMeta(name, value) {
    const el = document.querySelector('meta[name="' + name + '"]');
    if (el) el.setAttribute('content', value);
  }

  /** Swaps the new page in below the deepest shared layout. Returns false if it can't. */
  function swapPage(next) {
    const before = layoutsOf(document);
    const after = layoutsOf(next);
    let shared = 0;
    while (shared < before.length && shared < after.length && before[shared] === after[shared]) shared++;
    const layout = shared === 0 ? '' : before[shared - 1];
    const oldSlot = slotOf(document, layout);
    const newSlot = slotOf(next, layout);
    if (!oldSlot || !newSlot) return null;

    document.title = next.title || (next.querySelector('title') ? next.querySelector('title').textContent : '');
    setMeta('lyn-layouts', after.join(','));
    mergeHead(next);

    while (oldSlot.childNodes.length) oldSlot.removeChild(oldSlot.childNodes[0]);
    for (const node of Array.from(newSlot.childNodes)) oldSlot.appendChild(node);

    const components = next.querySelector('script[data-lyn-components]');
    if (components) runScript(components.textContent);
    hydrateAll();
    return oldSlot;
  }

  function markActiveLinks() {
    if (typeof document === 'undefined' || typeof document.querySelectorAll !== 'function' || !global.location) return;
    const here = new URL(global.location.href);
    for (const a of nav.active) {
      if (a.getAttribute('aria-current') === 'page') a.removeAttribute('aria-current');
    }
    nav.active.clear();
    const links = document.querySelectorAll('a[href]');
    for (let i = 0; i < links.length; i++) {
      const a = links[i];
      if (a.hasAttribute('aria-current')) continue;
      let url;
      try {
        url = new URL(a.getAttribute('href'), here.href);
      } catch (_) {
        continue;
      }
      // The same page: path and query (/products?sort=price is not /products)
      if (url.origin === here.origin && pageKey(url) === pageKey(here)) {
        a.setAttribute('aria-current', 'page');
        nav.active.add(a);
      }
    }
  }

  /** Tells screen readers the page changed, and moves focus to its heading. */
  function announce(slot) {
    if (!nav.announcer && document.body) {
      const el = document.createElement('div');
      el.setAttribute('aria-live', 'assertive');
      el.setAttribute('aria-atomic', 'true');
      el.setAttribute('data-lyn-announcer', '');
      Object.assign(el.style, { position: 'absolute', width: '1px', height: '1px', overflow: 'hidden', clip: 'rect(0 0 0 0)', whiteSpace: 'nowrap' });
      document.body.appendChild(el);
      nav.announcer = el;
    }
    if (nav.announcer) nav.announcer.textContent = document.title;
    const heading = slot && typeof slot.querySelector === 'function' ? slot.querySelector('h1') : null;
    if (heading && typeof heading.focus === 'function') {
      if (!heading.hasAttribute('tabindex')) heading.setAttribute('tabindex', '-1');
      heading.focus({ preventScroll: true });
    }
  }

  function saveScroll() {
    const state = Object.assign({}, global.history.state || {}, { lyn: true, scrollX: global.scrollX || 0, scrollY: global.scrollY || 0 });
    global.history.replaceState(state, '');
  }

  /**
   * Shows another page of the app. Options: replace (replace the history entry instead of adding one).
   * Falls back to a normal page load whenever the page can't be swapped in.
   */
  async function navigate(href, options) {
    const opts = options || {};
    const url = new URL(href, global.location.href);
    if (!spaEnabled() || url.origin !== global.location.origin) {
      if (opts.replace) global.location.replace(url.href); else fullLoad(url.href);
      return;
    }
    if (!opts.pop && !emit('lyn:navigate', { url: url.href }, true)) return;

    const seq = ++nav.seq;
    if (nav.controller) nav.controller.abort();
    nav.controller = typeof AbortController === 'function' ? new AbortController() : null;
    const root = document.documentElement;
    if (root && root.setAttribute) root.setAttribute('data-lyn-loading', '');

    let page = null;
    try {
      const pending = !opts.pop ? takePrefetched(url.href) : null;
      page = pending ? await pending : await fetchPage(url.href, nav.controller ? nav.controller.signal : undefined);
    } catch (err) {
      if (err && err.name === 'AbortError') return;
      page = null;
    } finally {
      if (seq === nav.seq && root && root.removeAttribute) root.removeAttribute('data-lyn-loading');
    }
    if (seq !== nav.seq) return; // a newer navigation started

    if (!page || page.html === null) {
      fullLoad(page ? page.url : url.href);
      return;
    }
    const next = lyn.parseHtml(page.html);
    if (!next || metaContent(next, 'lyn-navigation') === null || metaContent(next, 'lyn-version') !== metaContent(document, 'lyn-version')) {
      fullLoad(page.url);
      return;
    }

    const finalUrl = new URL(page.url, global.location.href);
    if (!finalUrl.hash && url.hash) finalUrl.hash = url.hash;
    if (!opts.pop) {
      saveScroll();
      const state = { lyn: true, scrollX: 0, scrollY: 0 };
      if (opts.replace) global.history.replaceState(state, '', finalUrl.href);
      else global.history.pushState(state, '', finalUrl.href);
    }
    const slot = swapPage(next);
    if (!slot) {
      fullLoad(finalUrl.href);
      return;
    }
    nav.current = pageKey(finalUrl);

    if (opts.pop && opts.state) {
      global.scrollTo(opts.state.scrollX || 0, opts.state.scrollY || 0);
    } else if (finalUrl.hash) {
      const target = document.getElementById ? document.getElementById(decodeURIComponent(finalUrl.hash.slice(1))) : null;
      if (target && target.scrollIntoView) target.scrollIntoView(); else global.scrollTo(0, 0);
    } else {
      global.scrollTo(0, 0);
    }
    markActiveLinks();
    if (!opts.pop) announce(slot);
    emit('lyn:navigated', { url: finalUrl.href, status: page.status }, false);
  }

  function startNavigation() {
    if (typeof document === 'undefined' || typeof document.addEventListener !== 'function') return;
    const hmrUrl = metaContent(document, 'lyn-hmr');
    if (hmrUrl) hot(hmrUrl);
    markActiveLinks();
    if (!spaEnabled() || nav.started) return;
    nav.started = true;
    nav.current = pageKey(new URL(global.location.href));
    if ('scrollRestoration' in global.history) global.history.scrollRestoration = 'manual';
    global.history.replaceState(Object.assign({}, global.history.state || {}, { lyn: true }), '');

    document.addEventListener('click', (event) => {
      const a = event.target && event.target.closest ? event.target.closest('a[href]') : null;
      const url = linkTarget(a, event);
      if (!url) return;
      event.preventDefault();
      navigate(url.href);
    });

    let hoverTimer = null;
    const onHover = (event, delay) => {
      const a = event.target && event.target.closest ? event.target.closest('a[href]') : null;
      const url = linkTarget(a, null);
      if (!url || a.hasAttribute('data-no-prefetch')) return;
      clearTimeout(hoverTimer);
      hoverTimer = setTimeout(() => prefetch(url), delay);
    };
    document.addEventListener('mouseover', (e) => onHover(e, 65));
    document.addEventListener('touchstart', (e) => onHover(e, 0), { passive: true });
    document.addEventListener('mouseout', () => clearTimeout(hoverTimer));

    global.addEventListener('popstate', (event) => {
      const url = new URL(global.location.href);
      if (pageKey(url) === nav.current) return; // only the #fragment changed
      navigate(url.href, { pop: true, state: event.state });
    });
  }

  // ---------------------------------------------------------------------------------------------
  // Hot reloading (development): `lyn serve` and Laravel in local mode turn it on. The server keeps a
  // fingerprint of the sources; when .lyn files change the page is fetched again and its body swapped in
  // place: islands keep their state (matched by component and position), context values and the scroll
  // position stay. When only stylesheets change, just those reload.
  //
  // Push first: the lyn-hmr binary (in front of the dev server) streams each new fingerprint the moment a
  // file is saved (Server-Sent Events). A server without it answers the same URL with plain JSON, which
  // ends the stream at once; the browser then polls that URL twice a second instead.

  const hmr = { url: null, last: null, busy: false, pending: null, overlay: null, timer: null, source: null, mode: null };

  function hot(url) {
    if (!url || hmr.url || typeof fetch !== 'function') return;
    hmr.url = url;
    if (typeof global.EventSource === 'function' && !lyn.hmrPoll) hmrStream();
    else hmrPoll();
  }

  function hmrStream() {
    hmr.mode = 'push';
    const source = new global.EventSource(hmr.url);
    hmr.source = source;
    source.onmessage = (event) => {
      let fp;
      try {
        fp = JSON.parse(event.data);
      } catch (_) {
        return;
      }
      hmrReceive(fp);
    };
    source.onerror = () => {
      // CONNECTING: the dev server restarts and the browser reconnects by itself. CLOSED: the URL isn't a
      // stream (no lyn-hmr in front of this server), so poll it.
      if (source.readyState !== 2 || hmr.source !== source) return;
      hmr.source = null;
      hmr.last = null;
      hmrPoll();
    };
  }

  /** A pushed fingerprint: applied now, or after the update in progress (only the newest is kept). */
  async function hmrReceive(fp) {
    if (hmr.busy) {
      hmr.pending = fp;
      return;
    }
    let next = fp;
    while (next) {
      hmr.pending = null;
      try {
        await hmrApply(next);
      } catch (_) {
        // the page couldn't be fetched: the next change tries again
      }
      next = hmr.pending;
    }
  }

  function hmrPoll() {
    hmr.mode = 'poll';
    hmrTick();
  }

  function hmrSchedule() {
    hmr.timer = setTimeout(hmrTick, lyn.hmrInterval || 500);
    if (hmr.timer && typeof hmr.timer.unref === 'function') hmr.timer.unref(); // tests: don't keep Node alive
  }

  async function hmrTick() {
    if (!(document.hidden || hmr.busy)) {
      try {
        await hmrCheck();
      } catch (_) {
        // the dev server is restarting: try again on the next tick
      }
    }
    hmrSchedule();
  }

  /** Asks the server for its fingerprint and applies what changed. Resolves to 'code', 'css' or null. */
  async function hmrCheck() {
    const res = await fetch(hmr.url, { cache: 'no-store', credentials: 'same-origin' });
    if (!res.ok) return null;
    return hmrApply(await res.json());
  }

  async function hmrApply(now) {
    const before = hmr.last;
    hmr.last = now;
    if (!before) return null;
    if (now.code !== before.code) {
      hmr.busy = true;
      try {
        await hotSwap(now.changed, now.timing);
      } finally {
        hmr.busy = false;
      }
      if (now.css !== before.css) reloadStyles();
      return 'code';
    }
    if (now.css !== before.css) {
      reloadStyles();
      return 'css';
    }
    return null;
  }

  function reloadStyles() {
    const stamp = String(Date.now());
    for (const link of Array.from(document.querySelectorAll('link[rel="stylesheet"][href]'))) {
      let url;
      try {
        url = new URL(link.getAttribute('href'), global.location.href);
      } catch (_) {
        continue;
      }
      if (url.origin !== global.location.origin) continue;
      url.searchParams.set('lyn-hmr', stamp);
      link.setAttribute('href', url.pathname + url.search + url.hash);
    }
  }

  function plain(value) {
    try {
      return JSON.parse(JSON.stringify(value));
    } catch (_) {
      return undefined;
    }
  }

  function sameShape(a, b) {
    if (Array.isArray(a) || Array.isArray(b)) return Array.isArray(a) && Array.isArray(b);
    return typeof a === typeof b || a === null || b === null;
  }

  function clock() {
    return global.performance && typeof global.performance.now === 'function' ? global.performance.now() : Date.now();
  }

  /** Milliseconds by name from a Server-Timing header ("lyn-compile;dur=1.2, lyn-render;dur=0.4"). */
  function serverTiming(header) {
    const out = {};
    for (const part of String(header || '').split(',')) {
      const m = /^\s*lyn-([a-z]+).*?;\s*dur=([\d.]+)/.exec(part);
      if (m) out[m[1]] = +m[2];
    }
    return out;
  }

  async function hotSwap(changed, pushed) {
    const t0 = clock();
    let page;
    try {
      page = await fetchPage(global.location.href);
    } catch (_) {
      return;
    }
    const t1 = clock();
    const next = page.html !== null ? lyn.parseHtml(page.html) : null;
    const t2 = clock();
    if (page.status >= 500 || !next) {
      showOverlay(next ? errorText(next) : 'HTTP ' + page.status);
      return;
    }
    if (!next.querySelector('meta[name="lyn-hmr"]') || !next.body || !document.body) {
      global.location.reload(); // not a page Lyn rendered as a whole (a Blade view): reload it
      return;
    }
    hideOverlay();

    // Each island's current state, by component and position on the page
    const saved = Object.create(null);
    for (const el of Array.from(document.querySelectorAll('[data-pe-id]'))) {
      const comp = el.getAttribute('data-pe-comp');
      (saved[comp] = saved[comp] || []).push(el.__peState ? plain(el.__peState) : null);
    }
    const restored = [];
    const seen = Object.create(null);
    for (const el of Array.from(next.querySelectorAll('[data-pe-id]'))) {
      const comp = el.getAttribute('data-pe-comp');
      const index = seen[comp] = (seen[comp] || 0) + 1;
      const old = saved[comp] && saved[comp][index - 1];
      const script = next.querySelector('script[type="application/json"][data-pe-state="' + el.getAttribute('data-pe-id') + '"]');
      if (!old || !script) continue;
      let data;
      try {
        data = JSON.parse(script.textContent || '{}');
      } catch (_) {
        continue;
      }
      let changed = false;
      for (const key of Object.keys(data.state || {})) {
        if (key in old && sameShape(old[key], data.state[key]) && JSON.stringify(old[key]) !== JSON.stringify(data.state[key])) {
          data.state[key] = old[key];
          changed = true;
        }
      }
      if (changed) {
        script.textContent = JSON.stringify(data).replace(/</g, '\\u003c');
        restored.push(el.getAttribute('data-pe-id'));
      }
    }

    const x = global.scrollX || 0;
    const y = global.scrollY || 0;
    document.title = next.title || (next.querySelector('title') ? next.querySelector('title').textContent : '');
    for (const meta of Array.from(next.querySelectorAll('meta[name]'))) {
      if (meta.getAttribute('name').indexOf('lyn-') === 0) setMeta(meta.getAttribute('name'), meta.getAttribute('content') || '');
    }
    mergeHead(next);

    const body = document.body;
    for (const node of Array.from(body.childNodes)) {
      if (node === nav.announcer || node === hmr.overlay) continue;
      if (node.nodeType === 1 && node.tagName === 'SCRIPT' && node.hasAttribute('data-lyn-runtime')) continue;
      body.removeChild(node);
    }
    const runtimeTag = body.querySelector('script[data-lyn-runtime]');
    let components = null;
    for (const node of Array.from(next.body.childNodes)) {
      if (node.nodeType === 1 && node.tagName === 'SCRIPT') {
        if (node.hasAttribute('data-lyn-components')) components = node;
        if ((node.getAttribute('type') || '') !== 'application/json') continue; // only data, never re-run code
      }
      body.insertBefore(node, runtimeTag && runtimeTag.parentNode === body ? runtimeTag : null);
    }
    const t3 = clock();
    if (components) runScript(components.textContent);
    hydrateAll();
    for (const id of restored) {
      const el = document.querySelector('[data-pe-id="' + id + '"]');
      if (el && typeof el.__peUpdate === 'function') el.__peUpdate();
    }
    markActiveLinks();
    if (typeof global.scrollTo === 'function') global.scrollTo(x, y);
    const t4 = clock();
    // Where the time went, in milliseconds: the binary's part (push only), the server's, then this page's
    const round = (n) => Math.round(n * 10) / 10;
    const server = serverTiming(page.timing);
    const timing = {
      detect: pushed ? round(pushed.lag) : null,
      fetch: round(t1 - t0),
      compile: server.compile !== undefined ? server.compile : null,
      render: server.render !== undefined ? server.render : null,
      parse: round(t2 - t1),
      swap: round(t3 - t2),
      hydrate: round(t4 - t3),
      total: round(t4 - t0 + (pushed ? pushed.lag : 0)),
    };
    emit('lyn:hot', { url: global.location.href, mode: hmr.mode, changed: changed || [], timing });
  }

  function errorText(doc) {
    // `lyn serve` puts the error in a <pre>; frameworks' error pages (Laravel's) put it in the title
    const title = doc.querySelector('title') ? doc.querySelector('title').textContent.trim() : '';
    if (title && title !== 'Lyn error') return title;
    const pre = doc.querySelector('pre');
    const text = (pre ? pre.textContent : (doc.body ? doc.body.textContent : '')) || '';
    return text.replace(/\n{3,}/g, '\n\n').trim().slice(0, 4000) || 'The server answered with an error';
  }

  function showOverlay(message) {
    if (!document.body) return;
    if (!hmr.overlay) {
      const el = document.createElement('div');
      el.setAttribute('data-lyn-hmr-overlay', '');
      el.setAttribute('role', 'alert');
      Object.assign(el.style, {
        position: 'fixed', left: '0', right: '0', top: '0', maxHeight: '60vh', overflow: 'auto', zIndex: '2147483647',
        background: '#1c1917', color: '#fecaca', borderBottom: '3px solid #ef4444', padding: '16px 20px',
        font: '13px/1.5 ui-monospace, SFMono-Regular, Menlo, monospace', whiteSpace: 'pre-wrap'
      });
      document.body.appendChild(el);
      hmr.overlay = el;
    }
    hmr.overlay.textContent = message + '\n\nSave the fix: the page updates by itself.';
  }

  function hideOverlay() {
    if (hmr.overlay && hmr.overlay.parentNode) hmr.overlay.parentNode.removeChild(hmr.overlay);
    hmr.overlay = null;
  }


  const lyn = {
    h,
    frag,
    /** Overrides the RPC endpoint (default: <meta name="lyn-rpc">, then /_lyn/rpc). */
    rpcUrl: null,
    async callServer(name, args) {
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
    },
    // The page's context values (read-only view, for debugging)
    context(name) {
      return contextGet(name);
    },
    register(name, def) {
      registry.set(name, def);
      if (document.readyState !== 'loading') {
        hydrateAll();
      }
    },
    hydrateAll,
    // Shows another page of the app (in place with navigation 'spa', otherwise a normal page load)
    navigate,
    // Development: hot reloading from the URL given; check() runs one poll now (tests)
    hot,
    hmrCheck,
    // 'push' or 'poll': how this page hears about changes (null when hot reloading is off)
    hmrMode: () => hmr.mode,
    // How fetched pages are parsed; replaceable for tests
    parseHtml(html) {
      return new DOMParser().parseFromString(html, 'text/html');
    },
    evalScript: null
  };

  global.__lyn = lyn;
  global.__pe = Object.assign(global.__pe || {}, { h, frag, php, fn: (global.__pe && global.__pe.fn) || {} });

  if (typeof document !== 'undefined' && document.readyState === 'loading' && typeof document.addEventListener === 'function') {
    document.addEventListener('DOMContentLoaded', () => {
      hydrateAll();
      startNavigation();
    });
  } else {
    startNavigation();
  }
})(typeof window !== 'undefined' ? window : globalThis);
