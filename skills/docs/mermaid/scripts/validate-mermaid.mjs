#!/usr/bin/env node

/**
 * Copyright (c) 2026 Pronovix and contributors
 *
 * For the full copyright and license information, please view
 * the LICENSE.md file that was distributed with this source code.
 *
 * @see https://github.com/Pronovix/skills/blob/main/LICENSE.md
 */

import { execFileSync } from 'node:child_process';
import fs from 'node:fs';
import { createRequire } from 'node:module';
import os from 'node:os';
import path from 'node:path';
import { pathToFileURL } from 'node:url';

const validatorManifest = JSON.parse(
  fs.readFileSync(new URL('./package.json', import.meta.url), 'utf8'),
);
const PINNED_MERMAID_VERSION = validatorManifest.dependencies.mermaid;
const PINNED_JSDOM_VERSION = validatorManifest.dependencies.jsdom;

function printUsage() {
  process.stdout.write(
    [
      'Usage: node validate-mermaid.mjs [--cache-dir <dir>] <file...>',
      '',
      'Validates Mermaid blocks in Markdown and HTML files using official mermaid.parse().',
      '',
      'Options:',
      '  --cache-dir <dir>  Override the isolated dependency cache directory',
      '                     (default: $MERMAID_VALIDATOR_CACHE_DIR or {tmpdir}/mermaid-validator-{uid})',
      '  -h, --help         Show this help message',
      '',
    ].join('\n'),
  );
}

function parseArgs(argv) {
  let cacheDirOverride = null;
  const files = [];
  let stopFlags = false;

  for (let i = 0; i < argv.length; i += 1) {
    const arg = argv[i];
    if (stopFlags) {
      files.push(arg);
      continue;
    }
    if (arg === '--') {
      stopFlags = true;
      continue;
    }
    if (arg === '-h' || arg === '--help') {
      return { help: true, cacheDirOverride, files };
    }
    if (arg === '--cache-dir') {
      if (i + 1 >= argv.length) {
        throw new Error('Missing value for --cache-dir');
      }
      cacheDirOverride = argv[i + 1];
      i += 1;
      continue;
    }
    if (arg.startsWith('--cache-dir=')) {
      cacheDirOverride = arg.slice('--cache-dir='.length);
      if (cacheDirOverride === '') {
        throw new Error('Missing value for --cache-dir');
      }
      continue;
    }
    if (arg.startsWith('-')) {
      throw new Error(`Unknown option: ${arg}`);
    }
    files.push(arg);
  }

  return { help: false, cacheDirOverride, files };
}

function resolveDefaultCacheDir() {
  const uid = typeof process.getuid === 'function' ? String(process.getuid()) : (process.env.USERNAME || 'default');
  return path.join(os.tmpdir(), `mermaid-${uid}`);
}

function isExistingDirSafe(dirPath, label) {
  let stat;
  try {
    stat = fs.lstatSync(dirPath);
  } catch (err) {
    if (err && err.code === 'ENOENT') {
      return false;
    }
    throw err;
  }

  if (stat.isSymbolicLink()) {
    throw new Error(`Refusing ${label} because it is a symbolic link: ${dirPath}`);
  }
  if (!stat.isDirectory()) {
    throw new Error(`Refusing ${label} because it is not a directory: ${dirPath}`);
  }
  if (typeof process.getuid === 'function' && stat.uid !== process.getuid()) {
    throw new Error(`Refusing ${label} because it is owned by another user (uid ${stat.uid}): ${dirPath}`);
  }
  return true;
}

function ensureSafeCacheDir(cacheDir) {
  const resolved = path.resolve(cacheDir);
  if (!isExistingDirSafe(resolved, 'cache directory')) {
    fs.mkdirSync(resolved, { recursive: true, mode: 0o700 });
    isExistingDirSafe(resolved, 'cache directory');
  }

  const nodeModulesDir = path.join(resolved, 'node_modules');
  isExistingDirSafe(nodeModulesDir, 'cache node_modules directory');

  return resolved;
}

function readInstalledVersion(cacheDir, pkgName) {
  const pkgJsonPath = path.join(cacheDir, 'node_modules', pkgName, 'package.json');
  try {
    const pkg = JSON.parse(fs.readFileSync(pkgJsonPath, 'utf8'));
    return typeof pkg.version === 'string' ? pkg.version : null;
  } catch {
    return null;
  }
}

