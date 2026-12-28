#!/usr/bin/env node
// Self-test for the parity harness. No database and no real API needed.
//   node scripts/parity/selftest.mjs
//
// 1. Unit checks on differ.mjs (what is ignored, rounded, sorted, reported).
// 2. End-to-end: two local fake servers ("node" and "php") with crafted JSON,
//    compare.mjs run against them as a child process, outcome per request
//    checked, report and console output checked for leaked credentials.

import { execFile } from 'node:child_process';
import { randomBytes } from 'node:crypto';
import { mkdtempSync, readFileSync, writeFileSync, existsSync } from 'node:fs';
import { createServer } from 'node:http';
import { tmpdir } from 'node:os';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';
import { strict as assert } from 'node:assert';
import { compareResponses, diff, normalize } from './differ.mjs';

const HERE = dirname(fileURLToPath(import.meta.url));
const COMPARE = join(HERE, 'compare.mjs');

let passed = 0;
let failed = 0;
function check(name, fn) {
  try {
    fn();
    passed++;
    console.log(`ok    ${name}`);
  } catch (e) {
    failed++;
    console.log(`FAIL  ${name}\n      ${e.message.split('\n').join('\n      ')}`);
  }
}

// ------------------------------------------------------------ unit checks

check('ignored keys keep their presence and mask their values', () => {
  assert.deepEqual(normalize({ id: 1, x: { id: 2 }, n: null }), {
    id: '<ignored>',
    x: { id: '<ignored>' },
    n: null,
  });
});

check('volatile values differ without a diff', () => {
  const a = normalize({ id: 1, createdAt: 'a', uptimeSec: 5, v: 1 });
  const b = normalize({ id: 2, createdAt: 'b', uptimeSec: 99, v: 1 });
  assert.deepEqual(diff(a, b), []);
});

check('a key missing on one side is a diff even when ignored', () => {
  const d = diff(normalize({ id: 1 }), normalize({}));
  assert.equal(d.length, 1);
  assert.equal(d[0].path, 'id');
  assert.equal(d[0].b, '<missing>');
});

check('null versus a value is a diff even for an ignored key', () => {
  const d = diff(normalize({ id: null }), normalize({ id: 3 }));
  assert.equal(d.length, 1);
  assert.equal(d[0].path, 'id');
});

check('numbers are compared at 2dp', () => {
  assert.deepEqual(diff(normalize({ v: 1.234 }), normalize({ v: 1.231 })), []);
  const d = diff(normalize({ v: 1.234 }), normalize({ v: 1.236 }));
  assert.equal(d.length, 1);
  assert.equal(d[0].path, 'v');
  assert.equal(d[0].a, 1.23);
  assert.equal(d[0].b, 1.24);
});

check('arrays of objects are order-sensitive unless sortBy is set', () => {
  const a = [{ employeeCode: 'EITF001' }, { employeeCode: 'EITF002' }];
  const b = [{ employeeCode: 'EITF002' }, { employeeCode: 'EITF001' }];
  assert.ok(diff(normalize(a), normalize(b)).length > 0);
  assert.deepEqual(diff(normalize(a, { sortBy: 'employeeCode' }), normalize(b, { sortBy: 'employeeCode' })), []);
});

check('array length difference and element paths are reported', () => {
  const d = diff(normalize({ items: [{ name: 'a' }, { name: 'b' }] }), normalize({ items: [{ name: 'a' }, { name: 'c' }] }));
  assert.deepEqual(d.map((x) => x.path), ['items[1].name']);
  const len = diff(normalize({ items: [1, 2, 3] }), normalize({ items: [1] }));
  assert.ok(len.some((x) => x.path === 'items.length' && x.a === 3 && x.b === 1));
});

check('type change is a diff ("1" versus 1)', () => {
  assert.equal(diff(normalize({ v: '1' }), normalize({ v: 1 })).length, 1);
});

