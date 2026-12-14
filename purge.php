<?php

namespace Deployer;

/**
 * Page and edge cache purging on deploy, set by `purge`:
 *
 * - `soft` (default): run every task in `purge_tasks`. Soft-purge where the CDN
 *   can (sage-cachetags with a soft invalidator), so visitors are served the old
 *   page while it revalidates; Kinsta has no soft purge, so it is always emptied.
 * - `hard`: the same, but `wp cachetags flush --hard`, so nothing old is served.
 * - `auto`: `hard` when the built assets or a file in `purge_files` changed,
 *   otherwise nothing. Use it where a deploy that only changes PHP doesn't need
 *   every page re-rendered. `purge_files` defaults to `composer.lock`: a plugin
 *   update can change the markup of every page without touching the theme build
 *   (Gravity Forms 3.2.3 changed its form state checksum, so cached pages kept
 *   serving forms whose submissions failed validation).
 * - `none`: purge nothing.
 *
 * Rollbacks don't check the assets, so under `auto` they always purge.
 *
 *     import('vendor/generoi/deployer-genero/purge.php');
 *
 *     set('purge', 'auto');
 *     set('purge_tasks', ['cache:clear:kinsta', 'cache:clear:cachetags']);
 *     set('assets_dirs', ['{{theme_dir}}/build']);
 *
 *     task('cache:clear', [
 *         'cache:wp:acorn',
 *         'cache:clear:wp:objectcache:only',
 *         'cache:clear:opcache',
 *         'cache:purge',
 *     ]);
 *
 * Keep that order on every site. Acorn first: `acorn optimize` deletes the
 * compiled Blade loaders whose paths WooCommerce keeps in the object cache, so
 * flushing that cache afterwards drops paths to deleted loaders. The page cache
 * last, once the release renders from warm caches. `cache:clear:opcache` comes
 * from `cachetool.php`.
 *
 * A deploy overrides the site's mode with `dep deploy production -o purge=hard`.
 * To purge without deploying, run the task on its own; it purges the live
 * release with the site's own `purge_tasks`:
 *
 *     vendor/bin/dep cache:purge production -o purge=hard
 */
set('purge', 'soft');
set('purge_tasks', []);
set('assets_dirs', ['{{theme_dir}}/build']);
set('purge_files', ['composer.lock']);
set('assets_changed', true);
set('purge_hard', false);
set('objectcache_flush_groups', []);

function purgeMode(): string
{
    $mode = get('purge');

    if (! in_array($mode, ['auto', 'none', 'soft', 'hard'], true)) {
        throw new \RuntimeException("purge must be auto, none, soft or hard, not '$mode'");
    }

    return $mode;
}

/**
 * Checksum of the built files under `assets_dirs` in one release. A missing
 * directory hashes as empty, so the first deploy counts as a change.
 */
function assetsChecksum(string $root): string
{
    $dirs = implode(' ', array_map(fn ($dir) => escapeshellarg(parse($dir)), get('assets_dirs')));

    return run("{ cd $root && find $dirs -type f -exec md5sum {} +; } 2>/dev/null | LC_ALL=C sort | md5sum");
}

/**
 * Checksum of the `purge_files` in one release. A missing file hashes as empty.
 */
function purgeFilesChecksum(string $root): string
{
    $files = implode(' ', array_map(fn ($file) => escapeshellarg(parse($file)), get('purge_files')));

    return run("{ cd $root && md5sum $files; } 2>/dev/null | md5sum");
}

desc('Check whether the built assets changed');
task('cache:check_assets', function () {
    // Fail an invalid mode before the release goes live, not after.
    purgeMode();

    foreach (get('assets_dirs') as $dir) {
        if (! test('[ -d {{release_path}}/'.$dir.' ]')) {
            warning(parse("assets_dirs: $dir isn't in the release, so every deploy purges"));
            set('assets_changed', true);

            return;
        }
    }

    $assetsChanged = assetsChecksum('{{current_path}}') !== assetsChecksum('{{release_path}}');
    $filesChanged = get('purge_files') !== [] && purgeFilesChecksum('{{current_path}}') !== purgeFilesChecksum('{{release_path}}');

    set('assets_changed', $assetsChanged || $filesChanged);
});

/**
 * Build the PHP code passed to `wp eval` by `cache:clear:wp:objectcache:only`.
 *
 * When `$groups` is empty, flushes the full object cache. Otherwise flushes
 * each listed group via `wp_cache_flush_group()`, falling back to a full
 * `wp_cache_flush()` if the drop-in does not support group flushes or any
 * group flush returns `false`.
 */
function objectCacheFlushCode(array $groups): string
{
    $groups = array_values(array_filter(array_map('strval', $groups), fn (string $group) => $group !== ''));

    if ($groups === []) {
        return 'wp_cache_flush();';
    }

    $exported = implode(', ', array_map(fn (string $group) => var_export($group, true), $groups));

    return sprintf(
        'if (! function_exists("wp_cache_supports") || ! wp_cache_supports("flush_group")) { wp_cache_flush(); } else { foreach ([%s] as $group) { if (wp_cache_flush_group($group) === false) { wp_cache_flush(); break; } } }',
        $exported,
    );
}

desc('Flush the object cache, without purging the page cache');
task('cache:clear:wp:objectcache:only', function () {
    // Not `wp cache flush`: kinsta-mu-plugins hooks that command and purges the
    // whole Kinsta page cache after it.
    $code = objectCacheFlushCode((array) get('objectcache_flush_groups', []));
    run('cd {{deploy_path}}/current/web && {{bin/wp}} eval '.escapeshellarg($code));
});

desc('Flush sage-cachetags (Cloudflare, Fastly, …)');
task('cache:clear:cachetags', function () {
    $hard = '';

    // --hard arrived in sage-cachetags 3.2; WP-CLI rejects it on older ones.
    if (get('purge_hard')) {
        if (test('cd {{deploy_path}}/current/web && {{bin/wp}} help cachetags flush | grep -q -- --hard')) {
            $hard = ' --hard';
        } else {
            warning('sage-cachetags has no flush --hard, so a soft invalidator still purges softly');
        }
    }

    run("cd {{deploy_path}}/current/web && {{bin/wp}} cachetags flush$hard");
});

desc('Purge the page and edge caches as `purge` says');
task('cache:purge', function () {
    $mode = purgeMode();

    if ($mode === 'auto') {
        $mode = get('assets_changed') ? 'hard' : 'none';
    }

    info("purge: $mode");

    if ($mode === 'none') {
        return;
    }

    set('purge_hard', $mode === 'hard');

    if (get('purge_tasks') === []) {
        warning("purge: $mode, but purge_tasks is empty, so nothing was purged");

        return;
    }

    // Best-effort: a CDN hiccup must not fail a deploy whose release is live.
    foreach (get('purge_tasks') as $task) {
        try {
            invoke($task);
        } catch (\Throwable $e) {
            warning("$task failed, pages stay cached until they expire: ".$e->getMessage());
        }
    }
});

before('deploy:symlink', 'cache:check_assets');
