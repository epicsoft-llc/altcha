// The widget files of the PHP edition in php/widget/: exactly what the Docker image serves under the same paths, from
// loadAssets() of the Node service, plus manifest.json with type and ETag per path and the licence of the widget.
// Run after every update of the `altcha` package - test/php-widget.test.js fails until the files match again.
//
//   node php/tools/build-widget.mjs           write the files
//   node php/tools/build-widget.mjs --check   only compare, exit 1 on a difference

import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { loadAssets } from '../../src/server.js';

const ROOT = fileURLToPath(new URL('../../', import.meta.url));
export const WIDGET_DIR = path.join(ROOT, 'php', 'widget');

// relative path -> content
export function widgetFiles() {
  const { widgetVersion, widgets } = loadAssets();
  const files = new Map();
  const manifest = { version: widgetVersion, files: {} };
  for (const [route, asset] of widgets) {
    const file = route.slice(1);
    files.set(file, Buffer.from(asset.body));
    manifest.files[route] = { file, type: asset.type, etag: asset.etag };
  }
  // the files are copies of the MIT licensed widget, which asks for its notice to travel with them
  files.set('LICENSE.txt', fs.readFileSync(path.join(ROOT, 'node_modules', 'altcha', 'LICENSE.txt')));
  files.set('manifest.json', Buffer.from(JSON.stringify(manifest, null, 2) + '\n'));
  return files;
}

export function filesOnDisk(dir = WIDGET_DIR) {
  const found = new Map();
  if (!fs.existsSync(dir)) {
    return found;
  }
  for (const entry of fs.readdirSync(dir, { recursive: true, withFileTypes: true })) {
    if (entry.isFile()) {
      const full = path.join(entry.parentPath, entry.name);
      found.set(path.relative(dir, full).split(path.sep).join('/'), fs.readFileSync(full));
    }
  }
  return found;
}

// the paths that differ: missing, changed or no longer part of the widget
export function differences(expected, actual) {
  const names = new Set([...expected.keys(), ...actual.keys()]);
  return [...names].filter((name) => !expected.has(name) || !actual.has(name) || !expected.get(name).equals(actual.get(name))).sort();
}

if (process.argv[1] === fileURLToPath(import.meta.url)) {
  const expected = widgetFiles();
  if (process.argv.includes('--check')) {
    const changed = differences(expected, filesOnDisk());
    if (changed.length > 0) {
      console.error(`php/widget/ differs from the widget the service serves: ${changed.join(', ')} - run npm run php:widget`);
      process.exit(1);
    }
    console.log(`php/widget/ matches the widget (${expected.size} files)`);
  }
  else {
    fs.rmSync(WIDGET_DIR, { recursive: true, force: true });
    for (const [name, content] of expected) {
      const target = path.join(WIDGET_DIR, ...name.split('/'));
      fs.mkdirSync(path.dirname(target), { recursive: true });
      fs.writeFileSync(target, content);
    }
    console.log(`php/widget/: ${expected.size} files written`);
  }
}