check('extra key on one side is reported with <missing> on the other', () => {
  const d = diff(normalize({ a: 1, extra: 2 }), normalize({ a: 1 }));
  assert.equal(d.length, 1);
  assert.equal(d[0].path, 'extra');
  assert.equal(d[0].b, '<missing>');
});

check('compareResponses: status and content-type differences', () => {
  const r = compareResponses(
    { status: 200, contentType: 'application/json; charset=utf-8', text: '{"a":1}' },
    { status: 500, contentType: 'text/html', text: '{"a":1}' }
  );
  assert.equal(r.equal, false);
  assert.ok(r.diffs.some((d) => d.path === '<status>'));
  assert.ok(r.diffs.some((d) => d.path === '<content-type>'));
});

check('compareResponses: JSON on one side only is a body diff', () => {
  const r = compareResponses(
    { status: 200, contentType: 'application/json', text: '{"a":1}' },
    { status: 200, contentType: 'application/json', text: '<html>oops</html>' }
  );
  assert.ok(r.diffs.some((d) => d.path === '<body>'));
});

check('compareResponses: CSV reports the first differing line', () => {
  const r = compareResponses(
    { status: 200, contentType: 'text/csv', text: 'a,b\n1,2\n' },
    { status: 200, contentType: 'text/csv; charset=utf-8', text: 'a,b\n1,3\n' }
  );
  assert.equal(r.kind, 'text');
  assert.deepEqual(r.diffs.map((d) => d.path), ['<line 2>']);
});

check('compareResponses: binary bodies are not compared byte for byte, filename is', () => {
  const ct = 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet';
  const same = compareResponses(
    { status: 200, contentType: ct, disposition: 'attachment; filename="r.xlsx"', text: 'PK-one' },
    { status: 200, contentType: ct, disposition: 'attachment; filename="r.xlsx"', text: 'PK-two-longer' }
  );
  assert.equal(same.kind, 'binary');
  assert.equal(same.equal, true);
  const renamed = compareResponses(
    { status: 200, contentType: ct, disposition: 'attachment; filename="r.xlsx"', text: 'x' },
    { status: 200, contentType: ct, disposition: 'attachment; filename="s.xlsx"', text: 'x' }
  );
  assert.deepEqual(renamed.diffs.map((d) => d.path), ['<filename>']);
});

// ------------------------------------------------------- fake backends

// Random per run: nothing secret is hard-coded, and the report must not contain them.
const CREDS = {
  admin: { id: `adm-${randomBytes(4).toString('hex')}`, pw: randomBytes(12).toString('hex') },
  employee: { id: `emp-${randomBytes(4).toString('hex')}`, pw: randomBytes(12).toString('hex') },
};

