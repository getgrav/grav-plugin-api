<?php

declare(strict_types=1);

namespace Grav\Plugin\Api\Controllers;

use Psr\Http\Message\ServerRequestInterface;

/**
 * Resolves the admin-next frontend base URL (scheme + host + port + any base
 * path) for building self-referential links inside emails (password reset,
 * invitations, …). Shared by AuthController and InvitationsController.
 *
 * These links carry pre-auth secrets (reset/invite tokens), so the host must
 * never be taken from client input on trust. A candidate base URL is accepted
 * only when its origin (scheme + host + port) is one we already trust:
 *   - the server's own origin (system.custom_base_url, else Grav's root URL), or
 *   - an origin explicitly allowlisted in the API's `cors.origins` — the same
 *     list the browser already had to be granted for cross-origin calls.
 *
 * Resolution order (each candidate must pass the origin allowlist):
 *   1. Explicit admin_base_url from the request body — the admin-next client
 *      sends `window.location.origin + base`.
 *   2. Referer header — fallback when the body field is missing.
 *   3. Origin header + Grav base path.
 * Anything else falls back to the server's own root URL — always safe.
 *
 * This closes GHSA-5xc4-j99p-cp4m (pre-auth reset-token poisoning): an
 * attacker-supplied `admin_base_url`/Referer/Origin pointing at an external
 * host no longer redirects the reset link, because it isn't in the allowlist.
 */
trait ResolvesAdminBaseUrl
{
    /**
     * @param string[] $stripSuffixes path suffixes to trim off the Referer
     *                                 path (e.g. ['/forgot', '/invite']) so we
     *                                 land at the admin-next root.
     */
    protected function resolveAdminBaseUrl(
        mixed $clientBaseUrl,
        ServerRequestInterface $request,
        array $stripSuffixes = ['/forgot'],
    ): string {
        $serverUrl = rtrim($this->trustedAdminBaseUrl() ?? (string) $this->grav['uri']->rootUrl(true), '/');
        $allowedOrigins = $this->allowedAdminOrigins();

        // 1. Explicit admin_base_url from the request body.
        if (is_string($clientBaseUrl) && $clientBaseUrl !== '') {
            $candidate = $this->sanitizeHttpUrl($clientBaseUrl);
            if ($candidate !== null && $this->originAllowed($candidate, $allowedOrigins)) {
                return $candidate;
            }
        }

        // 2. Referer header.
        $referer = $request->getHeaderLine('Referer');
        if ($referer !== '') {
            $parts = parse_url($referer);
            if (!empty($parts['scheme']) && !empty($parts['host'])) {
                $origin = $parts['scheme'] . '://' . $parts['host'];
                if (!empty($parts['port'])) {
                    $origin .= ':' . $parts['port'];
                }
                $path = $parts['path'] ?? '';
                foreach ($stripSuffixes as $suffix) {
                    if ($suffix !== '' && str_ends_with($path, $suffix)) {
                        $path = substr($path, 0, -\strlen($suffix));
                        break;
                    }
                }
                $candidate = $this->sanitizeHttpUrl($origin . rtrim($path, '/'));
                if ($candidate !== null && $this->originAllowed($candidate, $allowedOrigins)) {
                    return $candidate;
                }
            }
        }

        // 3. Origin header + Grav base path.
        $origin = $request->getHeaderLine('Origin');
        if ($origin !== '') {
            $basePath = (string) $this->grav['uri']->rootUrl(false);
            $candidate = $this->sanitizeHttpUrl(rtrim($origin, '/') . $basePath);
            if ($candidate !== null && $this->originAllowed($candidate, $allowedOrigins)) {
                return $candidate;
            }
        }

        // Last resort: Grav's own root URL plus the Admin2 route, never
        // attacker-controlled. Every link built on this base (reset, invite)
        // is an Admin2 page, so the route has to be part of it.
        $route = '/' . trim((string) $this->config->get('plugins.admin2.route', '/admin'), '/');

        return $serverUrl . ($route === '/' ? '' : $route);
    }

