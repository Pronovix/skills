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
import test from 'node:test';
import { fileURLToPath } from 'node:url';

const __dirname = path.dirname(fileURLToPath(import.meta.url));
const repoRoot = path.resolve(__dirname, '../..');
const validatorScript = path.join(repoRoot, 'skills/docs/mermaid/scripts/validate-mermaid.mjs');
const VALID_FLOWCHART = '```mermaid\nflowchart TD\n  A --> B\n```\n';

const cacheDir = process.env.MERMAID_VALIDATOR_CACHE_DIR;
if (!cacheDir) {
  console.error('MERMAID_VALIDATOR_CACHE_DIR must be set to a pre-populated cache directory for offline tests.');
  process.exit(1);
}

function runValidator(args, options = {}) {
  return spawnSync(process.execPath, [validatorScript, ...args], {
    encoding: 'utf8',
    env: {
      ...process.env,
      MERMAID_VALIDATOR_CACHE_DIR: cacheDir,
      ...(options.env ?? {}),
    },
    cwd: options.cwd ?? repoRoot,
  });
}

function withTempDir(fn) {
  const dir = fs.mkdtempSync(path.join(os.tmpdir(), 'mermaid-cli-test-'));
  try {
    return fn(dir);
  } finally {
    fs.rmSync(dir, { recursive: true, force: true });
  }
}

test('validates a Markdown file with a single valid Mermaid diagram', () => {
  withTempDir((dir) => {
    const mdPath = path.join(dir, 'valid.md');
    fs.writeFileSync(
      mdPath,
      [
        '# Architecture',
        '',
        '```mermaid',
        'flowchart TD',
        '  A[Start] --> B[End]',
        '```',
        '',
      ].join('\n'),
    );

    const res = runValidator([mdPath]);
    assert.equal(res.status, 0, `Expected exit 0, got ${res.status}\nstderr: ${res.stderr}\nstdout: ${res.stdout}`);
    assert.match(res.stdout, /1 Mermaid block/i);
  });
});

test('validates multi-diagram Markdown and ignores non-Mermaid code fences', () => {
  withTempDir((dir) => {
    const mdPath = path.join(dir, 'multi.md');
    fs.writeFileSync(
      mdPath,
      [
        '# Multi-diagram doc',
        '',
        '```js',
        'this is not valid {{{ javascript',
        '```',
        '',
        '```mermaid',
        'flowchart LR',
        '  A --> B',
        '```',
        '',
        '```php',
        '<?php broken syntax ===',
        '```',
        '',
        '```mermaid',
        'stateDiagram-v2',
        '  [*] --> Idle',
        '  Idle --> Running: "start"',
        '```',
        '',
        '~~~mermaid',
        'sequenceDiagram',
        '  Alice->>Bob: Hello Bob',
        '~~~',
        '',
      ].join('\n'),
    );

    const res = runValidator([mdPath]);
    assert.equal(res.status, 0, `Expected exit 0, got ${res.status}\nstderr: ${res.stderr}\nstdout: ${res.stdout}`);
    assert.match(res.stdout, /3 Mermaid blocks/i);
  });
});

test('exits cleanly with informative status on prose-only Markdown file', () => {
  withTempDir((dir) => {
    const mdPath = path.join(dir, 'prose.md');
    fs.writeFileSync(
      mdPath,
      [
        '# Prose only',
        '',
        'This document has no diagrams, only a regular code block:',
        '',
        '```bash',
        'echo "hello"',
        '```',
        '',
      ].join('\n'),
    );

    const res = runValidator([mdPath]);
    assert.equal(res.status, 0, `Expected exit 0, got ${res.status}\nstderr: ${res.stderr}\nstdout: ${res.stdout}`);
    assert.match(res.stdout, /0 Mermaid blocks/i);
  });
});

