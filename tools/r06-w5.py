#!/usr/bin/env python3
"""Check W5 resources for fresh Module, Theme and Carrier publication on Linux.

The study directory contains fixtures/<case>/{archive.tar,target.json} and
runs/<case>-{trace,clean-1,clean-2}/ from the existing isolated W5 runner.
This checks packaged work. It also reports runtime I/O and clean observations.
"""

import argparse
from collections import Counter, defaultdict
from hashlib import sha256
import json
from pathlib import Path, PurePosixPath
import re
import tarfile

ARCHIVE_CHUNK = 65536
TREE_CHUNK = 8192
RESERVATION_BLOCK = 4096
MIB = 1024 * 1024
# Retain the useful R06 limits on this controlled one-vCPU profile.
CLEAN_LIMITS = {'module': (3, 128, 40), 'theme': (8, 192, 144), 'carrier': (3, 128, 40)}
PHASES = ('intake', 'verifyIntake', 'unpack', 'seal', 'verifyTree', 'publish')
PATH_CALLS = set("""
    access faccessat faccessat2 open openat openat2 creat stat stat64 lstat lstat64 statx
    newfstatat fstatat64 readlink readlinkat statfs statfs64
    mkdir mkdirat rmdir unlink unlinkat link linkat symlink symlinkat
    rename renameat renameat2 chmod fchmodat fchmodat2 chown fchownat lchown
    truncate utime utimes utimensat futimesat inotify_add_watch
    execve execveat name_to_handle_at open_by_handle_at
    listxattr llistxattr getxattr lgetxattr setxattr lsetxattr removexattr lremovexattr
    mknod mknodat getcwd chdir
""".split())
FILE_CALLS = set("""
    read readv write writev pread64 preadv preadv2 pwrite64 pwritev pwritev2
    close close_range fstat fstat64 fstatfs fstatfs64 fchmod fchown ftruncate
    getdents getdents64 lseek _llseek flock fcntl fcntl64 fsync fdatasync syncfs
    fallocate readahead fadvise64 fadvise64_64 flistxattr fgetxattr fsetxattr
    fremovexattr sendfile sendfile64 copy_file_range splice sync_file_range
    dup dup2 dup3 mmap mmap2 msync fchdir
""".split())
CALL = re.compile(r'^\s*\d+\s+\d+\.\d+\s+(\w+)\(')
DESCRIPTOR = re.compile(r'\b\d+</')
TRANSFER = re.compile(r'\b(read|write)\(\d+<(/[^>]+)>, .+ = (\d+)\s')
PACKAGE_PATH = re.compile(r'(?:<|")/(?:scratch|input)(?:[/">])')
RENAME = {'rename', 'renameat', 'renameat2'}
SYNC = {'fsync', 'fdatasync'}
MODES = {'chmod', 'fchmodat', 'fchmodat2', 'fchmod'}
MKDIR = {'mkdir', 'mkdirat'}
MARKERS = ('ANNABEL_R06_W5_NATIVE_BEGIN', 'ANNABEL_R06_W5_NATIVE_END')
CASES = {
    'module-compact-1', 'module-compact-8', 'module-compact-16', 'module-wide-16',
    'module-deep-16', 'module-files-16', 'module-retained', 'theme-compact-4',
    'theme-compact-32', 'theme-compact-64', 'theme-wide-64', 'theme-deep-64',
    'theme-files-64', 'theme-retained',
}
G1_PINS = {
    'module-g1-max': (
        'bdd3b791f550da6aecaee733e35360ed6285018d5fc039c6922d4721a2c5479d',
        '5d09dcd9fa352028f3d5fd2d605d073a584d4fe35dfdeeb51f93f45fa889b69a',
    ),
    'theme-g1-max': (
        'eb460d89d78e8bd16e189a9c6f4b839d09a20b61d28d29ea88124302b4b58714',
        'd42850c9b2d1bf534a2ed706f4332e5bd3726bb7065093d2b0e84d7739050de6',
    ),
    'carrier-g1-max': (
        '4bb79d61dfbf97ab68e86b25201caacb14d3cb90454d565765dfdd823385e52b',
        '5b4aa67b2f98f782c174120c6e10f2f207518bd049740c0a3e8d5a46cb86f3b4',
    ),
    'carrier-component-peak': (
        'da0bd32ad437560f45aa9643b8fb99b8cdd1bf537fc8a1e776f4522e2b71ad1b',
        '164f395d69425517ac391c0b663809132e9defe098c40c04b13533f401378d81',
    ),
}