function npmInvocation() {
  const isWindows = process.platform === 'win32';
  const npmBin = isWindows ? 'npm.cmd' : 'npm';
  const nodeDir = path.dirname(process.execPath);
  const siblingNpm = path.join(nodeDir, npmBin);
  const pathKey = Object.keys(process.env).find((key) => key.toLowerCase() === 'path') ?? 'PATH';
  const currentPath = process.env[pathKey] ?? '';
  // Prepend nodeDir to PATH so npm's `#!/usr/bin/env node` and Windows cmd.exe resolve the paired toolchain.
  const env = {
    ...process.env,
    [pathKey]: currentPath ? `${nodeDir}${path.delimiter}${currentPath}` : nodeDir,
  };
  const cmd = !isWindows && fs.existsSync(siblingNpm) ? siblingNpm : npmBin;
  return { cmd, env, shell: isWindows };
}

function ensureDependencies(cacheDir) {
  const safeCacheDir = ensureSafeCacheDir(cacheDir);

  const hasMermaid = readInstalledVersion(safeCacheDir, 'mermaid') === PINNED_MERMAID_VERSION;
  const hasJsdom = readInstalledVersion(safeCacheDir, 'jsdom') === PINNED_JSDOM_VERSION;

  if (!hasMermaid || !hasJsdom) {
    const manifestPath = path.join(safeCacheDir, 'package.json');
    if (!fs.existsSync(manifestPath)) {
      fs.writeFileSync(manifestPath, JSON.stringify({ private: true }, null, 2) + '\n', { mode: 0o600 });
    }
    const { cmd, env, shell } = npmInvocation();
    execFileSync(
      cmd,
      [
        'install',
        '--prefix',
        safeCacheDir,
        '--no-save',
        '--no-audit',
        '--no-fund',
        `mermaid@${PINNED_MERMAID_VERSION}`,
        `jsdom@${PINNED_JSDOM_VERSION}`,
      ],
      {
        cwd: safeCacheDir,
        env,
        stdio: ['ignore', 'pipe', 'pipe'],
        shell,
      },
    );
  }

  return safeCacheDir;
}

async function loadValidatorRuntime(cacheDir) {
  const req = createRequire(path.join(cacheDir, 'noop.js'));
  const jsdomEntry = req.resolve('jsdom');
  const mermaidEntry = req.resolve('mermaid');

  const { JSDOM } = await import(pathToFileURL(jsdomEntry).href);
  const dom = new JSDOM('<!DOCTYPE html><html><body></body></html>');

  globalThis.window = dom.window;
  globalThis.document = dom.window.document;
  if (!globalThis.DOMParser) {
    globalThis.DOMParser = dom.window.DOMParser;
  }

  const mermaidMod = await import(pathToFileURL(mermaidEntry).href);
  const mermaid = mermaidMod.default;
  mermaid.initialize({ startOnLoad: false });
  return { mermaid, JSDOM };
}

function isHtmlFile(filePath) {
  const ext = path.extname(filePath).toLowerCase();
  return ext === '.html' || ext === '.htm';
}

function extractHtmlMermaidBlocks(content, JSDOM) {
  const dom = new JSDOM(content, { includeNodeLocations: true });
  const elements = dom.window.document.querySelectorAll('pre.mermaid');
  const blocks = [];

  for (const element of elements) {
    const location = dom.nodeLocation(element);
    blocks.push({
      index: blocks.length + 1,
      line: location ? location.startLine : 1,
      source: element.textContent ?? '',
    });
  }

  return blocks;
}

function extractMarkdownMermaidBlocks(content) {
  const lines = content.split(/\r?\n/);
  const blocks = [];
  let fence = null;

  const flushFence = () => {
    if (fence && fence.isMermaid) {
      blocks.push({
        index: blocks.length + 1,
        line: fence.startLine,
        source: fence.buffer.join('\n'),
      });
    }
    fence = null;
  };

  for (let i = 0; i < lines.length; i += 1) {
    const line = lines[i];
    if (!fence) {
      const openMatch = line.match(/^\s{0,3}(`{3,}|~{3,})(.*)$/);
      if (openMatch) {
        const marker = openMatch[1];
        const info = openMatch[2].trim();
        const firstToken = info.split(/\s+/)[0].toLowerCase();
        if (marker[0] === '`' && info.includes('`')) {
          continue;
        }
        fence = {
          char: marker[0],
          length: marker.length,
          isMermaid: firstToken === 'mermaid',
          startLine: i + 1,
          buffer: [],
        };
      }
    } else {
      const closeMatch = line.match(/^\s{0,3}(`{3,}|~{3,})\s*$/);
      if (closeMatch && closeMatch[1][0] === fence.char && closeMatch[1].length >= fence.length) {
        flushFence();
      } else if (fence.isMermaid) {
        fence.buffer.push(line);
      }
    }
  }

  flushFence();
  return blocks;
}