test('reports diagnostics and exits non-zero on broken single-block Markdown', () => {
  withTempDir((dir) => {
    const mdPath = path.join(dir, 'broken-single.md');
    fs.writeFileSync(
      mdPath,
      [
        '# Broken',
        '',
        '```mermaid',
        'flowchart TD',
        '  A --> --> B',
        '```',
        '',
      ].join('\n'),
    );

    const res = runValidator([mdPath]);
    assert.notEqual(res.status, 0, 'Expected non-zero exit code');
    assert.match(res.stderr, new RegExp(mdPath.replace(/[.*+?^${}()|[\]\\]/g, '\\$&')));
    assert.match(res.stderr, /block 1/i);
    assert.match(res.stderr, /:3\b/);
    assert.match(res.stderr, /flowchart/i);
    assert.match(res.stderr, /1 of 1 Mermaid block failed/i);
  });
});

test('reports all failing blocks across multiple blocks and files without stopping on first error', () => {
  withTempDir((dir) => {
    const file1 = path.join(dir, 'mixed.md');
    const file2 = path.join(dir, 'also-broken.md');

    fs.writeFileSync(
      file1,
      [
        '# Mixed',
        '',
        '```mermaid',
        'flowchart TD',
        '  A --> --> B',
        '```',
        '',
        '```mermaid',
        'flowchart LR',
        '  X --> Y',
        '```',
        '',
        '```mermaid',
        'sequenceDiagram',
        '  Alice ->->-> Bob: broken',
        '```',
        '',
      ].join('\n'),
    );

    fs.writeFileSync(
      file2,
      [
        '# Second file',
        '',
        '```mermaid',
        'stateDiagram-v2',
        '  [*] -->',
        '```',
        '',
      ].join('\n'),
    );

    const res = runValidator([file1, file2]);
    assert.notEqual(res.status, 0, 'Expected non-zero exit code');
    assert.match(res.stderr, /mixed\.md:3 \(block 1, flowchart\)/);
    assert.match(res.stderr, /mixed\.md:13 \(block 3, sequenceDiagram\)/);
    assert.match(res.stderr, /also-broken\.md:3 \(block 1, stateDiagram-v2\)/);
    assert.match(res.stdout, /mixed\.md:8 \(block 2, flowchart/);
    assert.match(res.stderr, /3 of 4 Mermaid blocks failed/i);
  });
});

test('exits non-zero when an input path is missing or unreadable', () => {
  withTempDir((dir) => {
    const missingPath = path.join(dir, 'does-not-exist.md');
    const unreadablePath = path.join(dir, 'unreadable.md');
    const validPath = path.join(dir, 'valid.md');
    fs.writeFileSync(unreadablePath, VALID_FLOWCHART);
    fs.chmodSync(unreadablePath, 0o000);
    fs.writeFileSync(validPath, VALID_FLOWCHART);

    try {
      const inputs = typeof process.getuid === 'function' && process.getuid() !== 0
        ? [missingPath, unreadablePath, validPath]
        : [missingPath, validPath];
      const res = runValidator(inputs);
      assert.notEqual(res.status, 0, 'Expected non-zero exit code for missing/unreadable input path');
      assert.match(res.stderr, /does-not-exist\.md/);
      if (inputs.includes(unreadablePath)) {
        assert.match(res.stderr, /unreadable\.md/);
      }
      assert.match(res.stdout, /valid\.md/);
    } finally {
      fs.chmodSync(unreadablePath, 0o644);
    }
  });
});

test('--cache-dir CLI flag overrides MERMAID_VALIDATOR_CACHE_DIR environment variable', () => {
  withTempDir((dir) => {
    const mdPath = path.join(dir, 'valid.md');
    fs.writeFileSync(mdPath, VALID_FLOWCHART);
    const badEnvCache = path.join(dir, 'symlink-env-cache');
    fs.symlinkSync(cacheDir, badEnvCache);

    const res = runValidator(['--cache-dir', cacheDir, mdPath], {
      env: { MERMAID_VALIDATOR_CACHE_DIR: badEnvCache },
    });
    assert.equal(res.status, 0, `Expected exit 0 when --cache-dir overrides env, got ${res.status}\nstderr: ${res.stderr}`);
  });
});

test('refuses a symlinked cache directory', () => {
  withTempDir((dir) => {
    const mdPath = path.join(dir, 'valid.md');
    fs.writeFileSync(mdPath, VALID_FLOWCHART);
    const symlinkCache = path.join(dir, 'symlink-cache');
    fs.symlinkSync(cacheDir, symlinkCache);

    const res = runValidator(['--cache-dir', symlinkCache, mdPath]);
    assert.notEqual(res.status, 0, 'Expected non-zero exit code for symlinked cache directory');
    assert.match(res.stderr, /symbolic link/i);
  });
});

test('refuses a symlinked node_modules inside cache directory', () => {
  withTempDir((dir) => {
    const mdPath = path.join(dir, 'valid.md');
    fs.writeFileSync(mdPath, VALID_FLOWCHART);
    const fakeCache = path.join(dir, 'cache-with-symlink-nm');
    fs.mkdirSync(fakeCache);
    fs.symlinkSync(path.join(cacheDir, 'node_modules'), path.join(fakeCache, 'node_modules'));

    const res = runValidator(['--cache-dir', fakeCache, mdPath]);
    assert.notEqual(res.status, 0, 'Expected non-zero exit code for symlinked node_modules');
    assert.match(res.stderr, /symbolic link/i);
  });
});

test('refuses a non-directory file as cache directory', () => {
  withTempDir((dir) => {
    const mdPath = path.join(dir, 'valid.md');
    fs.writeFileSync(mdPath, VALID_FLOWCHART);
    const fileAsCache = path.join(dir, 'not-a-dir');
    fs.writeFileSync(fileAsCache, 'hello');

    const res = runValidator(['--cache-dir', fileAsCache, mdPath]);
    assert.notEqual(res.status, 0, 'Expected non-zero exit code for non-directory cache path');
    assert.match(res.stderr, /not a directory/i);
  });
});

test('refuses a foreign-owned cache directory', { skip: typeof process.getuid !== 'function' || process.getuid() === 0 }, () => {
  withTempDir((dir) => {
    const mdPath = path.join(dir, 'valid.md');
    fs.writeFileSync(mdPath, VALID_FLOWCHART);

    const res = runValidator(['--cache-dir', '/etc', mdPath]);
    assert.notEqual(res.status, 0, 'Expected non-zero exit code for foreign-owned cache directory');
    assert.match(res.stderr, /owned by another user/i);
  });
});

test('does not write to or modify consumer repository files', () => {
  withTempDir((dir) => {
    const consumerManifest = path.join(dir, 'package.json');
    const consumerLock = path.join(dir, 'package-lock.json');
    const mdPath = path.join(dir, 'diagram.md');
    const manifestContent = '{"name":"consumer","private":true}\n';
    const lockContent = '{"name":"consumer","lockfileVersion":3}\n';
    fs.writeFileSync(consumerManifest, manifestContent);
    fs.writeFileSync(consumerLock, lockContent);
    fs.writeFileSync(mdPath, VALID_FLOWCHART);

    const res = runValidator([mdPath], { cwd: dir });
    assert.equal(res.status, 0, `Expected exit 0, got ${res.status}\nstderr: ${res.stderr}`);
    assert.equal(fs.readFileSync(consumerManifest, 'utf8'), manifestContent);
    assert.equal(fs.readFileSync(consumerLock, 'utf8'), lockContent);
    assert.equal(fs.existsSync(path.join(dir, 'node_modules')), false);
  });
});

test('validates unclosed mermaid fence at EOF rather than silently ignoring it', () => {
  withTempDir((dir) => {
    const mdPath = path.join(dir, 'unclosed.md');
    fs.writeFileSync(mdPath, '# Unclosed\n\n```mermaid\nflowchart TD\n  A --> --> B\n');

    const res = runValidator([mdPath]);
    assert.notEqual(res.status, 0, 'Expected non-zero exit code for unclosed broken mermaid block');
    assert.match(res.stderr, /block 1, flowchart/);
  });
});

test('infers diagram type past YAML frontmatter when a block fails', () => {
  withTempDir((dir) => {
    const mdPath = path.join(dir, 'frontmatter-broken.md');
    fs.writeFileSync(
      mdPath,
      [
        '```mermaid',
        '---',
        'title: Broken State',
        '---',
        'stateDiagram-v2',
        '  [*] -->',
        '```',
        '',
      ].join('\n'),
    );

    const res = runValidator([mdPath]);
    assert.notEqual(res.status, 0);
    assert.match(res.stderr, /block 1, stateDiagram-v2/);
  });
});

test('validates HTML file with entity-encoded <pre class="mermaid"> blocks and ignores non-mermaid <pre>', () => {
  withTempDir((dir) => {
    const htmlPath = path.join(dir, 'audit-report.html');
    fs.writeFileSync(
      htmlPath,
      [
        '<!doctype html>',
        '<html lang="en">',
        '<body>',
        '  <pre class="language-php">echo "not mermaid {{{";</pre>',
        '  <!-- <pre class="mermaid">flowchart TD\n  A --> --> B</pre> -->',
        '  <pre class="mermaid">',
        '    flowchart LR',
        '      A[&quot;Input &lt; 10&quot;] --&gt; B[Valid &amp; Clean]',
        '  </pre>',
        '  <pre id="seq" class=\'mermaid extra-class\'>',
        '    sequenceDiagram',
        '      Alice-&gt;&gt;Bob: Hi &amp; bye',
        '  </pre>',
        '</body>',
        '</html>',
        '',
      ].join('\n'),
    );

    const res = runValidator([htmlPath]);
    assert.equal(res.status, 0, `Expected exit 0, got ${res.status}\nstderr: ${res.stderr}\nstdout: ${res.stdout}`);
    assert.match(res.stdout, /2 Mermaid blocks/i);
  });
});

test('exits cleanly on HTML file with no Mermaid blocks', () => {
  withTempDir((dir) => {
    const htmlPath = path.join(dir, 'empty-report.html');
    fs.writeFileSync(
      htmlPath,
      [
        '<!doctype html>',
        '<html><body>',
        '  <h1>Audit Report</h1>',
        '  <pre><code>SELECT * FROM users;</code></pre>',
        '</body></html>',
        '',
      ].join('\n'),
    );

    const res = runValidator([htmlPath]);
    assert.equal(res.status, 0, `Expected exit 0, got ${res.status}\nstderr: ${res.stderr}\nstdout: ${res.stdout}`);
    assert.match(res.stdout, /0 Mermaid blocks/i);
  });
});

test('reports diagnostics and exits non-zero on invalid HTML <pre class="mermaid"> block', () => {
  withTempDir((dir) => {
    const htmlPath = path.join(dir, 'broken-report.html');
    fs.writeFileSync(
      htmlPath,
      [
        '<!doctype html>',
        '<html><body>',
        '  <pre class="mermaid">',
        '    flowchart TD',
        '      A --&gt; --&gt; B',
        '  </pre>',
        '</body></html>',
        '',
      ].join('\n'),
    );

    const res = runValidator([htmlPath]);
    assert.notEqual(res.status, 0, 'Expected non-zero exit code');
    assert.match(res.stderr, /broken-report\.html:3 \(block 1, flowchart\)/);
    assert.match(res.stderr, /Error at line|Expected/i);
    assert.match(res.stderr, /1 of 1 Mermaid block failed/i);
  });
});

test('reports all failing blocks across multiple HTML blocks and mixed Markdown/HTML files without stopping on first error', () => {
  withTempDir((dir) => {
    const htmlPath = path.join(dir, 'mixed-report.html');
    const mdPath = path.join(dir, 'notes.md');

    fs.writeFileSync(
      htmlPath,
      [
        '<!doctype html>',
        '<html><body>',
        '  <pre class="mermaid">',
        '    flowchart TD',
        '      A --&gt; --&gt; B',
        '  </pre>',
        '  <pre class="mermaid">',
        '    flowchart LR',
        '      X --&gt; Y',
        '  </pre>',
        '  <pre class="mermaid">',
        '    stateDiagram-v2',
        '      [*] --&gt;',
        '  </pre>',
        '</body></html>',
        '',
      ].join('\n'),
    );

    fs.writeFileSync(
      mdPath,
      [
        '# Notes',
        '',
        '```mermaid',
        'sequenceDiagram',
        '  Alice ->->-> Bob: broken',
        '```',
        '',
      ].join('\n'),
    );

    const res = runValidator([htmlPath, mdPath]);
    assert.notEqual(res.status, 0, 'Expected non-zero exit code');
    assert.match(res.stderr, /mixed-report\.html:3 \(block 1, flowchart\)/);
    assert.match(res.stdout, /mixed-report\.html:7 \(block 2, flowchart/);
    assert.match(res.stderr, /mixed-report\.html:11 \(block 3, stateDiagram-v2\)/);
    assert.match(res.stderr, /notes\.md:3 \(block 1, sequenceDiagram\)/);
    assert.match(res.stderr, /3 of 4 Mermaid blocks failed/i);
  });
});

test('validator manifest pins exact mermaid and jsdom versions', () => {
  const manifestPath = path.join(repoRoot, 'skills/docs/mermaid/scripts/package.json');
  const manifest = JSON.parse(fs.readFileSync(manifestPath, 'utf8'));
  const exactSemver = /^\d+\.\d+\.\d+$/;
  assert.match(manifest.dependencies?.mermaid ?? '', exactSemver, 'mermaid must be an exact X.Y.Z version');
  assert.match(manifest.dependencies?.jsdom ?? '', exactSemver, 'jsdom must be an exact X.Y.Z version');
});

// Mirrors npmInvocation() in validate-mermaid.mjs: only meaningful when npm sits beside node.
const siblingNpmPath = path.join(path.dirname(process.execPath), 'npm');

test(
  'prefers sibling npm beside process.execPath over an earlier npm wrapper on PATH',
  {
    skip: process.platform === 'win32' || !fs.existsSync(siblingNpmPath),
  },
  () => {
    withTempDir((dir) => {
      const decoyBinDir = path.join(dir, 'decoy-bin');
      const markerPath = path.join(dir, 'decoy-called');
      const emptyCacheDir = path.join(dir, 'empty-cache');
      const emptyNpmCache = path.join(dir, 'empty-npm-cache');
      const mdPath = path.join(dir, 'valid.md');

      fs.mkdirSync(decoyBinDir);
      fs.writeFileSync(
        path.join(decoyBinDir, 'npm'),
        `#!/bin/sh\necho called > "${markerPath}"\nexit 0\n`,
        { mode: 0o755 },
      );
      fs.writeFileSync(mdPath, VALID_FLOWCHART);

      const res = runValidator(['--cache-dir', emptyCacheDir, mdPath], {
        env: {
          PATH: `${decoyBinDir}${path.delimiter}${process.env.PATH ?? ''}`,
          npm_config_offline: 'true',
          npm_config_cache: emptyNpmCache,
        },
      });

      assert.notEqual(res.status, 0, 'Expected offline install into empty cache to fail');
      assert.match(
        res.stderr,
        new RegExp(siblingNpmPath.replace(/[.*+?^${}()|[\]\\]/g, '\\$&')),
        `Expected stderr to show sibling npm (${siblingNpmPath}) ran, got:\n${res.stderr}`,
      );
      assert.equal(
        fs.existsSync(markerPath),
        false,
        'Expected validator to invoke sibling npm beside process.execPath rather than earlier PATH wrapper',
      );
    });
  },
);
