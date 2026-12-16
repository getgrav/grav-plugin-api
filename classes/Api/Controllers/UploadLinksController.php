<?php

declare(strict_types=1);

namespace Grav\Plugin\Api\Controllers;

use Grav\Common\User\Interfaces\UserInterface;
use Grav\Framework\Psr7\Response;
use Grav\Plugin\Api\AdminProxy;
use Grav\Plugin\Api\Audit\AuditContext;
use Grav\Plugin\Api\Auth\ApiKeyManager;
use Grav\Plugin\Api\Exceptions\ApiException;
use Grav\Plugin\Api\Exceptions\NotFoundException;
use Grav\Plugin\Api\Exceptions\ValidationException;
use Grav\Plugin\Api\Response\ApiResponse;
use Grav\Plugin\Api\Uploads\UploadLinkStore;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\UploadedFileInterface;

/**
 * Upload links: let a person add files to a page by opening a URL.
 *
 * An assistant in a chat client can see an image the person attached but has
 * no way to pass its bytes to a tool. It asks for a link instead
 * (POST /upload-links), shows it, and the person drops the file onto the page
 * that GET /upload-links/{token} serves. The form posts back to the same URL,
 * and the files are stored by MediaController::uploadPageMedia() acting as the
 * account that issued the link, so they get exactly the checks an Admin2
 * upload gets: api.media.write, the page's own media rules, the dangerous
 * extension list, SVG sanitizing, onApiBeforeMediaUpload and the size cap.
 *
 * The token in the URL is the only credential on the public routes. It's
 * random, stored hashed, tied to one page, expires after a few minutes, takes
 * a fixed number of files, and only images, video, audio and PDF. It stops
 * working as soon as the account is disabled or signed out everywhere, or the
 * API key that asked for it is revoked, and a scoped key's scopes still cap
 * what the upload may do.
 */
class UploadLinksController extends AbstractApiController
{
    use ResolvesAdminBaseUrl;

    /** Minutes a link stays usable unless `upload_links.ttl` says otherwise. */
    private const DEFAULT_TTL_MINUTES = 15;

    /** Files one link accepts. */
    private const MAX_FILES = 10;

    /** What a link accepts: media people attach in a chat, nothing that runs. */
    public const EXTENSIONS = [
        'jpg', 'jpeg', 'png', 'gif', 'webp', 'avif', 'svg',
        'mp4', 'webm', 'mov', 'm4v',
        'mp3', 'm4a', 'ogg', 'wav', 'flac',
        'pdf',
    ];

    /**
     * POST /upload-links - Create a link for adding files to a page's media.
     */
    public function create(ServerRequestInterface $request): ResponseInterface
    {
        $this->requirePermission($request, 'api.media.write');

        $body = $this->getRequestBody($request);
        $this->requireFields($body, ['route']);
        $route = trim((string) $body['route'], '/');

        $page = $this->resolvePageByRoute($route);
        if (!$page) {
            throw new NotFoundException("Page '/{$route}' not found.");
        }
        $this->assertPageMediaChangeable($request, $page);
        if (!$page->path() || !is_dir($page->path())) {
            throw new NotFoundException('Page directory does not exist on disk.');
        }

        $maxFiles = isset($body['max_files']) ? (int) $body['max_files'] : self::MAX_FILES;
        if ($maxFiles < 1 || $maxFiles > self::MAX_FILES) {
            throw new ValidationException('max_files must be between 1 and ' . self::MAX_FILES . '.');
        }

        $user = $this->getUser($request);
        $now = time();
        $ttl = max(1, (int) $this->config->get('plugins.api.upload_links.ttl', self::DEFAULT_TTL_MINUTES)) * 60;
        $token = UploadLinkStore::generateToken();
        $scopes = $request->getAttribute('api_key_scopes');
        $keyId = $request->getAttribute('api_key_id');

        (new UploadLinkStore())->add($token, [
            'user' => $user->username,
            'route' => $route,
            'scopes' => is_array($scopes) ? array_values($scopes) : [],
            'key_id' => is_string($keyId) && $keyId !== '' ? $keyId : null,
            'created' => $now,
            'expires' => $now + $ttl,
            'max_files' => $maxFiles,
            'files' => [],
            'pending' => 0,
        ]);

        $siteUrl = rtrim($this->trustedAdminBaseUrl() ?? (string) $this->grav['uri']->rootUrl(true), '/');

        return ApiResponse::create([
            'url' => $siteUrl . $this->getApiBaseUrl() . '/upload-links/' . $token,
            'route' => '/' . $route,
            'expires_at' => gmdate('c', $now + $ttl),
            'max_files' => $maxFiles,
            'accepts' => self::EXTENSIONS,
            'max_file_size' => $this->maxFileSize(),
        ], 201);
    }

