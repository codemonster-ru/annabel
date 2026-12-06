import assert from 'node:assert/strict';
import { createHash, createPrivateKey, createPublicKey, sign, verify } from 'node:crypto';
import { readFileSync } from 'node:fs';

// Public synthetic seed from RFC 8032 §7.1 TEST 1. Never an issuer key.
const seed = Buffer.from('9d61b19deffd5a60ba844af492ec2cc44449c5697b326919703bac031cae7f60', 'hex');
const pkcs8Prefix = Buffer.from('302e020100300506032b657004220420', 'hex');
const privateKey = createPrivateKey({ key: Buffer.concat([pkcs8Prefix, seed]), format: 'der', type: 'pkcs8' });
const publicKey = createPublicKey(privateKey);
const sha256 = value => createHash('sha256').update(value).digest('hex');

function canonical(value) {
  if (value === null || typeof value !== 'object') return JSON.stringify(value);
  if (Array.isArray(value)) return '[' + value.map(canonical).join(',') + ']';
  return '{' + Object.keys(value).sort().map(key => JSON.stringify(key) + ':' + canonical(value[key])).join(',') + '}';
}

const bytes = readFileSync(new URL('./license-request-vector.json', import.meta.url));
const envelope = JSON.parse(bytes);
const payload = canonical(envelope.signed);
const input = Buffer.from('ANNABEL-SIGNED-v1\n' + payload);
const signature = sign(null, input, privateKey);
const clientKey = publicKey.export({ format: 'jwk' }).x;
assert.equal(envelope.signed.clientKey, clientKey);
assert.equal(sha256(Buffer.from(clientKey, 'base64url')), '21fe31dfa154a261626bf854046fd2271b7bed4b6abe45aa58877ef47f9721b9');
assert.equal(sha256(payload), 'ac0b9e255284828279866deb809d3f75b7702b823f96beb769affeb1ee57a6d8');
assert.equal(sha256(input), '34154c97b3616042010980f2ed79c4ce2d6103c82615471598ea155072dcdf3c');
assert.equal(bytes.length, 653);
assert.equal(sha256(bytes), '5b187c4cdec97f5168cfb2fe390c0f2a005840aede50366b2af57a234f8321ed');
assert.equal(canonical(envelope), bytes.toString('utf8'));
assert.equal(signature.toString('base64url'), envelope.signatures[0].sig);
assert(verify(null, input, publicKey, signature));
assert(!verify(null, Buffer.from('other-role\n' + payload), publicKey, signature));
console.log('Independent Node Ed25519 request vector: PASS');
