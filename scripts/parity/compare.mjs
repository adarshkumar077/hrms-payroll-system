#!/usr/bin/env node
// Node (NestJS, apps/api) vs PHP (Laravel, apps/api-php) parity runner.
//
// Sends every request in the list to both backends with each backend's own
// Bearer token, diffs status codes and bodies after normalisation, prints a
// PASS/FAIL line per request and writes scripts/parity/report.md.
//
// Exit codes: 0 all PASS (SKIP is not a failure), 1 any FAIL or ERROR,
// 2 usage, login or configuration problem.
//
// See scripts/parity/README.md for env vars and how to read the report.

import { existsSync, mkdirSync, readFileSync, writeFileSync } from 'node:fs';
import { dirname, join, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';
import { DEFAULT_IGNORE_KEYS, MISSING, compareResponses, snip } from './differ.mjs';

const HERE = dirname(fileURLToPath(import.meta.url));
const DEFAULT_NODE = 'http://localhost:3001/api/v1';
const DEFAULT_PHP = 'http://localhost:8000/api/v1';

class UsageError extends Error {}

function usage() {
  return `Usage: node scripts/parity/compare.mjs [options]

  --requests <file>     request list (default: requests.core.json next to this script)
  --write               also run requests.write.json (needs PARITY_ALLOW_WRITE=1)
  --only <tags>         comma-separated module tags to run, e.g. health,payroll
  --base-node <url>     Node API base incl. /api/v1 (default ${DEFAULT_NODE})
  --base-php <url>      PHP API base incl. /api/v1 (default ${DEFAULT_PHP})
  --ignore <keys>       extra comma-separated keys to mask (added to the defaults)
  --sort-by <key>       sort arrays of objects by this key before diffing
  --report <file>       report path (default: scripts/parity/report.md)
  --timeout <ms>        per-request timeout (default 30000)
  --help                show this text

Env: PARITY_USER, PARITY_PASS (admin/HR/SA pass), PARITY_EMP_USER, PARITY_EMP_PASS
(employee pass), PARITY_BASE_NODE, PARITY_BASE_PHP, PARITY_IGNORE_KEYS,
PARITY_ALLOW_WRITE=1 (required for --write).`;
}

function parseArgs(argv) {
  const a = {
    requests: null,
    write: false,
    only: null,
    baseNode: process.env.PARITY_BASE_NODE || DEFAULT_NODE,
    basePhp: process.env.PARITY_BASE_PHP || DEFAULT_PHP,
    ignore: [],
    sortBy: null,
    report: join(HERE, 'report.md'),
    timeout: 30000,
    help: false,
  };
  const takeValue = (flag, i) => {
    const v = argv[i + 1];
    if (v === undefined || v.startsWith('--')) throw new UsageError(`${flag} needs a value`);
    return v;
  };
  for (let i = 0; i < argv.length; i++) {
    const f = argv[i];
    switch (f) {
      case '--help':
      case '-h':
        a.help = true;
        break;
      case '--write':
        a.write = true;
        break;
      case '--requests':
        a.requests = takeValue(f, i++);
        break;
      case '--only':
        a.only = takeValue(f, i++).split(',').map((s) => s.trim()).filter(Boolean);
        break;
      case '--base-node':
        a.baseNode = takeValue(f, i++);
        break;
      case '--base-php':
        a.basePhp = takeValue(f, i++);
        break;
      case '--ignore':
        a.ignore.push(...takeValue(f, i++).split(',').map((s) => s.trim()).filter(Boolean));
        break;
      case '--sort-by':
        a.sortBy = takeValue(f, i++);
        break;
      case '--report':
        a.report = resolve(takeValue(f, i++));
        break;
      case '--timeout':
        a.timeout = Number(takeValue(f, i++));
        if (!Number.isFinite(a.timeout) || a.timeout <= 0) throw new UsageError('--timeout must be a positive number');
        break;
      default:
        throw new UsageError(`unknown argument: ${f}`);
    }
  }
  return a;
}

const stripSlash = (u) => String(u).replace(/\/+$/, '');

function loadRequestFile(file) {
  if (!existsSync(file)) throw new UsageError(`request file not found: ${file}`);
  let doc;
  try {
    doc = JSON.parse(readFileSync(file, 'utf8'));
  } catch (e) {
    throw new UsageError(`request file is not valid JSON: ${file} (${e.message})`);
  }
  const list = Array.isArray(doc) ? doc : doc.requests;
  if (!Array.isArray(list)) throw new UsageError(`${file}: expected "requests" array`);
  const captures = Array.isArray(doc) ? [] : doc.captures ?? [];
  const names = new Set();
  for (const r of list) {
    if (!r.name || !r.path) throw new UsageError(`${file}: every request needs "name" and "path"`);
    if (names.has(r.name)) throw new UsageError(`${file}: duplicate request name "${r.name}"`);
    names.add(r.name);
    r.method = (r.method || 'GET').toUpperCase();
    r.auth = r.auth || 'admin';
    r.tag = r.tag || 'untagged';
    if (!['admin', 'employee', 'none'].includes(r.auth)) {
      throw new UsageError(`${file}: request "${r.name}" has unknown auth "${r.auth}"`);
    }
  }
  for (const c of captures) {
    if (!c.from || !c.path || !c.as) throw new UsageError(`${file}: capture needs "from", "path" and "as"`);
    if (!names.has(c.from)) throw new UsageError(`${file}: capture "${c.as}" reads unknown request "${c.from}"`);
  }
  return { list, captures };
}

// ---------------------------------------------------------------- HTTP

async function send(base, method, path, { query, body, token, timeout }) {
  const url = new URL(stripSlash(base) + path);
  for (const [k, v] of Object.entries(query || {})) {
    if (v !== undefined && v !== null) url.searchParams.set(k, String(v));
  }
  const headers = { accept: 'application/json, text/csv, text/html, */*;q=0.5' };
  if (token) headers.authorization = `Bearer ${token}`;
  let payload;
  if (body !== undefined) {
    headers['content-type'] = 'application/json';
    payload = JSON.stringify(body);
  }
  const res = await fetch(url, {
    method,
    headers,
    body: payload,
    redirect: 'manual',
    signal: AbortSignal.timeout(timeout),
  });
  const text = await res.text();
  return {
    status: res.status,
    contentType: res.headers.get('content-type') || '',
    disposition: res.headers.get('content-disposition') || '',
    text,
  };
}

async function sendSafe(...args) {
  try {
    return { ok: true, res: await send(...args) };
  } catch (e) {
    const cause = e?.cause?.code || e?.cause?.message || e?.name || 'error';
    return { ok: false, error: `${e.message} (${cause})` };
  }
}

// ---------------------------------------------------------- placeholders

const PH = /\{\{\s*([A-Za-z_][A-Za-z0-9_]*)\s*\}\}/g;

class UnresolvedError extends Error {}

function fill(str, vars) {
  return String(str).replace(PH, (_, name) => {
    if (!Object.prototype.hasOwnProperty.call(vars, name)) throw new UnresolvedError(name);
    return encodeURIComponent(String(vars[name]));
  });
}

// Strings that are exactly one placeholder keep the captured type (number stays number).
function fillDeep(v, vars) {
  if (typeof v === 'string') {
    const whole = /^\{\{\s*([A-Za-z_][A-Za-z0-9_]*)\s*\}\}$/.exec(v);
    if (whole) {
      if (!Object.prototype.hasOwnProperty.call(vars, whole[1])) throw new UnresolvedError(whole[1]);
      return vars[whole[1]];
    }
    return String(v).replace(PH, (_, name) => {
      if (!Object.prototype.hasOwnProperty.call(vars, name)) throw new UnresolvedError(name);
      return String(vars[name]);
    });
  }
  if (Array.isArray(v)) return v.map((x) => fillDeep(x, vars));
  if (v && typeof v === 'object') {
    const out = {};
    for (const [k, x] of Object.entries(v)) out[k] = fillDeep(x, vars);
    return out;
  }
  return v;
}

// Dotted path lookup. Numeric segments index arrays. `match` filters an array first.
function extract(root, pathExpr, match) {
  let cur = root;
  if (match && Array.isArray(cur)) {
    cur = cur.filter((item) => item && Object.entries(match).every(([k, v]) => item[k] === v));
  }
  for (const seg of pathExpr.split('.').filter(Boolean)) {
    if (cur === null || cur === undefined) return undefined;
    cur = Array.isArray(cur) && /^\d+$/.test(seg) ? cur[Number(seg)] : cur[seg];
  }
  return cur;
}

// ----------------------------------------------------------------- report

// Strings are shown quoted so "null" (text) and null (JSON) look different.
const cell = (v) => {
  let s;
  if (v === MISSING) s = MISSING;
  else if (typeof v === 'string') s = snip(JSON.stringify(v), 160);
  else s = snip(v, 160);
  return s.replace(/\|/g, '\\|').replace(/\n/g, ' ');
};

function buildReport(ctx) {
  const { results, meta } = ctx;
  const count = (s) => results.filter((r) => r.status === s).length;
  const lines = [];
  lines.push('# Node vs PHP parity report', '');
  lines.push(`Generated: ${new Date().toISOString()}`);
  lines.push(`Node base: ${meta.baseNode}`);
  lines.push(`PHP base: ${meta.basePhp}`);
  lines.push(`Lists: ${meta.lists.join(', ')}${meta.only ? ` (only tags: ${meta.only.join(', ')})` : ''}`);
  lines.push(`Credentials: admin ${meta.hasAdmin ? 'configured' : 'NOT configured'}, employee ${meta.hasEmployee ? 'configured' : 'NOT configured'} (values never recorded)`);
  lines.push(`Masked keys: ${meta.ignoreKeys.join(', ')}`);
  lines.push(`Array sort key: ${meta.sortBy || 'none'}; numbers rounded to 2dp`, '');
  lines.push(`**Totals:** ${results.length} run, ${count('PASS')} PASS, ${count('FAIL')} FAIL, ${count('ERROR')} ERROR, ${count('SKIP')} SKIP`, '');

  lines.push('## Summary', '');
  lines.push('| Result | Tag | Request | Node | PHP | Diffs |');
  lines.push('|---|---|---|---|---|---|');
  for (const r of results) {
    lines.push(`| ${r.status} | ${r.tag} | ${r.name} | ${r.nodeStatus ?? '-'} | ${r.phpStatus ?? '-'} | ${r.diffs?.length ?? '-'} |`);
  }
  lines.push('');

  const bad = results.filter((r) => r.status === 'FAIL' || r.status === 'ERROR');
  lines.push('## Differences', '');
  if (!bad.length) lines.push('No FAIL or ERROR results.', '');
  for (const r of bad) {
    lines.push(`### ${r.name} (${r.tag}): ${r.status}`, '');
    lines.push(`${r.method} \`${r.path}\` as \`${r.auth}\``, '');
    if (r.status === 'ERROR') {
      lines.push(`- Node: ${r.nodeError ? `request error: ${r.nodeError}` : `HTTP ${r.nodeStatus}`}`);
      lines.push(`- PHP: ${r.phpError ? `request error: ${r.phpError}` : `HTTP ${r.phpStatus}`}`, '');
    }
    if (r.diffs?.length) {
      lines.push('| Path | Node | PHP |', '|---|---|---|');
      for (const d of r.diffs) lines.push(`| \`${d.path}\` | ${cell(d.a)} | ${cell(d.b)} |`);
      lines.push('');
    }
  }

  const skipped = results.filter((r) => r.status === 'SKIP');
  if (skipped.length) {
    lines.push('## Skipped', '');
    for (const r of skipped) lines.push(`- ${r.name}: ${r.note}`);
    lines.push('');
  }
  return lines.join('\n');
}

// ------------------------------------------------------------------- main

async function main() {
  let args;
  try {
    args = parseArgs(process.argv.slice(2));
  } catch (e) {
    console.error(e.message);
    console.error(usage());
    return 2;
  }
  if (args.help) {
    console.log(usage());
    return 0;
  }

  const listFiles = [args.requests ? resolve(args.requests) : join(HERE, 'requests.core.json')];
  if (args.write) {
    if (process.env.PARITY_ALLOW_WRITE !== '1') {
      console.error('--write refused: set PARITY_ALLOW_WRITE=1 (write checks mutate data).');
      return 2;
    }
    if (stripSlash(args.baseNode) === stripSlash(args.basePhp)) {
      console.error('--write refused: both backends point at the same base URL. Write checks must run against two COPIES of the database, one per backend.');
      return 2;
    }
    listFiles.push(join(HERE, 'requests.write.json'));
    console.warn('WRITE MODE: mutating requests will run on BOTH backends.');
    console.warn('Confirm Node and PHP use separate COPIES of the database, never the real one.');
  }

  let requests;
  let captures;
  try {
    requests = [];
    captures = [];
    for (const f of listFiles) {
      const loaded = loadRequestFile(f);
      requests.push(...loaded.list);
      captures.push(...loaded.captures);
    }
  } catch (e) {
    if (e instanceof UsageError) {
      console.error(e.message);
      return 2;
    }
    throw e;
  }
  const names = new Set(requests.map((r) => r.name));
  if (names.size !== requests.length) {
    console.error('duplicate request names across the request lists');
    return 2;
  }

  const onlySet = args.only ? new Set(args.only) : null;
  if (onlySet && !requests.some((r) => onlySet.has(r.tag))) {
    console.error(`no requests match --only ${args.only.join(',')}`);
    return 2;
  }

  const ignoreKeys = [
    ...new Set([
      ...DEFAULT_IGNORE_KEYS,
      ...args.ignore,
      ...(process.env.PARITY_IGNORE_KEYS || '').split(',').map((s) => s.trim()).filter(Boolean),
    ]),
  ];

  // ---- login on both backends with the same credentials
  const creds = {
    admin: { id: process.env.PARITY_USER, pw: process.env.PARITY_PASS },
    employee: { id: process.env.PARITY_EMP_USER, pw: process.env.PARITY_EMP_PASS },
  };
  const sides = {
    node: { label: 'Node', base: args.baseNode, token: {}, vars: {} },
    php: { label: 'PHP', base: args.basePhp, token: {}, vars: {} },
  };
  const hasAdmin = Boolean(creds.admin.id && creds.admin.pw);
  const hasEmployee = Boolean(creds.employee.id && creds.employee.pw);
  if (!hasAdmin) console.warn('PARITY_USER/PARITY_PASS not set: admin-auth requests will be SKIPPED.');
  if (!hasEmployee) console.warn('PARITY_EMP_USER/PARITY_EMP_PASS not set: employee-auth requests will be SKIPPED.');

  for (const [role, c] of Object.entries(creds)) {
    if (!c.id || !c.pw) continue;
    for (const side of Object.values(sides)) {
      const r = await sendSafe(side.base, 'POST', '/auth/login', {
        body: { identifier: c.id, password: c.pw },
        timeout: args.timeout,
      });
      if (!r.ok) {
        console.error(`${side.label}: login (${role}) could not reach ${side.base}: ${r.error}`);
        return 2;
      }
      const json = safeJson(r.res.text);
      if (r.res.status < 200 || r.res.status >= 300 || !json?.accessToken) {
        console.error(`${side.label}: login (${role}) failed with HTTP ${r.res.status} (credentials and base URL checked, body not printed)`);
        return 2;
      }
      side.token[role] = json.accessToken;
      console.log(`${side.label}: logged in as ${role}`);
    }
  }

  // ---- run
  const captureSources = new Set(captures.map((c) => c.from));
  const results = [];
  for (const req of requests) {
    const selected = !onlySet || onlySet.has(req.tag);
    if (!selected && !captureSources.has(req.name)) continue;
    const result = await runOne(req, { sides, creds, args, ignoreKeys, captures });
    if (selected) {
      results.push(result);
      logResult(result);
    }
  }

  // ---- report and exit code
  const report = buildReport({
    results,
    meta: {
      baseNode: args.baseNode,
      basePhp: args.basePhp,
      lists: listFiles.map((f) => f.replace(`${HERE}/`, '')),
      only: args.only,
      hasAdmin,
      hasEmployee,
      ignoreKeys,
      sortBy: args.sortBy,
    },
  });
  mkdirSync(dirname(args.report), { recursive: true });
  writeFileSync(args.report, report + '\n');

  const count = (s) => results.filter((r) => r.status === s).length;
  console.log('');
  console.log(`Total ${results.length}: PASS ${count('PASS')}, FAIL ${count('FAIL')}, ERROR ${count('ERROR')}, SKIP ${count('SKIP')}`);
  console.log(`Report: ${args.report}`);
  return count('FAIL') + count('ERROR') > 0 ? 1 : 0;
}

function safeJson(text) {
  try {
    return JSON.parse(text);
  } catch {
    return undefined;
  }
}

function skipResult(req, note) {
  return { name: req.name, tag: req.tag, method: req.method, path: req.path, auth: req.auth, status: 'SKIP', note, diffs: [] };
}

async function runOne(req, ctx) {
  const { sides, creds, args, ignoreKeys, captures } = ctx;

  // Resolve placeholders and auth per side.
  const prepared = {};
  for (const [key, side] of Object.entries(sides)) {
    if (req.auth !== 'none' && !side.token[req.auth]) {
      return skipResult(req, `no ${req.auth} credentials`);
    }
    try {
      prepared[key] = {
        path: fill(req.path, side.vars),
        query: Object.fromEntries(
          Object.entries(req.query || {}).map(([k, v]) => [k, typeof v === 'string' ? fill(v, side.vars) : v])
        ),
        body: req.body === undefined ? undefined : fillDeep(req.body, side.vars),
        token: req.auth === 'none' ? null : side.token[req.auth],
      };
    } catch (e) {
      if (e instanceof UnresolvedError) return skipResult(req, `unresolved placeholder {{${e.message}}} (earlier request failed or was skipped)`);
      throw e;
    }
  }

  const responses = {};
  const errors = {};
  for (const [key, side] of Object.entries(sides)) {
    const p = prepared[key];
    const r = await sendSafe(side.base, req.method, p.path, {
      query: p.query,
      body: p.body,
      token: p.token,
      timeout: args.timeout,
    });
    if (r.ok) responses[key] = r.res;
    else errors[key] = r.error;
  }

  let result;
  if (errors.node || errors.php) {
    result = {
      name: req.name, tag: req.tag, method: req.method, path: prepared.node.path, auth: req.auth,
      status: 'ERROR', nodeStatus: responses.node?.status, phpStatus: responses.php?.status,
      nodeError: errors.node, phpError: errors.php, diffs: [],
    };
  } else {
    const sortBy = req.sortBy ?? args.sortBy ?? null;
    const ignore = [...new Set([...ignoreKeys, ...(req.ignore || [])])];
    const cmp = compareResponses(responses.node, responses.php, { ignoreKeys: ignore, sortBy });
    result = {
      name: req.name, tag: req.tag, method: req.method, path: prepared.node.path, auth: req.auth,
      status: cmp.equal ? 'PASS' : 'FAIL', nodeStatus: responses.node.status, phpStatus: responses.php.status,
      kind: cmp.kind, diffs: cmp.diffs,
    };
  }

  // Captures: pull values out of successful JSON responses, per side.
  for (const c of captures.filter((x) => x.from === req.name)) {
    for (const [key, side] of Object.entries(sides)) {
      const res = responses[key];
      delete side.vars[c.as];
      if (!res || res.status < 200 || res.status >= 300) continue;
      const json = safeJson(res.text);
      if (json === undefined) continue;
      const v = extract(json, c.path, c.match);
      if (v === null || typeof v === 'string' || typeof v === 'number' || typeof v === 'boolean') {
        if (v !== null) side.vars[c.as] = v;
      }
    }
  }
  return result;
}

function logResult(r) {
  const tag = `[${r.tag}]`.padEnd(16);
  if (r.status === 'SKIP') {
    console.log(`SKIP  ${tag} ${r.name}  ${r.note}`);
    return;
  }
  if (r.status === 'PASS') {
    console.log(`PASS  ${tag} ${r.name}  (${r.nodeStatus})`);
    return;
  }
  if (r.status === 'ERROR') {
    console.log(`ERROR ${tag} ${r.name}  node=${r.nodeStatus ?? r.nodeError} php=${r.phpStatus ?? r.phpError}`);
    return;
  }
  console.log(`FAIL  ${tag} ${r.name}  node=${r.nodeStatus} php=${r.phpStatus}  ${r.diffs.length} diff(s)`);
  for (const d of r.diffs.slice(0, 3)) console.log(`        ${d.path}: node=${snip(d.a, 80)} php=${snip(d.b, 80)}`);
  if (r.diffs.length > 3) console.log(`        ... see report for the rest`);
}

main().then(
  (code) => {
    process.exitCode = code;
  },
  (err) => {
    console.error(err?.stack || err);
    process.exitCode = 2;
  }
);
