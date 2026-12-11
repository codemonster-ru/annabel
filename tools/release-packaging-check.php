<?php

declare(strict_types=1);

/**
 * Checks that public Composer manifests and package splitting are releasable.
 */

$root = dirname(__DIR__);
$violations = [];

$packageManifests = packageComposerFiles($root);
$publicManifests = array_merge(
    $packageManifests,
    [
        $root . '/skeleton/annabel-skeleton/composer.json',
        $root . '/applications/annabel-cms/composer.json',
    ],
);

foreach ($publicManifests as $composerFile) {
    inspectComposerManifest($root, $composerFile, $violations);
    inspectChangelog($root, $composerFile, $violations);
    inspectReleaseFiles($root, $composerFile, $violations);
}

inspectSplitWorkflows($root, $violations);
inspectMirrorInventory($root, $publicManifests, $violations);
inspectPackageTestMatrix($root, $packageManifests, $violations);
inspectCmsAssets($root, $violations);

if ($violations !== []) {
    fwrite(STDERR, "Release packaging violations:\n\n");

    foreach ($violations as $violation) {
        fwrite(STDERR, " - {$violation}\n");
    }

    exit(1);
}

printf("Release packaging is valid (%d public manifests checked).\n", count($publicManifests));

/**
 * @return list<string>
 */
function packageComposerFiles(string $root): array
{
    $files = glob($root . '/packages/*/composer.json') ?: [];
    sort($files);

    return $files;
}

/**
 * @param list<string> $violations
 */
function inspectComposerManifest(string $root, string $composerFile, array &$violations): void
{
    $composer = json_decode((string) file_get_contents($composerFile), true, flags: JSON_THROW_ON_ERROR);
    $relativeFile = relativePath($root, $composerFile);

    foreach (['require', 'conflict', 'replace', 'provide'] as $section) {
        if (!isset($composer[$section]) || !is_array($composer[$section])) {
            continue;
        }

        foreach ($composer[$section] as $package => $constraint) {
            if (!is_string($constraint)) {
                continue;
            }

            if (str_contains($constraint, '@dev')) {
                $violations[] = "{$relativeFile}: {$section}.{$package} must not require dev stability in a public release constraint";
            }
        }
    }

    if (str_contains((string) ($composer['version'] ?? ''), 'dev')) {
        $violations[] = "{$relativeFile}: public release manifests must not pin a dev version";
    }

    foreach (($composer['repositories'] ?? []) as $index => $repository) {
        if (!is_array($repository) || ($repository['type'] ?? null) !== 'path') {
            continue;
        }

        if (($repository['canonical'] ?? null) !== false) {
            $violations[] = "{$relativeFile}: repositories.{$index}.canonical must be false for local package development";
        }
    }
}

/**
 * @param list<string> $violations
 */
function inspectChangelog(string $root, string $composerFile, array &$violations): void
{
    $packageDirectory = dirname($composerFile);
    $changelogFile = $packageDirectory . '/CHANGELOG.md';

    if (!is_file($changelogFile)) {
        return;
    }

    $composer = json_decode((string) file_get_contents($composerFile), true, flags: JSON_THROW_ON_ERROR);
    $relativeFile = relativePath($root, $changelogFile);
    $contents = (string) file_get_contents($changelogFile);

    if (!preg_match('/^##\s+\[([0-9]+\.[0-9]+\.[0-9]+)\]\s+-\s+([0-9]{4}-[0-9]{2}-[0-9]{2})\s*$/m', $contents, $matches)) {
        $violations[] = "{$relativeFile}: first release heading must use ## [x.y.z] - YYYY-MM-DD so split releases can extract notes";

        return;
    }

    $releaseVersion = $matches[1];
    $branchAlias = $composer['extra']['branch-alias']['dev-main'] ?? null;

    if (!is_string($branchAlias) || !preg_match('/^([0-9]+\.[0-9]+)\.x-dev$/', $branchAlias, $aliasMatches)) {
        return;
    }

    if (!str_starts_with($releaseVersion, $aliasMatches[1] . '.')) {
        $violations[] = "{$relativeFile}: release {$releaseVersion} does not match branch alias {$branchAlias}";
    }
}

/**
 * @param list<string> $violations
 */
function inspectReleaseFiles(string $root, string $composerFile, array &$violations): void
{
    $directory = dirname($composerFile);

    foreach (['README.md', 'LICENSE'] as $file) {
        $path = $directory . '/' . $file;

        if (!is_file($path)) {
            $violations[] = relativePath($root, $path) . ': required release file is missing';
        }
    }
}

/**
 * @param list<string> $packageManifests
 * @param list<string> $violations
 */
function inspectPackageTestMatrix(string $root, array $packageManifests, array &$violations): void
{
    $workflowFile = $root . '/.github/workflows/tests.yml';

    if (!is_file($workflowFile)) {
        $violations[] = '.github/workflows/tests.yml: package test workflow is missing';

        return;
    }

    $contents = (string) file_get_contents($workflowFile);

    foreach ($packageManifests as $composerFile) {
        $packageDirectory = relativePath($root, dirname($composerFile));

        if (!preg_match('/^\\s+-\\s+' . preg_quote($packageDirectory, '/') . '\\s*$/m', $contents)) {
            $violations[] = ".github/workflows/tests.yml: {$packageDirectory} is missing from the package test matrix";
        }
    }
}

