import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs/promises';
import {createHash} from 'node:crypto';
import path from 'node:path';
import os from 'node:os';
import {syncExternalArchive} from '../tools/backup/external-archive.mjs';

const name = 'portal-20261201-010000-1234abcd.ogbackup';
const second = 'portal-20261202-010000-1234abcd.ogbackup';
const contents = Buffer.from('synthetic archive');
const sha256 = createHash('sha256').update(contents).digest('hex');

async function fixture() {
  const dir = await fs.mkdtemp(path.join(os.tmpdir(), 'omnigo-external-sync-'));
  const local = path.join(dir, 'local');
  const external = path.join(dir, 'external');
  await fs.mkdir(local);
  await fs.mkdir(external);
  return {local, external, run:() => syncExternalArchive(local, external)};
}

async function pair(dir, file, indent = 0) {
  const manifest = {file, state:'verified', format:2, bytes:contents.length, sha256,
    recovery:{algorithm:'RSA-OAEP-SHA1', envelope:'test'},
    parts:[{file:file + '.part-000000.json', bytes:contents.length, sha256}]};
  await fs.writeFile(path.join(dir, file), contents);
  await fs.writeFile(path.join(dir, file + '.transport.json'), JSON.stringify(manifest, null, indent));
}

test('Copies all local sets offline and reuses verified pairs without rewriting files', async () => {
  const {local, external, run} = await fixture();
  await pair(local, name);
  await pair(local, second);
  const first = await run();
  assert.equal(first.state, 'verified');
  assert.equal(first.verified, 2);
  assert.equal(first.reused, 0);
  assert.equal((await fs.readdir(external)).length, 4);
  assert.deepEqual(await fs.readFile(path.join(external, name)), contents);
  assert.deepEqual(await fs.readFile(path.join(external, second + '.transport.json')),
    await fs.readFile(path.join(local, second + '.transport.json')));
  assert.equal((await run()).reused, 2);
  first.receipts[name].verifiedAt = '2020-01-01T00:00:00Z';
  await fs.writeFile(path.join(local, 'external-sync.json'), JSON.stringify(first));
  const refreshed = await run();
  assert.equal(refreshed.reused, 1);
  assert.equal(refreshed.verified, 2);
});

test('Keeps previous manifests, verification receipts and historical transport files intact', async () => {
  const {local, external, run} = await fixture();
  await pair(local, name);
  await pair(external, name, 2);
  await fs.writeFile(path.join(external, name + '.verified.json'), 'old receipt');
  await fs.writeFile(path.join(external, name + '.part-000000.json'), 'old transport');
  const list = async () => Promise.all((await fs.readdir(external)).sort().map(async file => {
    const filename = path.join(external, file);
    const st = await fs.stat(filename, {bigint:true});
    return [file, st.ino, st.mtimeNs, await fs.readFile(filename)];
  }));
  const before = await list();
  assert.equal((await run()).verified, 1);
  assert.deepEqual(await list(), before);
});

test('A same-size external corruption never gets overwritten or reported as verified', async () => {
  const {local, external, run} = await fixture();
  await pair(local, name);
  await run();
  const bad = Buffer.alloc(contents.length, 0);
  const file = path.join(external, name);
  await fs.writeFile(file, bad);
  await fs.utimes(file, new Date(0), new Date(0));
  const result = await run();
  assert.equal(result.state, 'failed');
  assert.equal(result.failures[0].code, 'HASH_MISMATCH');
  assert.equal(result.receipts[name], undefined);
  assert.deepEqual(await fs.readFile(file), bad);
});

test('Missing manifests and damaged local copies are excluded without blocking healthy sets', async () => {
  const {local, external, run} = await fixture();
  const third = 'portal-20261203-010000-1234abcd.ogbackup';
  await pair(local, name);
  await pair(local, second);
  await fs.writeFile(path.join(local, second), 'damaged');
  await fs.writeFile(path.join(local, third), contents);
  const result = await run();
  assert.equal(result.state, 'failed');
  assert.equal(result.verified, 1);
  assert.deepEqual(result.failures.map(x => x.code).sort(), ['INCOMPLETE_LOCAL_PAIR', 'SIZE_MISMATCH']);
  assert.deepEqual((await fs.readdir(external)).sort(), [name, name + '.transport.json']);
});
