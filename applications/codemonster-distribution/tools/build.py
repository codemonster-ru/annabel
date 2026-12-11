#!/usr/bin/env python3
"""Assemble an offline runtime from the owned sources and exact published dist packages."""

import argparse
import gzip
import hashlib
import io
import json
from pathlib import Path
import shutil
import stat
import subprocess
import tarfile

ROOT = Path(__file__).resolve().parents[1]
CMS = ROOT.parent / 'annabel-cms' / 'app'
PROTOCOL = 'Support/Distribution/Protocol'
PROTOCOL_MANIFEST = '2d88526c57ef7fdc7d008ae51749aa32ba44c24f99cf2f745439c4f18e482722'
PACKAGE = 'Support/Distribution/Package'
DATA = [
    'Modules/Auth/Services/PermissionRegistry.php',
    'Modules/Core/ArtifactIntegrity.php',
    'Modules/Core/ModuleDefinition.php',
    'Modules/Core/ModuleManifest.php',
    'Modules/Core/ModuleManifestV2.php',
    'Modules/Core/ModuleRoutes.php',
    'Modules/Core/ModuleSettingsSchema.php',
    'Modules/Core/ModuleTranslations.php',
    'Modules/Core/ReleaseCatalog.php',
    'Support/Assets/AssetEntry.php',
    'Support/Assets/AssetFailure.php',
    'Support/Assets/AssetPublisher.php',
    'Support/Assets/AssetRules.php',
    'Support/Assets/AssetScope.php',
    'Support/Components/ComponentManifest.php',
    'Support/Components/ComponentDocument.php',
    'Support/Components/ComponentLocator.php',
    'Support/Components/ComponentSchema.php',
    'Support/Distribution/Licensing/Entitlement.php',
    'Support/StrictJson.php',
    'Support/Themes/ThemeArtifact.php',
    'Support/Themes/ThemeFailure.php',
    'Support/Themes/ThemeMetadata.php',
    'Support/Themes/ThemeSettings.php',
    'Support/Themes/ThemeTexts.php',
]
EPOCH = 0


def digest(data):
    return hashlib.sha256(data).hexdigest()


def copy(source, destination):
    if source.is_symlink() or not source.is_file():
        raise ValueError(f'Unexpected source: {source}')
    destination.parent.mkdir(parents=True, exist_ok=True)
    shutil.copyfile(source, destination)
    destination.chmod(0o755 if source.stat().st_mode & 0o111 else 0o644)


def shared(dest):
    protocol = sorted((CMS / PROTOCOL).glob('*.php'))
    expected = ''.join(f'{digest(path.read_bytes())}  src/{path.name}\n' for path in protocol).encode()
    if digest(expected) != PROTOCOL_MANIFEST:
        raise ValueError('Canonical G1 protocol manifest differs from the accepted G4 SHA-256')
    sources = protocol + sorted((CMS / PACKAGE).glob('*.php')) + [CMS / filename for filename in DATA]
    lines = []
    for path in sources:
        relative = path.relative_to(CMS)
        target = dest / 'shared' / relative
        copy(path, target)
        value = digest(target.read_bytes())
        if value != digest(path.read_bytes()):
            raise ValueError(f'Copy changed: {relative}')
        lines.append(f'{value}  shared/{relative}\n')
    (dest / 'shared/source-manifest.sha256').write_text(''.join(sorted(lines)))
    (dest / 'shared/protocol-manifest.sha256').write_bytes(expected)


def archive(source, target):
    root = source.resolve()
    with target.open('xb') as stream, gzip.GzipFile(filename='', mode='wb', fileobj=stream, mtime=EPOCH, compresslevel=9) as output:
        with tarfile.open(fileobj=output, mode='w|', format=tarfile.PAX_FORMAT) as tar:
            for path in sorted(root.rglob('*')):
                relative = path.relative_to(root).as_posix()
                if path.is_symlink() or not (path.is_dir() or path.is_file()):
                    raise ValueError(f'Unexpected member: {relative}')
                if {'.git', '.env'}.intersection(Path(relative).parts):
                    raise ValueError(f'Unexpected build input: {relative}')
                member = tarfile.TarInfo(relative)
                member.mode = 0o755 if path.is_dir() or path.stat().st_mode & stat.S_IXUSR else 0o644
                member.mtime = EPOCH
                if path.is_dir():
                    member.type = tarfile.DIRTYPE
                    tar.addfile(member)
                else:
                    body = path.read_bytes()
                    member.size = len(body)
                    tar.addfile(member, io.BytesIO(body))


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('destination', type=Path, help='new clean runtime directory')
    parser.add_argument('artifact', type=Path, help='new gzip archive outside the runtime directory')
    args = parser.parse_args()
    dest = args.destination.resolve()
    artifact = args.artifact.resolve()
    if artifact == dest or dest in artifact.parents:
        parser.error('artifact must be outside the clean runtime directory')
    dest.mkdir(mode=0o755)
    copy(ROOT.parents[1] / 'LICENSE', dest / 'LICENSE')
    for name in ['composer.json', 'composer.lock']:
        copy(ROOT / name, dest / name)
    for area in ['app', 'bootstrap', 'bin', 'database', 'public']:
        for path in sorted((ROOT / area).rglob('*')):
            if path.is_file() or path.is_symlink():
                copy(path, dest / path.relative_to(ROOT))
    shared(dest)
    subprocess.run(['composer', 'install', '--no-dev', '--prefer-dist', '--no-interaction', '--no-plugins', '--no-scripts',
                    '--no-progress', '--classmap-authoritative'], check=True, cwd=dest)
    installed = json.loads((dest / 'vendor/composer/installed.json').read_text())['packages']
    lock = json.loads((dest / 'composer.lock').read_text())['packages']
    if len(installed) != len(lock) or any(entry.get('installation-source') != 'dist' or entry['dist']['type'] == 'path' for entry in installed):
        raise ValueError('Expected exact published dist installs')
    archive(dest, artifact)
    print(f'{digest(artifact.read_bytes())}  {artifact}')


if __name__ == '__main__':
    main()
