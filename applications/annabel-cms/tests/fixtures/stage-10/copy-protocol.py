#!/usr/bin/env python3
"""Build a test consumer's source tree from the only canonical protocol owner."""

import argparse
import hashlib
from pathlib import Path


def copy_protocol(repository, output):
    source = repository / "applications/annabel-cms/app/Support/Distribution/Protocol"
    if not source.is_dir() or source.resolve() != source:
        raise ValueError("Invalid protocol source")

    files = sorted(source.iterdir(), key=lambda entry: entry.name.encode("ascii"))
    if not files or any(entry.is_symlink() or not entry.is_file() or entry.suffix != ".php" for entry in files):
        raise ValueError("Unexpected protocol source entry")

    output.mkdir()
    target = output / "src"
    target.mkdir()
    manifest = []
    for entry in files:
        body = entry.read_bytes()
        (target / entry.name).write_bytes(body)
        manifest.append(f"{hashlib.sha256(body).hexdigest()}  src/{entry.name}\n")

    (output / "source-manifest.sha256").write_bytes("".join(manifest).encode("ascii"))


if __name__ == "__main__":
    parser = argparse.ArgumentParser()
    parser.add_argument("repository", type=Path)
    parser.add_argument("output", type=Path)
    arguments = parser.parse_args()
    copy_protocol(arguments.repository.resolve(strict=True), arguments.output.resolve())