    /**
     * Origins (scheme://host[:port]) that may legitimately appear in a
     * self-referential admin link: the server's own origin plus any browser
     * origins explicitly allowlisted for CORS. A `*` wildcard is deliberately
     * NOT honored here — it is meaningful only for reflecting unauthenticated
     * CORS responses, never for trusting a host that receives a secret token.
     *
     * @return string[]
     */
    private function allowedAdminOrigins(): array
    {
        $origins = [];

        // Anchor on the operator-configured hostname. Falling back to Grav's
        // root URL here would seed the allowlist with the request `Host` header,
        // letting an anonymous caller allowlist their own domain and poison a
        // reset/invite link (GHSA-262p-56vv-7v5r).
        $trusted = $this->trustedAdminBaseUrl();
        $serverOrigin = $this->normalizeOrigin($trusted ?? (string) $this->grav['uri']->rootUrl(true));
        if ($serverOrigin !== null) {
            $origins[$serverOrigin] = true;
        }

        foreach ((array) $this->config->get('plugins.api.cors.origins', []) as $corsOrigin) {
            if (!is_string($corsOrigin) || $corsOrigin === '' || $corsOrigin === '*') {
                continue;
            }
            $normalized = $this->normalizeOrigin($corsOrigin);
            if ($normalized !== null) {
                $origins[$normalized] = true;
            }
        }

        return array_keys($origins);
    }

    /**
     * @param string[] $allowedOrigins
     */
    private function originAllowed(string $url, array $allowedOrigins): bool
    {
        $origin = $this->normalizeOrigin($url);

        return $origin !== null && in_array($origin, $allowedOrigins, true);
    }

    /**
     * The operator-configured base URL for self-referential admin links, or null
     * when the site has none and we would otherwise fall back to the request
     * `Host`. Mirrors the Login plugin's own trusted-host settings so both plugins
     * agree on what a trusted origin is (GHSA-262p-56vv-7v5r).
     */
    protected function trustedAdminBaseUrl(): ?string
    {
        foreach ([
            (string) $this->config->get('system.custom_base_url', ''),
            (string) $this->config->get('plugins.login.site_host', ''),
        ] as $configured) {
            $configured = trim($configured);
            if ($configured !== '' && $this->normalizeOrigin($configured) !== null) {
                return rtrim($configured, '/');
            }
        }

        return null;
    }

    /**
     * True when the operator has turned on require_trusted_host but has not set a
     * hostname to trust, so any self-referential link would be built from the
     * request `Host`. Callers hold the link back in that case rather than mailing
     * a spoofable token (GHSA-262p-56vv-7v5r).
     */
    protected function trustedHostRequiredButMissing(): bool
    {
        return (bool) $this->config->get('plugins.login.require_trusted_host', false)
            && $this->trustedAdminBaseUrl() === null;
    }

    /**
     * Reduce a URL to its canonical origin (lowercased scheme + host, plus an
     * explicit port if present) for case-insensitive allowlist comparison.
     */
    private function normalizeOrigin(string $url): ?string
    {
        $parts = parse_url(trim($url));
        if (empty($parts['scheme']) || empty($parts['host'])) {
            return null;
        }
        $origin = strtolower($parts['scheme']) . '://' . strtolower($parts['host']);
        if (!empty($parts['port'])) {
            $origin .= ':' . $parts['port'];
        }

        return $origin;
    }

    /**
     * Reduce a candidate to scheme://host[:port]/path, rebuilt from the parsed
     * parts so the link we mail carries exactly the origin that was checked.
     *
     * Anything a browser would read differently from parse_url() is refused
     * outright: a browser treats `\` as `/` in an http(s) URL, so
     * `https://evil.test\@site.test` is host `site.test` to PHP but `evil.test`
     * to the browser. Userinfo, whitespace and control characters go the same way.
     */
    protected function sanitizeHttpUrl(string $url): ?string
    {
        $url = trim($url);
        if ($url === '' || preg_match('/[\\\\\s\x00-\x1F\x7F]/', $url)) {
            return null;
        }
        $parts = parse_url($url);
        if (!is_array($parts) || empty($parts['scheme']) || empty($parts['host'])) {
            return null;
        }
        if (isset($parts['user']) || isset($parts['pass'])) {
            return null;
        }
        $scheme = strtolower($parts['scheme']);
        if (!in_array($scheme, ['http', 'https'], true)) {
            return null;
        }

        $rebuilt = $scheme . '://' . $parts['host'];
        if (!empty($parts['port'])) {
            $rebuilt .= ':' . $parts['port'];
        }

        return rtrim($rebuilt . ($parts['path'] ?? ''), '/');
    }
}
