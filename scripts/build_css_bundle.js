#!/usr/bin/env node
/**
 * Build script for flattened CSS bundles (zero external dependencies).
 * Eliminates render-blocking @import chains and outputs:
 *  - css/style.css: flat bundle of base + components + booking + admin + print (used by portal-admin)
 *  - css/site.min.css: flat bundle of tailwind.generated + base + components + booking + print (used by customer pages)
 */
'use strict';

const fs = require('fs');
const path = require('path');
const zlib = require('zlib');

const ROOT_DIR = path.resolve(__dirname, '..');
const CSS_DIR = path.join(ROOT_DIR, 'css');

const BUNDLES = [
  {
    name: 'style.css',
    output: path.join(CSS_DIR, 'style.css'),
    files: [
      'base.css',
      'components.css',
      'booking.css',
      'admin.css',
      'print.css'
    ]
  },
  {
    name: 'site.min.css',
    output: path.join(CSS_DIR, 'site.min.css'),
    files: [
      'tailwind.generated.css',
      'base.css',
      'components.css',
      'booking.css',
      'print.css'
    ]
  }
];

/**
 * Strip CSS comments and collapse redundant whitespace while preserving strings and calc() spacing.
 */
function minifyCss(raw) {
  let out = '';
  let i = 0;
  const len = raw.length;

  while (i < len) {
    const ch = raw[i];
    if (ch === '"' || ch === "'") {
      const quote = ch;
      out += ch;
      i++;
      while (i < len) {
        const c = raw[i];
        out += c;
        if (c === '\\' && i + 1 < len) {
          out += raw[i + 1];
          i += 2;
          continue;
        }
        i++;
        if (c === quote) break;
      }
      continue;
    }

    if (ch === '/' && raw[i + 1] === '*') {
      i += 2;
      while (i < len && !(raw[i] === '*' && raw[i + 1] === '/')) {
        i++;
      }
      i += 2;
      continue;
    }

    out += ch;
    i++;
  }

  return out
    .split(/\r?\n/)
    .map(line => line.trim())
    .filter(Boolean)
    .join('\n')
    .replace(/\s*\{\s*/g, '{')
    .replace(/\s*\}\s*/g, '}\n')
    .replace(/;\s+/g, ';')
    .trim() + '\n';
}

function buildCssBundle(bundle) {
  const chunks = [];
  for (const relFile of bundle.files) {
    const absPath = path.join(CSS_DIR, relFile);
    if (!fs.existsSync(absPath)) {
      throw new Error(`Missing CSS source file for ${bundle.name}: ${absPath}`);
    }
    const raw = fs.readFileSync(absPath, 'utf8');
    chunks.push(minifyCss(raw));
  }

  const combined = chunks.join('\n');
  if (/@import\s+/i.test(combined)) {
    throw new Error(`Unexpected @import left in bundled css/${bundle.name}`);
  }

  fs.writeFileSync(bundle.output, combined, 'utf8');
  const rawKb = (Buffer.byteLength(combined, 'utf8') / 1024).toFixed(1);
  const gzKb = (zlib.gzipSync(Buffer.from(combined, 'utf8')).length / 1024).toFixed(1);
  console.log(`[build_css_bundle] OK: css/${bundle.name} (${bundle.files.length} files, raw ${rawKb} KB, gzip ${gzKb} KB)`);
}

function main() {
  for (const bundle of BUNDLES) {
    buildCssBundle(bundle);
  }
}

try {
  main();
} catch (err) {
  console.error('[build_css_bundle] FAILED:', err && err.message ? err.message : err);
  process.exit(1);
}
