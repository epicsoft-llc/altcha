// Both editions side by side with one secret: the Docker image's service in-process, the PHP edition in PHP's built-in
// server. Challenges of either verify in the other, the widget's solver solves the PHP edition's challenges, and both
// answer the same requests alike - refusals, widget files, mails. Needs PHP on the PATH, or its path in PHP_BINARY:
//
//   node --test php/tests/interop.test.mjs

import assert from 'node:assert/strict';
import { spawn } from 'node:child_process';
import fs from 'node:fs';
import net from 'node:net';
import path from 'node:path';
import { after, before, test } from 'node:test';
import { fileURLToPath } from 'node:url';
import { TEST_SECRET, createSite, solve, startService, startSmtpSink, tempDir } from '../../test/helpers.js';

const PHP_ROOT = fileURLToPath(new URL('../', import.meta.url));
const ORIGIN = 'https://example.com';
const SITE = { name: 'example', origins: [ORIGIN], recipient: 'office@example.com', subjectPrefix: '[example.com]' };

let node;
let php;
let phpProcess;
let phpLog = '';
let nodeSink;
let phpSink;
let dir;

function freePort() {
  return new Promise((resolve) => {
    const server = net.createServer();
    server.listen(0, '127.0.0.1', () => {
      const { port } = server.address();
      server.close(() => resolve(port));
    });
  });
}

async function waitForPort(port) {
  for (let attempt = 0; attempt < 100; attempt++) {
    const open = await new Promise((resolve) => {
      const socket = net.connect(port, '127.0.0.1', () => {
        socket.end();
        resolve(true);
      });
      socket.on('error', () => resolve(false));
    });
    if (open) {
      return;
    }
    await new Promise((resolve) => setTimeout(resolve, 50));
  }
  throw new Error(`the PHP edition did not start: ${phpLog}`);
}

before(async () => {
  nodeSink = await startSmtpSink();
  phpSink = await startSmtpSink();
  node = await startService({
    SMTP_HOST: '127.0.0.1',
    SMTP_PORT: String(nodeSink.port),
    SMTP_SECURITY: 'none',
    SMTP_FROM: 'forms@example.com',
    SMTP_FROM_NAME: 'Forms',
    RATE_CHALLENGE_PER_IP: '0',
    RATE_SUBMIT_PER_IP: '0',
  });
  assert.equal((await createSite(node, SITE)).status, 201);

  dir = tempDir();
  fs.writeFileSync(path.join(dir, 'config.json'), JSON.stringify({
    secret: TEST_SECRET,
    altcha: { cost: 1, counterMin: 1, counterMax: 20 },
    rate: { challengePerIp: 0, submitPerIp: 0 },
    mail: { transport: 'smtp', from: 'forms@example.com', fromName: 'Forms', host: '127.0.0.1', port: phpSink.port, security: 'none' },
    sites: [SITE],
  }));
  fs.writeFileSync(path.join(dir, 'altcha-config.php'),
    "<?php return json_decode((string) file_get_contents(__DIR__ . '/config.json'), true, 512, JSON_THROW_ON_ERROR);\n");
  const port = await freePort();
  phpProcess = spawn(process.env.PHP_BINARY || 'php', ['-S', `127.0.0.1:${port}`, '-t', path.join(PHP_ROOT, 'public'), path.join(PHP_ROOT, 'public', 'index.php')], {
    env: { ...process.env, ALTCHA_CONFIG: path.join(dir, 'altcha-config.php') },
  });
  phpProcess.stdout.on('data', (chunk) => { phpLog += chunk; });
  phpProcess.stderr.on('data', (chunk) => { phpLog += chunk; });
  await waitForPort(port);
  php = { base: `http://127.0.0.1:${port}` };
});

after(async () => {
  phpProcess?.kill();
  await node?.close();
  await nodeSink?.close();
  await phpSink?.close();
  if (dir) {
    fs.rmSync(dir, { recursive: true, force: true });
  }
});

async function challenge(edition) {
  const response = await fetch(`${edition.base}/challenge`, { headers: { Origin: ORIGIN } });
  assert.equal(response.status, 200, phpLog);
  return response.json();
}

function post(edition, route, body, headers = {}) {
  return fetch(`${edition.base}${route}`, {
    method: 'POST',
    headers: { Origin: ORIGIN, 'Content-Type': 'application/json', ...headers },
    body: typeof body === 'string' ? body : JSON.stringify(body),
  });
}

async function answer(response) {
  return { status: response.status, body: await response.text() };
}

