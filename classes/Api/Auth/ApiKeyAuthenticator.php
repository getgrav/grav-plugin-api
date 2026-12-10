<?php

declare(strict_types=1);

namespace Grav\Plugin\Api\Auth;

use Grav\Common\Grav;
use Grav\Common\User\Interfaces\UserCollectionInterface;
use Grav\Common\User\Interfaces\UserInterface;
use Psr\Http\Message\ServerRequestInterface;

class ApiKeyAuthenticator implements AuthenticatorInterface
{
    /**
     * Scopes of the key that last authenticated successfully, or null if none
     * has. The AuthMiddleware reads this immediately after authenticate() to
     * stamp the request with `api_key_scopes` so requirePermission() can cap a
     * scoped key to exactly its declared permissions (GHSA-x7hm). A fresh
     * authenticator instance is built per request, so this is request-local.
     *
     * @var array<int, mixed>|null
     */
    private ?array $authenticatedScopes = null;

    /** Id of the key that last authenticated successfully, request-local like the scopes. */
    private ?string $authenticatedKeyId = null;

    public function __construct(
        protected readonly Grav $grav,
    ) {}

    /**
     * Scopes recorded for the most recent successful authenticate() call.
     * An empty array means an unscoped key (full account access).
     *
     * @return array<int, mixed>
     */
    public function getAuthenticatedScopes(): array
    {
        return $this->authenticatedScopes ?? [];
    }

    /**
     * Id of the key recorded by the most recent successful authenticate()
     * call. Anything the key hands out that outlives the request (an upload
     * link) keeps it, so revoking the key revokes that too.
     */
    public function getAuthenticatedKeyId(): ?string
    {
        return $this->authenticatedKeyId;
    }

    public function authenticate(ServerRequestInterface $request): ?UserInterface
    {
        $apiKey = $this->extractApiKey($request);
        if (!$apiKey || !str_starts_with($apiKey, 'grav_')) {
            return null;
        }

        $manager = new ApiKeyManager();
        $match = $manager->findKey($apiKey);

        if (!$match) {
            return null;
        }

        $keyData = $match['data'];
        $keyId = $match['key_id'];
        $username = $match['username'];

        // Check if key is active
        if (($keyData['active'] ?? true) === false) {
            return null;
        }

        // Check expiry
        if (isset($keyData['expires']) && $keyData['expires'] < time()) {
            return null;
        }

        // Load the associated user
        /** @var UserCollectionInterface $accounts */
        $accounts = $this->grav['accounts'];
        $user = $accounts->load($username);

        if (!$user->exists()) {
            return null;
        }

        // A disabled account must not authenticate through its keys either. The
        // login endpoints and JwtAuthenticator::userTokenStillValid() refuse it,
        // but the 1.0.4 kill switch (api_tokens_valid_after) only reaches JWTs,
        // so a grav_ key outlived the account it belonged to. Checked here, after
        // the account load and past the verified-key cache, so the state is read
        // on every request; `!== 'enabled'` mirrors core's UserTrait::authorize().
        // (#37)
        if ($user->get('state', 'enabled') !== 'enabled') {
            return null;
        }

        // A key created before this account was belongs to an earlier account
        // with the same username.
        $created = (int) $user->get('created', 0);
        if ($created > 0 && (int) ($keyData['created'] ?? 0) < $created) {
            return null;
        }

        // Auto-rehash legacy SHA-256 keys to bcrypt
        if (!str_starts_with($keyData['hash'], '$2')) {
            $manager->rehashKey($keyId, $apiKey);
        }

        // Update last_used timestamp
        $manager->touchKey($keyId);

        // Record the key's scopes so the middleware can cap this request to
        // them (GHSA-x7hm). An empty/absent list means full account access.
        $this->authenticatedScopes = isset($keyData['scopes']) && is_array($keyData['scopes'])
            ? $keyData['scopes']
            : [];
        $this->authenticatedKeyId = $keyId;

        return $user;
    }

    protected function extractApiKey(ServerRequestInterface $request): ?string
    {
        // Check X-API-Key header first
        $key = $request->getHeaderLine('X-API-Key');
        if ($key) {
            return $key;
        }

        // Fall back to query parameter
        $query = $request->getQueryParams();
        return $query['api_key'] ?? null;
    }
}
