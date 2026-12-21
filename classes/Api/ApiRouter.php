<?php

declare(strict_types=1);

namespace Grav\Plugin\Api;

use FastRoute\Dispatcher;
use FastRoute\RouteCollector;
use Grav\Common\Config\Config;
use Grav\Common\Grav;
use Grav\Common\Processors\ProcessorBase;
use Grav\Framework\Psr7\Response;
use Grav\Plugin\Api\Audit\AuditContext;
use Grav\Plugin\Api\Popularity\PopularityTracker;
use Grav\Plugin\Api\Services\AdminLabels;
use Grav\Plugin\Api\Controllers\AuditController;
use Grav\Plugin\Api\Controllers\AuthController;
use Grav\Plugin\Api\Controllers\BootController;
use Grav\Plugin\Api\Controllers\DashboardBatchController;
use Grav\Plugin\Api\Controllers\CaptchaController;
use Grav\Plugin\Api\Controllers\BlueprintController;
use Grav\Plugin\Api\Controllers\BlueprintFilesController;
use Grav\Plugin\Api\Controllers\BlueprintUploadController;
use Grav\Plugin\Api\Controllers\ConfigController;
use Grav\Plugin\Api\Controllers\DashboardController;
use Grav\Plugin\Api\Controllers\DashboardWidgetController;
use Grav\Plugin\Api\Controllers\GpmController;
use Grav\Plugin\Api\Controllers\McpController;
use Grav\Plugin\Api\Controllers\MediaController;
use Grav\Plugin\Api\Controllers\SchedulerController;
use Grav\Plugin\Api\Controllers\PagesController;
use Grav\Plugin\Api\Controllers\PreferencesController;
use Grav\Plugin\Api\Controllers\ReportsController;
use Grav\Plugin\Api\Controllers\MenubarController;
use Grav\Plugin\Api\Controllers\EditorButtonsController;
use Grav\Plugin\Api\Controllers\PasswordPolicyController;
use Grav\Plugin\Api\Controllers\SettingsController;
use Grav\Plugin\Api\Controllers\SetupController;
use Grav\Plugin\Api\Controllers\SidebarController;
use Grav\Plugin\Api\Controllers\SsoController;
use Grav\Plugin\Api\Controllers\FloatingWidgetController;
use Grav\Plugin\Api\Controllers\ContextPanelController;
use Grav\Plugin\Api\Controllers\SystemController;
use Grav\Plugin\Api\Controllers\TranslationsEditorController;
use Grav\Plugin\Api\Controllers\UsersController;
use Grav\Plugin\Api\Controllers\GroupsController;
use Grav\Plugin\Api\Controllers\InvitationsController;
use Grav\Plugin\Api\Controllers\UploadLinksController;
use Grav\Plugin\Api\Controllers\AccountsConfigController;
use Grav\Plugin\Api\Controllers\WebhookController;
use Grav\Plugin\Api\Controllers\DemoController;
use Grav\Plugin\Api\Demo\DemoManager;
use Grav\Plugin\Api\Exceptions\ApiException;
use Grav\Plugin\Api\Exceptions\ValidationException;
use Grav\Plugin\Api\Middleware\AuthMiddleware;
use Grav\Plugin\Api\Middleware\CorsMiddleware;
use Grav\Plugin\Api\Middleware\DemoModeMiddleware;
use Grav\Plugin\Api\Middleware\JsonBodyParserMiddleware;
use Grav\Plugin\Api\Middleware\MethodOverrideMiddleware;
use Grav\Plugin\Api\Middleware\RateLimitMiddleware;
use Grav\Plugin\Api\Response\ErrorResponse;
use Grav\Plugin\Api\Response\ResponseCompressor;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use RocketTheme\Toolbox\Event\Event;
use Throwable;

class ApiRouter extends ProcessorBase
{
    public $id = 'api_router';
    public $title = 'API Router';

    protected Config $config;

    /** @var array<int,string>|null Cached public-route prefixes after plugin contributions. */
    protected ?array $publicPrefixes = null;

    /** @var array<int,string>|null Cached public-route exact paths after plugin contributions. */
    protected ?array $publicExact = null;

    /**
     * Whether this request is one of the few endpoints that legitimately own PHP
     * session state (the SSO browser hand-off). Set per request in process().
     */
    protected bool $statefulSession = false;


    public function __construct(Grav $container, Config $config)
    {
        parent::__construct($container);
        $this->config = $config;
    }

    /**
     * Open a Grav debugger timer for an API phase, so it lands in the Clockwork
     * timeline next to Grav's own boot processors — giving the admin-next debug
     * panel an auth-vs-controller split that Grav's processor-level timeline
     * can't see on its own (admin2#65). Gated on the debugger being enabled, so
     * it adds nothing in production; Grav's own Server-Timing header already
     * carries the boot phases when the debugger is on.
     */
    protected function startPhase(string $name, string $desc): void
    {
        $debugger = $this->container['debugger'] ?? null;
        if ($debugger && $debugger->enabled()) {
            $debugger->startTimer('api_' . $name, $desc);
        }
    }

    /** Close the phase timer opened by startPhase(). */
    protected function stopPhase(string $name): void
    {
        $debugger = $this->container['debugger'] ?? null;
        if ($debugger && $debugger->enabled()) {
            $debugger->stopTimer('api_' . $name);
        }
    }

    /**
     * Commit and release the session lock for read-only requests so the SPA's
     * parallel GETs (all sharing one session cookie) don't serialize on PHP's
     * exclusive per-session file lock. Only GET/HEAD — mutations may still queue
     * flash messages or rotate the session — and skippable via config.
     *
     * Stateful endpoints are exempt: closing the session here commits it, and a
     * closed session silently drops every later write (Session::reopen() only
     * revives a read-only start), which is what left the SSO CSRF state
     * unpersisted and failed every admin SSO login (#22).
     */
    protected function closeSessionEarly(string $method): void
    {
        if ($this->statefulSession) {
            return;
        }
        if ($method !== 'GET' && $method !== 'HEAD') {
            return;
        }
        if (!$this->config->get('plugins.api.session_early_close', true)) {
            return;
        }
        $session = $this->container['session'] ?? null;
        if ($session && $session->isStarted()) {
            $session->close();
        }
    }

    /**
     * Whether the request carries a bearer token (so authentication will be
     * stateless and not touch the session). Checks X-API-Token first since
     * FPM/FastCGI strips the Authorization header on some hosts.
     */
    protected function requestHasBearerToken(ServerRequestInterface $request): bool
    {
        if ($request->getHeaderLine('X-API-Token') !== '') {
            return true;
        }
        return stripos($request->getHeaderLine('Authorization'), 'Bearer ') === 0;
    }

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $this->startTimer();

