<?php

namespace Deployer;

/**
 * Shared OPcache clearing and cachetool configuration.
 *
 * Import alongside Deployer's own recipe, after it so these win:
 *
 *     import('contrib/cachetool.php');
 *     import('vendor/generoi/deployer-genero/cachetool.php');
 *
 * Then add `cache:clear:opcache` to the site's `cache:clear`.
 *
 * By default (including all Kinsta sites, where PHP 8.5's FPM socket
 * `/var/run/php*-fpm-*.sock` is `0600 www-data:www-data` so cachetool cannot
 * connect), `cache:clear:opcache` drops an ephemeral mu-plugin into
 * `current/web/app/mu-plugins/_deployer-opcache-reset.php`, POSTs to it over
 * loopback HTTPS with a one-time token so PHP-FPM calls `opcache_reset()`
 * itself, and removes the file in `finally`.
 *
 * On hosts that explicitly configure `cachetool_args`, `cachetool_options` or
 * `cachetool` (for example multi-pool VPSes), `cache:clear:opcache` runs
 * `cachetool:clear:opcache` instead, e.g.
 *
 *     ->set('cachetool_args', '--fcgi=127.0.0.1:11008 --tmp-dir={{deploy_path}}')
 *
 * Clearing FPM's opcache is not optional on these servers: with
 * `opcache.revalidate_path=0`, opcache resolves the path through the `current`
 * symlink to its already-cached entry and never re-resolves it, so
 * `validate_timestamps` checks the previous release's file, finds it unchanged,
 * and keeps serving stale bytecode after a deploy.
 */
set('cachetool_version', '10.0.0');
set('cachetool_url', 'https://github.com/gordalina/cachetool/releases/download/{{cachetool_version}}/cachetool.phar');
set('opcache_reset_curl_args', '');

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
 * Whether the current host explicitly configures cachetool (`cachetool_args`,
 * `cachetool_options`, or `cachetool`). When false, `cache:clear:opcache` uses
 * the ephemeral mu-plugin drop-in instead.
 */
function usesCachetool(): bool
{
    if (has('cachetool_options')) {
        $options = array_filter(
            (array) get('cachetool_options'),
            fn ($option) => is_string($option) && trim($option) !== '',
        );

        if ($options !== []) {
            return true;
        }
    }

    if (has('cachetool_args') && trim((string) get('cachetool_args')) !== '') {
        return true;
    }

    if (has('cachetool')) {
        $addresses = array_filter(
            (array) get('cachetool'),
            fn ($address) => is_string($address) && trim($address) !== '',
        );

        if ($addresses !== []) {
            return true;
        }
    }

    return false;
}

/**
 * Generate the PHP source of the ephemeral mu-plugin drop-in that exposes a
 * one-time, loopback-only, token-authenticated `POST /gds/v1/opcache-reset`
 * endpoint.
 */
function opcacheResetDropin(string $token, int $expires): string
{
    $exportedToken = var_export($token, true);

    return <<<PHP
<?php

declare(strict_types=1);

add_filter('rest_authentication_errors', static function (\$access) {
    if (! (\$access instanceof \WP_Error) || \$access->get_error_code() !== 'rest_login_required') {
        return \$access;
    }

    \$route = isset(\$GLOBALS['wp']->query_vars['rest_route'])
        ? untrailingslashit((string) \$GLOBALS['wp']->query_vars['rest_route'])
        : '';

    \$remoteAddr = \$_SERVER['REMOTE_ADDR'] ?? '';
    if (\$route === '/gds/v1/opcache-reset' && in_array(\$remoteAddr, ['127.0.0.1', '::1'], true)) {
        return null;
    }

    return \$access;
}, 102);

add_action('rest_api_init', static function (): void {
    register_rest_route('gds/v1', '/opcache-reset', [
        'methods' => 'POST',
        'permission_callback' => static function (\WP_REST_Request \$request): bool {
            \$remoteAddr = \$_SERVER['REMOTE_ADDR'] ?? '';
            if (! in_array(\$remoteAddr, ['127.0.0.1', '::1'], true)) {
                return false;
            }

            if (time() > $expires) {
                return false;
            }

            \$provided = \$request->get_header('x-opcache-reset-token');

            return is_string(\$provided) && hash_equals($exportedToken, \$provided);
        },
        'callback' => static function (): \WP_REST_Response {
            @unlink(__FILE__);
            \$reset = function_exists('opcache_reset') && opcache_reset();

            return new \WP_REST_Response(
                ['reset' => \$reset],
                200,
                ['Cache-Control' => 'no-store'],
            );
        },
    ]);
});

PHP;
}

