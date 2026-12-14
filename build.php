<?php

namespace Deployer;

/**
 * Shared local-build implementation.
 *
 *     import('vendor/generoi/deployer-genero/build.php');
 *
 * Only the implementations live here. The `build` and `deploy` task *lists*
 * stay in each project's deploy.php on purpose: they document that project's
 * pipeline, and reading deploy.php should tell you what a deploy does.
 *
 * `cache:clear` stays per project — it genuinely differs across sites.
 * `build:theme` ships a shared default (`composer build`) with optional
 * pre-built asset cache restore/export for CI (`DEPLOYER_THEME_BUILD_CACHE_HIT`
 * / `DEPLOYER_THEME_BUILD_EXPORT` / `DEPLOYER_THEME_BUILD_PATHS`), and projects
 * with custom build steps can still override `build:theme` and call
 * `restoreCachedThemeBuild()` inside it.
 *
 * Any setting below can be overridden per project, e.g. a site that needs an
 * extra path kept out of the artifact re-declares `build_artifact_exclude`.
 */

/*
 * The project root, computed from this file's own location: the package is
 * installed at <root>/vendor/generoi/deployer-genero, so the root is three
 * levels up.
 *
 * __DIR__ cannot be used directly (it is the package directory), and
 * Deployer\Support\deployer_root() cannot be used either — it does not exist
 * in Deployer 7, which half the fleet still runs. getcwd() is the fallback for
 * a non-standard install location.
 */
set('build_repository', function () {
    $root = dirname(__DIR__, 3);

    return is_file($root.'/composer.json') ? $root : getcwd();
});

// Named after the project directory, so concurrent builds of different projects
// cannot collide in /tmp.
//
// On GitHub Actions, build under $RUNNER_TEMP instead: from ubuntu-26.04 /tmp is
// a RAM-backed tmpfs with a ~6 GB per-user quota, which a full build exceeds
// ("Disk quota exceeded"). $RUNNER_TEMP is on the runner's disk and emptied
// after every job. https://github.com/actions/runner-images/issues/14777
set('build_path', function () {
    $tmp = getenv('RUNNER_TEMP') ?: '/tmp';

    return rtrim($tmp, '/').'/dep-'.basename(get('build_repository'));
});

set('build_artifact_dir', '{{build_path}}/artifact');

set('build_artifact_exclude', [
    '.git',
    'node_modules',
    '*.sql',
    '/.*',
    '/*.md',
    '/config/*.yml',
    '/config/patches',
    '/*.php',
    '/*.xml',
    '/*.yml',
]);

/*
 * Frontend build cache integration (used with generoi/github-actions).
 *
 * When CI has already restored compiled frontend output directories into the
 * workspace under an exact input hash, it sets:
 *   DEPLOYER_THEME_BUILD_CACHE_HIT=1
 *   DEPLOYER_THEME_BUILD_PATHS="web/app/themes/gds/build\n..."
 *
 * On a cache miss, CI sets DEPLOYER_THEME_BUILD_EXPORT=1 so the freshly built
 * directories are copied back from {{build_path}} into {{build_repository}}
 * after `build:theme`, where `actions/cache` saves them when the job succeeds.
 */
set('build_theme_command', 'composer build');
set('build_theme_paths', ['{{theme_dir}}/build']);
set('build_theme_timeout', 1000);
set('build_theme_cache_hit', fn () => getenv('DEPLOYER_THEME_BUILD_CACHE_HIT') === '1');
set('build_theme_export', fn () => getenv('DEPLOYER_THEME_BUILD_EXPORT') === '1');

/**
 * Validate and normalize a relative frontend build output path.
 */
function normalizeThemeBuildPath(string $path): string
{
    $trimmed = trim($path);

    if ($trimmed === '' || strpos($trimmed, '/') === 0 || strpos($trimmed, '\\') === 0) {
        throw new \InvalidArgumentException("build_theme_paths entry must be a relative path, got '$path'");
    }

    $normalized = trim(preg_replace('#^\./+#', '', str_replace('\\', '/', $trimmed)), '/');

    if ($normalized === '' || $normalized === '.') {
        throw new \InvalidArgumentException("build_theme_paths entry must not be empty or '.', got '$path'");
    }

    foreach (explode('/', $normalized) as $segment) {
        if ($segment === '..' || $segment === '') {
            throw new \InvalidArgumentException("build_theme_paths entry contains an invalid segment: '$path'");
        }
    }

    return $normalized;
}

/**
 * Parse a newline-, colon-, or comma-separated list of relative build paths.
 *
 * @return list<string>
 */
function parseThemeBuildPaths(string $raw): array
{
    $parts = preg_split('/[\r\n:,]+/', $raw) ?: [];
    $paths = [];

    foreach ($parts as $part) {
        $part = trim($part);
        if ($part === '') {
            continue;
        }
        $normalized = normalizeThemeBuildPath($part);
        if (! in_array($normalized, $paths, true)) {
            $paths[] = $normalized;
        }
    }

    return $paths;
}

/**
 * Resolve the list of compiled frontend output paths for this build.
 *
 * Prefers `DEPLOYER_THEME_BUILD_PATHS` when set by CI so the exact same list
 * governs cache hashing, restore, and export; falls back to `build_theme_paths`.
 *
 * @return list<string>
 */
function buildThemePaths(): array
{
    $env = getenv('DEPLOYER_THEME_BUILD_PATHS');
    if (is_string($env) && trim($env) !== '') {
        return parseThemeBuildPaths($env);
    }

    $paths = [];
    foreach ((array) get('build_theme_paths', []) as $entry) {
        $parsed = trim(parse((string) $entry));
        if ($parsed === '') {
            continue;
        }
        $normalized = normalizeThemeBuildPath($parsed);
        if (! in_array($normalized, $paths, true)) {
            $paths[] = $normalized;
        }
    }

    return $paths;
}