function formatBlockCount(count) {
  return `${count} Mermaid ${count === 1 ? 'block' : 'blocks'}`;
}

function inferDiagramType(source) {
  const lines = source.split(/\r?\n/);
  let inFrontmatter = false;
  let sawFirstLine = false;

  for (const rawLine of lines) {
    const line = rawLine.trim();
    if (!sawFirstLine && line === '') {
      continue;
    }
    if (!sawFirstLine) {
      sawFirstLine = true;
      if (line === '---') {
        inFrontmatter = true;
        continue;
      }
    } else if (inFrontmatter) {
      if (line === '---') {
        inFrontmatter = false;
      }
      continue;
    }

    if (line === '' || line.startsWith('%%')) {
      continue;
    }
    const token = line.split(/[\s({]/)[0];
    return token || 'unknown';
  }
  return 'unknown';
}

async function main() {
  let parsedArgs;
  try {
    parsedArgs = parseArgs(process.argv.slice(2));
  } catch (err) {
    process.stderr.write(`Error: ${err.message}\n`);
    process.exitCode = 1;
    return;
  }

  if (parsedArgs.help) {
    printUsage();
    return;
  }

  if (parsedArgs.files.length === 0) {
    process.stderr.write('Error: No input files provided.\n');
    printUsage();
    process.exitCode = 1;
    return;
  }

  const cacheDirRaw =
    parsedArgs.cacheDirOverride ??
    (process.env.MERMAID_VALIDATOR_CACHE_DIR && process.env.MERMAID_VALIDATOR_CACHE_DIR.trim() !== ''
      ? process.env.MERMAID_VALIDATOR_CACHE_DIR
      : resolveDefaultCacheDir());

  let mermaid;
  let JSDOM;
  try {
    const safeCacheDir = ensureDependencies(cacheDirRaw);
    ({ mermaid, JSDOM } = await loadValidatorRuntime(safeCacheDir));
  } catch (err) {
    process.stderr.write(`Error: Failed to prepare Mermaid validator cache: ${err.message}\n`);
    process.exitCode = 1;
    return;
  }

  let hasErrors = false;
  let totalBlocks = 0;
  let failedBlocks = 0;

  for (const filePath of parsedArgs.files) {
    let content;
    try {
      content = fs.readFileSync(filePath, 'utf8');
    } catch (err) {
      hasErrors = true;
      process.stderr.write(`ERROR: ${filePath}: Unable to read file (${err.message})\n`);
      continue;
    }

    const blocks = isHtmlFile(filePath)
      ? extractHtmlMermaidBlocks(content, JSDOM)
      : extractMarkdownMermaidBlocks(content);
    if (blocks.length === 0) {
      process.stdout.write(`OK: ${filePath} (0 Mermaid blocks)\n`);
      continue;
    }

    let fileFailed = 0;
    for (const block of blocks) {
      totalBlocks += 1;
      try {
        const result = await mermaid.parse(block.source);
        const diagramType = result && result.diagramType ? result.diagramType : inferDiagramType(block.source);
        process.stdout.write(`OK: ${filePath}:${block.line} (block ${block.index}, ${diagramType})\n`);
      } catch (err) {
        hasErrors = true;
        failedBlocks += 1;
        fileFailed += 1;
        const diagramType = inferDiagramType(block.source);
        const message = err && err.message ? err.message.trim() : String(err);
        process.stderr.write(
          `ERROR: ${filePath}:${block.line} (block ${block.index}, ${diagramType}): ${message}\n`,
        );
      }
    }

    if (fileFailed === 0) {
      process.stdout.write(`OK: ${filePath} (${formatBlockCount(blocks.length)})\n`);
    }
  }

  if (hasErrors) {
    process.stderr.write(
      `Validation failed: ${failedBlocks} of ${formatBlockCount(totalBlocks)} failed.\n`,
    );
    process.exitCode = 1;
  }
}

await main();
