#!/usr/bin/env python3
"""Package an assembled CMS directory using stable ownership, modes and times."""

import argparse
import gzip
from pathlib import Path
import tarfile


# PHP-FPM OPcache did not cache PHP archive members with a zero mtime in
# the qualified profile. Use the same mature, nonzero time for every member.
MEMBER_MTIME = 946684800


def archive_distribution(source, target):
    source = source.resolve(strict=True)
    target = target.resolve()
    if not source.is_dir() or source in target.parents:
        raise ValueError("Use an assembled directory and place the archive outside it.")

    with target.open("wb") as stream, gzip.GzipFile(
        fileobj=stream, mode="wb", filename="", mtime=0
    ) as compressed, tarfile.open(fileobj=compressed, mode="w") as archive:
        for path in [source, *sorted(source.rglob("*"))]:
            entry = archive.gettarinfo(str(path), "./" + path.relative_to(source).as_posix())
            if not (entry.isdir() or entry.isfile()):
                raise ValueError(f"Unexpected archive member: {path}")
            entry.mtime = MEMBER_MTIME
            entry.uid = entry.gid = 0
            entry.uname = entry.gname = ""
            entry.mode = 0o755 if entry.isdir() or entry.mode & 0o111 else 0o644
            if entry.isfile():
                with path.open("rb") as contents:
                    archive.addfile(entry, contents)
            else:
                archive.addfile(entry)


if __name__ == "__main__":
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("source", type=Path)
    parser.add_argument("archive", type=Path)
    options = parser.parse_args()
    archive_distribution(options.source, options.archive)