// headers and text of a mail the sink received; the time of arrival differs by nature
function readMail(message) {
  const raw = message.data.join('\r\n');
  const [head, body] = raw.split('\r\n\r\n');
  const headers = {};
  for (const line of head.replace(/\r\n[ \t]+/g, ' ').split('\r\n')) {
    const at = line.indexOf(':');
    headers[line.slice(0, at).toLowerCase()] = line.slice(at + 1).trim()
      .replace(/\?=\s+=\?/g, '?==?')
      .replace(/=\?UTF-8\?B\?([A-Za-z0-9+/=]*)\?=/g, (_, text) => Buffer.from(text, 'base64').toString('utf8'));
  }
  delete headers.date;
  delete headers['message-id'];
  const text = Buffer.from(body.replace(/\s+/g, ''), 'base64').toString('utf8').replace(/^Received: .*$/m, 'Received: -');
  return { headers, text };
}

test('the widget solves a challenge of the PHP edition, which mails the form', async () => {
  const altcha = await solve(await challenge(php));

  const response = await post(php, '/submit', { altcha, name: 'Ada', email: 'ada@example.org', message: 'Hello' });

  assert.deepEqual(await response.json(), { ok: true });
  assert.equal(phpSink.messages.length, 1);
});

test('a challenge of either edition verifies in the other', async () => {
  for (const [issuer, verifier] of [[node, php], [php, node]]) {
    const altcha = await solve(await challenge(issuer));
    const response = await post(verifier, '/verify', { altcha });
    assert.deepEqual(await response.json(), { ok: true, verified: true, site: 'example' });
  }
});

test('both editions mail the same message', async () => {
  const fields = { name: 'Ada Lovelace', email: 'ada@example.org', subject: 'Grüße aus Tiflis', message: 'Line one\nLine two\n.dot' };
  const before = { node: nodeSink.messages.length, php: phpSink.messages.length };

  for (const edition of [node, php]) {
    const response = await post(edition, '/submit', { altcha: await solve(await challenge(edition)), ...fields });
    assert.equal(response.status, 200);
  }

  const fromNode = readMail(nodeSink.messages[before.node]);
  const fromPhp = readMail(phpSink.messages[before.php]);
  assert.deepEqual(fromPhp, fromNode);
  assert.equal(fromPhp.headers.subject, '[example.com] Grüße aus Tiflis');
});

test('both editions refuse alike', async () => {
  const tampered = (altcha) => {
    const payload = JSON.parse(Buffer.from(altcha, 'base64').toString('utf8'));
    payload.challenge.parameters.data.site = 'other';
    return Buffer.from(JSON.stringify(payload)).toString('base64');
  };
  const cases = [
    ['an unknown origin', (edition) => fetch(`${edition.base}/challenge`, { headers: { Origin: 'https://evil.example.org' } })],
    ['no solution', (edition) => post(edition, '/verify', { name: 'x' })],
    ['a solution it cannot read', (edition) => post(edition, '/verify', { altcha: 'bm90IEpTT04=' })],
    ['altered parameters', async (edition) => post(edition, '/verify', { altcha: tampered(await solve(await challenge(edition))) })],
    ['a solution spent before', async (edition) => {
      const altcha = await solve(await challenge(edition));
      await post(edition, '/verify', { altcha });
      return post(edition, '/verify', { altcha });
    }],
    ['broken JSON', (edition) => post(edition, '/verify', '{"altcha":')],
    ['a multipart form', (edition) => post(edition, '/verify', '--x--\r\n', { 'Content-Type': 'multipart/form-data; boundary=x' })],
    ['a newsletter sign-up without a list', (edition) => post(edition, '/subscribe', { email: 'ada@example.org' })],
    ['an unknown route', (edition) => fetch(`${edition.base}/nothing`)],
  ];
  for (const [name, send] of cases) {
    assert.deepEqual(await answer(await send(php)), await answer(await send(node)), name);
  }

  const preflight = async (edition) => {
    const response = await fetch(`${edition.base}/submit`, { method: 'OPTIONS', headers: { Origin: ORIGIN } });
    const names = ['access-control-allow-origin', 'access-control-allow-methods', 'access-control-allow-headers', 'access-control-max-age', 'vary'];
    return [response.status, ...names.map((name) => response.headers.get(name))];
  };
  assert.deepEqual(await preflight(php), await preflight(node));
});

test('both editions serve the same widget files', async () => {
  for (const route of ['/widget.csp.js', '/widget.js', '/widget.i18n.js', '/widget.css', '/i18n/de.js', '/i18n/ka.js']) {
    const read = async (edition) => {
      const response = await fetch(`${edition.base}${route}`);
      const names = ['content-type', 'etag', 'cache-control', 'access-control-allow-origin', 'cross-origin-resource-policy'];
      return [response.status, ...names.map((name) => response.headers.get(name)), Buffer.from(await response.arrayBuffer()).toString('base64')];
    };
    assert.deepEqual(await read(php), await read(node), route);
  }
});
