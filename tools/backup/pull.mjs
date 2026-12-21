import {runRetention} from './retention.mjs';

// Manual invocations and legacy launchers only copy and verify.
try {
  await runRetention('--copy');
} catch (error) {
  console.error('Yedek kopyası tamamlanamadı.', error.code || 'CHECK_FAILED');
  process.exitCode=1;
}