function fakeBackend(side) {
  return createServer(async (req, res) => {
    const url = new URL(req.url, 'http://fake');
    const p = url.pathname;
    const send = (status, body, type = 'application/json') => {
      res.writeHead(status, { 'content-type': type });
      res.end(typeof body === 'string' ? body : JSON.stringify(body));
    };
    const json = (status, obj) => send(status, obj);

    let raw = '';
    for await (const chunk of req) raw += chunk;

    if (req.method === 'POST' && p === '/api/v1/auth/login') {
      let body = {};
      try {
        body = JSON.parse(raw);
      } catch {
        /* ignore */
      }
      if (body.identifier === CREDS.admin.id && body.password === CREDS.admin.pw) {
        return json(200, { accessToken: `${side}-admin-token`, user: { id: 'u1' } });
      }
      if (body.identifier === CREDS.employee.id && body.password === CREDS.employee.pw) {
        return json(200, { accessToken: `${side}-employee-token`, user: { id: 'u2' } });
      }
      return json(401, { message: 'Invalid User ID/Email or Password.' });
    }

    const auth = req.headers.authorization || '';
    const validToken = auth === `Bearer ${side}-admin-token` || auth === `Bearer ${side}-employee-token`;

    switch (p) {
      case '/api/v1/health':
        return json(200, { status: 'ok', uptimeSec: Math.floor(Math.random() * 1000), ts: new Date().toISOString() });
      case '/api/v1/items': {
        const a = [
          { id: 'a1', employeeCode: 'EITF001', name: 'Alpha', amount: 5 },
          { id: 'a2', employeeCode: 'EITF002', name: 'Bravo', amount: 10.004 },
        ];
        const b = [
          { id: 'b2', employeeCode: 'EITF002', name: 'Bravo', amount: 10.0 },
          { id: 'b1', employeeCode: 'EITF001', name: 'Alpha', amount: 5 },
        ];
        return json(200, { total: 2, items: side === 'node' ? a : b });
      }
      case '/api/v1/rounding':
        return json(200, { value: side === 'node' ? 1.234 : 1.231 });
      case '/api/v1/rounding-fail':
        return json(200, { value: side === 'node' ? 1.234 : 1.236 });
      case '/api/v1/presence':
        return json(
          200,
          side === 'node'
            ? { id: 'x', createdAt: '2026-01-01', n: null, keep: 'k', extraNode: 1 }
            : { id: 'y', createdAt: '2030-01-01', n: 'set', keep: 'k', extraPhp: 1 }
        );
      case '/api/v1/status-mismatch':
        return side === 'node' ? json(200, { ok: true }) : json(500, { message: 'boom' });
      case '/api/v1/csv':
        return send(200, side === 'node' ? 'a,b\n1,2\n' : 'a,b\n1,3\n', 'text/csv; charset=utf-8');
      default:
        break;
    }
    if (p === '/api/v1/xlsx-filename') {
      res.writeHead(200, {
        'content-type': 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        'content-disposition': `attachment; filename="${side === 'node' ? 'report.xlsx' : 'other.xlsx'}"`,
      });
      return res.end('PK-same');
    }
    if (p === '/api/v1/xlsx') {
      res.writeHead(200, {
        'content-type': 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        'content-disposition': 'attachment; filename="report.xlsx"',
      });
      return res.end(`PK-${side}-bytes`);
    }
    if (p === '/api/v1/private') {
      return validToken ? json(200, { ok: true }) : json(401, { message: 'Unauthorized' });
    }
    if (p === '/api/v1/list') {
      return json(200, { items: [{ id: `${side}-row`, code: 'C1' }] });
    }
    if (p.startsWith('/api/v1/by-code/')) {
      return json(200, { code: decodeURIComponent(p.slice('/api/v1/by-code/'.length)), ok: true });
    }
    return json(404, { message: 'Not Found' });
  });
}

const listen = (server) =>
  new Promise((resolve) => server.listen(0, '127.0.0.1', () => resolve(`http://127.0.0.1:${server.address().port}/api/v1`)));

// ------------------------------------------------------------ request list

const REQUESTS = {
  captures: [{ from: 'list', path: 'items.0.code', as: 'firstCode' }],
  requests: [
    { name: 'health', tag: 'health', path: '/health', auth: 'none' },
    { name: 'items.sorted', tag: 'data', path: '/items', sortBy: 'employeeCode' },
    { name: 'items.unsorted', tag: 'data', path: '/items' },
    { name: 'rounding', tag: 'data', path: '/rounding' },
    { name: 'rounding-fail', tag: 'data', path: '/rounding-fail' },
    { name: 'presence', tag: 'data', path: '/presence' },
    { name: 'status-mismatch', tag: 'data', path: '/status-mismatch' },
    { name: 'csv', tag: 'data', path: '/csv' },
    { name: 'xlsx', tag: 'data', path: '/xlsx', auth: 'none' },
    { name: 'xlsx-filename', tag: 'data', path: '/xlsx-filename', auth: 'none' },
    { name: 'private', tag: 'auth', path: '/private' },
    { name: 'employee.private', tag: 'auth', path: '/private', auth: 'employee' },
    { name: 'list', tag: 'data', path: '/list' },
    { name: 'capture.code', tag: 'data', path: '/by-code/{{firstCode}}' },
    { name: 'capture.unresolved', tag: 'data', path: '/by-code/{{nothingHere}}' },
    { name: 'not-found', tag: 'data', path: '/does-not-exist', auth: 'none' },
  ],
};