def require(condition, reason):
    if not condition:
        raise ValueError(reason)


def chunks(size, block):
    return (size + block - 1) // block


def sha(path):
    digest = sha256()
    with path.open('rb') as stream:
        for block in iter(lambda: stream.read(1024 * 1024), b''):
            digest.update(block)
    return digest.hexdigest()


def read_json(archive, path):
    return json.load(archive.extractfile(path))


def shape(files, dirs):
    return {'files': len(files), 'directories': len(dirs),
            'maxDepth': max(len(p.parts) for p in files.keys() | dirs),
            'payloadBytes': sum(files.values())}


def geometry(path, subtree):
    files = {}
    dirs = set()
    component = None
    with tarfile.open(path, 'r:') as archive:
        wrapper = archive.getmember('package.json').size
        for member in archive:
            if not member.name.startswith('artifact/'):
                continue
            relative = PurePosixPath(member.name.removeprefix('artifact/'))
            require(relative.parts and '..' not in relative.parts and not relative.is_absolute(),
                    f'{path}: unexpected archived path')
            if member.isdir():
                dirs.add(relative)
            elif member.isfile():
                files[relative] = member.size
            else:
                raise ValueError(f'{path}: unexpected archived object')

        # One inventory hash and two secure PackageTree scans cover every file.
        # Add each explicit semantic read of these positive W5 fixture roles.
        if PurePosixPath('module.json') in files:
            manifest = read_json(archive, 'artifact/module.json')
            require(not ({'assets', 'localization', 'admin'} & manifest.keys()),
                    f'{path}: distinguish the optional Module validators in a separate case')
            extra = [files[PurePosixPath('module.json')]] * 2
            if subtree is not None:
                subfiles = {p.relative_to(subtree): size for p, size in files.items() if subtree in p.parents}
                subdirs = {p.relative_to(subtree) for p in dirs if subtree in p.parents}
                component = subfiles, subdirs
                manifest_path = subtree / 'component.json'
                manifest = read_json(archive, 'artifact/' + str(manifest_path))
                # The native component preparation hashes its own inventory.
                extra.extend(subfiles.values())
                extra.extend([files[manifest_path]] * 2)
                extra.extend(subfiles[PurePosixPath(view)] for view in manifest['renderer']['views'].values())
                extra.extend(subfiles[PurePosixPath(locale)]
                             for locale in manifest.get('localization', {}).get('catalogues', {}).values())
        else:
            manifest = read_json(archive, 'artifact/theme.json')
            require('previewImage' not in manifest, f'{path}: distinguish preview image reads')
            extra = [files[PurePosixPath('theme.json')]] * 2
            extra.extend(size for file, size in files.items() if file.name.endswith('.razor.php'))
            if 'settings' in manifest:
                extra.append(files[PurePosixPath(manifest['settings']['schema'])])
            if 'localization' in manifest:
                for locale in manifest['localization']['catalogues'].values():
                    extra.append(files[PurePosixPath(locale)])
            if 'assets' in manifest:
                descriptor = PurePosixPath(manifest['assets']['manifest'])
                extra.extend([files[descriptor]] * 2)
                for asset in read_json(archive, 'artifact/' + str(descriptor))['files']:
                    size = files[descriptor.parent / asset]
                    # Both ThemeArtifact and PackageAssets sample MIME and hash.
                    extra.extend([size, min(size, 1024)] * 2)
    require(files and all(file.parent in dirs or not file.parent.parts for file in files),
            f'{path}: missing parents or empty tree')
    return files, dirs, wrapper, extra, component


def next_phase(phase, call, line):
    if phase == 'intake' and call in ('openat', 'open') and 'intake.tar", O_RDONLY' in line:
        return 'verifyIntake'
    if phase == 'verifyIntake' and call == 'lseek' and 'intake.tar>, 0, SEEK_SET) = 0' in line:
        return 'unpack'
    if phase == 'unpack' and call == 'close' and 'intake.tar>) = 0' in line:
        return 'seal'
    if phase == 'seal' and call == 'flock' and '.g2-lock>, LOCK_EX) = 0' in line:
        return 'verifyTree'
    if phase == 'verifyTree' and call in RENAME and '/candidate"' in line:
        return 'publish'
    return phase


def area(path):
    if path == '/input/archive.tar':
        return 'archive'
    if path == '/input/target.json':
        return 'target'
    if path.endswith('/intake.tar'):
        return 'intake'
    if '/candidate/artifact/' in path:
        return 'tree'
    if '/candidate/' in path:
        return 'metadata'
    return 'runtime'


