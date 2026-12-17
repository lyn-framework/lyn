// The PHP functions browser code can call, with PHP's behaviour: strlen, array_map, number_format and the
// rest. They aren't in lyn.js: a page brings only the ones its components use (and the ones those call),
// with its component code, as __pe.php.extend(...). runtime/build.mjs minifies each one on its own into
// dist/php.json, where Lyn\Runtime\BrowserFunctions picks them from, so keep this file's shape: helpers as
// `function name(...)` blocks, then one `name(...) { ... },` entry per function in the returned object, at the
// indentation used here.
(({ php, global, entriesOf, fromEntries, isArrayLike, isNumericString, isPlainObject, keysOf, raw, setKey, toNumber, typeName, utf8Length, valuesOf, ownKeys, delKey, nextIndex, castKey, toJson, parseJson, isIntNumber, ORDER, NEXT }) => {
  // The characters trim() takes away: the default ones, or those given, where 'a..f' is a range as in PHP
  function trimSet(chars) {
    if (chars === undefined) return ' \n\r\t\v\0';
    const given = php.strval(chars);
    return given.replace(/([^])\.\.([^])/g, (m, from, to) => {
      const a = from.charCodeAt(0);
      const b = to.charCodeAt(0);
      if (b < a) return m; // (PHP warns and keeps the characters as they are)
      let out = '';
      for (let c = a; c <= b; c++) out += String.fromCharCode(c);
      return out;
    });
  }

  // Whether a string is in the Basic Multilingual Plane, where a UTF-16 unit is a character: the mb_ functions
  // then index it directly, instead of splitting it into code points on every call
  function astral(s) {
    return /[\uD800-\uDFFF]/.test(s);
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

  // A number for printf's %e and %f, without its sign: PHP rounds to the nearest decimal, and an exact tie to the
  // even digit (sprintf('%.1f', 0.25) is 0.2), where toExponential and toFixed go away from zero. %f writes
  // every digit, where toFixed switches to an exponent from 1e21.
  function printfNumber(n, precision, conv) {
    const a = Math.abs(n);
    if (conv === 'f' && a >= 1e21) return BigInt(a) + (precision ? '.' + '0'.repeat(precision) : '');
    const [exact, exp] = (conv === 'e' ? a.toExponential(100) : a.toFixed(100)).split('e');
    const cut = exact.indexOf('.') + precision + 1;
    const kept = exact.slice(0, cut).replace(/\.$/, '');
    const tie = exact[cut] === '5' && /^0*$/.test(exact.slice(cut + 1));
    if (tie && /[02468]$/.test(kept)) return kept + (conv === 'e' ? 'e' + exp : '');
    return conv === 'e' ? a.toExponential(precision) : a.toFixed(precision);
  }

  // printf's %g, without its sign: precision significant digits, written plainly or, when the exponent is below
  // -4 or reaches that many digits, as 1.5e+7 (PHP's way, with ".0" when there is one digit), and no trailing zeros
  function printfShortest(n, precision) {
    if (n === 0) return '0';
    const [m, e] = printfNumber(n, precision - 1, 'e').split('e');
    const digits = m.replace('.', '').replace(/0+$/, '');
    const exp = Number(e);
    if (exp < -4 || exp >= precision) return digits[0] + '.' + (digits.slice(1) || '0') + 'e' + e;
    if (exp < 0) return '0.' + '0'.repeat(-exp - 1) + digits;
    return digits.length > exp + 1 ? digits.slice(0, exp + 1) + '.' + digits.slice(exp + 1) : digits + '0'.repeat(exp + 1 - digits.length);
  }

  // Makes arr (changed in place, for sort() and the like) hold values with keys 0, 1, 2...: a list, or a map
  // that is one in all but name. A map's entries in rest come after them, with their string keys and their
  // integer keys numbered on, as array_shift() and array_unshift() renumber them. Its order and next key start over.
  function relist(arr, values, rest = []) {
    if (Array.isArray(arr)) {
      arr.length = 0;
      arr.push(...values);
      return;
    }
    for (const k of Object.keys(arr)) delete arr[k];
    const r = raw(arr);
    delete r[ORDER];
    delete r[NEXT];
    let i = 0;
    for (; i < values.length; i++) setKey(arr, i, values[i]);
    for (const [k, v] of rest) setKey(arr, typeof k === 'number' ? i++ : k, v);
  }

  /** Entries with their integer keys numbered 0, 1, 2... and their string keys kept, as array_slice() gives them. */
  function renumber(entries) {
    let i = 0;
    return entries.map(([k, v]) => [typeof k === 'number' ? i++ : k, v]);
  }

  function zState() {
    // Not just any value: an element with id="__lynZ" is window.__lynZ until something is assigned there
    const z = global.__lynZ;
    if (!z || Object.getPrototypeOf(z) !== Object.prototype) {
      global.__lynZ = {
        layers: { base: 0, sticky: 100, dropdown: 200, overlay: 300, drawer: 400, modal: 500, popover: 600, toast: 700, tooltip: 800 },
        stacks: {},
      };
    }
    return global.__lynZ;
  }

  function lynPermissions() {
    if (Array.isArray(global.__lyn_permissions)) return global.__lyn_permissions;
    if (global.document && typeof global.document.querySelector === 'function') {
      const meta = global.document.querySelector('meta[name="lyn-permissions"]');
      if (meta) {
        try {
          const parsed = JSON.parse(meta.getAttribute('content') || '[]');
          if (Array.isArray(parsed)) return parsed;
        } catch {}
      }
    }
    return [];
  }

  return {
    // --- strings
    strlen(s) { return utf8Length(php.strval(s)); },
    mb_strlen(s) {
      const str = php.strval(s);
      return astral(str) ? [...str].length : str.length;
    },
    trim(s, chars) { return php.rtrim(php.ltrim(s, chars), chars); },
    ltrim(s, chars) {
      const set = trimSet(chars);
      const str = php.strval(s);
      let i = 0;
      while (i < str.length && set.includes(str[i])) i++;
      return str.slice(i);
    },
    rtrim(s, chars) {
      const set = trimSet(chars);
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
    http_build_query(data) {
      const out = [];
      const add = (name, v) => {
        if (v === null || v === undefined) return;
        if (isArrayLike(v)) {
          for (const [k, item] of entriesOf(v)) add(name + '%5B' + php.urlencode(k) + '%5D', item);
          return;
        }
        out.push(name + '=' + php.urlencode(v === true ? '1' : v === false ? '0' : php.strval(v)));
      };
      for (const [k, v] of entriesOf(data)) add(php.urlencode(k), v);
      return out.join('&');
    },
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
      // PHP counts bytes (str_pad('日本', 8, '*') adds two): a multibyte pad is cut at the last whole character
      const total = php.intval(length) - utf8Length(str);
      if (pad === '') throw new Error('str_pad(): Argument #3 ($pad_string) must not be empty');
      if (total <= 0) return str;
      const mode = type === undefined ? 1 : type;
      const padChars = [...pad];
      const make = (n) => {
        let out = '';
        let bytes = 0;
        for (let i = 0; ; i++) {
          const ch = padChars[i % padChars.length];
          const size = utf8Length(ch);
          if (bytes + size > n) return out;
          out += ch;
          bytes += size;
        }
      };
      if (mode === 0) return make(total) + str;
      if (mode === 2) return make(Math.floor(total / 2)) + str + make(Math.ceil(total / 2));
      return str + make(total);
    },
    str_split(s, n) {
      const str = php.strval(s);
      const size = n === undefined ? 1 : php.intval(n);
      if (size < 1) throw new Error('str_split(): Argument #2 ($length) must be greater than 0');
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
      const str = php.strval(s);
      const chars = astral(str) ? [...str] : str;
      let st = php.intval(start);
      if (st < 0) st = Math.max(0, chars.length + st);
      const join = (part) => (typeof part === 'string' ? part : part.join(''));
      if (length === undefined || length === null) return join(chars.slice(st));
      const len = php.intval(length);
      const end = len < 0 ? chars.length + len : st + len;
      return end <= st ? '' : join(chars.slice(st, end));
    },
    mb_str_split(s, n) {
      const size = n === undefined ? 1 : php.intval(n);
      if (size < 1) throw new Error('mb_str_split(): Argument #2 ($length) must be greater than 0');
      const chars = [...php.strval(s)];
      const out = [];
      for (let i = 0; i < chars.length; i += size) out.push(chars.slice(i, i + size).join(''));
      return out;
    },
    strpos(h, n, offset) {
      const str = php.strval(h);
      let off = offset === undefined ? 0 : php.intval(offset);
      if (off < 0) off += str.length;
      const i = str.indexOf(php.strval(n), off);
      return i === -1 ? false : i;
    },
    mb_strpos(h, n, offset) {
      const chars = [...php.strval(h)];
      let off = offset === undefined ? 0 : php.intval(offset);
      if (off < 0) off += chars.length;
      const i = php.strpos(chars.slice(off).join(''), n);
      return i === false ? false : off + [...chars.slice(off).join('').slice(0, i)].length;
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
      if (!isArrayLike(arr)) throw new TypeError('implode(): Argument #2 ($array) must be of type ?array, ' + typeName(arr) + ' given');
      return valuesOf(arr).map(php.strval).join(php.strval(sep));
    },
    explode(sep, s, limit) {
      const d = php.strval(sep);
      if (d === '') throw new Error('explode(): Argument #1 ($separator) cannot be empty');
      const parts = php.strval(s).split(d);
      if (limit === undefined) return parts;
      const l = php.intval(limit);
      if (l > 0) return parts.length > l ? parts.slice(0, l - 1).concat([parts.slice(l - 1).join(d)]) : parts;
      if (l < 0) return parts.slice(0, l);
      return [parts.join(d)];
    },
    sprintf(format, ...args) {
      const spec = /%(?:(\d+)\$)?((?:[-+ 0]|'.)*)(\d+)?(?:\.(\d+))?([bcdeEfFgGosuxX%])/g;
      const str = php.strval(format);
      // PHP checks there are enough arguments before it writes anything
      let next = 0;
      let needed = 0;
      for (const m of str.matchAll(spec)) {
        if (m[5] !== '%') needed = Math.max(needed, m[1] ? Number(m[1]) : ++next);
      }
      if (needed > args.length) {
        const e = new Error(`${needed + 1} arguments are required, ${args.length + 1} given`);
        e.name = 'ArgumentCountError';
        throw e;
      }
      // A negative number as %u, %x, %o or %b: its 64 bits, read as an unsigned number
      const unsigned = (value) => {
        const n = Math.trunc(php.intval(value));
        return n < 0 ? BigInt.asUintN(64, BigInt(n)) : n;
      };
      let argIndex = 0;
      return str.replace(spec, (match, argnum, flags, width, precision, conv) => {
        if (conv === '%') return '%';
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
        const p = precision === undefined ? 6 : Number(precision);
        let s;
        switch (conv) {
          case 'd': {
            const n = Math.trunc(php.intval(value));
            s = (n < 0 ? '-' : (plus ? '+' : '')) + String(Math.abs(n));
            break;
          }
          case 'e': case 'E': case 'f': case 'F': case 'g': case 'G': {
            const n = php.floatval(value);
            const lower = conv.toLowerCase();
            const body = lower === 'g' ? printfShortest(n, p || 1) : printfNumber(n, p, lower);
            s = (n < 0 ? '-' : (plus ? '+' : '')) + (conv === 'E' || conv === 'G' ? body.toUpperCase() : body);
            break;
          }
          case 's': {
            s = php.strval(value);
            if (precision !== undefined) s = s.slice(0, p);
            break;
          }
          case 'u': s = String(unsigned(value)); break;
          case 'x': s = unsigned(value).toString(16); break;
          case 'X': s = unsigned(value).toString(16).toUpperCase(); break;
          case 'o': s = unsigned(value).toString(8); break;
          case 'b': s = unsigned(value).toString(2); break;
          case 'c': s = String.fromCharCode(php.intval(value)); break;
        }
        if (width !== undefined && s.length < Number(width)) {
          const fill = pad.repeat(Number(width) - s.length);
          if (left) s += pad === '0' ? ' '.repeat(fill.length) : fill;
          else if (pad === '0' && /^[+-]/.test(s)) s = s[0] + fill + s.slice(1);
          else s = fill + s;
        }
        return s;
      });
    },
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
      const forceObject = (f & 16) !== 0;
      // A closure is an object with no properties to PHP: {}. A map with keys 0, 1, 2..., in that order, is a list.
      const replacer = (_, x) => {
        if (typeof x === 'function') return {};
        if (x === null || typeof x !== 'object') return x;
        const r = raw(x);
        if (forceObject && Array.isArray(r)) return Object.assign({}, r);
        if (!forceObject && isPlainObject(r) && keysOf(r).every((k, i) => k === i)) return valuesOf(r);
        return x;
      };
      let s = toJson(v === undefined ? null : v, (f & 128) ? 4 : undefined, replacer);
      if (!(f & 64)) s = s.replace(/\//g, '\\/');
      if (!(f & 256)) s = s.replace(/[\u0080-￿]/g, (c) => '\\u' + c.charCodeAt(0).toString(16).padStart(4, '0'));
      return s;
    },
    json_decode(s) {
      // -0 without a fraction is the integer 0 in PHP (-0.0 stays a float)
      const text = php.strval(s).replace(/"(?:[^"\\]|\\.)*"|-0(?![.\deE])/g, (m) => (m === '-0' ? '0' : m));
      try { return parseJson(text); } catch (_) { return null; }
    },
    is_numeric(v) { return typeof v === 'number' || isNumericString(v); },
    is_string(v) { return typeof v === 'string'; },
    is_int(v) { return typeof v === 'number' && isIntNumber(v); },
    is_float(v) { return typeof v === 'number' && !isIntNumber(v); },
    is_bool(v) { return typeof v === 'boolean'; },
    is_array(v) { return isArrayLike(v); },
    is_null(v) { return v === null || v === undefined; },
    is_scalar(v) { return ['string', 'number', 'boolean'].includes(typeof v); },

    // --- arrays
    count(v, mode) {
      const r = raw(v);
      if (Array.isArray(r)) {
        const n = r !== v ? r.length : Object.keys(r).length;
        if (mode === 1) return valuesOf(r).reduce((acc, item) => acc + (isArrayLike(item) ? php.count(item, 1) : 0), n);
        return n;
      }
      if (!isPlainObject(r)) {
        throw new TypeError('count(): Argument #1 ($value) must be of type Countable|array, ' + typeName(v) + ' given');
      }
      const n = Object.keys(r).length;
      if (mode === 1) return valuesOf(r).reduce((acc, item) => acc + (isArrayLike(item) ? php.count(item, 1) : 0), n);
      return n;
    },
    array_map(cb, arr, ...more) {
      if (more.length > 0) {
        // Several arrays: a list, as long as the longest, of cb(a[i], b[i], ...) (missing items are null)
        const lists = [arr, ...more].map(valuesOf);
        const n = Math.max(...lists.map((l) => l.length));
        const out = [];
        for (let i = 0; i < n; i++) {
          const args = lists.map((l) => (i < l.length ? l[i] : null));
          out.push(cb === null ? args : cb(...args));
        }
        return out;
      }
      const r = raw(arr);
      if (cb === null) return fromEntries(entriesOf(r), true);
      if (Array.isArray(r)) {
        const out = new Array(r.length);
        for (let i = 0; i < r.length; i++) out[i] = cb(r[i]);
        return out;
      }
      return fromEntries(entriesOf(r).map(([k, v]) => [k, cb(v)]), true);
    },
    array_filter(arr, cb) {
      const r = raw(arr);
      const test = cb === undefined || cb === null ? php.bool : (v) => php.bool(cb(v));
      if (Array.isArray(r)) {
        const out = {};
        let all = true;
        for (let i = 0; i < r.length; i++) {
          if (test(r[i])) out[i] = r[i];
          else all = false;
        }
        return all ? r.slice() : out;
      }
      const kept = entriesOf(r).filter(([, v]) => test(v));
      return fromEntries(kept, true);
    },
    array_reduce(arr, cb, initial) {
      return valuesOf(arr).reduce((acc, v) => cb(acc, v), initial === undefined ? null : initial);
    },
    array_values(arr) {
      const r = raw(arr);
      return Array.isArray(r) ? r.slice() : valuesOf(r);
    },
    array_keys(arr, search, strict) {
      if (search === undefined) return keysOf(arr);
      return entriesOf(arr).filter(([, v]) => (strict ? php.same(v, search) : php.eq(v, search))).map(([k]) => k);
    },
    array_merge(...arrays) {
      if (arrays.every((a) => Array.isArray(raw(a)))) return [].concat(...arrays.map(valuesOf));
      const out = {};
      let next = 0;
      for (const a of arrays) {
        for (const [k, v] of entriesOf(a)) setKey(out, typeof k === 'number' ? next++ : k, v);
      }
      return fromEntries(entriesOf(out), true);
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
      return fromEntries(preserveKeys ? part : renumber(part), true);
    },
    array_reverse(arr, preserveKeys) {
      const e = entriesOf(arr).reverse();
      return fromEntries(preserveKeys ? e : renumber(e), true);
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
      if (!isArrayLike(arr)) throw new TypeError('array_key_exists(): Argument #2 ($array) must be of type array, ' + typeName(arr) + ' given');
      const k = String(castKey(key));
      return Object.prototype.hasOwnProperty.call(arr, k) && !(k === 'length' && Array.isArray(raw(arr)));
    },
    array_count_values(arr) {
      const out = {};
      for (const v of valuesOf(arr)) {
        if (typeof v !== 'string' && !(typeof v === 'number' && isIntNumber(v))) continue; // PHP warns and skips the rest
        const k = castKey(v);
        setKey(out, k, (Object.prototype.hasOwnProperty.call(out, k) ? out[k] : 0) + 1);
      }
      return fromEntries(entriesOf(out), true);
    },
    array_column(rows, column, indexKey) {
      const useIndex = indexKey !== undefined && indexKey !== null;
      const out = useIndex ? {} : [];
      let next = 0; // the key a row without indexKey gets: one past the largest integer key so far, as PHP's []
      for (const row of valuesOf(rows)) {
        if (!isArrayLike(row)) continue;
        const value = column === null ? row : row[column];
        if (value === undefined) continue;
        if (!useIndex) { out.push(value); continue; }
        const key = row[indexKey] === undefined ? next : row[indexKey];
        setKey(out, key, value);
        if (/^(0|-?[1-9]\d*)$/.test(String(key))) next = Math.max(next, Number(key) + 1);
      }
      return out;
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
      return fromEntries(entriesOf(arr).map(([k, v]) => [castKey(v), k]), true);
    },
    array_combine(keys, values) {
      const k = valuesOf(keys);
      const v = valuesOf(values);
      if (k.length !== v.length) throw new Error('array_combine(): Argument #1 ($keys) and argument #2 ($values) must have the same number of elements');
      return fromEntries(k.map((key, i) => [castKey(php.strval(key)), v[i]]), true);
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
      if (isPlainObject(raw(arr))) {
        for (const v of values) {
          const next = nextIndex(arr);
          if (raw(arr) === arr) setKey(arr, next, v); else arr[next] = v;
        }
        return Object.keys(arr).length;
      }
      throw new TypeError('array_push(): Argument #1 ($array) must be of type array, ' + typeName(arr) + ' given');
    },
    array_pop(arr) {
      if (Array.isArray(arr)) { const v = arr.pop(); return v === undefined ? null : v; }
      if (isPlainObject(raw(arr))) {
        const keys = ownKeys(raw(arr));
        if (!keys.length) return null;
        const k = keys[keys.length - 1];
        const v = arr[k];
        // PHP gives the popped key out again only when it was the last one given
        const next = nextIndex(arr);
        Object.defineProperty(raw(arr), NEXT, { value: /^(0|-?[1-9]\d*)$/.test(k) && Number(k) === next - 1 ? next - 1 : next, writable: true, configurable: true });
        if (raw(arr) === arr) delKey(arr, k); else delete arr[k];
        return v;
      }
      throw new TypeError('array_pop(): Argument #1 ($array) must be of type array, ' + typeName(arr) + ' given');
    },
    array_shift(arr) {
      if (Array.isArray(arr)) { const v = arr.shift(); return v === undefined ? null : v; }
      if (isPlainObject(arr)) {
        const e = entriesOf(arr);
        if (!e.length) return null;
        relist(arr, [], e.slice(1));
        return e[0][1];
      }
      throw new TypeError('array_shift(): Argument #1 ($array) must be of type array, ' + typeName(arr) + ' given');
    },
    array_unshift(arr, ...values) {
      if (Array.isArray(arr)) return arr.unshift(...values);
      if (isPlainObject(arr)) {
        relist(arr, values, entriesOf(arr));
        return Object.keys(arr).length;
      }
      throw new TypeError('array_unshift(): Argument #1 ($array) must be of type array, ' + typeName(arr) + ' given');
    },
    sort(arr) {
      if (!isArrayLike(arr)) throw new TypeError('sort(): Argument #1 ($array) must be of type array, ' + typeName(arr) + ' given');
      relist(arr, valuesOf(arr).sort(php.cmp));
      return true;
    },
    rsort(arr) {
      if (!isArrayLike(arr)) throw new TypeError('rsort(): Argument #1 ($array) must be of type array, ' + typeName(arr) + ' given');
      relist(arr, valuesOf(arr).sort((a, b) => php.cmp(b, a)));
      return true;
    },
    usort(arr, cb) {
      if (!isArrayLike(arr)) throw new TypeError('usort(): Argument #1 ($array) must be of type array, ' + typeName(arr) + ' given');
      relist(arr, valuesOf(arr).sort((a, b) => php.intval(cb(a, b))));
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
      const lo = typeof min === 'number' ? Math.trunc(min) : php.intval(min);
      const hi = typeof max === 'number' ? Math.trunc(max) : php.intval(max);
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
    time() { return Math.floor(Date.now() / 1000); },

    // --- UI z-index manager
    z_index(layer, offset) {
      const st = zState();
      const key = String(layer === undefined ? 'base' : layer).trim().toLowerCase();
      if (!Object.prototype.hasOwnProperty.call(st.layers, key)) {
        throw new Error("Unknown z-index layer '" + layer + "'");
      }
      return st.layers[key] + (offset === undefined ? 0 : php.intval(offset));
    },
    z_index_next(layer) {
      const key = String(layer === undefined ? 'modal' : layer).trim().toLowerCase();
      const base = php.z_index(key, 0);
      const st = zState();
      const stack = st.stacks[key] || (st.stacks[key] = []);
      const next = (stack.length ? Math.max(...stack) : base) + 1;
      stack.push(next);
      return next;
    },
    z_index_current(layer) {
      const key = String(layer === undefined ? 'modal' : layer).trim().toLowerCase();
      const base = php.z_index(key, 0);
      const stack = zState().stacks[key];
      return stack && stack.length ? Math.max(...stack) : base;
    },
    z_index_release(layer, value) {
      const key = String(layer).trim().toLowerCase();
      php.z_index(key, 0);
      const stack = zState().stacks[key];
      if (!stack) return false;
      const idx = stack.indexOf(php.intval(value));
      if (idx === -1) return false;
      stack.splice(idx, 1);
      return true;
    },

    // --- Granular RBAC permissions
    is_allowed(permission) {
      const rawKey = String(permission === undefined || permission === null ? '' : permission).trim().toLowerCase();
      if (!rawKey) return false;
      const wanted = rawKey.split(/[|,]+/).map((s) => s.trim()).filter(Boolean);
      if (!wanted.length) return false;
      const grants = lynPermissions();
      for (let i = 0; i < wanted.length; i++) {
        const needle = wanted[i];
        for (let j = 0; j < grants.length; j++) {
          const g = String(grants[j] || '').trim().toLowerCase();
          if (!g) continue;
          if (g === '*' || g === needle) return true;
          if (g.endsWith('.*') && needle.startsWith(g.slice(0, -1))) return true;
          if (g.endsWith(':*') && needle.startsWith(g.slice(0, -1))) return true;
        }
      }
      return false;
    },
  };
})