const EXPECTED = {
  health: 'PASS',
  'items.sorted': 'PASS', // per-request sortBy makes the reversed order match; ids ignored; 10.004 ~ 10.00
  'items.unsorted': 'FAIL', // same data without sortBy: order differs
  rounding: 'PASS',
  'rounding-fail': 'FAIL',
  presence: 'FAIL',
  'status-mismatch': 'FAIL',
  csv: 'FAIL',
  xlsx: 'PASS',
  'xlsx-filename': 'FAIL',
  private: 'PASS',
  'employee.private': 'PASS',
  list: 'PASS',
  'capture.code': 'PASS',
  'capture.unresolved': 'SKIP',
  'not-found': 'PASS',
};

// ------------------------------------------------------------------ run

function runCompare(args, env) {
  return new Promise((resolve) => {
    execFile(process.execPath, [COMPARE, ...args], { env, timeout: 90000, maxBuffer: 8 * 1024 * 1024 }, (err, stdout, stderr) => {
      const code = err ? (typeof err.code === 'number' ? err.code : 2) : 0;
      resolve({ code, stdout, stderr });
    });
  });
}

// Child env: inherit everything except PARITY_* (so a developer's own exported
// values cannot leak into the test), then apply the test's values.
function baseEnv(extra = {}) {
  const env = {};
  for (const [k, v] of Object.entries(process.env)) {
    if (!k.startsWith('PARITY_')) env[k] = v;
  }
  return { ...env, ...extra };
}

