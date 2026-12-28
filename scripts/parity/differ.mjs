// Normalisation and diff logic for the Node-vs-PHP parity harness.
// No dependencies. Node 20+.

// Keys whose VALUES are volatile between runs. The key must still be present
// on both sides (presence is compared); only non-null values are masked.
export const DEFAULT_IGNORE_KEYS = [
  'id',
  'requestId',
  'timestamp',
  'createdAt',
  'updatedAt',
  'ts',
  'uptimeSec',
  'memoryMb',
  'accessToken',
  'refreshToken',
  'expiresAt',
];

export const IGNORED = '<ignored>';
export const MISSING = '<missing>';

const isPlainObject = (v) => v !== null && typeof v === 'object' && !Array.isArray(v);

/**
 * Normalise a parsed JSON value before diffing.
 * @param {unknown} value
 * @param {{ignoreKeys?: Set<string>|string[], sortBy?: string|null, decimals?: number}} opts
 */
export function normalize(value, opts = {}) {
  const ignore = new Set(opts.ignoreKeys ?? DEFAULT_IGNORE_KEYS);
  const sortBy = opts.sortBy ?? null;
  const decimals = opts.decimals ?? 2;
  const factor = 10 ** decimals;

  const walk = (v) => {
    if (typeof v === 'number') {
      return Number.isFinite(v) ? Math.round(v * factor) / factor : v;
    }
    if (Array.isArray(v)) {
      let out = v.map(walk);
      if (sortBy && out.length && out.every((e) => isPlainObject(e) && e[sortBy] !== undefined)) {
        out = out
          .map((e) => ({ e, s: String(e[sortBy]), j: JSON.stringify(e) }))
          .sort((x, y) => (x.s < y.s ? -1 : x.s > y.s ? 1 : x.j < y.j ? -1 : x.j > y.j ? 1 : 0))
          .map((x) => x.e);
      }
      return out;
    }
    if (isPlainObject(v)) {
      const out = {};
      for (const k of Object.keys(v)) {
        const child = v[k];
        if (ignore.has(k)) {
          out[k] = child === null || child === undefined ? child : IGNORED;
        } else {
          out[k] = walk(child);
        }
      }
      return out;
    }
    return v;
  };
  return walk(value);
}

const join = (base, key) => (base ? `${base}.${key}` : key);

/**
 * Deep diff of two normalised values. Returns [{path, a, b}].
 * Paths look like `items[0].employeeCode`. A key present on one side only
 * is reported with MISSING on the other side.
 */
export function diff(a, b, path = '') {
  const out = [];
  const here = path || '$';

  if (isPlainObject(a) && isPlainObject(b)) {
    const keys = [...new Set([...Object.keys(a), ...Object.keys(b)])].sort();
    for (const k of keys) {
      const p = join(path, k);
      const inA = Object.prototype.hasOwnProperty.call(a, k);
      const inB = Object.prototype.hasOwnProperty.call(b, k);
      if (!inA) out.push({ path: p, a: MISSING, b: b[k] });
      else if (!inB) out.push({ path: p, a: a[k], b: MISSING });
      else out.push(...diff(a[k], b[k], p));
    }
    return out;
  }

  if (Array.isArray(a) && Array.isArray(b)) {
    if (a.length !== b.length) {
      out.push({ path: `${here}.length`, a: a.length, b: b.length });
    }
    const n = Math.min(a.length, b.length);
    for (let i = 0; i < n; i++) {
      out.push(...diff(a[i], b[i], `${path}[${i}]`));
    }
    return out;
  }

  if (!Object.is(a, b)) {
    out.push({ path: here, a, b });
  }
  return out;
}

/** Mime type without parameters, lower-cased. */
export function mimeOf(contentType) {
  return String(contentType || '').split(';')[0].trim().toLowerCase();
}

const isJsonMime = (m) => m === 'application/json' || m.endsWith('+json');

/**
 * Compare two HTTP responses.
 * @param {{status:number, contentType:string, disposition?:string, text:string}} A
 * @param {{status:number, contentType:string, disposition?:string, text:string}} B
 * @param {object} opts  passed to normalize (ignoreKeys, sortBy, decimals)
 * @returns {{equal:boolean, kind:string, diffs:Array<{path,a,b}>}}
 */
export function compareResponses(A, B, opts = {}) {
  const diffs = [];
  if (A.status !== B.status) diffs.push({ path: '<status>', a: A.status, b: B.status });

  const mA = mimeOf(A.contentType);
  const mB = mimeOf(B.contentType);
  if (mA !== mB) diffs.push({ path: '<content-type>', a: mA || '(none)', b: mB || '(none)' });

  let kind;
  if (isJsonMime(mA) || isJsonMime(mB) || (!mA && !mB && looksJson(A.text) && looksJson(B.text))) {
    kind = 'json';
    const pa = tryParse(A.text);
    const pb = tryParse(B.text);
    if (pa.ok && pb.ok) {
      diffs.push(...diff(normalize(pa.value, opts), normalize(pb.value, opts)));
    } else if (!pa.ok && !pb.ok) {
      if (A.text.trim() !== B.text.trim()) diffs.push({ path: '<body>', a: snip(A.text), b: snip(B.text) });
    } else {
      diffs.push({ path: '<body>', a: pa.ok ? '(json)' : snip(A.text), b: pb.ok ? '(json)' : snip(B.text) });
    }
  } else if (mA.startsWith('text/') || mB.startsWith('text/')) {
    kind = 'text';
    const la = A.text.replace(/\r\n/g, '\n').trimEnd().split('\n');
    const lb = B.text.replace(/\r\n/g, '\n').trimEnd().split('\n');
    if (la.length !== lb.length) diffs.push({ path: '<lines>', a: la.length, b: lb.length });
    const n = Math.min(la.length, lb.length);
    for (let i = 0; i < n; i++) {
      if (la[i] !== lb[i]) {
        diffs.push({ path: `<line ${i + 1}>`, a: snip(la[i]), b: snip(lb[i]) });
        break; // first differing line is enough to locate it
      }
    }
  } else {
    // Binary (xlsx, pdf, ...): zip/pdf bytes carry timestamps, so only the
    // disposition filename is compared here (status and content-type are above).
    kind = 'binary';
    const dA = filenameOf(A.disposition);
    const dB = filenameOf(B.disposition);
    if (dA !== dB) diffs.push({ path: '<filename>', a: dA ?? '(none)', b: dB ?? '(none)' });
  }
  return { equal: diffs.length === 0, kind, diffs };
}

function looksJson(t) {
  const s = String(t).trim();
  return s.startsWith('{') || s.startsWith('[');
}

function tryParse(text) {
  if (text === '' || text === undefined) return { ok: true, value: null };
  try {
    return { ok: true, value: JSON.parse(text) };
  } catch {
    return { ok: false };
  }
}

function filenameOf(disposition) {
  if (!disposition) return null;
  const m = /filename\*?=(?:UTF-8'')?"?([^";]+)"?/i.exec(disposition);
  return m ? m[1].trim() : null;
}

export function snip(v, max = 160) {
  const s = typeof v === 'string' ? v : JSON.stringify(v);
  if (s === undefined) return 'undefined';
  return s.length > max ? `${s.slice(0, max)}...` : s;
}