def trace(path):
    phases = {}
    phase = None
    markers = []
    with path.open() as stream:
        for line in stream:
            if MARKERS[0] in line:
                markers.append('begin')
                phase = PHASES[0]
                continue
            if MARKERS[1] in line:
                markers.append('end')
                phase = None
                continue
            if phase is None:
                continue
            match = CALL.match(line)
            require(match is not None, f'{path}: split or unrecognized native syscall')
            call = match[1]
            phase = next_phase(phase, call, line)
            data = phases.setdefault(phase, defaultdict(Counter))
            if call not in PATH_CALLS and (call not in FILE_CALLS or not DESCRIPTOR.search(line)):
                if call in FILE_CALLS and ' = -1 ' in line:
                    data['unattributedFailedDescriptorOps'][call] += 1
                continue
            data['filesystemCalls'][call] += 1
            if ' = -1 ' in line:
                data['failedFilesystemCalls'][call] += 1
            if PACKAGE_PATH.search(line):
                data['packageCalls'][call] += 1
            move = TRANSFER.search(line)
            if move:
                operation, pathname, count = move.groups()
                field = f'{operation}:{area(pathname)}'
                data['fileTransfers'][field] += 1
                data['fileBytes'][field] += int(count)
    require(markers == ['begin', 'end'] and tuple(phases) == PHASES,
            f'{path}: incomplete or non-fresh publication')
    return phases


def limits(files, dirs, sizes, semantic_reads, subtree, component):
    a, target, wrapper = sizes
    metadata = target + wrapper
    payload = sum(files.values())
    stream = chunks(a, ARCHIVE_CHUNK)
    write_tree = sum(chunks(n, ARCHIVE_CHUNK) for n in files.values())

    # Linux profile with canonical /scratch/staging/.attempt-.../candidate/artifact.
    # An uncached no-link validation can lstat each prefix plus the object.
    # Opening and closing adds the actual calls, fstat/seek and stream setup.
    def validation(depth):
        return depth + 1

    def handle(depth):
        return depth + 6

    def create(depth):
        return validation(depth - 1) + handle(depth)

    def mkdir(depth):
        return validation(depth - 1) + depth + 2

    def sync(depth):
        return validation(depth) + handle(depth) + 1

    def root_check():
        return sum(validation(level) for level in (0, 1, 2))

    file_depths = [5 + len(path.parts) for path in files]
    dir_depths = [5] + [5 + len(path.parts) for path in dirs]
    body_reads = 3 * sum(chunks(n, TREE_CHUNK) + 2 for n in files.values())
    body_reads += sum(chunks(n, TREE_CHUNK) + 2 for n in semantic_reads)
    metadata_reads = 2 * sum(chunks(n, TREE_CHUNK) + 2 for n in (target, wrapper))

    # All entries and dot records can be returned individually. Count reads of
    # directories for two secure scans, the domain inventory and its asset walk.
    dir_stream = sum(handle(depth) for depth in dir_depths) + len(files) + 4 * len(dir_depths)
    scan = sum(2 * validation(depth) for depth in dir_depths) + dir_stream
    scan += sum(1 + 3 * validation(depth) + handle(depth) + 2 for depth in file_depths)
    domain = 2 * dir_stream + 2 * validation(5)
    domain += sum(2 * validation(depth) + depth + 12 for depth in file_depths + dir_depths)
    if component is not None:
        subfiles, subdirs = component
        root_depth = 5 + len(subtree.parts)
        subfile_depths = [root_depth + len(path.parts) for path in subfiles]
        subdir_depths = [root_depth] + [root_depth + len(path.parts) for path in subdirs]
        # Scoped inventory uses one walker, in addition to the whole carrier.
        domain += validation(root_depth) + sum(handle(depth) + 4 for depth in subdir_depths) + len(subfiles)
        domain += sum(2 * validation(depth) + depth + 12 for depth in subfile_depths + subdir_depths)
    # Get a protected path, plus the semantic helper's own path/open checks.
    domain += len(semantic_reads) * (3 * validation(max(file_depths)) + handle(max(file_depths)) + 6)

    # Count product-path calls. Runtime imports are tracked in raw Qfs separately.
    control = {
        'intake': handle(2) + 2 * validation(2) + root_check() + mkdir(3) + validation(3) + 1
                  + 4 * validation(2) + handle(2) + create(4) + validation(4) + 4,
        'verifyIntake': handle(4) + 3 * validation(4) + 3,
        'unpack': mkdir(4) + sum(mkdir(depth) for depth in dir_depths)
                  + sum(create(depth) + 1 for depth in file_depths) + validation(4) + 4,
        'seal': 2 * (create(5) + validation(5) + 2)
                + sum(validation(depth) + 1 for depth in file_depths)
                + sum(validation(depth) + sync(depth) + 1 for depth in dir_depths)
                + sync(4) + 2 * (root_check() + validation(3))
                + create(3) + 4 * validation(3) + handle(3) + 3,
        'verifyTree': 2 * scan + domain + handle(4) + 4 + 3 * validation(4)
                      + 4 * (4 * validation(5) + handle(5) + 2),
        'publish': sync(2) + root_check() + 2 * validation(3) + handle(3)
                   + validation(4) + 10,
    }
    transfers = {
        'intake': stream * 2 + 1 + chunks(target, TREE_CHUNK) + 2,
        'verifyIntake': stream + 1,
        'unpack': stream + 1 + write_tree,
        'seal': chunks(target, ARCHIVE_CHUNK) + chunks(wrapper, ARCHIVE_CHUNK),
        'verifyTree': body_reads + metadata_reads,
        'publish': 0,
    }
    exact = {
        'intake': {'read:target': target, 'read:archive': a, 'write:intake': a},
        'verifyIntake': {'read:intake': a},
        'unpack': {'read:intake': a, 'write:tree': payload},
        'seal': {'write:metadata': metadata},
        'verifyTree': {'read:tree': 3 * payload + sum(semantic_reads), 'read:metadata': 2 * metadata},
        'publish': {},
    }
    return control, transfers, exact