async function main() {
  const nodeSrv = fakeBackend('node');
  const phpSrv = fakeBackend('php');
  const nodeBase = await listen(nodeSrv);
  const phpBase = await listen(phpSrv);

  const dir = mkdtempSync(join(tmpdir(), 'parity-selftest-'));
  const reqFile = join(dir, 'requests.json');
  writeFileSync(reqFile, JSON.stringify(REQUESTS, null, 2));
  const reportFile = join(dir, 'report.md');

  const env = baseEnv({
    PARITY_USER: CREDS.admin.id,
    PARITY_PASS: CREDS.admin.pw,
    PARITY_EMP_USER: CREDS.employee.id,
    PARITY_EMP_PASS: CREDS.employee.pw,
  });

  try {
    // Full run: must exit 1 because of the intended FAILs.
    const full = await runCompare(['--requests', reqFile, '--base-node', nodeBase, '--base-php', phpBase, '--report', reportFile], env);
    const statuses = {};
    for (const line of full.stdout.split('\n')) {
      const m = /^(PASS|FAIL|SKIP|ERROR)\s+\[[^\]]*\]\s+(\S+)/.exec(line);
      if (m) statuses[m[2]] = m[1];
    }
    check('full run exits 1 when a request FAILs', () => assert.equal(full.code, 1, `exit ${full.code}\n${full.stderr}`));
    for (const [name, want] of Object.entries(EXPECTED)) {
      check(`request "${name}" is ${want}`, () => assert.equal(statuses[name], want, `got ${statuses[name]}`));
    }
    check('summary line printed', () => assert.match(full.stdout, /Total \d+: PASS \d+, FAIL \d+, ERROR \d+, SKIP \d+/));

    const report = readFileSync(reportFile, 'utf8');
    check('report lists the differing paths', () => {
      for (const needle of ['items[0].employeeCode', '<line 2>', '<status>', '<filename>', 'extraNode', 'extraPhp']) {
        assert.ok(report.includes(needle), `missing ${needle} in report`);
      }
    });
    check('report shows the differing values side by side', () => {
      assert.match(report, /\| `n` \| null \| "set" \|/);
    });
    check('volatile values (id, createdAt, uptimeSec, ts) are not reported as diffs', () => {
      const diffSection = report.split('## Differences')[1].split('## Skipped')[0];
      for (const key of ['`id`', '`createdAt`', '`uptimeSec`', '`ts`']) {
        assert.ok(!diffSection.includes(key), `${key} wrongly reported`);
      }
    });
    check('report does not contain credentials or tokens', () => {
      for (const secret of [CREDS.admin.pw, CREDS.employee.pw, CREDS.admin.id, 'node-admin-token', 'php-admin-token']) {
        assert.ok(!report.includes(secret), 'secret leaked into report');
        assert.ok(!full.stdout.includes(secret) && !full.stderr.includes(secret), 'secret leaked into console');
      }
    });

    // Scoped run: only tag "health" and exit 0.
    const scoped = await runCompare(['--requests', reqFile, '--base-node', nodeBase, '--base-php', phpBase, '--only', 'health', '--report', join(dir, 'r2.md')], env);
    check('--only health exits 0 when all selected requests PASS', () => assert.equal(scoped.code, 0, `exit ${scoped.code}\n${scoped.stdout}`));
    check('--only health runs only the health request', () => assert.match(scoped.stdout, /Total 1: PASS 1/));

    // Missing credentials: admin requests are skipped, not failed.
    const noCreds = await runCompare(['--requests', reqFile, '--base-node', nodeBase, '--base-php', phpBase, '--only', 'health', '--report', join(dir, 'r3.md')], baseEnv({ PARITY_USER: '', PARITY_PASS: '' }));
    check('health still runs without credentials', () => assert.equal(noCreds.code, 0, `exit ${noCreds.code}\n${noCreds.stderr}`));

    // Bad login aborts with exit 2 and does not echo the password.
    const wrongPw = `wrong-${randomBytes(6).toString('hex')}`;
    const badLogin = await runCompare(['--requests', reqFile, '--base-node', nodeBase, '--base-php', phpBase, '--report', join(dir, 'r4.md')], baseEnv({ PARITY_USER: CREDS.admin.id, PARITY_PASS: wrongPw }));
    check('wrong credentials exit 2', () => assert.equal(badLogin.code, 2));
    check('wrong credentials are not echoed', () => assert.ok(!(badLogin.stdout + badLogin.stderr).includes(wrongPw)));

    // Write mode guards.
    const writeNoFlag = await runCompare(['--write', '--base-node', nodeBase, '--base-php', phpBase, '--report', join(dir, 'r5.md')], env);
    check('--write without PARITY_ALLOW_WRITE=1 is refused (exit 2)', () => assert.equal(writeNoFlag.code, 2));
    const writeSame = await runCompare(['--write', '--base-node', nodeBase, '--base-php', nodeBase, '--report', join(dir, 'r6.md')], baseEnv({ ...env, PARITY_ALLOW_WRITE: '1' }));
    check('--write refuses when both backends share one base URL (exit 2)', () => assert.equal(writeSame.code, 2));

    // Unknown option is a usage error.
    const badArg = await runCompare(['--nope'], env);
    check('unknown argument exits 2', () => assert.equal(badArg.code, 2));

    // The real core and write lists must load (validation runs before any network call).
    const realList = await runCompare(['--base-node', nodeBase, '--base-php', nodeBase, '--only', 'no-such-tag', '--report', join(dir, 'r7.md')], env);
    check('real core list loads (unknown --only tag exits 2 before any network call)', () => assert.equal(realList.code, 2, realList.stderr));
    check('test report file was written', () => assert.ok(existsSync(reportFile)));
  } finally {
    nodeSrv.close();
    phpSrv.close();
  }

  console.log(`\nselftest: ${passed} passed, ${failed} failed`);
  process.exitCode = failed ? 1 : 0;
}

main().catch((e) => {
  console.error(e);
  process.exitCode = 1;
});
