/**
 * Copyright (c) 2026 Pronovix and contributors
 *
 * For the full copyright and license information, please view
 * the LICENSE.md file that was distributed with this source code.
 *
 * @see https://github.com/Pronovix/skills/blob/main/LICENSE.md
 */

import assert from 'node:assert/strict';
import { spawnSync } from 'node:child_process';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const __dirname = path.dirname(fileURLToPath(import.meta.url));
const repoRoot = path.resolve(__dirname, '../..');
const validatorScript = path.join(repoRoot, 'skills/docs/mermaid/scripts/validate-mermaid.mjs');

const tempRoot = fs.mkdtempSync(path.join(os.tmpdir(), 'mermaid-provision-smoke-'));
try {
  const coldCacheDir = path.join(tempRoot, 'cold-cache');
  const consumerDir = path.join(tempRoot, 'consumer-repo');
  fs.mkdirSync(consumerDir);

  const manifestPath = path.join(consumerDir, 'package.json');
  const lockPath = path.join(consumerDir, 'package-lock.json');
  const manifestContent = '{"name":"consumer","private":true}\n';
  const lockContent = '{"name":"consumer","lockfileVersion":3}\n';
  fs.writeFileSync(manifestPath, manifestContent);
  fs.writeFileSync(lockPath, lockContent);

  const mdPath = path.join(consumerDir, 'architecture.md');
  fs.writeFileSync(
    mdPath,
    [
      '# Cold Start Smoke Test',
      '',
      '```mermaid',
      'flowchart TD',
      '  A[Cold Cache] --> B[Provisioned]',
      '```',
      '',
    ].join('\n'),
  );

  const env = { ...process.env };
  delete env.MERMAID_VALIDATOR_CACHE_DIR;

  const res = spawnSync(process.execPath, [validatorScript, '--cache-dir', coldCacheDir, mdPath], {
    encoding: 'utf8',
    cwd: consumerDir,
    env,
  });

  assert.equal(res.status, 0, `Expected exit 0, got ${res.status}\nstderr: ${res.stderr}\nstdout: ${res.stdout}`);
  assert.match(res.stdout, /1 Mermaid block/i);

  const validatorManifest = JSON.parse(
    fs.readFileSync(path.join(repoRoot, 'skills/docs/mermaid/scripts/package.json'), 'utf8'),
  );
  const mermaidPkg = JSON.parse(fs.readFileSync(path.join(coldCacheDir, 'node_modules/mermaid/package.json'), 'utf8'));
  const jsdomPkg = JSON.parse(fs.readFileSync(path.join(coldCacheDir, 'node_modules/jsdom/package.json'), 'utf8'));
  assert.equal(mermaidPkg.version, validatorManifest.dependencies.mermaid);
  assert.equal(jsdomPkg.version, validatorManifest.dependencies.jsdom);

  assert.equal(fs.readFileSync(manifestPath, 'utf8'), manifestContent);
  assert.equal(fs.readFileSync(lockPath, 'utf8'), lockContent);
  assert.equal(fs.existsSync(path.join(consumerDir, 'node_modules')), false);

  process.stdout.write('ok - cold-start provisioning smoke test passed\n');
} finally {
  fs.rmSync(tempRoot, { recursive: true, force: true });
}