def assess(folder, label):
    fixture = folder / 'fixtures' / label
    archive = fixture / 'archive.tar'
    target_bytes = (fixture / 'target.json').read_bytes()
    target = json.loads(target_bytes)
    identity = {
        'archiveSha256': sha(archive),
        'archiveBytes': archive.stat().st_size,
        'targetRef': sha256(target_bytes).hexdigest(),
    }
    require(target['package']['archiveSha256'] == identity['archiveSha256']
            and target['package']['archiveBytes'] == identity['archiveBytes'], 'fixture pin differs')
    subtree = PurePosixPath(target['owner']['subtreePath']) if target['extension']['kind'] == 'component' else None
    files, dirs, wrapper, semantic_reads, component = geometry(archive, subtree)
    tree = shape(files, dirs)
    component_tree = None if component is None else shape(*component) | {
        'path': str(subtree), 'sha256': target['owner']['subtreeSha256'],
    }
    if label in G1_PINS:
        require((identity['archiveSha256'], identity['targetRef']) == G1_PINS[label], f'{label}: G1 pin differs')
        entries, payload = (1024, 64 * MIB) if label.startswith('theme') else (512, 16 * MIB)
        require((len(files) + len(dirs), tree['payloadBytes'], tree['maxDepth']) == (entries, payload, 12),
                f'{label}: G1 combined input geometry differs')
    if label == 'carrier-component-peak':
        require(component is not None and (len(component[0]) + len(component[1]),
                 component_tree['payloadBytes'], component_tree['maxDepth']) == (125, 2 * MIB, 8),
                f'{label}: native component peak differs')
    sizes = identity['archiveBytes'], len(target_bytes), wrapper
    control, transfers, exact = limits(files, dirs, sizes, semantic_reads, subtree, component)
    profiles = []
    clean = []
    for mode in ('clean-1', 'clean-2', 'trace'):
        run = folder / 'runs' / f'{label}-{mode}'
        report = json.loads((run / 'result.json').read_bytes())
        require(all(report[k] == v for k, v in identity.items()), f'{run}: extracted receipt differs')
        require((run / 'markers.log').read_text().splitlines() == list(MARKERS), f'{run}: boundary differs')
        profiles.append((run / 'profile.txt').read_text())
        if label in G1_PINS:
            require(' - ext4 ' in (run / 'ext4.txt').read_text(), f'{run}: expected ext4 mount evidence')
        if mode != 'trace':
            clean.append(report)
    require(len(set(profiles)) == 1, f'{label}: trace and clean profile differ')
    profile = profiles[0].splitlines()
    require(len(profile) == 6 and profile[0].startswith('PHP 8.5.13 (cli)')
            and profile[1:] == ['Linux aarch64', 'ext2/ext3', '100000 100000', '1073741824', '0'],
            f'{label}: resource limits require the pinned profile')

    seconds, rss_mib, disk_mib = CLEAN_LIMITS[label.split('-')[0]]
    failures = []
    for repeat, report in enumerate(clean, 1):
        if not (0 < report['elapsedNs'] <= seconds * 10**9):
            failures.append(f'clean-{repeat}: wall time exceeds {seconds} s')
        cpu = report['userCpuUs'] + report['systemCpuUs']
        if not (0 < cpu <= seconds * 10**6):
            failures.append(f'clean-{repeat}: CPU exceeds the {seconds} s one-vCPU allowance')
        if not (0 < report['processPeakRssKiB'] <= rss_mib * 1024):
            failures.append(f'clean-{repeat}: process RSS exceeds {rss_mib} MiB')
    # PackageWorkspace charges one block for the attempt, one per directory
    # (including the two created roots), then at least a block per file.
    blocks = 3 + len(dirs) + sum(max(1, chunks(n, RESERVATION_BLOCK))
                                 for n in [*files.values(), *sizes])
    reserved = blocks * RESERVATION_BLOCK
    if reserved > disk_mib * MIB:
        failures.append(f'logical charged staging exceeds {disk_mib} MiB')

    phases = trace(folder / 'runs' / f'{label}-trace' / 'strace.log')
    calls = Counter()
    for phase, item in phases.items():
        native = item['filesystemCalls']
        package = item['packageCalls']
        data_calls = package['read'] + package['write']
        path_calls = sum(package.values()) - data_calls
        item['rawQfs'] = sum(native.values())
        item['packageQfs'] = sum(package.values())
        item['runtimeQfs'] = item['rawQfs'] - item['packageQfs']
        item['pathCalls'] = path_calls
        item['transferCalls'] = data_calls
        item['pathCeiling'] = control[phase]
        item['transferCeiling'] = transfers[phase]
        item['expectedBytes'] = exact[phase]
        account = {k: v for k, v in item['fileBytes'].items() if not k.endswith(':runtime') and v}
        if account != exact[phase]:
            failures.append(f'{phase}: exact successful file bytes differ')
        if path_calls > control[phase]:
            failures.append(f'{phase}: path calls {path_calls} exceed {control[phase]}')
        if data_calls > transfers[phase]:
            failures.append(f'{phase}: transfer calls {data_calls} exceed {transfers[phase]}')
        calls.update(package)
    required = [(MKDIR, len(dirs) + 3), (SYNC, len(files) + len(dirs) + 6),
                (MODES, len(files) + len(dirs) + 5), (RENAME, 1), ({'flock'}, 1)]
    for names, expected in required:
        actual = sum(calls[name] for name in names)
        if actual != expected:
            failures.append(f'{sorted(names)}: {actual} instead of {expected}')
    return identity | tree | {
        'metadataBytes': sizes[1] + sizes[2], 'nativeProfile': profiles[0], 'componentSubtree': component_tree,
        'rawQfs': sum(item['rawQfs'] for item in phases.values()), 'phases': phases,
        'clean': clean, 'violations': failures,
        'logicalChargedStagingBytes': reserved,
        'limits': {'wallNs': seconds * 10**9, 'cpuUs': seconds * 10**6,
                   'peakRssKiB': rss_mib * 1024, 'logicalChargedStagingBytes': disk_mib * MIB},
    }


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('study', type=Path)
    parser.add_argument('output', type=Path)
    selection = parser.add_mutually_exclusive_group()
    selection.add_argument('--case', action='append', choices=sorted(CASES | G1_PINS.keys()),
                           help='run an explicit subset for diagnostics')
    selection.add_argument('--g1-maxima', action='store_true', help='check the four combined upper-bound inputs')
    args = parser.parse_args()
    selected = set(args.case or (G1_PINS if args.g1_maxima else CASES))
    results = {label: assess(args.study, label) for label in sorted(selected)}
    with args.output.open('x') as stream:
        json.dump({'fullStructuralSet': selected == CASES, 'fullG1MaximaSet': selected == G1_PINS.keys(),
                   'oldOfficialCredit': 0, 'cases': results},
                  stream, sort_keys=True, indent=2)
        stream.write('\n')
    for label, result in results.items():
        print(f'{label} Qfs={result["rawQfs"]} '
              + ('PASS' if not result['violations'] else ', '.join(result['violations'])))
    return int(any(result['violations'] for result in results.values()))


if __name__ == '__main__':
    raise SystemExit(main())