    /**
     * GET /upload-links/{token} - The upload page (HTML).
     */
    public function page(ServerRequestInterface $request): ResponseInterface
    {
        $token = (string) $this->getRouteParam($request, 'token');
        $record = (new UploadLinkStore())->get($token);
        $user = $record !== null ? $this->linkUser($record) : null;

        if ($record === null || $user === null) {
            return $this->html(404, $this->render([
                'state' => 'gone',
                'title' => 'This upload link has expired',
                'page_title' => '',
            ]));
        }

        $page = $this->resolvePageByRoute((string) $record['route']);

        return $this->html(200, $this->render([
            'state' => UploadLinkStore::remaining($record) > 0 ? 'open' : 'full',
            'title' => 'Add files',
            'page_title' => $page ? (string) $page->title() : '/' . $record['route'],
            'site_title' => (string) $this->config->get('site.title', ''),
            'expires' => (int) $record['expires'],
            'remaining' => UploadLinkStore::remaining($record),
            'uploaded' => array_values((array) ($record['files'] ?? [])),
            'accept' => implode(',', array_map(static fn(string $e) => '.' . $e, self::EXTENSIONS)),
            'max_file_size' => $this->maxFileSize(),
        ]));
    }

    /**
     * POST /upload-links/{token} - Store the files posted by the upload page.
     */
    public function upload(ServerRequestInterface $request): ResponseInterface
    {
        $token = (string) $this->getRouteParam($request, 'token');
        $store = new UploadLinkStore();

        $files = $this->flatten($request->getUploadedFiles());
        if ($files === []) {
            throw new ValidationException('No files were uploaded.');
        }
        foreach ($files as $file) {
            $ext = strtolower(pathinfo((string) $file->getClientFilename(), PATHINFO_EXTENSION));
            if (!in_array($ext, self::EXTENSIONS, true)) {
                throw new ValidationException(sprintf(
                    "'%s' can't be added here. This link takes images, video, audio and PDF files.",
                    basename((string) $file->getClientFilename())
                ));
            }
        }

        $record = $store->reserve($token, count($files));
        if ($record === null) {
            $live = $store->get($token);
            throw new ApiException(
                410,
                'Gone',
                $live === null
                    ? 'This upload link has expired. Ask for a new one.'
                    : sprintf('This link takes %d more file(s).', UploadLinkStore::remaining($live)),
            );
        }

        $stored = [];
        try {
            $user = $this->linkUser($record);
            if ($user === null) {
                throw new ApiException(410, 'Gone', 'This upload link is no longer valid. Ask for a new one.');
            }

            $request = $this->actAs($request, $user, $record);
            $media = new MediaController($this->grav, $this->config);

            // One file at a time, so every file that reaches the page counts
            // against the link, even when a later one in the same post is
            // refused. The upload page itself posts one file per request.
            foreach ($files as $file) {
                $media->uploadPageMedia($request->withUploadedFiles(['file' => $file]));
                $stored[] = basename((string) $file->getClientFilename());
            }
        } finally {
            $store->finish($token, count($files), $stored);
        }

        return ApiResponse::create([
            'files' => $stored,
            'remaining' => UploadLinkStore::remaining((array) $store->get($token)),
        ], 201);
    }

