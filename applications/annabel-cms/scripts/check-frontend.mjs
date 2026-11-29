import { readdir, readFile } from 'node:fs/promises';
import { join } from 'node:path';

const legacy = /vue[-_]?forge|@codemonster-ru\/ui-vue\/historical/i;
const assetRoots = ['public/admin/assets', 'public/setup/assets'];
const textAsset = /\.(?:js|vue|json|css|svg|map|lock)$/;

async function scan(path, optional = false) {
  const contents = await readFile(path, 'utf8').catch((error) => {
    if (optional && error.code === 'ENOENT') return '';
    throw error;
  });
  if (legacy.test(contents)) throw new Error(`Legacy frontend reference in ${path}`);
}

async function scanDirectory(directory) {
  for (const entry of await readdir(directory, { withFileTypes: true })) {
    const path = join(directory, entry.name);
    if (entry.isDirectory()) await scanDirectory(path);
    else if (entry.isFile() && textAsset.test(entry.name)) await scan(path);
  }
}

for (const path of ['package.json', 'package-lock.json', 'composer.json']) {
  await scan(path);
}
for (const path of ['composer.lock', 'composer.dev.json', 'composer.dev.lock']) {
  await scan(path, true);
}
for (const directory of ['app', ...assetRoots]) {
  await scanDirectory(directory);
}

console.log('Admin and Setup frontend graphs contain no legacy UI references.');
