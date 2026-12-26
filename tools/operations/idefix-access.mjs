import { randomUUID } from 'node:crypto';
import { rename, unlink, writeFile } from 'node:fs/promises';

const paths = [
  'https://ide-mc.idefiks.net/auth/login',
  'https://ide-pimapi.idefiks.net/api/connector/product-category',
  'https://ide-omsapi.idefiks.net/api/shipment/connect/954/claim-list',
];

async function probe(url, request) {
  try {
    const response = await request(url, {
      method: 'GET', credentials: 'omit', redirect: 'manual', signal: AbortSignal.timeout(12000),
    });
    await response.body?.cancel();
    return response.status;
  } catch {
    return 0;
  }
}

export async function checkAccess(request = fetch) {
  const codes = await Promise.all(paths.map(url => probe(url, request)));
  const [panel, pim, oms] = codes;
  // HTTP reachability is never evidence of permission to write stock.
  const apiResponded = status => status === 401 || status === 200;
  let state = 'unknown';
  if (codes.some(code => code === 503 || code === 403)) state = 'blocked';
  else if (panel === 200 && apiResponded(pim) && apiResponded(oms)) state = 'reachable';
  return { checkedAt: new Date().toISOString(), panel, pim, oms, state };
}

if (import.meta.main) {
  const temp = '.status-' + randomUUID() + '.tmp';
  try {
    const result = await checkAccess();
    await writeFile(temp, JSON.stringify(result) + '\n', { mode: 0o600, flag: 'wx' });
    await rename(temp, 'status.json');
  } catch {
    await unlink(temp).catch(() => {});
    console.error('Cannot persist Idefix reachability status.');
    process.exitCode = 1;
  }
}