    /**
     * The account a link acts for, or null when the link should no longer
     * work: the account is gone or disabled, was signed out everywhere after
     * the link was made, or the API key that made it was revoked or expired.
     *
     * @param array<string, mixed> $record
     */
    private function linkUser(array $record): ?UserInterface
    {
        $user = $this->grav['accounts']->load((string) ($record['user'] ?? ''));
        if (!$user->exists() || $user->get('state', 'enabled') !== 'enabled') {
            return null;
        }
        if ((int) $user->get('api_tokens_valid_after', 0) > (int) ($record['created'] ?? 0)) {
            return null;
        }

        $keyId = $record['key_id'] ?? null;
        if (is_string($keyId) && $keyId !== '') {
            $key = (new ApiKeyManager())->loadKeys()[$keyId] ?? null;
            if (!is_array($key)
                || ($key['active'] ?? true) === false
                || (isset($key['expires']) && $key['expires'] < time())
                || ($key['username'] ?? null) !== $user->username) {
                return null;
            }
        }

        return $user;
    }

    /**
     * The request as the link's account would send it to
     * POST /pages/{route}/media: same user, same key scopes, the link's page.
     * Mirrors what AuthMiddleware and ApiRouter do for an authenticated call.
     *
     * @param array<string, mixed> $record
     */
    private function actAs(ServerRequestInterface $request, UserInterface $user, array $record): ServerRequestInterface
    {
        $scopes = array_values((array) ($record['scopes'] ?? []));

        $request = $request
            ->withAttribute('api_user', $user)
            ->withAttribute('api_auth_method', 'upload_link')
            ->withAttribute('api_key_scopes', $scopes)
            ->withAttribute('route_params', ['route' => (string) $record['route']]);

        // As AuthMiddleware::setActiveUser(): a scoped key stays a guest to core.
        if ($scopes === []) {
            $user->set('authenticated', true);
            $user->set('authorized', true);
            unset($this->grav['user']);
            $this->grav['user'] = $user;
        }

        if (!isset($this->grav['admin'])) {
            (new AdminProxy($this->grav, $user))->register();
        }
        AuditContext::capture($request, $user);

        return $request;
    }

    /**
     * @param array<mixed> $files
     * @return UploadedFileInterface[]
     */
    private function flatten(array $files): array
    {
        $result = [];
        foreach ($files as $file) {
            if ($file instanceof UploadedFileInterface) {
                $result[] = $file;
            } elseif (is_array($file)) {
                $result = [...$result, ...$this->flatten($file)];
            }
        }
        return $result;
    }

    /** The largest file PHP will take, in bytes (the API's own cap is 64 MB). */
    private function maxFileSize(): int
    {
        $limits = [64 * 1_048_576];
        foreach (['upload_max_filesize', 'post_max_size'] as $ini) {
            $bytes = self::iniBytes((string) ini_get($ini));
            if ($bytes > 0) {
                $limits[] = $bytes;
            }
        }
        return min($limits);
    }

    private static function iniBytes(string $value): int
    {
        $value = trim($value);
        if ($value === '') {
            return 0;
        }
        $number = (int) $value;
        return match (strtolower(substr($value, -1))) {
            'g' => $number * 1_073_741_824,
            'm' => $number * 1_048_576,
            'k' => $number * 1024,
            default => $number,
        };
    }

    /**
     * @param array<string, mixed> $vars
     */
    private function render(array $vars): string
    {
        $template = (string) file_get_contents(__DIR__ . '/../Uploads/upload-link.html');
        $config = json_encode($vars, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_SLASHES);

        return strtr($template, [
            '{{title}}' => htmlspecialchars((string) $vars['title'], ENT_QUOTES),
            '{{config}}' => (string) $config,
            '{{nonce}}' => $this->nonce(),
        ]);
    }

    private ?string $nonce = null;

    private function nonce(): string
    {
        return $this->nonce ??= base64_encode(random_bytes(16));
    }

    private function html(int $status, string $body): ResponseInterface
    {
        $nonce = $this->nonce();

        return new Response($status, [
            'Content-Type' => 'text/html; charset=utf-8',
            'Cache-Control' => 'no-store',
            // The token is in the URL: never send it on to another site.
            'Referrer-Policy' => 'no-referrer',
            'X-Robots-Tag' => 'noindex, nofollow',
            'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "default-src 'none'; style-src 'nonce-{$nonce}'; script-src 'nonce-{$nonce}'; "
                . "connect-src 'self'; img-src 'self' blob: data:; form-action 'self'; base-uri 'none'; frame-ancestors 'none'",
        ], $body);
    }
}
