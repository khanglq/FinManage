import { createHash, randomUUID } from 'node:crypto';
import { spawnSync } from 'node:child_process';
import { existsSync, mkdirSync, readFileSync, readdirSync, statSync, writeFileSync } from 'node:fs';
import path from 'node:path';

const root = process.cwd();
const vite = path.join(root, 'node_modules', 'vite', 'bin', 'vite.js');
if (!existsSync(vite)) {
    throw new Error('Vite is not installed. Install the dependencies from package-lock.json first.');
}

function sourceFingerprint() {
    const hash = createHash('sha256');
    function visit(relativePath) {
        const fullPath = path.join(root, relativePath);
        const info = statSync(fullPath);
        if (info.isDirectory()) {
            for (const name of readdirSync(fullPath).sort()) {
                visit(path.join(relativePath, name));
            }
            return;
        }
        hash.update(relativePath.split(path.sep).join('/'));
        hash.update('\0');
        hash.update(readFileSync(fullPath));
        hash.update('\0');
    }
    for (const entry of ['resources', 'vite.config.js', 'package.json', 'package-lock.json']) {
        visit(entry);
    }
    return hash.digest('hex');
}

const timestamp = new Intl.DateTimeFormat('sv-SE', {
    timeZone: 'Asia/Ho_Chi_Minh',
    year: 'numeric', month: '2-digit', day: '2-digit',
    hour: '2-digit', minute: '2-digit', second: '2-digit', hourCycle: 'h23',
}).format(new Date()).replace(/[-: ]/g, '');
const runId = `${timestamp.slice(0, 8)}-${timestamp.slice(8)}-build-${randomUUID()}`;
const parent = path.join(root, '.local-work', 'runs', 'vite', 'oss-frontend');
mkdirSync(parent, { recursive: true });
const runDirectory = path.join(parent, runId);
mkdirSync(runDirectory);
const outputDirectory = path.join(runDirectory, 'build');
const before = sourceFingerprint();
const args = [vite, 'build', '--configLoader', 'runner', '--emptyOutDir=false', '--outDir', outputDirectory];
const result = spawnSync(process.execPath, args, {
    cwd: root,
    env: { ...process.env, FINMANAGE_VITE_BUILD_DIRECTORY: 'build' },
    stdio: 'inherit',
});
if (result.error || result.status !== 0) {
    throw new Error(`Frontend build failed: ${result.error?.message || result.status}`);
}
if (sourceFingerprint() !== before) {
    throw new Error('Frontend source changed during the build. Keep this run and build again.');
}

const manifestPath = path.join(outputDirectory, 'manifest.json');
const manifestBytes = readFileSync(manifestPath);
const manifest = JSON.parse(manifestBytes);
for (const [entry, details] of Object.entries(manifest)) {
    for (const file of [details.file, ...(details.css || []), ...(details.assets || [])].filter(Boolean)) {
        const resolved = path.resolve(outputDirectory, file);
        if (!resolved.startsWith(outputDirectory + path.sep) || !existsSync(resolved) || !statSync(resolved).isFile()) {
            throw new Error(`Manifest entry ${entry} references a missing or invalid asset: ${file}`);
        }
    }
    for (const imported of [...(details.imports || []), ...(details.dynamicImports || [])]) {
        if (!Object.hasOwn(manifest, imported)) {
            throw new Error(`Manifest entry ${entry} references a missing module: ${imported}`);
        }
    }
}
const record = {
    createdAt: new Date().toISOString(),
    node: process.version,
    sourceFingerprint: before,
    manifestSha256: createHash('sha256').update(manifestBytes).digest('hex'),
    manifestEntries: Object.keys(manifest).length,
    outputDirectory,
};
writeFileSync(path.join(runDirectory, 'build-record.json'), JSON.stringify(record, null, 2) + '\n', { flag: 'wx' });
console.log(`Validated build: ${outputDirectory}`);
console.log(`Build record: ${path.join(runDirectory, 'build-record.json')}`);
