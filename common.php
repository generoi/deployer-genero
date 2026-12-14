<?php

namespace Deployer;

use Deployer\Host\Localhost;
use Deployer\Task\Context;

desc('Open a remote SSH session');
task('ssh', function () {
    run('bash');
});

/**
 * Rsync optimizations for release deploys.
 *
 * Import `common.php` after Deployer's `contrib/rsync.php` so the faster
 * `rsync:warmup` override and `before('rsync', 'rsync:prepare')` hook win:
 *
 *     import('contrib/rsync.php');
 *     import('vendor/generoi/deployer-genero/common.php');
 *
 * - `rsync_warmup_hardlink` (default `true`): `rsync:warmup` hardlinks files
 *   from the live release into the new release (`rsync -rlpt --link-dest=...`)
 *   instead of copying 250-400 MB byte-for-byte on every deploy. Safe because
 *   downstream `rsync` does not pass `--inplace` (changed files are written to
 *   a temp file and atomically renamed, unlinking the hardlink), `writable_dirs`
 *   and `shared_files` are excluded via `rsync_excludes`, and `deploy:cleanup`
 *   only decrements link counts. Falls back to a plain copy if hardlinking
 *   fails (e.g. cross-device or unsupported filesystem). Set to `false` on any
 *   host that runs `readonly.php` (which `chmod`s release files in place).
 * - `rsync_checksum` (default `true`): adds `--checksum` to `rsync` so files
 *   with unchanged content are skipped instead of delta-transferred and
 *   rewritten. Local `build:setup` (`git clone`) gives every file a fresh
 *   mtime, so without `--checksum` rsync rewrites every file in the release,
 *   breaking every hardlink created by `rsync:warmup`.
 * - `rsync_compress` (default `true`): adds `--compress` to `rsync` so changed
 *   files transfer compressed over SSH.
 * - `rsync_verbose` (default `false`): strips `-v` / `--verbose` from `rsync`
 *   unless enabled or running Deployer with `-vvv` (debug), avoiding streaming
 *   thousands of filenames over SSH on every deploy.
 */
set('rsync_warmup_hardlink', true);
set('rsync_checksum', true);
set('rsync_compress', true);
set('rsync_verbose', false);

/**
 * Normalize a `rsync` config array with checksum, compression, and verbosity
 * preferences, without duplicating flags or breaking Deployer 7's `-{$flags}`.
 */
function rsyncEffectiveConfig(array $config, bool $checksum, bool $compress, bool $verbose): array
{
    $flags = (string) ($config['flags'] ?? '');
    $options = array_values((array) ($config['options'] ?? []));

    if (! $verbose) {
        $stripped = str_replace('v', '', $flags);
        if ($stripped !== '') {
            $flags = $stripped;
        }
        $options = array_values(array_filter(
            $options,
            fn ($option) => $option !== 'verbose',
        ));
    }

    if ($checksum && strpos($flags, 'c') === false && ! in_array('checksum', $options, true)) {
        $options[] = 'checksum';
    }

    if ($compress && strpos($flags, 'z') === false && ! in_array('compress', $options, true)) {
        $options[] = 'compress';
    }

    $config['flags'] = $flags;
    $config['options'] = $options;

    return $config;
}

desc('Warmups remote Rsync target');
task('rsync:warmup', function () {
    $config = get('rsync', []);
    $timeout = $config['timeout'] ?? 3600;

    if (! test('[ -d "{{current_path}}" ]')) {
        writeln('<comment>No way to warmup rsync.</comment>');

        return;
    }

    // Resolve `current` to its canonical directory so `--link-dest` receives a
    // real absolute path rather than a symlink (POSIX-portable across Linux/BSD).
    $resolve = 'source=$(cd "{{current_path}}" && pwd -P)';
    $filters = '{{rsync_excludes}}{{rsync_includes}}{{rsync_filter}}';
    $paths = '"$source/" "{{deploy_path}}/release/"';

    if (get('rsync_warmup_hardlink', true)) {
        try {
            run("$resolve && rsync -rlpt --link-dest=\"\$source\"$filters $paths", timeout: $timeout);

            return;
        } catch (\Throwable $e) {
            warning('rsync:warmup hardlink failed, falling back to full copy: '.$e->getMessage());
        }
    }

    run("$resolve && rsync -rlpt$filters $paths", timeout: $timeout);
});

desc('Apply checksum, compression, and verbosity defaults to rsync');
task('rsync:prepare', function () {
    $config = get('rsync');
    if (! is_array($config)) {
        return;
    }

    $verbose = (bool) get('rsync_verbose', false) || output()->isDebug();

    set('rsync', rsyncEffectiveConfig(
        $config,
        (bool) get('rsync_checksum', true),
        (bool) get('rsync_compress', true),
        $verbose,
    ));
});

before('rsync', 'rsync:prepare');

set('rsync_verify_options', function () {
    return '--checksum --dry-run --info=NAME '.get('rsync_options');
});

/**
 * @see https://github.com/deployphp/deployer/blob/master/contrib/rsync.php
 */
task('rsync:verify', function () {
    $config = get('rsync');

    $src = get('rsync_src');
    while (is_callable($src)) {
        $src = $src();
    }

    if (! trim($src)) {
        // if $src is not set here rsync is going to do a directory listing
        // exiting with code 0, since only doing a directory listing clearly
        // is not what we want to achieve we need to throw an exception
        throw new \RuntimeException('You need to specify a source path.');
    }

    $dst = get('rsync_dest');
    while (is_callable($dst)) {
        $dst = $dst();
    }

    if (! trim($dst)) {
        // if $dst is not set here we are going to sync to root
        // and even worse - depending on rsync flags and permission -
        // might end up deleting everything we have write permission to
        throw new \RuntimeException('You need to specify a destination path.');
    }

    $host = Context::get()->getHost();
    // Original flags but ensure --verbose is not passed to it
    $flags = str_replace('v', '', $config['flags']);

    if ($host instanceof Localhost) {
        $rsyncCmd = "rsync -{$flags} {{rsync_verify_options}}{{rsync_includes}}{{rsync_excludes}}{{rsync_filter}} '$src/' '$dst/'";
    } else {
        $sshArguments = $host->connectionOptionsString();
        $rsyncCmd = "rsync -{$flags} -e 'ssh $sshArguments' {{rsync_verify_options}}{{rsync_includes}}{{rsync_excludes}}{{rsync_filter}} '$src/' '{$host->connectionString()}:$dst/'";
    }

    // Exit if there are any file changes reported
    runLocally("if [ $({$rsyncCmd} | wc -c) -ne 0 ]; then echo 'rsync integrity check failed'; exit 1; fi", timeout: $config['timeout'] ?? 3600);
});
