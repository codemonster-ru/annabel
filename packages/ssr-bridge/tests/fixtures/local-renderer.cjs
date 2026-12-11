'use strict';

const { readFileSync, writeFileSync } = require('node:fs');
const { basename } = require('node:path');

const { component, props } = JSON.parse(readFileSync(0, 'utf8'));

if (component === 'Slow') {
    if (props.pidFile) {
        writeFileSync(props.pidFile, String(process.pid));
    }
    setTimeout(() => process.stdout.write('<p>Slow render</p>'), 2000);
} else if (component === 'Failed') {
    process.stderr.write('diagnostics for ' + props.marker);
    process.exitCode = 1;
} else if (component === 'Empty') {
    process.exitCode = 0;
} else if (component === 'Zero') {
    process.stdout.write('0');
} else if (component === 'Nul') {
    process.stdout.write(Buffer.from([0]));
} else if (component === 'WorkingDirectory') {
    process.stdout.write(basename(process.cwd()));
} else {
    process.stderr.write('renderer note');
    process.stdout.write(`<p>${component}: ${props.name}</p>`);
}
