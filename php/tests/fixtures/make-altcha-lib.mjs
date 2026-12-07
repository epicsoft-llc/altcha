// Writes altcha-lib.json: challenges created and solved by altcha-lib exactly as the Docker image does it (src/altcha.js),
// one per algorithm and one without a key signature. AltchaTest checks that the PHP edition derives the same keys and
// accepts the solutions. Run from the repository root after an update of altcha-lib: node php/tests/fixtures/make-altcha-lib.mjs

import crypto from 'node:crypto';
import fs from 'node:fs';
import { createChallenge, solveChallenge } from 'altcha-lib';
import { deriveKey as pbkdf2 } from 'altcha-lib/algorithms/pbkdf2';
import { deriveKey as sha } from 'altcha-lib/algorithms/sha';
import { ALGORITHMS } from '../../../src/config.js';

// a fixture, not a secret
const SECRET = 'fixture-secret-0123456789-0123456789-abcdef';
// 2100-01-01: the fixtures do not expire
const EXPIRES_AT = 4102444800;

function subkey(secret, purpose) {
  return crypto.createHmac('sha256', secret).update('altcha-service/' + purpose).digest('hex');
}

async function fixture(algorithm, withKeySignature) {
  const deriveKey = algorithm.startsWith('PBKDF2/') ? pbkdf2 : sha;
  const challenge = await createChallenge({
    algorithm,
    cost: 5000,
    counter: crypto.randomInt(2, 10),
    deriveKey,
    expiresAt: EXPIRES_AT,
    data: { site: 'example' },
    hmacSignatureSecret: subkey(SECRET, 'challenge-signature'),
    ...(withKeySignature ? { hmacKeySignatureSecret: subkey(SECRET, 'key-signature') } : {}),
  });
  const solution = await solveChallenge({ challenge, deriveKey });
  return { algorithm, secret: SECRET, challenge, solution: { counter: solution.counter, derivedKey: solution.derivedKey } };
}

const fixtures = {
  library: JSON.parse(fs.readFileSync(new URL('../../../node_modules/altcha-lib/package.json', import.meta.url), 'utf8')).version,
  subkeys: { secret: SECRET, challengeSignature: subkey(SECRET, 'challenge-signature'), keySignature: subkey(SECRET, 'key-signature') },
  challenges: [],
};
for (const algorithm of ALGORITHMS) {
  fixtures.challenges.push(await fixture(algorithm, true));
}
fixtures.challenges.push(await fixture('PBKDF2/SHA-256', false));
fs.writeFileSync(new URL('altcha-lib.json', import.meta.url), JSON.stringify(fixtures, null, 2) + '\n');
console.log(`altcha-lib.json: ${fixtures.challenges.length} challenges of altcha-lib ${fixtures.library}`);