/**
 * Validate the `curl -w '\n%{http_code}'` output from the opcache reset
 * endpoint.
 */
function assertOpcacheResetResponse(string $response): void
{
    $response = rtrim($response);
    $split = strrpos($response, "\n");
    $body = $split === false ? '' : trim(substr($response, 0, $split));
    $code = $split === false ? trim($response) : trim(substr($response, $split + 1));
    $data = json_decode($body, true);

    if ($code !== '200' || ! is_array($data) || ($data['reset'] ?? null) !== true) {
        throw new \RuntimeException("opcache reset endpoint returned HTTP $code $body");
    }
}

/**
 * Reset FPM OPcache by dropping an ephemeral mu-plugin, calling it over
 * loopback HTTPS, and always removing the file afterwards.
 */
function resetOpcacheViaDropin(): void
{
    $url = get('url', '');
    $host = is_string($url) ? parse_url($url, PHP_URL_HOST) : null;

    if (! is_string($host) || $host === '') {
        throw new \RuntimeException('opcache reset: host has no valid `url` configured');
    }

    $token = bin2hex(random_bytes(32));
    $expires = time() + 60;
    $dropin = parse('{{deploy_path}}/current/web/app/mu-plugins/_deployer-opcache-reset.php');
    $encoded = base64_encode(opcacheResetDropin($token, $expires));
    $extraArgs = trim((string) get('opcache_reset_curl_args', ''));

    try {
        run(sprintf(
            'rm -f %1$s && umask 077 && printf %%s %2$s | base64 -d > %1$s',
            escapeshellarg($dropin),
            escapeshellarg($encoded),
        ));

        $curl = sprintf(
            "curl -sSk -w '\\n%%{http_code}' --max-time 15 --resolve %s -X POST -H %s%s %s",
            escapeshellarg("$host:443:127.0.0.1"),
            escapeshellarg("X-Opcache-Reset-Token: $token"),
            $extraArgs !== '' ? ' '.$extraArgs : '',
            escapeshellarg("https://$host/wp-json/gds/v1/opcache-reset"),
        );

        assertOpcacheResetResponse(run($curl));
    } finally {
        run('rm -f '.escapeshellarg($dropin));
    }
}

/**
 * Kinsta does not clear OPcache on deploy, and each release is cached under its
 * own `releases/NNN` path, so old releases' entries stay until PHP restarts.
 * A few deploys fill the cache; requests then compile the code themselves and
 * run slow or out of memory. On suomentyokalu (2026-11) the 640 MiB cache held
 * ~4.5 releases with 40 bytes free and a 36% hit rate, and boot alone used
 * ~230 MB of the 256 MB limit.
 *
 * Best-effort, so an OPcache reset failure can't abort a deploy, but warned
 * loudly.
 */
desc('Reset FPM OPcache, without failing the deploy');
task('cache:clear:opcache', function () {
    try {
        if (usesCachetool()) {
            invoke('cachetool:clear:opcache');
        } else {
            resetOpcacheViaDropin();
        }
    } catch (\Throwable $e) {
        warning('cache:clear:opcache failed, old releases stay in OPcache: '.$e->getMessage());
    }
});
