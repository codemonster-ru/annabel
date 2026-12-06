#!/usr/bin/env python3
"""Independent ustar reference for the four fixed Stage 10 G2 author trees."""

import argparse
import hashlib
import json
from pathlib import Path
import tarfile


CASES = (
    ("minimal", "modules-v2/minimal", "codemonster/minimal", "module"),
    ("faq1", "modules/content-reference", "codemonster/faq", "component"),
    ("faq2", "component-upgrades/content-reference-v2", "codemonster/faq", "component"),
    ("fieldnotes", "themes/fieldnotes", "codemonster/fieldnotes", "theme"),
)


def sha(body):
    return hashlib.sha256(body).hexdigest()


def json_bytes(value):
    # All keys and values of the reference wrapper and inventory are ASCII.
    return json.dumps(value, ensure_ascii=False, sort_keys=True, separators=(",", ":")).encode("ascii")


def children(root):
    return sorted(root.rglob("*"), key=lambda path: path.relative_to(root).as_posix().encode("ascii"))


def domain_digest(root):
    inventory = {path.relative_to(root).as_posix(): "dir" if path.is_dir() else sha(path.read_bytes())
                 for path in children(root)}
    # Preserve the slash escaping used by the existing PHP domain digest.
    return sha(json_bytes(inventory).replace(b"/", b"\\/"))


def header(path, size, directory=False):
    entry = tarfile.TarInfo(path)
    entry.size = size
    entry.mode = 0o755 if directory else 0o644
    entry.type = tarfile.DIRTYPE if directory else tarfile.REGTYPE
    entry.mtime = 946684800
    # stdlib header, with the profile's split, directory name and device fields.
    raw = bytearray(entry.tobuf(format=tarfile.USTAR_FORMAT, encoding="ascii", errors="strict"))
    if len(path) <= 100:
        prefix, name = "", path
    else:
        split = max(i for i, char in enumerate(path) if char == "/" and i <= 155 and 1 <= len(path) - i - 1 <= 100)
        prefix, name = path[:split], path[split + 1:]
    raw[:100] = name.encode("ascii").ljust(100, b"\0")
    raw[345:500] = prefix.encode("ascii").ljust(155, b"\0")
    raw[329:345] = b"0000000\0" * 2
    raw[148:156] = b" " * 8
    raw[148:156] = format(sum(raw), "06o").encode("ascii") + b"\0 "
    return raw


def member(path, body):
    if body is None:
        return header(path, 0, directory=True)
    return header(path, len(body)) + body + b"\0" * (-len(body) % 512)


def build(root, product, kind):
    tree = domain_digest(root)
    owner = data = None
    if kind == "component":
        module = json.loads((root / "module.json").read_bytes())
        subtree = root / "components/faq"
        record = json.loads((subtree / "component.json").read_bytes())
        data = record["instanceSchemaVersion"]
        owner = dict(id=module["id"], version=module["version"], manifestSchema=module["schema_version"],
                     subtreePath="components/faq", treeSha256=tree, subtreeSha256=domain_digest(subtree))
    else:
        record = json.loads((root / (kind + ".json")).read_bytes())
    extension = dict(id=record["id"], version=record["version"], kind=kind, authorApi=1,
                     manifestSchema=2 if kind == "module" else 1, dataSchema=data)
    wrapper = json_bytes(dict(format=1, productId=product, extension=extension, treeSha256=tree, owner=owner))
    contents = member("package.json", wrapper) + member("artifact", None)
    for path in children(root):
        if path.is_symlink() or not (path.is_dir() or path.is_file()):
            raise ValueError(f"Unexpected reference entry {path.name}")
        contents += member("artifact/" + path.relative_to(root).as_posix(), None if path.is_dir() else path.read_bytes())
    contents += b"\0" * 1024
    return contents, dict(bytes=len(contents), archiveSha256=sha(contents), wrapperSha256=sha(wrapper),
                          treeSha256=tree, subtreeSha256=None if owner is None else owner["subtreeSha256"])


if __name__ == "__main__":
    parser = argparse.ArgumentParser()
    parser.add_argument("fixtures", type=Path)
    parser.add_argument("output", type=Path)
    args = parser.parse_args()
    args.output.mkdir()
    vectors = {}
    for key, relative, product, kind in CASES:
        archive, row = build(args.fixtures / relative, product, kind)
        (args.output / (key + ".tar")).write_bytes(archive)
        vectors[key] = dict(source=relative, product=product, kind=kind, **row)
    block = header("artifact/" + "a" * 80 + "/" + "b" * 40, 4)
    vectors["longPrefix"] = sha(block)
    (args.output / "long-header.bin").write_bytes(block)
    (args.output / "g2-vectors.json").write_text(json.dumps(vectors, indent=2) + "\n")
