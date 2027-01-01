import fs from 'node:fs/promises';
import path from 'node:path';
import {randomUUID} from 'node:crypto';
import {constants} from 'node:fs';
import {isDeepStrictEqual} from 'node:util';

import {archiveName, atomicJson, fileDigest, openSource, sha, snapshots, validateManifest} from './replica.mjs';
import {recovery} from './recovery-key.mjs';
import {verifyWebCopy} from './web-companion.mjs';

const week = 7 * 24 * 60 * 60 * 1000;

function requireValid(condition, code) {
  if (!condition) throw Object.assign(new Error(code), {code});
}

// Trust only a receipt kept on the PC. A replaced file or a different disk
// invalidates it, even when the replacement preserves the original write time.
export async function fingerprint(file) {
  try {
    const stat = await fs.lstat(file, {bigint:true});
    requireValid(stat.isFile(), 'NOT_REGULAR_FILE');
    return [stat.dev, stat.ino, stat.size, stat.birthtimeNs, stat.mtimeNs, stat.ctimeNs].join(':');
  } catch (error) {
    if (error.code === 'ENOENT') return null;
    throw error;
  }
}

async function requireDirectory(dir) {
  const stat = await fs.lstat(dir);
  requireValid(stat.isDirectory() && !stat.isSymbolicLink(), 'INVALID_DIRECTORY');
}

async function readManifest(file, name) {
  const raw = await fs.readFile(file);
  const manifest = JSON.parse(raw.toString('utf8'));
  requireValid(Number.isSafeInteger(manifest?.bytes) && manifest.bytes > 0 &&
    manifest.recovery?.envelope && Array.isArray(manifest.parts), 'INVALID_MANIFEST');
  validateManifest(manifest, {name, bytes:manifest.bytes});
  return {manifest, sha256:sha(raw), bytes:raw.length};
}

async function verify(file, bytes, sha256) {
  requireValid((await fs.stat(file)).size === bytes, 'SIZE_MISMATCH');
  requireValid(await fileDigest(file) === sha256, 'HASH_MISMATCH');
}

// Stage and read back each new copy before publishing it. Existing archives,
// legacy part files, and old verification records are never overwritten.
export async function publish(source, target, bytes, sha256) {
  const staged = target + '.' + randomUUID() + '.partial';
  await fs.copyFile(source, staged, constants.COPYFILE_EXCL);
  const output = await fs.open(staged, 'r+');
  try {
    await output.sync();
  } finally {
    await output.close();
  }
  await verify(staged, bytes, sha256);
  requireValid(await fingerprint(target) === null, 'DESTINATION_CHANGED');
  await fs.rename(staged, target);
}

async function syncPair(local, external, name, receipt) {
  const source = path.join(local, name);
  const target = path.join(external, name);
  const files = [source, source + '.transport.json', target, target + '.transport.json'];
  const stamps = () => Promise.all(files.map(fingerprint));
  const before = await stamps();
  requireValid(before[0] && before[1], 'INCOMPLETE_LOCAL_PAIR');
  const age = Date.now() - Date.parse(receipt?.verifiedAt);
  if (before.every(Boolean) && age >= 0 && age < week && isDeepStrictEqual(receipt?.stamps, before)) {
    return receipt;
  }

  const {manifest, bytes, sha256} = await readManifest(files[1], name);
  if (before[3]) {
    // Older copies may use PHP's escaped slashes or different indentation.
    const previous = await readManifest(files[3], name);
    requireValid(isDeepStrictEqual(previous.manifest, manifest), 'MANIFEST_CONFLICT');
  }
  await verify(source, manifest.bytes, manifest.sha256);
  if (before[2]) await verify(target, manifest.bytes, manifest.sha256);
  else await publish(source, target, manifest.bytes, manifest.sha256);
  if (!before[3]) await publish(files[1], files[3], bytes, sha256);

  const after = await stamps();
  requireValid(after.every((stamp, index) => stamp && (!before[index] || before[index] === stamp)),
    'CHANGED_DURING_VERIFY');
  return {verifiedAt:new Date().toISOString(), bytes:manifest.bytes, sha256:manifest.sha256,
    manifestSha256:sha256, stamps:after};
}