        try {
            // Run through API middleware chain
            $request = (new JsonBodyParserMiddleware())->processRequest($request);
            $request = (new CorsMiddleware($this->config))->processRequest($request);
            // Must run before routing so dispatch sees the overridden method.
            $request = (new MethodOverrideMiddleware())->processRequest($request);

            // Handle CORS preflight
            if ($request->getMethod() === 'OPTIONS') {
                return (new CorsMiddleware($this->config))->createPreflightResponse($request);
            }

            // Require and apply Grav environment
            $this->applyEnvironment($request);

            // Authenticate (skip for public endpoints - use Grav route which is subdirectory-safe)
            $route = $request->getAttribute('route');
            $routePath = $route ? $route->getRoute() : '';
            $base = $this->config->get('plugins.api.route', '/api');
            $prefix = $this->config->get('plugins.api.version_prefix', 'v1');
            $apiBase = '/' . trim($base, '/') . '/' . $prefix;
            $publicPrefixes = [
                $apiBase . '/auth/',
                $apiBase . '/translations/',
                $apiBase . '/thumbnails/',
                // Admin-next web component modules, imported by Admin2 as
                // same-origin scripts (see GpmController::moduleScript). Reads
                // only; the same files are public on disk.
                'GET ' . $apiBase . '/admin-next/modules/',
                // Upload links: the token in the path is the credential
                // (UploadLinksController). Creating one, POST /upload-links
                // with no trailing segment, is not covered and needs auth.
                $apiBase . '/upload-links/',
            ];
            $publicExact = [
                $apiBase . '/ping',
            ];

            // Let plugins contribute additional public routes. The event fires once and
            // its result is cached on this ApiRouter instance.
            if ($this->publicPrefixes === null) {
                $event = new Event([
                    'api_base' => $apiBase,
                    'prefixes' => $publicPrefixes,
                    'exact'    => $publicExact,
                ]);
                $this->container->fireEvent('onApiCollectPublicRoutes', $event);
                $this->publicPrefixes = (array) $event['prefixes'];
                $this->publicExact    = (array) $event['exact'];
            }
            $publicPrefixes = $this->publicPrefixes;
            $publicExact    = $this->publicExact;

            // Entries may be method-scoped as "METHOD /path" (e.g. "GET /api/v1/foo/")
            // so plugins can expose public reads while writes on the same paths
            // still require authentication. Method-less entries match all methods.
            $method = $request->getMethod();
            $matches = static function (string $entry, bool $prefix) use ($method, $routePath): bool {
                $entryMethod = null;
                if (str_contains($entry, ' ')) {
                    [$entryMethod, $entry] = explode(' ', $entry, 2);
                }
                if ($entryMethod !== null && strcasecmp($entryMethod, $method) !== 0) {
                    return false;
                }
                return $prefix ? str_starts_with($routePath, $entry) : $routePath === $entry;
            };

            $isPublic = false;
            foreach ($publicExact as $entry) {
                if ($matches($entry, false)) {
                    $isPublic = true;
                    break;
                }
            }
            if (!$isPublic) {
                foreach ($publicPrefixes as $entry) {
                    if ($matches($entry, true)) {
                        $isPublic = true;
                        break;
                    }
                }
            }

            // Route path (base + version prefix stripped), computed once and
            // shared by the session-statefulness check, the demo gate and
            // dispatch so they all classify identically.
            $apiRoutePath = $this->resolveApiRoutePath($request);

            // A handful of endpoints are stateful by nature: the SSO hand-off
            // parks its CSRF state and return target in the PHP session between
            // two browser navigations. They must keep the session open for the
            // whole request AND keep its cookie, so flag them before anything
            // downstream closes or strips either (#22).
            $this->statefulSession = $this->isStatefulSessionRoute($apiRoutePath);

            // When the caller presents a bearer token (the admin SPA always
            // does), authentication is stateless and never reads the session —
            // so release Grav's exclusive session lock BEFORE the comparatively
            // expensive auth (JWT verification) and dispatch, rather than after.
            // Without this, a burst of parallel GETs from one SPA tab serialize
            // through boot+auth on the single session lock and saturate the
            // PHP-FPM pool (503s). Token auth is authoritative when a token is
            // supplied, so we don't fall back to session passthrough here;
            // session-cookie callers keep the lock until the user is resolved
            // (the post-auth closeSessionEarly below). (admin2#65)
            if ($this->requestHasBearerToken($request)) {
                $this->closeSessionEarly($request->getMethod());
            }

            $this->startPhase('auth', 'API: Authentication');
            if (!$isPublic) {
                $request = (new AuthMiddleware($this->container, $this->config))->processRequest($request);
            } else {
                // Optimistic auth: public endpoints still see the caller when
                // credentials are supplied (richer, permission-filtered
                // responses); anonymous callers continue as guests.
                $request = (new AuthMiddleware($this->container, $this->config))->processOptional($request);
            }
            $this->stopPhase('auth');

            // Register admin proxy so Grav core treats API requests as
            // admin-scoped (page visibility, Flex auth scope, events, etc.)
            $user = $request->getAttribute('api_user');
            if ($user && !isset($this->container['admin'])) {
                (new AdminProxy($this->container, $user))->register();
            }

            // Capture request-level forensic context (actor, IP, user-agent) for
            // the audit trail. The semantic onApi* events fired downstream carry
            // only the affected object; this fills in the who/where. Runs whether
            // or not auditing is enabled; it's a few array writes, so the
            // context is ready the moment a controller fires an audited event.
            AuditContext::capture($request, $user);

            // Admin2 signs in with a JWT, never the front-end session, so the
            // admin's own front-end page views reach the popularity tracker as
            // a guest. Mark the browser instead (getgrav/grav-plugin-api#45).
            if ($user
                && $request->getAttribute('api_auth_method') === 'jwt'
                && empty($_COOKIE[PopularityTracker::EXCLUDE_COOKIE])
                && $this->config->get('plugins.api.popularity.exclude_admin', true)
                && PopularityTracker::isAdminUser($user)) {
                PopularityTracker::sendExcludeCookie(true);
            }

            // Release the PHP session lock for read-only requests. Grav core
            // starts and EXCLUSIVELY locks the session during boot on every
            // request; the admin SPA fires many GETs that all carry the same
            // session cookie, so without this they serialize on that single
            // lock. GET/HEAD never write session state (flash messages are only
            // queued on mutations), and the user is already resolved above, so
            // committing the session now lets those parallel reads run
            // concurrently instead of queuing (admin2#65).
            $this->closeSessionEarly($request->getMethod());

            // Demo mode: block writes from demo accounts (except the writable
            // allowlist and public /auth routes). Runs before rate limiting and
            // dispatch so it uniformly catches core AND plugin-registered routes,
            // and before any controller executes. No-op for non-demo users.
            if ($user) {
                $demoGrant = (new DemoModeMiddleware(
                    (array) $this->config->get('plugins.api.demo.writable', []),
                    (array) $this->config->get('plugins.api.demo.allow_routes', []),
                ))->check(
                    $user,
                    $request->getMethod(),
                    $apiRoutePath,
                    $isPublic,
                    self::explicitPageRoute($request->getMethod(), $apiRoutePath, $request->getQueryParams()) !== null,
                );
                if ($demoGrant !== null) {
                    $request = $request->withAttribute(DemoModeMiddleware::ATTRIBUTE, $demoGrant);
                }
            }

            // Opportunistically reset stale demo content back to the baseline.
            // Cheap and inert unless a baseline has been captured; never throws.
            (new DemoManager($this->container, $this->config))->maybeAutoReset();

            // Rate limit (after auth so we can rate limit per-user)
            $rateLimitResult = (new RateLimitMiddleware($this->config))->check($request);
            if ($rateLimitResult['limited']) {
                $response = ErrorResponse::create(429, 'Too Many Requests', 'Rate limit exceeded. Try again later.');
                return $this->addRateLimitHeaders($response, $rateLimitResult);
            }

            // Dispatch the route
            $response = $this->dispatch($request, $apiRoutePath);
            self::dropSessionPragma($response);

            // Add rate limit headers to successful responses
            $response = $this->addRateLimitHeaders($response, $rateLimitResult);

            // Add CORS headers to response
            $response = (new CorsMiddleware($this->config))->addHeaders($request, $response);

        } catch (ApiException $e) {
            // Client-facing 4xx errors (validation, auth, not-found). These were
            // previously returned with no log line at all, which made genuine
            // misconfigurations — e.g. an upload destination that resolves to
            // nothing ("Stream not resolvable") — impossible to diagnose from the
            // server side. Log at debug so routine 401/404s don't flood production
            // logs while the detail stays recoverable on demand.
            $this->container['log']->debug('API client error: ' . $e->getMessage(), [
                'status' => $e->getStatusCode(),
                'method' => $request->getMethod(),
                'path' => $request->getUri()->getPath(),
            ]);
            $response = ErrorResponse::fromException($e);
            if (isset($rateLimitResult)) {
                $response = $this->addRateLimitHeaders($response, $rateLimitResult);
            }
            // CORS headers on error responses so browsers don't block them
            $response = (new CorsMiddleware($this->config))->addHeaders($request, $response);
        } catch (Throwable $e) {
            if ($e instanceof \RuntimeException && $e->getMessage() === "Encoding YAML failed: '<<' cannot be used as a key") {
                $response = ErrorResponse::create(422, 'Unprocessable Entity', "'<<' cannot be used as a YAML key.");
            } elseif ($e instanceof \Grav\Framework\Flex\FlexRestrictException) {
                $response = $this->flexRestrictResponse($e, $request);
            } elseif ($e instanceof \RuntimeException && $e->getCode() === 409) {
                $response = ErrorResponse::create(409, 'Conflict', 'The saved record has changed. Reload it before saving again.');
            } else {
                $this->container['log']->error('API unhandled exception: ' . $e->getMessage(), [
                    'file' => $e->getFile(),
                    'line' => $e->getLine(),
                    'trace' => $e->getTraceAsString(),
                ]);
                $response = ErrorResponse::create(
                    500,
                    'Internal Server Error',
                    $this->config->get('system.debugger.enabled') ? $e->getMessage() : 'An unexpected error occurred.'
                );
            }
            // CORS headers on error responses so browsers don't block them
            $response = (new CorsMiddleware($this->config))->addHeaders($request, $response);
        }

