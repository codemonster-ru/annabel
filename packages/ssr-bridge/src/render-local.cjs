'use strict';

const { spawnSync } = require('node:child_process');
const { readFileSync } = require('node:fs');

const [timeout, limit, ...args] = process.argv.slice(2);
const maxBuffer = Number(limit);
const result = spawnSync(process.execPath, args, {
    input: readFileSync(0),
    timeout: Number(timeout),
    maxBuffer,
    killSignal: 'SIGKILL',
    shell: false,
    windowsHide: true,
});

if (result.error?.code === 'ETIMEDOUT') {
    process.exitCode = 10;
} else if (result.error?.code === 'ENOBUFS') {
    process.exitCode = 11;
} else if (result.error || result.status !== 0) {
    process.exitCode = 1;
} else if (result.stdout.length + result.stderr.length > maxBuffer) {
    process.exitCode = 11;
} else {
    process.stdout.write(result.stdout);
}
