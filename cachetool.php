<?php

namespace Deployer;

/**
 * Shared cachetool configuration.
 *
 * Import alongside Deployer's own recipe, after it so these win:
 *
 *     import('contrib/cachetool.php');
 *     import('vendor/generoi/deployer-genero/cachetool.php');
 *
 * By default (e.g. Kinsta), `cachetool_args` uses CacheTool's SymfonyHttpClient
 * web adapter over local nginx (`https://127.0.0.1` with the host's `url` as
 * `--web-host`), so OPcache is reset inside PHP-FPM without needing access to
 * the FPM socket (which Kinsta PHP 8.5 restricts to `0600 www-data:www-data`).
 * Elsewhere (e.g. multi-pool VPSes), each site sets its own `cachetool_args`
 * with the FPM address, since that is genuinely per-host, e.g.
 *
 *     ->set('cachetool_args', '--fcgi=127.0.0.1:11008 --tmp-dir={{deploy_path}}')
 *
 * Then add `cache:clear:opcache` to the site's `cache:clear`.
 *
 * Clearing FPM's opcache is not optional on these servers: with
 * `opcache.revalidate_path=0`, opcache resolves the path through the `current`
 * symlink to its already-cached entry and never re-resolves it, so
 * `validate_timestamps` checks the previous release's file, finds it unchanged,
 * and keeps serving stale bytecode after a deploy.
 */
set('cachetool_version', '10.0.0');
set('cachetool_url', 'https://github.com/gordalina/cachetool/releases/download/{{cachetool_version}}/cachetool.phar');

/**
 * Cache the phar per version in the persistent `.dep` directory instead of the
 * release directory, so it is fetched once per version rather than once per
 * deploy. On 2026-08-12 GitHub throttled a fleet-wide deploy and the
 * per-release download broke production deploys; with this, a GitHub outage can
 * only affect the first deploy after a version bump.
 */
set('bin/cachetool', function () {
    $binary = parse('{{deploy_path}}/.dep/cachetool-{{cachetool_version}}.phar');

    if (! test("[ -f $binary ]")) {
        run('mkdir -p {{deploy_path}}/.dep');
        run("curl -fsSL --retry 3 {{cachetool_url}} -o $binary");
    }

    return $binary;
});

/**
 * Default (Kinsta): reset OPcache via CacheTool's SymfonyHttpClient web adapter
 * against local nginx on 127.0.0.1, passing the site's host header. Kinsta's
 * PHP 8.5 FPM socket (`/var/run/php8.5-fpm-<site>.sock`) is `0600
 * www-data:www-data`, so `--fcgi` fails with Permission denied as the SSH
 * deploy user. Sites that set `cachetool_args` themselves (e.g. multi-pool
 * VPSes using TCP FPM) override this.
 */
set('cachetool_args', function () {
    $host = parse_url((string) get('url'), PHP_URL_HOST);

    if (! is_string($host) || $host === '') {
        throw new \RuntimeException('cachetool: host `url` is not set; set `url` or `cachetool_args` for this host');
    }

    return sprintf(
        '--web=SymfonyHttpClient --web-path=%s --web-url=https://127.0.0.1 --web-host=%s --web-allow-insecure',
        escapeshellarg(parse('{{deploy_path}}/current/web')),
        escapeshellarg($host),
    );
});

/**
 * Kinsta does not clear OPcache on deploy, and each release is cached under its
 * own `releases/NNN` path, so old releases' entries stay until PHP restarts.
 * A few deploys fill the cache; requests then compile the code themselves and
 * run slow or out of memory. On suomentyokalu (2026-11) the 640 MiB cache held
 * ~4.5 releases with 40 bytes free and a 36% hit rate, and boot alone used
 * ~230 MB of the 256 MB limit.
 *
 * Best-effort, so a hiccup can't fail a deploy, but warned loudly.
 */
desc('Reset FPM OPcache, without failing the deploy');
task('cache:clear:opcache', function () {
    try {
        invoke('cachetool:clear:opcache');
    } catch (\Throwable $e) {
        warning('cachetool:clear:opcache failed, old releases stay in OPcache: '.$e->getMessage());
    }
});