/**
 * Return true when `$dir` exists and contains at least one file (recursively).
 */
function themeBuildDirHasFiles(string $dir): bool
{
    if (! is_dir($dir)) {
        return false;
    }

    $iterator = new \RecursiveIteratorIterator(
        new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
    );

    foreach ($iterator as $item) {
        if ($item->isFile() || $item->isLink()) {
            return true;
        }
    }

    return false;
}

/**
 * Restore pre-built frontend asset directories from `{{build_repository}}` into
 * `{{build_path}}` when `build_theme_cache_hit` is true.
 *
 * Verifies every expected directory exists and is non-empty before copying
 * anything; returns false on any discrepancy so the caller falls back to a full
 * frontend build.
 */
function restoreCachedThemeBuild(): bool
{
    if (! get('build_theme_cache_hit')) {
        return false;
    }

    $paths = buildThemePaths();
    if ($paths === []) {
        warning('build:theme: cache hit signaled, but build_theme_paths is empty; rebuilding');

        return false;
    }

    $repo = rtrim(parse('{{build_repository}}'), '/');
    $buildPath = rtrim(parse('{{build_path}}'), '/');

    foreach ($paths as $rel) {
        if (! themeBuildDirHasFiles($repo.'/'.$rel)) {
            warning("build:theme: cached directory '$rel' is missing or empty in workspace; rebuilding");

            return false;
        }
    }

    foreach ($paths as $rel) {
        $src = $repo.'/'.$rel.'/';
        $dst = $buildPath.'/'.$rel.'/';
        runLocally('mkdir -p '.escapeshellarg($buildPath.'/'.$rel));
        runLocally('rsync -r --delete --links '.escapeshellarg($src).' '.escapeshellarg($dst));

        if (! themeBuildDirHasFiles($buildPath.'/'.$rel)) {
            warning("build:theme: restored directory '$rel' is empty; rebuilding");

            return false;
        }
    }

    info('build:theme: restored cached frontend assets ('.implode(', ', $paths).')');

    return true;
}

/**
 * Copy freshly built frontend output directories from `{{build_path}}` back
 * into `{{build_repository}}` when `build_theme_export` is true (cache miss in
 * CI), so `actions/cache` can persist them at the end of a successful deploy.
 */
function exportThemeBuildToWorkspace(): void
{
    if (! get('build_theme_export') || get('build_theme_cache_hit')) {
        return;
    }

    $paths = buildThemePaths();
    if ($paths === []) {
        return;
    }

    $repo = rtrim(parse('{{build_repository}}'), '/');
    $buildPath = rtrim(parse('{{build_path}}'), '/');

    foreach ($paths as $rel) {
        if (! themeBuildDirHasFiles($buildPath.'/'.$rel)) {
            warning("build:theme:export: '$rel' is missing or empty in build_path; skipping export");

            return;
        }
    }

    foreach ($paths as $rel) {
        $src = $buildPath.'/'.$rel.'/';
        $dst = $repo.'/'.$rel.'/';
        runLocally('mkdir -p '.escapeshellarg($repo.'/'.$rel));
        runLocally('rsync -r --delete --links '.escapeshellarg($src).' '.escapeshellarg($dst));
    }

    info('build:theme: exported frontend assets to workspace for caching ('.implode(', ', $paths).')');
}

/*
 * These run on the machine invoking dep, so they must use its own git and
 * composer. Deployer's {{bin/git}} / {{bin/composer}} are resolved against the
 * REMOTE host even inside runLocally(), and {{bin/composer}} will install
 * composer.phar onto the production server when it is not found there.
 */
desc('Clone the working tree into a clean build path');
task('build:setup', function () {
    runLocally('rm -rf {{build_path}}');
    runLocally('mkdir -p {{build_path}}');
    runLocally('git clone {{build_repository}} {{build_path}}');
});

desc('Install Composer dependencies into the build');
task('build:composer', function () {
    runLocally('cd {{build_path}} && composer {{composer_action}} {{composer_options}}');
});

desc('Build frontend assets (or restore them from a verified workspace cache)');
task('build:theme', function () {
    if (restoreCachedThemeBuild()) {
        return;
    }

    runLocally('cd {{build_path}} && {{build_theme_command}}', timeout: (int) get('build_theme_timeout', 1000));

    $buildPath = rtrim(parse('{{build_path}}'), '/');
    foreach (buildThemePaths() as $path) {
        runLocally('ls '.escapeshellarg($buildPath.'/'.$path));
    }
});

desc('Export freshly built frontend assets back to workspace on CI cache miss');
task('build:theme:export', function () {
    exportThemeBuildToWorkspace();
});

after('build:theme', 'build:theme:export');

desc('Copy the build into a sanitised artifact directory');
task('build:artifact', function () {
    $exclude = array_reduce(get('build_artifact_exclude'), function ($carry, $exclude) {
        return $carry.' --exclude='.escapeshellarg($exclude);
    }, '');

    runLocally("rsync -r --delete --links $exclude '{{build_path}}/' '{{build_artifact_dir}}/'");
});

/*
 * A sane default, in the same spirit as recipe/common.php shipping a minimal
 * `deploy` that recipe/laravel.php overrides.
 *
 * `build:theme` is not included: it is the one step that genuinely differs per
 * site (16 distinct implementations across the fleet). A project with a theme
 * build overrides this list and slots it in:
 *
 *     task('build', [
 *         'build:setup',
 *         'build:composer',
 *         'build:theme',
 *         'build:artifact',
 *     ]);
 */
desc('Build release locally');
task('build', [
    'build:setup',
    'build:composer',
    'build:artifact',
]);