/**
 * @param list<string> $violations
 */
function inspectCmsAssets(string $root, array &$violations): void
{
    inspectCmsAssetBundle(
        $root,
        'admin',
        'applications/annabel-cms/public/admin/assets',
        'resources/js/main.js',
        $violations,
    );

    inspectCmsAssetBundle(
        $root,
        'setup',
        'applications/annabel-cms/public/setup/assets',
        'resources/js/main.js',
        $violations,
    );
}

/**
 * @param list<string> $violations
 */
function inspectCmsAssetBundle(
    string $root,
    string $name,
    string $relativeAssetsDirectory,
    string $entrypoint,
    array &$violations,
): void {
    $assetsDirectory = $root . '/' . $relativeAssetsDirectory;
    $manifestPath = $relativeAssetsDirectory . '/.vite/manifest.json';
    $manifestFile = $root . '/' . $manifestPath;

    if (!is_file($manifestFile)) {
        $violations[] = "{$manifestPath}: compiled {$name} assets must be shipped";

        return;
    }

    $manifest = json_decode((string) file_get_contents($manifestFile), true);
    $entry = is_array($manifest) ? ($manifest[$entrypoint] ?? null) : null;

    if (!is_array($entry) || !is_string($entry['file'] ?? null)) {
        $violations[] = "{$manifestPath}: {$name} entrypoint is missing";

        return;
    }

    $stylesheets = $entry['css'] ?? [];

    if (!is_array($stylesheets)) {
        $violations[] = "{$manifestPath}: {$name} stylesheets must be an array";

        return;
    }

    $files = [$entry['file']];

    foreach ($stylesheets as $stylesheet) {
        if (is_string($stylesheet)) {
            $files[] = $stylesheet;
        }
    }

    foreach ($files as $file) {
        if (!is_file($assetsDirectory . '/' . ltrim($file, '/'))) {
            $violations[] = "{$relativeAssetsDirectory}/{$file}: manifest target is missing";
        }
    }
}

/**
 * @param list<string> $violations
 */
function inspectSplitWorkflows(string $root, array &$violations): void
{
    $splitFile = '.github/workflows/split-ci.yml';
    $publisherFile = '.github/workflows/publisher.yml';

    if (is_file($root . '/.github/workflows/split.yml')) {
        $violations[] = '.github/workflows/split.yml: retired publication workflow must remain absent';
    }

    if (!is_file($root . '/' . $splitFile) || !is_file($root . '/' . $publisherFile)) {
        $violations[] = 'Release packaging requires both the Split Packages and Publisher workflows';

        return;
    }

    $split = (string) file_get_contents($root . '/' . $splitFile);
    $publisher = (string) file_get_contents($root . '/' . $publisherFile);

    if (!str_contains($split, 'run: python3 .github/scripts/split_packages.py qualify')
        || preg_match('/^[ \t]*(?:tags|tags-ignore|workflow_dispatch|environment):|\bcontents:[ \t]*write\b|\bsecrets\.|\bgit[ \t]+push\b|(?:split_packages|package_publisher)\.py[ \t]+publish\b/m', $split)) {
        $violations[] = "{$splitFile}: qualification must stay read-only and use the exact split check";
    }

    if (!preg_match('/^on:\R[ \t]+workflow_dispatch:/m', $publisher)
        || preg_match('/^[ \t]+(?:push|pull_request|pull_request_target|workflow_call|workflow_run|repository_dispatch|release|schedule|tags):/m', $publisher)
        || !str_contains($publisher, 'run: python3 .github/scripts/package_publisher.py publish ')) {
        $violations[] = "{$publisherFile}: package publication must use only manual Publisher dispatch";
    }
}

/**
 * @param list<string> $publicManifests
 * @param list<string> $violations
 */
function inspectMirrorInventory(string $root, array $publicManifests, array &$violations): void
{
    $inventoryFile = '.github/scripts/package-mirrors.tsv';

    if (!is_file($root . '/' . $inventoryFile)) {
        $violations[] = "{$inventoryFile}: package mirror inventory is missing";

        return;
    }

    $expected = [];

    foreach ($publicManifests as $composerFile) {
        $directory = relativePath($root, dirname($composerFile));
        $name = basename($directory);
        $packageId = match ($directory) {
            'skeleton/annabel-skeleton' => 'skeleton',
            'applications/annabel-cms' => 'cms',
            default => $name,
        };
        $mirror = $packageId === 'framework' ? 'annabel-framework' : $name;
        $expected[$directory] = "{$packageId}\t{$directory}\tcodemonster-ru/{$mirror}";
    }

    $entries = file($root . '/' . $inventoryFile, FILE_IGNORE_NEW_LINES) ?: [];

    foreach ($entries as $index => $entry) {
        $columns = explode("\t", $entry);

        if (count($columns) !== 3 || ($expected[$columns[1]] ?? null) !== $entry) {
            $line = $index + 1;
            $violations[] = "{$inventoryFile}: invalid or duplicate package mirror entry on line {$line}";

            continue;
        }

        unset($expected[$columns[1]]);
    }

    foreach ($expected as $directory => $entry) {
        $violations[] = "{$inventoryFile}: missing mirror entry for {$directory}";
    }
}

function relativePath(string $root, string $path): string
{
    return ltrim(str_replace($root, '', $path), DIRECTORY_SEPARATOR);
}