async function syncWeb(local,external,name) {
  const src=path.join(local,name),out=path.join(external,name);
  const present=await fingerprint(src+'.web');
  const onDisk=await fingerprint(out+'.web');
  const receipt=await fingerprint(src+'.checked.json')
    ? JSON.parse(await fs.readFile(src+'.checked.json','utf8')) : null;
  if(!present&&!onDisk&&!receipt?.web)return null;
  requireValid(present&&receipt?.file===name&&receipt.state==='verified'&&receipt.web,'MISSING_WEB_COPY');
  const web=receipt.web;
  await verifyWebCopy(src+'.web',web);
  if(!onDisk)await publish(src+'.web',out+'.web',web.bytes,web.sha256);
  await verifyWebCopy(out+'.web',web);
  return web;
}

async function readReceipts(file) {
  try {
    const record = JSON.parse(await fs.readFile(file, 'utf8'));
    if (record?.version === 1 && record.receipts && typeof record.receipts === 'object') return record.receipts;
  } catch (error) {
    if (error.code !== 'ENOENT' && !(error instanceof SyntaxError)) throw error;
  }
  return {};
}

// The PC is the source, even for sets already retired from the hosting account.
export async function syncExternalArchive(local, external) {
  await requireDirectory(local);
  await fs.mkdir(external, {recursive:true});
  await requireDirectory(external);
  const report = path.join(local, 'external-sync.json');
  const receipts = await readReceipts(report);
  const archives = (await fs.readdir(local)).filter(name => archiveName.test(name)).sort().reverse();
  const state = {version:1, startedAt:new Date().toISOString(), state:'running',
    archives:archives.length, verified:0, reused:0, failures:[], receipts};
  await atomicJson(report, state);
  for (const name of archives) {
    const previous = receipts[name];
    try {
      const receipt = await syncPair(local, external, name, receipts[name]);
      const web=await syncWeb(local,external,name);
      if(web)receipt.web=web;
      if (receipt === receipts[name]) state.reused++;
      receipts[name] = receipt;
      state.verified++;
    } catch (error) {
      delete receipts[name];
      state.failures.push({file:name, code:error.code || 'VERIFICATION_FAILED'});
    }
    // Preserve progress when the user disconnects the drive mid-transfer.
    if (previous !== receipts[name]) await atomicJson(report, state);
  }
  state.state = state.verified && !state.failures.length ? 'verified' : 'failed';
  state.checkedAt = new Date().toISOString();
  await atomicJson(report, state);
  return state;
}

// Preserve the existing read-only remote inspection command. Ordinary USB
// synchronization requires neither an internet connection nor a cPanel token.
async function inspectRemote() {
  const archives = (await snapshots(await openSource())).length;
  console.log(JSON.stringify({archives, protected:Math.min(archives, 7)}));
}

async function main(drive) {
  if (drive === '--inspect') return inspectRemote();
  requireValid(/^[A-Za-z]:\\$/.test(drive), 'INVALID_DRIVE');
  requireValid(path.parse(recovery).root.toLowerCase() !== drive.toLowerCase(), 'SAME_DRIVE');
  const result = await syncExternalArchive(recovery, path.join(drive, 'Omnigo-Yedekleri'));
  const {state, archives, verified, reused, failures} = result;
  console.log(JSON.stringify({state, archives, verified, reused, failed:failures.length}));
  if (state !== 'verified') process.exitCode = 1;
}

if (import.meta.main) {
  main(process.argv[2]).catch(error => {
    console.error('External archive failed:', error.code || 'SYNC_ERROR');
    process.exitCode = 1;
  });
}