        // Don't let a stateless API call leave a front-end session cookie
        // behind that would boot a visitor logged in to the public site in the
        // same browser (admin2#79, #88).
        $this->protectSharedSession();

        $response = $this->compressResponse($request, $response);

        $this->stopTimer();

        return $response;
    }

    /**
     * A Flex delete core refused because of relations (`on_delete`), from any controller (users, groups, plugins):
     * the 409 the flex-objects API sends, with counts only. This handler doesn't know what the caller may list, so it
     * never names the objects that point at the deleted one. Collection titles are in the caller's admin language.
     */
    protected function flexRestrictResponse(\Grav\Framework\Flex\FlexRestrictException $e, ?ServerRequestInterface $request = null): ResponseInterface
    {
        if ($e->getReason() === $e::TOO_LARGE) {
            return ErrorResponse::problem(409, 'Conflict', $e->getMessage(), ['code' => 'flex_delete_too_large', 'writes' => $e->getWrites()]);
        }

        $languages = null;
        if ($request !== null) {
            try {
                $languages = (new AdminLabels($this->container, $this->config))->languages($request);
            } catch (Throwable) {
                // The site language, as before.
            }
        }

        $flex = $this->container['flex'] ?? null;
        $blockers = [];
        foreach ($e->getBlockers() as $entry) {
            $relation = $entry['relation'];
            $directory = is_object($flex) && method_exists($flex, 'getDirectory') ? $flex->getDirectory($relation->sourceType) : null;
            $title = $relation->sourceType;
            if ($directory) {
                $title = $languages !== null && method_exists($directory, 'getTranslatedTitle') ? $directory->getTranslatedTitle($languages) : $directory->getTitle();
            }
            $blockers[] = [
                'relation' => $relation->inverse ?? $relation->name,
                'type' => $relation->sourceType,
                'field' => $relation->field,
                'title' => $title,
                'count' => $entry['count'],
                'items' => [],
            ];
        }

        return ErrorResponse::problem(409, 'Conflict', $e->getMessage(), ['code' => 'flex_restricted', 'blockers' => $blockers]);
    }

    /**
     * Gzip a large JSON response when the client accepts it (plugins.api.compression).
     *
     * Grav's shutdown handler, on a host without fastcgi_finish_request() and
     * with system.cache.gzip or allow_webserver_gzip on, sends its own
     * `Content-Encoding: identity` after the body is written, which would
     * mislabel a gzipped body. Compression is skipped in that one setup.
     */
    protected function compressResponse(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $shutdownRewritesEncoding = !function_exists('fastcgi_finish_request')
            && $this->config->get('system.debugger.shutdown.close_connection', true)
            && ($this->config->get('system.cache.gzip') || $this->config->get('system.cache.allow_webserver_gzip'));

        try {
            return (new ResponseCompressor(
                $this->config->get('plugins.api.compression', 'auto'),
                (bool) $shutdownRewritesEncoding,
            ))->compress($request, $response);
        } catch (Throwable $e) {
            $this->container['log']->warning('API: response compression skipped: ' . $e->getMessage());

            return $response;
        }
    }

    /**
     * Stop a stateless API call from planting the shared front-end PHP session
     * cookie.
     *
     * The `/api` route is never under the admin path, so it rides the
     * front-end `grav-site-*` session cookie (no `-admin` split). When the SPA
     * reaches the API from a different origin or port — or any time the browser
     * otherwise doesn't send that cookie — Grav still starts a fresh front-end
     * session during boot and queues a `Set-Cookie` for it. Emitted, that
     * cookie overwrites the session of a visitor logged in to the public site
     * in the same browser and boots them; repeated on every background poll it
     * reads as being logged out "every few minutes" once Grav core's
     * obsolete-session grace window elapses (admin2#79, #88).
     *
     * JWT and API-key auth are stateless, so a caller that brought no session
     * cookie of its own has nothing in that freshly-minted session worth
     * keeping: drop its planted `Set-Cookie` so the visitor's own session (or
     * lack of one) is left exactly as it was. A caller that DID present a
     * session cookie is a real browser session — possibly the front-end
     * visitor, or an admin tab — and Grav is just refreshing it, so leave it
     * untouched (an authenticated request carrying the session cookie does not
     * rotate or clear it).
     *
     * Stateful endpoints are exempt: the SSO hand-off deliberately parks state
     * in the session and needs the browser to come back to the callback holding
     * the key to it. Stripping the cookie there is what made a first-time SSO
     * login (no prior front-end session) fail with `sso_state_mismatch` (#22).
     */
    protected function protectSharedSession(): void
    {
        if ($this->statefulSession) {
            return;
        }
        if (!$this->config->get('plugins.api.protect_frontend_session', true)) {
            return;
        }
        if (headers_sent()) {
            return;
        }

        $session = $this->container['session'] ?? null;
        if (!$session) {
            return;
        }

        $sessionName = $session->getName();
        if (!$sessionName || isset($_COOKIE[$sessionName])) {
            // No session name resolved, or the caller brought its own session
            // cookie — there is nothing freshly-minted to strip.
            return;
        }

        // Remove only the just-planted session cookie, preserving every other
        // Set-Cookie (CORS, remember-me, etc.). Mirrors the header rewrite in
        // Grav\Framework\Session\Session::removeCookie(), which we can't call
        // (protected). The leading space matches "Set-Cookie: <name>=".
        $needle = " {$sessionName}=";
        $kept = [];
        $found = false;
        foreach (headers_list() as $header) {
            if (stripos($header, 'Set-Cookie:') !== 0) {
                continue;
            }
            if (str_contains($header, $needle)) {
                $found = true;
            } else {
                $kept[] = $header;
            }
        }

        if (!$found) {
            return;
        }

        header_remove('Set-Cookie');
        foreach ($kept as $header) {
            header($header, false);
        }
    }

    /**
     * The API route path for this request — the URL path with the API base and
     * version prefix peeled off (e.g. `/api/v1/pages/foo` → `/pages/foo`),
     * normalized the same way dispatch() matches against. Extracted so the demo
     * write gate in process() classifies routes exactly as the dispatcher does.
     */
    protected function resolveApiRoutePath(ServerRequestInterface $request): string
    {
        $base = $this->config->get('plugins.api.route', '/api');
        $prefix = $this->config->get('plugins.api.version_prefix', 'v1');
        $basePath = '/' . trim($base, '/') . '/' . $prefix;

        // Use Grav's route (base-path-stripped) not the raw URI
        $route = $request->getAttribute('route');
        $gravPath = $route ? $route->getRoute() : $request->getUri()->getPath();

        // Grav's Uri::init strips trailing extensions that match a registered
        // page type (e.g. .md, .txt, .html) before the route is built. Without
        // this re-attach, `DELETE /api/v1/media/notes.txt` would arrive as
        // `/media/notes` and 404.
        //
        // RequestProcessor lowercases the extension, but the route path keeps
        // the file's original case. Compare case-insensitively so an uppercase
        // extension (e.g. `photo.JPG`) is not treated as missing and a duplicate
        // `.jpg` appended — which turned the filename into `photo.JPG.jpg` and
        // 404'd every media file with a non-lowercase extension (getgrav/grav#4196).
        if ($route) {
            $extension = (string)$route->getExtension();
            if ($extension !== '' && !str_ends_with(strtolower($gravPath), '.' . strtolower($extension))) {
                $gravPath .= '.' . $extension;
            }
        }

        // On subpath installs (e.g. /sync-testing/grav-c) the PSR-7 URI
        // path includes Grav's base; strip it so substr below cleanly peels
        // off `$basePath` to leave just the route path.
        $gravBase = rtrim((string)$this->container['uri']->rootUrl(false), '/');
        if ($gravBase !== '' && str_starts_with($gravPath, $gravBase)) {
            $gravPath = substr($gravPath, strlen($gravBase)) ?: '/';
        }

        $routePath = substr($gravPath, strlen($basePath)) ?: '/';

        // Ensure leading slash
        if (!str_starts_with($routePath, '/')) {
            $routePath = '/' . $routePath;
        }

        return $routePath;
    }

    /**
     * Whether this route owns PHP session state for the length of a browser
     * round-trip, rather than being stateless like the rest of the API.
     *
     * Only the SSO hand-off qualifies: `start` writes the provider's CSRF state
     * (and the SPA return target) into the session and 302s to the provider,
     * and `callback` reads them back when the browser returns. Everything else
     * under `/auth/sso/` is stateless — `providers` is a plain read and
     * `exchange` trades a cache-backed one-time code — so they stay on the
     * default path and keep their session lock released early.
     */
    protected function isStatefulSessionRoute(string $routePath): bool
    {
        return (bool) preg_match('#^/auth/sso/[^/]+/(start|callback)$#', $routePath);
    }

    /** The routes for a page itself, by method. */
    private const PAGE_ITSELF = [
        'GET' => [PagesController::class, 'show'],
        'PATCH' => [PagesController::class, 'update'],
        'DELETE' => [PagesController::class, 'delete'],
    ];

    /**
     * The page route a request names as a page in its own right, or null.
     *
     * `{route:.+}` can't tell a page from a sub-resource of its parent, so a
     * page whose route ends like one (`/ref/languages`, `/blog/media`,
     * `/blog/media/press`) matched `GET /pages/ref` + `/languages` instead of
     * itself and could not be opened, saved or deleted (admin2#213). With
     * `?resource=page` a GET, PATCH or DELETE takes the whole path as the page.
     * Without it the routes match exactly as before, so a parent's sub-resources
     * stay where they are.
     *
     * @param array<string, mixed> $query
     */
    public static function explicitPageRoute(string $method, string $routePath, array $query): ?string
    {
        if (($query['resource'] ?? null) !== 'page' || !isset(self::PAGE_ITSELF[strtoupper($method)])) {
            return null;
        }
        if (!str_starts_with($routePath, '/pages/')) {
            return null;
        }
        $route = substr($routePath, strlen('/pages/'));

        return $route === '' ? null : $route;
    }

    /**
     * Starting the session sends `Pragma: no-cache` (PHP's nocache cache
     * limiter), and Chrome treats that as `Cache-Control: no-cache` even when
     * the response says otherwise, so a response meant to be cached (plugin
     * modules for a year, media thumbnails for ten minutes) was revalidated on
     * every page load. Drop it when the response sets a lifetime of its own.
     */
    public static function dropSessionPragma(ResponseInterface $response): void
    {
        if (headers_sent() || !self::cacheableFor($response->getHeaderLine('Cache-Control'))) {
            return;
        }
        header_remove('Pragma');
    }

    /**
     * Whether a Cache-Control value lets the browser keep the response for a
     * while (a max-age above zero, and no no-cache or no-store).
     */
    public static function cacheableFor(string $cacheControl): bool
    {
        $value = strtolower($cacheControl);
        if ($value === '' || preg_match('/\bno-(cache|store)\b/', $value)) {
            return false;
        }

        return (bool) preg_match('/\bmax-age\s*=\s*"?[1-9]/', $value);
    }

    protected function dispatch(ServerRequestInterface $request, string $routePath): ResponseInterface
    {
        $this->startPhase('route', 'API: Routing');
        $dispatcher = $this->createDispatcher();

        $method = $request->getMethod();
        $pageRoute = self::explicitPageRoute($method, $routePath, $request->getQueryParams());
        $routeInfo = $pageRoute !== null
            ? [Dispatcher::FOUND, self::PAGE_ITSELF[strtoupper($method)], ['route' => $pageRoute]]
            : $dispatcher->dispatch($method, $routePath);
        $this->stopPhase('route');

        return match ($routeInfo[0]) {
            Dispatcher::NOT_FOUND => ErrorResponse::create(404, 'Not Found', "No route matches '{$method} {$routePath}'."),
            Dispatcher::METHOD_NOT_ALLOWED => ErrorResponse::create(
                405,
                'Method Not Allowed',
                "Method '{$method}' is not allowed. Allowed: " . implode(', ', $routeInfo[1]) . '.',
                ['Allow' => implode(', ', $routeInfo[1])]
            ),
            Dispatcher::FOUND => $this->handleRoute($request, $routeInfo[1], $routeInfo[2]),
        };
    }

    protected function handleRoute(ServerRequestInterface $request, array $handler, array $vars): ResponseInterface
    {
        [$controllerClass, $method] = $handler;

        $controller = new $controllerClass($this->container, $this->config);

        // Grav builds route paths from parse_url() which does not decode
        // percent-escaped octets, so captured params still contain raw %xx
        // sequences (e.g. "imäge1.png" arrives as "im%C3%A4ge1.png").
        // Decode once here so every controller sees real filenames.
        $vars = array_map(
            static fn($v) => is_string($v) ? rawurldecode($v) : $v,
            $vars
        );

        foreach ($vars as $value) {
            if (is_string($value) && str_contains($value, "\0")) {
                throw new ValidationException('Invalid route parameter.');
            }
        }

        $request = $request->withAttribute('route_params', $vars);

        $this->startPhase('controller', 'API: Controller');
        $response = $controller->$method($request);
        $this->stopPhase('controller');

        return $response;
    }

    /**
     * The route table, compiled once per distinct set of routes.
     *
     * The routes are collected on every request (core routes plus whatever
     * onApiRegisterRoutes adds) and the cache file is named after them, so the
     * table always matches the code that is running. Installing, enabling,
     * disabling, removing or upgrading a plugin needs no cache clear.
     *
     * Keying on anything read from disk instead (the enabled set, a blueprint's
     * mtime) can disagree with the code PHP runs: right after a plugin upgrade
     * the opcache may still serve the old plugin file for a while, the new
     * blueprint already changes the key, and the old routes get cached under
     * it for good. The new screens then load (their controllers are new files)
     * and every new route 404s (flex-objects#247). Only compiling the table is
     * costly, and that still happens once per route set.
     */
    protected function createDispatcher(): Dispatcher
    {
        $routes = new RouteRecorder();
        $this->registerCoreRoutes($routes);
        $this->registerPluginRoutes($routes);

        $cacheDir = $this->container['locator']->findResource('cache://api', true, true);
        $cacheFile = $cacheDir . '/route.' . $routes->fingerprint() . '.cache';
        $cacheDisabled = $this->config->get('system.debugger.enabled', false);

        // After a cache clear nothing else may have recreated cache://api yet
        // (the rate limiter does, but only when it's on), and FastRoute's
        // cache write then failed every request with a 500.
        if (!$cacheDisabled && !is_dir($cacheDir) && !@mkdir($cacheDir, 0775, true) && !is_dir($cacheDir)) {
            $cacheDisabled = true;
        }

        $data = $cacheDisabled ? null : self::readRouteCache($cacheFile);
        if ($data === null) {
            $collector = new RouteCollector(new \FastRoute\RouteParser\Std(), new \FastRoute\DataGenerator\GroupCountBased());
            $routes->replay($collector);
            $data = $collector->getData();

            if (!$cacheDisabled) {
                self::writeRouteCache($cacheFile, $data);
            }
        }

        return new \FastRoute\Dispatcher\GroupCountBased($data);
    }

    /**
     * The cached route table, or null when there is none or it can't be used.
     *
     * A file that is empty, cut short or otherwise broken (a write that died
     * half way, or one left by an older version that wrote in place) is a
     * cache miss: the table is rebuilt and the file replaced, instead of every
     * request failing until the next cache clear.
     */
    private static function readRouteCache(string $cacheFile): ?array
    {
        if (!is_file($cacheFile)) {
            return null;
        }

        try {
            $data = include $cacheFile;
        } catch (Throwable) {
            return null;
        }

        return is_array($data) ? $data : null;
    }

    /**
     * Write the route table where other requests can only ever see all of it.
     *
     * FastRoute 1.3's cachedDispatcher() wrote the file in place, so a request
     * that arrived during the write (admin2 sends several at once, right after
     * an upgrade cleared the cache) included an empty or half-written file and
     * failed with "Invalid cache file" or a ParseError (#83). The table goes to
     * a temporary file in the same folder and is renamed over the target, which
     * replaces it in one step. A failed write only costs the cache.
     */
    private static function writeRouteCache(string $cacheFile, array $data): void
    {
        $tmp = $cacheFile . '.' . bin2hex(random_bytes(6)) . '.tmp';
        if (@file_put_contents($tmp, '<?php return ' . var_export($data, true) . ';') === false || !@rename($tmp, $cacheFile)) {
            @unlink($tmp);

            return;
        }

        // Drop any bytecode OPcache kept for this path, so it compiles the
        // complete file the next time a request includes it.
        if (function_exists('opcache_invalidate')) {
            @opcache_invalidate($cacheFile, true);
        }
    }

    /**
     * The slugs of every enabled plugin, sorted.
     *
     * Shared with the MCP manifest loader, which keys its own fingerprint on the
     * same set: both want "what is switched on right now", and one definition of
     * that keeps the two from drifting apart.
     *
     * @return array<int, string>
     */
    public static function enabledPluginSlugs(Config $config): array
    {
        $enabled = [];
        foreach ((array) $config->get('plugins', []) as $slug => $settings) {
            // Grav treats a missing `enabled` as on, so only an explicit false
            // counts as disabled.
            if (!is_array($settings) || ($settings['enabled'] ?? true) !== false) {
                $enabled[] = (string) $slug;
            }
        }
        sort($enabled);

        return $enabled;
    }

    protected function registerCoreRoutes(RouteCollector $r): void
    {
        // Auth (no auth required for these)
        $r->addRoute('POST', '/auth/token', [AuthController::class, 'token']);
        $r->addRoute('POST', '/auth/2fa/verify', [AuthController::class, 'verify2fa']);
        $r->addRoute('GET',  '/auth/passkey', [AuthController::class, 'passkeyStatus']);
        $r->addRoute('POST', '/auth/passkey/options', [AuthController::class, 'passkeyOptions']);
        $r->addRoute('POST', '/auth/passkey', [AuthController::class, 'passkey']);
        $r->addRoute('POST', '/auth/refresh', [AuthController::class, 'refresh']);
        $r->addRoute('POST', '/auth/revoke', [AuthController::class, 'revoke']);
        $r->addRoute('POST', '/auth/forgot-password', [AuthController::class, 'forgotPassword']);
        $r->addRoute('POST', '/auth/reset-password', [AuthController::class, 'resetPassword']);
        // Invitation acceptance (public — under /auth/ so it inherits the
        // public-route prefix; the token is the only credential needed).
        $r->addRoute('GET',  '/auth/invite/{token}', [InvitationsController::class, 'validate']);
        $r->addRoute('POST', '/auth/invite/{token}', [InvitationsController::class, 'accept']);
        $r->addRoute('GET',  '/auth/setup', [SetupController::class, 'status']);
        $r->addRoute('POST', '/auth/setup', [SetupController::class, 'create']);
        $r->addRoute('GET',  '/auth/password-policy', [PasswordPolicyController::class, 'show']);

        // Login captcha (public — under /auth/). `captcha` is discovery: the
        // login page asks what challenge to render, the way it asks for SSO
        // providers. The challenge/redeem pair is the cap.js proof-of-work
        // round-trip, and only responds while cap is the active provider.
        $r->addRoute('GET',  '/auth/captcha', [CaptchaController::class, 'show']);
        $r->addRoute('POST', '/auth/captcha/challenge', [CaptchaController::class, 'challenge']);
        $r->addRoute('POST', '/auth/captcha/redeem', [CaptchaController::class, 'redeem']);

        // SSO / OAuth login bridge for admin-next (public — under /auth/). Static
        // routes before the parameterized ones (FastRoute matching order).
        $r->addRoute('GET',  '/auth/sso/providers', [SsoController::class, 'providers']);
        $r->addRoute('POST', '/auth/sso/exchange', [SsoController::class, 'exchange']);
        $r->addRoute('GET',  '/auth/sso/{provider}/start', [SsoController::class, 'start']);
        $r->addRoute('GET',  '/auth/sso/{provider}/callback', [SsoController::class, 'callback']);

        // Current user profile + resolved permissions (protected — auth required)
        $r->addRoute('GET', '/me', [AuthController::class, 'me']);

        // Languages
        $r->addRoute('GET', '/languages', [PagesController::class, 'siteLanguages']);

        // Pages
        $r->addRoute('GET', '/pages', [PagesController::class, 'index']);
        $r->addRoute('POST', '/pages', [PagesController::class, 'create']);
        $r->addRoute('POST', '/pages/batch', [PagesController::class, 'batch']);
        $r->addRoute('POST', '/pages/reorganize', [PagesController::class, 'reorganize']);
        $r->addRoute('GET', '/pages/{route:.+}/languages', [PagesController::class, 'languages']);
        $r->addRoute('POST', '/pages/{route:.+}/translate', [PagesController::class, 'translate']);
        $r->addRoute('POST', '/pages/{route:.+}/adopt-language', [PagesController::class, 'adoptLanguage']);
        $r->addRoute('POST', '/pages/{route:.+}/sync', [PagesController::class, 'sync']);
        $r->addRoute('POST', '/pages/{route:.+}/preview-token', [PagesController::class, 'previewToken']);
        $r->addRoute('GET', '/pages/{route:.+}/compare', [PagesController::class, 'compare']);
        $r->addRoute('GET', '/pages/{route:.+}/neighbors', [PagesController::class, 'neighbors']);
        $r->addRoute('POST', '/pages/{route:.+}/reorder', [PagesController::class, 'reorder']);
        $r->addRoute('GET', '/pages/{route:.+}/media', [MediaController::class, 'pageMedia']);
        $r->addRoute('POST', '/pages/{route:.+}/media', [MediaController::class, 'uploadPageMedia']);
        $r->addRoute('DELETE', '/pages/{route:.+}/media/{filename}', [MediaController::class, 'deletePageMedia']);
        // Per-file metadata (.meta.yaml sidecar) for page media. The static
        // `/meta` suffix keeps these distinct from the delete route above.
        $r->addRoute('GET', '/pages/{route:.+}/media/{filename}/meta', [MediaController::class, 'getPageMediaMeta']);
        $r->addRoute('PATCH', '/pages/{route:.+}/media/{filename}/meta', [MediaController::class, 'savePageMediaMeta']);
        $r->addRoute('DELETE', '/pages/{route:.+}/media/{filename}/meta', [MediaController::class, 'deletePageMediaMeta']);
        // Batch metadata for page media, the counterpart of `/media/batch/meta`
        // below. It only answers POST, so it cannot be shadowed by (or shadow)
        // the per-file routes above.
        $r->addRoute('POST', '/pages/{route:.+}/media/batch/meta', [MediaController::class, 'batchPageMediaMeta']);
        $r->addRoute('POST', '/pages/{route:.+}/move', [PagesController::class, 'move']);
        $r->addRoute('POST', '/pages/{route:.+}/copy', [PagesController::class, 'copy']);
        $r->addRoute('GET', '/pages/{route:.+}', [PagesController::class, 'show']);
        $r->addRoute('PATCH', '/pages/{route:.+}', [PagesController::class, 'update']);
        $r->addRoute('DELETE', '/pages/{route:.+}', [PagesController::class, 'delete']);

        // Thumbnails
        $r->addRoute('GET', '/thumbnails/{file:.+}', [MediaController::class, 'thumbnail']);

        // Destination-aware blueprint file-field uploads (theme/plugin/user
        // custom file fields that specify `destination:` in their blueprint).
        $r->addRoute('POST', '/blueprint-upload', [BlueprintUploadController::class, 'upload']);
        $r->addRoute('DELETE', '/blueprint-upload', [BlueprintUploadController::class, 'delete']);

        // Read-only browse for blueprint `folder:` fields (filepicker, mediapicker, …)
        // — any Grav stream, `self@:` token, or relative path under user/.
        $r->addRoute('GET', '/blueprint-files', [BlueprintFilesController::class, 'list']);

        // Upload links: a short-lived URL where a person adds files to a page's
        // media, for assistants that can't pass an attachment's bytes to a tool.
        $r->addRoute('POST', '/upload-links', [UploadLinksController::class, 'create']);
        $r->addRoute('GET', '/upload-links/{token}', [UploadLinksController::class, 'page']);
        $r->addRoute('POST', '/upload-links/{token}', [UploadLinksController::class, 'upload']);

        // Site-level media
        $r->addRoute('GET', '/media', [MediaController::class, 'siteMedia']);
        $r->addRoute('POST', '/media', [MediaController::class, 'uploadSiteMedia']);
        // Byte-serving fallback for site media the web server will not serve
        // directly: `user/config`, and `user/env` on server configs written
        // before Grav 2.2.4, so a multi-site `user://media` resolving to
        // `user/env/<host>/media` is served through here (#28).
        $r->addRoute('GET', '/media/raw/{path:.+}', [MediaController::class, 'rawSiteMedia']);
        $r->addRoute('POST', '/media/folders', [MediaController::class, 'createFolder']);
        $r->addRoute('POST', '/media/rename', [MediaController::class, 'renameFile']);
        // Per-file metadata (.meta.yaml sidecar) for site media. The file is
        // addressed by `?path=` (site paths contain slashes), and these static
        // routes MUST precede the greedy `/media/{filename:.+}` route below so
        // FastRoute doesn't let the catch-all shadow them.
        $r->addRoute('GET', '/media/meta', [MediaController::class, 'getSiteMediaMeta']);
        $r->addRoute('PATCH', '/media/meta', [MediaController::class, 'saveSiteMediaMeta']);
        $r->addRoute('DELETE', '/media/meta', [MediaController::class, 'deleteSiteMediaMeta']);
        $r->addRoute('POST', '/media/batch/meta', [MediaController::class, 'batchSiteMediaMeta']);
        $r->addRoute('POST', '/media/order', [MediaController::class, 'setSiteMediaOrder']);
        $r->addRoute('POST', '/media/folders/rename', [MediaController::class, 'renameFolder']);
        $r->addRoute('DELETE', '/media/folders/{path:.+}', [MediaController::class, 'deleteFolder']);
        $r->addRoute('DELETE', '/media/{filename:.+}', [MediaController::class, 'deleteSiteMedia']);

        // Taxonomy
        $r->addRoute('GET', '/taxonomy', [PagesController::class, 'taxonomy']);

        // Config
        $r->addRoute('GET', '/config', [ConfigController::class, 'index']);
        // Static config routes must be registered BEFORE the variable
        // /config/{scope:.+} route below — FastRoute rejects statics that
        // would be shadowed by an earlier-defined variable on the same path.
        $r->addRoute('GET',   '/config/accounts', [AccountsConfigController::class, 'show']);
        $r->addRoute('PATCH', '/config/accounts', [AccountsConfigController::class, 'update']);
        $r->addRoute('POST', '/config/{scope:.+}/revert', [ConfigController::class, 'revert']);
        $r->addRoute('GET', '/config/{scope:.+}', [ConfigController::class, 'show']);
        $r->addRoute('PATCH', '/config/{scope:.+}', [ConfigController::class, 'update']);

        // Users
        $r->addRoute('GET', '/users', [UsersController::class, 'index']);
        // Static route registered before the /users/{username} catch-all so the
        // tab-discovery endpoint is never swallowed as a username lookup.
        $r->addRoute('GET', '/users/filters', [UsersController::class, 'filters']);
        $r->addRoute('GET', '/users/columns', [UsersController::class, 'columns']);
        $r->addRoute('GET', '/users/row-actions', [UsersController::class, 'rowActions']);
        $r->addRoute('POST', '/users', [UsersController::class, 'create']);
        $r->addRoute('GET', '/users/{username}', [UsersController::class, 'show']);
        $r->addRoute('PATCH', '/users/{username}', [UsersController::class, 'update']);
        $r->addRoute('DELETE', '/users/{username}', [UsersController::class, 'delete']);
        $r->addRoute('POST', '/users/{username}/row-action', [UsersController::class, 'rowAction']);
        $r->addRoute('POST', '/users/{username}/avatar', [UsersController::class, 'uploadAvatar']);
        $r->addRoute('DELETE', '/users/{username}/avatar', [UsersController::class, 'deleteAvatar']);
        $r->addRoute('POST', '/users/{username}/2fa', [UsersController::class, 'generate2fa']);
        $r->addRoute('POST', '/users/{username}/2fa/enable', [UsersController::class, 'enable2fa']);
        $r->addRoute('POST', '/users/{username}/2fa/disable', [UsersController::class, 'disable2fa']);
        $r->addRoute('GET', '/users/{username}/passkeys', [UsersController::class, 'passkeys']);
        $r->addRoute('POST', '/users/{username}/passkeys/options', [UsersController::class, 'passkeyOptions']);
        $r->addRoute('POST', '/users/{username}/passkeys', [UsersController::class, 'addPasskey']);
        $r->addRoute('PATCH', '/users/{username}/passkeys/{id}', [UsersController::class, 'renamePasskey']);
        $r->addRoute('DELETE', '/users/{username}/passkeys/{id}', [UsersController::class, 'removePasskey']);
        $r->addRoute('DELETE', '/users/{username}/email-change', [UsersController::class, 'cancelEmailChange']);
        $r->addRoute('POST', '/users/{username}/email-change/resend', [UsersController::class, 'resendEmailChange']);
        $r->addRoute('GET', '/users/{username}/api-keys', [UsersController::class, 'apiKeys']);
        $r->addRoute('POST', '/users/{username}/api-keys', [UsersController::class, 'createApiKey']);
        $r->addRoute('DELETE', '/users/{username}/api-keys/{keyId}', [UsersController::class, 'deleteApiKey']);

        // Groups
        $r->addRoute('GET',    '/groups',         [GroupsController::class, 'index']);
        $r->addRoute('POST',   '/groups',         [GroupsController::class, 'create']);
        $r->addRoute('GET',    '/groups/{name}',  [GroupsController::class, 'show']);
        $r->addRoute('PATCH',  '/groups/{name}',  [GroupsController::class, 'update']);
        $r->addRoute('DELETE', '/groups/{name}',  [GroupsController::class, 'delete']);

        // Invitations (admin). Top-level path (not /users/...) so it never
        // collides with the GET /users/{username} catch-all.
        $r->addRoute('GET',    '/invitations',                 [InvitationsController::class, 'index']);
        $r->addRoute('POST',   '/invitations',                 [InvitationsController::class, 'create']);
        $r->addRoute('DELETE', '/invitations/{token}',         [InvitationsController::class, 'delete']);
        $r->addRoute('POST',   '/invitations/{token}/resend',  [InvitationsController::class, 'resend']);

        // Custom fields discovery (all plugins/themes)
        $r->addRoute('GET', '/custom-fields', [GpmController::class, 'allCustomFields']);

        // GPM (Package Manager)
        $r->addRoute('GET', '/gpm/plugins', [GpmController::class, 'plugins']);
        $r->addRoute('GET', '/gpm/plugins/{slug}', [GpmController::class, 'plugin']);
        $r->addRoute('GET', '/gpm/plugins/{slug}/readme', [GpmController::class, 'readme']);
        $r->addRoute('GET', '/gpm/plugins/{slug}/changelog', [GpmController::class, 'changelog']);
        $r->addRoute('GET', '/gpm/plugins/{slug}/fields', [GpmController::class, 'customFieldBundle']);
        $r->addRoute('GET', '/gpm/plugins/{slug}/field/{type}', [GpmController::class, 'customFieldScript']);
        $r->addRoute('GET', '/gpm/plugins/{slug}/page', [GpmController::class, 'pluginPage']);
        $r->addRoute('GET', '/gpm/plugins/{slug}/page-script', [GpmController::class, 'customPageScript']);
        $r->addRoute('GET', '/gpm/plugins/{slug}/report-script/{reportId}', [GpmController::class, 'reportScript']);
        $r->addRoute('GET', '/gpm/themes', [GpmController::class, 'themes']);
        $r->addRoute('GET', '/gpm/themes/{slug}', [GpmController::class, 'theme']);
        $r->addRoute('GET', '/gpm/themes/{slug}/readme', [GpmController::class, 'readme']);
        $r->addRoute('GET', '/gpm/themes/{slug}/changelog', [GpmController::class, 'changelog']);
        $r->addRoute('GET', '/gpm/themes/{slug}/fields', [GpmController::class, 'customFieldBundle']);
        $r->addRoute('GET', '/gpm/themes/{slug}/field/{type}', [GpmController::class, 'customFieldScript']);
        $r->addRoute('GET', '/gpm/updates', [GpmController::class, 'updates']);
        $r->addRoute('GET', '/gpm/grav/changelog', [GpmController::class, 'gravChangelog']);
        $r->addRoute('POST', '/gpm/install', [GpmController::class, 'install']);
        $r->addRoute('POST', '/gpm/remove', [GpmController::class, 'remove']);
        $r->addRoute('POST', '/gpm/update', [GpmController::class, 'update']);
        $r->addRoute('POST', '/gpm/update-all', [GpmController::class, 'updateAll']);
        $r->addRoute('POST', '/gpm/upgrade', [GpmController::class, 'upgrade']);
        $r->addRoute('POST', '/gpm/direct-install', [GpmController::class, 'directInstall']);
        $r->addRoute('GET', '/gpm/search', [GpmController::class, 'search']);
        $r->addRoute('GET', '/gpm/repository/plugins', [GpmController::class, 'repositoryPlugins']);
        $r->addRoute('GET', '/gpm/repository/themes', [GpmController::class, 'repositoryThemes']);
        $r->addRoute('GET', '/gpm/repository/{slug}', [GpmController::class, 'repositoryPackage']);

        // MCP tool manifests contributed by plugins, for an MCP server to load.
        $r->addRoute('GET', '/mcp/tools', [McpController::class, 'tools']);

        // Dashboard
        $r->addRoute('GET', '/dashboard/notifications', [DashboardController::class, 'notifications']);
        $r->addRoute('POST', '/dashboard/notifications/{id}/hide', [DashboardController::class, 'hideNotification']);
        $r->addRoute('GET', '/dashboard/feed', [DashboardController::class, 'feed']);
        $r->addRoute('GET', '/dashboard/stats', [DashboardController::class, 'stats']);
        $r->addRoute('GET', '/dashboard/security/exposure-probe', [DashboardController::class, 'securityProbe']);
        $r->addRoute('GET', '/dashboard/popularity', [DashboardController::class, 'popularity']);
        $r->addRoute('GET', '/dashboard/widgets', [DashboardWidgetController::class, 'widgets']);
        $r->addRoute('PATCH', '/dashboard/layout', [DashboardWidgetController::class, 'saveUserLayout']);
        $r->addRoute('PATCH', '/dashboard/site-layout', [DashboardWidgetController::class, 'saveSiteLayout']);

        // Admin-next boot: preferences, me, menubar, sidebar, floating widgets,
        // context panels, custom fields, languages, environments, stats and
        // the translations checksum in one request.
        $r->addRoute('GET', '/admin-next/boot', [BootController::class, 'show']);

        // Admin-next dashboard: its nine requests in one.
        $r->addRoute('GET', '/admin-next/dashboard', [DashboardBatchController::class, 'show']);

        // Plugin and theme web components as same-origin ES modules, with the
        // element tag line put in front (public; see $publicPrefixes above).
        $r->addRoute('GET', '/admin-next/modules/plugins/{slug}/{type:page|widget|panel}', [GpmController::class, 'moduleScript']);
        $r->addRoute('GET', '/admin-next/modules/plugins/{slug}/{type:modal|report|field}/{name}', [GpmController::class, 'moduleScript']);
        $r->addRoute('GET', '/admin-next/modules/themes/{slug}/{type:field}/{name}', [GpmController::class, 'moduleScript']);

        // Admin-next UI preferences (site defaults + per-user overrides + branding)
        $r->addRoute('GET', '/admin-next/preferences', [PreferencesController::class, 'show']);
        $r->addRoute('PATCH', '/admin-next/preferences/user', [PreferencesController::class, 'saveUser']);
        $r->addRoute('DELETE', '/admin-next/preferences/user', [PreferencesController::class, 'resetUser']);
        $r->addRoute('PATCH', '/admin-next/preferences/site', [PreferencesController::class, 'saveSite']);
        $r->addRoute('DELETE', '/admin-next/preferences/site', [PreferencesController::class, 'resetSite']);
        $r->addRoute('PATCH', '/admin-next/branding', [PreferencesController::class, 'saveBranding']);
        $r->addRoute('POST', '/admin-next/branding/logo', [PreferencesController::class, 'uploadLogo']);
        $r->addRoute('DELETE', '/admin-next/branding/logo', [PreferencesController::class, 'deleteLogo']);

        // Scheduler
        $r->addRoute('GET', '/scheduler/jobs', [SchedulerController::class, 'jobs']);
        $r->addRoute('GET', '/scheduler/status', [SchedulerController::class, 'status']);
        $r->addRoute('GET', '/scheduler/history', [SchedulerController::class, 'history']);
        $r->addRoute('POST', '/scheduler/run', [SchedulerController::class, 'run']);

        // System Info & Reports
        $r->addRoute('GET', '/systeminfo', [SchedulerController::class, 'systemInfo']);
        $r->addRoute('GET', '/reports', [ReportsController::class, 'index']);
        $r->addRoute('POST', '/reports/twig-content/allowlist', [ReportsController::class, 'allowlistAdd']);
        $r->addRoute('POST', '/reports/twig-content/trusted-partial', [ReportsController::class, 'trustedPartialAdd']);
        $r->addRoute('DELETE', '/reports/twig-content/events', [ReportsController::class, 'clearTwigEvents']);
        $r->addRoute('GET', '/reports/twig-content/page', [ReportsController::class, 'twigContentPageStatus']);
        $r->addRoute('GET', '/reports/twig-content/scan', [ReportsController::class, 'twigContentScan']);
        $r->addRoute('GET', '/reports/twig-content/sandbox-policy', [ReportsController::class, 'twigContentSandboxPolicy']);

        // Audit trail (super-admin only; off by default)
        $r->addRoute('GET', '/audit/status', [AuditController::class, 'status']);
        $r->addRoute('GET', '/audit/events', [AuditController::class, 'events']);
        $r->addRoute('GET', '/audit/facets', [AuditController::class, 'facets']);
        $r->addRoute('GET', '/audit/export', [AuditController::class, 'export']);

        // Webhooks
        $r->addRoute('GET', '/webhooks', [WebhookController::class, 'index']);
        $r->addRoute('POST', '/webhooks', [WebhookController::class, 'create']);
        $r->addRoute('GET', '/webhooks/{id}', [WebhookController::class, 'show']);
        $r->addRoute('PATCH', '/webhooks/{id}', [WebhookController::class, 'update']);
        $r->addRoute('DELETE', '/webhooks/{id}', [WebhookController::class, 'delete']);
        $r->addRoute('GET', '/webhooks/{id}/deliveries', [WebhookController::class, 'deliveries']);
        $r->addRoute('POST', '/webhooks/{id}/test', [WebhookController::class, 'test']);

        // Demo mode — status is readable by any authenticated user (drives the
        // banner/countdown); baseline capture + reset are super-admin only.
        $r->addRoute('GET', '/demo/status', [DemoController::class, 'status']);
        $r->addRoute('POST', '/demo/baseline', [DemoController::class, 'baseline']);
        $r->addRoute('POST', '/demo/reset', [DemoController::class, 'reset']);

        // Data resolver — generic endpoint for data-options@ directives
        $r->addRoute('GET', '/data/resolve', [BlueprintController::class, 'resolveData']);

        // Blueprints
        $r->addRoute('GET', '/blueprints/pages', [BlueprintController::class, 'pageTypes']);
        $r->addRoute('GET', '/blueprints/pages/{template:.+}', [BlueprintController::class, 'pageBlueprint']);
        $r->addRoute('GET', '/blueprints/plugins/{plugin}', [BlueprintController::class, 'pluginBlueprint']);
        $r->addRoute('GET', '/blueprints/plugins/{plugin}/pages/{pageId}', [BlueprintController::class, 'pluginPageBlueprint']);
        $r->addRoute('GET', '/blueprints/themes/{theme}', [BlueprintController::class, 'themeBlueprint']);
        $r->addRoute('GET', '/blueprints/users', [BlueprintController::class, 'userBlueprint']);
        $r->addRoute('GET', '/blueprints/users/permissions', [BlueprintController::class, 'permissionsBlueprint']);
        $r->addRoute('GET', '/blueprints/groups', [BlueprintController::class, 'groupBlueprint']);
        $r->addRoute('GET', '/blueprints/groups/new', [BlueprintController::class, 'groupNewBlueprint']);
        $r->addRoute('GET', '/blueprints/config/accounts', [BlueprintController::class, 'accountsConfigBlueprint']);
        $r->addRoute('GET', '/blueprints/config/{scope}', [BlueprintController::class, 'configBlueprint']);

        // System
        $r->addRoute('GET', '/ping', [SystemController::class, 'ping']);
        $r->addRoute('GET', '/system/environments', [SystemController::class, 'environments']);
        $r->addRoute('POST', '/system/environments', [SystemController::class, 'createEnvironment']);
        $r->addRoute('DELETE', '/system/environments/{name}', [SystemController::class, 'deleteEnvironment']);
        $r->addRoute('GET', '/system/info', [SystemController::class, 'info']);
        $r->addRoute('DELETE', '/cache', [SystemController::class, 'clearCache']);
        $r->addRoute('GET', '/system/logs/files', [SystemController::class, 'logFiles']);
        $r->addRoute('GET', '/system/logs', [SystemController::class, 'logs']);
        $r->addRoute('DELETE', '/system/logs', [SystemController::class, 'clearLog']);
        $r->addRoute('POST', '/system/backup', [SystemController::class, 'backup']);
        $r->addRoute('GET', '/system/backups', [SystemController::class, 'backups']);
        $r->addRoute('DELETE', '/system/backups/{filename}', [SystemController::class, 'deleteBackup']);
        $r->addRoute('GET', '/system/backups/{filename}/download', [SystemController::class, 'downloadBackup']);

        // Translations — the SPA's own dictionary. NOTE this whole prefix is
        // public (see $publicPrefixes above): the admin has to render its login
        // screen before anyone is authenticated. Nothing that reads or writes
        // site data may be added under it.
        $r->addRoute('GET', '/translations/{lang}', [SystemController::class, 'translations']);

        // Translation editor. Deliberately NOT under /translations — that
        // prefix skips authentication entirely, which would make the editor's
        // reads and writes anonymous. Static segments precede parameterized
        // ones so `/i18n/keys` is not swallowed by `/i18n/keys/{key}`.
        $r->addRoute('GET', '/i18n/sources', [TranslationsEditorController::class, 'sources']);
        $r->addRoute('GET', '/i18n/languages', [TranslationsEditorController::class, 'languages']);
        $r->addRoute('GET', '/i18n/coverage', [TranslationsEditorController::class, 'coverage']);
        $r->addRoute('GET', '/i18n/keys', [TranslationsEditorController::class, 'keys']);
        $r->addRoute('GET', '/i18n/translate', [TranslationsEditorController::class, 'translateStatus']);
        $r->addRoute('POST', '/i18n/translate', [TranslationsEditorController::class, 'translate']);
        $r->addRoute('GET', '/i18n/import/translation-strings', [TranslationsEditorController::class, 'importStatus']);
        $r->addRoute('POST', '/i18n/import/translation-strings', [TranslationsEditorController::class, 'import']);
        $r->addRoute('GET', '/i18n/keys/{key:[A-Za-z0-9_.\-]+}', [TranslationsEditorController::class, 'key']);
        $r->addRoute('GET', '/i18n/overrides/{lang}', [TranslationsEditorController::class, 'showOverrides']);
        $r->addRoute('PATCH', '/i18n/overrides/{lang}', [TranslationsEditorController::class, 'patchOverrides']);
        $r->addRoute('PUT', '/i18n/overrides/{lang}', [TranslationsEditorController::class, 'replaceOverrides']);

        // Admin UI languages (locales the admin itself can be rendered in,
        // as opposed to /languages which lists site content languages).
        $r->addRoute('GET', '/admin/languages', [SystemController::class, 'adminLanguages']);

        // Menubar
        $r->addRoute('GET', '/menubar/items', [MenubarController::class, 'items']);
        $r->addRoute('POST', '/menubar/actions/{plugin}/{action}', [MenubarController::class, 'executeAction']);

        // Markdown editor toolbar buttons (plugins register via onApiMarkdownEditorButtons)
        $r->addRoute('GET', '/editor/toolbar-buttons', [EditorButtonsController::class, 'items']);
        // Markdown editor text highlights (plugins register via onApiMarkdownEditorDecorations)
        $r->addRoute('GET', '/editor/decorations', [EditorButtonsController::class, 'decorations']);

        // Sidebar
        $r->addRoute('GET', '/sidebar/items', [SidebarController::class, 'items']);

        // Admin-next settings panels (plugins register via onApiAdminSettingsPanels)
        $r->addRoute('GET', '/settings/panels', [SettingsController::class, 'panels']);

        // Floating Widgets
        $r->addRoute('GET', '/floating-widgets', [FloatingWidgetController::class, 'items']);
        $r->addRoute('GET', '/gpm/plugins/{slug}/widget-script', [GpmController::class, 'widgetScript']);

        // Context Panels
        $r->addRoute('GET', '/context-panels', [ContextPanelController::class, 'items']);
        $r->addRoute('GET', '/gpm/plugins/{slug}/panel-script', [GpmController::class, 'panelScript']);

        // Plugin Modals (opened via window.__GRAV_DIALOGS.open / menubar `modal` intent)
        $r->addRoute('GET', '/gpm/plugins/{slug}/modal-script/{modalId}', [GpmController::class, 'modalScript']);
    }

    /**
     * Fire event to let other plugins register their API routes.
     */
    protected function registerPluginRoutes(RouteCollector $r): void
    {
        $event = new Event(['routes' => new ApiRouteCollector($r)]);
        $this->container->fireEvent('onApiRegisterRoutes', $event);
    }

    /**
     * Apply the X-Grav-Environment header if provided.
     * Defaults to Grav's auto-detected environment (from hostname) if not set.
     *
     * NOTE: once Grav has booted, `setup()` is idempotent (it early-returns on
     * the `initialized['setup']` guard), so this can only take effect for a
     * request that has NOT yet been set up — it does not switch the environment
     * of an already-booted request. Per-environment CONFIG reads/writes do not
     * rely on this: ConfigController resolves each scope for the requested
     * target from YAML files (ConfigDiffer::effective) when the target differs
     * from the booted environment, so base/"Default" sees base config even
     * though the live Grav instance stays on the hostname overlay.
     */
    protected function applyEnvironment(ServerRequestInterface $request): void
    {
        $environment = $request->getHeaderLine('X-Grav-Environment');

        if (!$environment) {
            // Default to Grav's auto-detected environment
            return;
        }

        // Sanitize — environment should be a valid hostname-style string
        if (!preg_match('/^[a-zA-Z0-9][a-zA-Z0-9._-]*$/', $environment)) {
            throw new Exceptions\ApiException(
                400,
                'Bad Request',
                'Invalid environment name. Use a valid hostname (e.g., localhost, mysite.com).'
            );
        }

        $currentEnv = $this->container['uri']->environment();

        // Only reinitialize if the requested environment differs from current
        if ($environment !== $currentEnv) {
            $this->container->setup($environment);
            $this->config->reload();
        }
    }

    protected function addRateLimitHeaders(ResponseInterface $response, array $result): ResponseInterface
    {
        if (!$this->config->get('plugins.api.rate_limit.enabled', true)) {
            return $response;
        }

        return $response
            ->withHeader('X-RateLimit-Limit', (string) $result['limit'])
            ->withHeader('X-RateLimit-Remaining', (string) $result['remaining'])
            ->withHeader('X-RateLimit-Reset', (string) $result['reset']);
    }
}
