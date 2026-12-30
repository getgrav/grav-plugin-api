<?php

declare(strict_types=1);

namespace Grav\Plugin\Api\Controllers;

use Grav\Common\Config\Config;
use Grav\Common\Data\Blueprint;
use Grav\Common\Data\Validation;
use Grav\Common\Grav;
use Grav\Common\Page\Interfaces\PageInterface;
use Grav\Common\User\DataUser\User as DataUser;
use Grav\Common\User\Interfaces\UserInterface;
use Grav\Common\Utils;
use Grav\Plugin\Api\Auth\JwtAuthenticator;
use Grav\Plugin\Api\Demo\DemoManager;
use Grav\Plugin\Api\Demo\DemoPolicy;
use Grav\Plugin\Api\Exceptions\ApiException;
use Grav\Plugin\Api\Exceptions\DemoModeException;
use Grav\Plugin\Api\Middleware\DemoModeMiddleware;
use Grav\Plugin\Api\Exceptions\ForbiddenException;
use Grav\Plugin\Api\Exceptions\UnauthorizedException;
use Grav\Plugin\Api\Exceptions\ValidationException;
use Grav\Plugin\Api\PageAcl;
use Grav\Plugin\Api\PermissionResolver;
use Grav\Plugin\Api\Response\ApiResponse;
use Grav\Plugin\Api\Serializers\UserSerializer;
use Grav\Plugin\Login\TwoFactorAuth\TwoFactorAuth;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use RocketTheme\Toolbox\Event\Event;

abstract class AbstractApiController
{
    /**
     * Purpose tag + TTL for the short-lived 2FA challenge token. Defined here
     * (rather than on AuthController) so every login transport that has to
     * mint or honor a 2FA challenge — password login, and the SSO/OAuth login
     * bridge — shares one set of values.
     */
    protected const CHALLENGE_2FA = '2fa_challenge';
    protected const CHALLENGE_TTL = 300;

    public function __construct(
        protected readonly Grav $grav,
        protected readonly Config $config,
    ) {}

    /**
     * Get the authenticated user from the request.
     */
    protected function getUser(ServerRequestInterface $request): UserInterface
    {
        $user = $request->getAttribute('api_user');
        if (!$user) {
            throw new UnauthorizedException();
        }
        return $user;
    }

    /**
     * Verify the user has the required permission.
     */
    protected function requirePermission(ServerRequestInterface $request, string $permission): void
    {
        $user = $this->getUser($request);

        // API-key scope cap (GHSA-x7hm). A key created with a NON-EMPTY `scopes`
        // list is restricted to exactly those permissions, regardless of the
        // owning account's ACL — so a scoped key minted on a super-admin account
        // is still capped. This is enforced BEFORE the super-admin short-circuit
        // below so super keys can't bypass it. An empty/absent scope set (the
        // default, and all JWT/session credentials) means full access.
        $scopes = $request->getAttribute('api_key_scopes');
        if (is_array($scopes) && $scopes !== [] && !$this->scopesPermit($scopes, $permission)) {
            throw new ForbiddenException("API key is not authorized for: {$permission}");
        }

        // Demo write-lock. Keyed on the exact permission being exercised — so
        // page-media (api.media.write) and page-content (api.pages.write) are
        // distinguished correctly even though they share the /pages route prefix.
        // Enforced BEFORE the super-admin short-circuit because a demo account is
        // typically also super. Reads are never blocked (browsing stays open).
        if ($this->isDemoUser($request) && $this->demoWriteBlocked($permission, $request)) {
            throw new DemoModeException();
        }

        // Super admin can do anything
        if ($this->isSuperAdmin($user)) {
            return;
        }

        // Check API access first
        if (!$this->hasPermission($user, 'api.access')) {
            throw new ForbiddenException('API access is not enabled for this user.');
        }

        // Check specific permission
        if (!$this->hasPermission($user, $permission)) {
            throw new ForbiddenException("Missing required permission: {$permission}");
        }
    }

    /**
     * Require super-admin for a privileged write, with the API-key scope cap applied.
     *
     * Prefer this over a bare `isSuperAdmin()` check on super-only endpoints. A
     * bare check reads the authenticated user's super flag directly, so a scoped
     * key minted on a super-admin account passes it and reaches the sink without
     * the `api_key_scopes` cap ever running (GHSA-jqgq-v53x-x99g). Routing through
     * requirePermission() enforces the cap first: an unscoped credential (session,
     * JWT, or unscoped key) on a super account still passes, but a scoped key must
     * carry `admin.super` (or `*`) in its scopes or it is rejected here.
     */
    protected function requireSuper(ServerRequestInterface $request): void
    {
        $this->requirePermission($request, 'admin.super');
    }

    /**
     * Non-throwing form of the API-key scope cap: whether the request's key is
     * permitted to exercise $permission. An unscoped credential (session, JWT, or
     * unscoped key) always returns true; a scoped key must carry the permission
     * (or a parent scope, or `*`) in its scopes.
     *
     * Use this for SOFT gates that strip or branch rather than reject — e.g. a
     * "may this caller grant super?" decision that must fall back to stripping the
     * super flag for a legitimate non-super, instead of throwing. A bare
     * isSuperAdmin() on such a gate skips the cap (GHSA-jqgq-v53x-x99g class).
     */
    protected function scopeAllows(ServerRequestInterface $request, string $permission): bool
    {
        $scopes = $request->getAttribute('api_key_scopes');

        return !is_array($scopes) || $scopes === [] || $this->scopesPermit($scopes, $permission);
    }

    /**
     * Whether the caller is a super-admin AND the API-key scope cap permits super
     * authority. Equivalent to isSuperAdmin() but honoring the scope cap, so a
     * scoped key minted on a super account returns false unless it carries
     * `admin.super` (or `*`). Use where the code needs super-ness as a boolean to
     * assemble a response rather than to hard-gate (which is requireSuper()).
     */
    protected function isSuperWithinScope(ServerRequestInterface $request): bool
    {
        return $this->isSuperAdmin($this->getUser($request))
            && $this->scopeAllows($request, 'admin.super');
    }

    /**
     * A non-super caller may only grant permissions it holds itself.
     *
     * Holding api.users.write lets an account manage other accounts and their
     * `access` maps. Without this check the only limit was "not super", so a
     * user manager could hand anyone (themselves included) api.gpm.write or
     * api.config.write, which are super in all but name. Now every permission
     * the new map grants has to resolve true for the caller, through their own
     * map or their groups, and pass the API-key scope cap.
     *
     * Entries the target already has with the same value are skipped: Admin2
     * sends the whole access map back on every save, so a manager can still
     * edit an account that holds more than they do, and can take permissions
     * away. Denials (false, 'no', null) never need checking. Super callers
     * (within scope) skip the check entirely.
     *
     * @param array<mixed> $access  the access map being written
     * @param mixed        $current the target's access map before the write
     */
    protected function assertCanGrantAccess(ServerRequestInterface $request, array $access, mixed $current = null): void
    {
        if ($this->isSuperWithinScope($request)) {
            return;
        }

        $caller = $this->getUser($request);
        $existing = is_array($current) ? Utils::arrayFlattenDotNotation($current) : [];

        foreach (Utils::arrayFlattenDotNotation($access) as $permission => $value) {
            $permission = (string) $permission;
            if (!$this->accessValueGrants($value)) {
                continue;
            }
            if ($this->alreadyGranted($existing, $permission, $value)) {
                continue;
            }
            if (!$this->callerHoldsPermission($request, $caller, $permission)) {
                throw new ForbiddenException(
                    "You cannot grant '{$permission}': your own account does not hold that permission."
                );
            }
        }
    }

    /**
     * Whether the caller may grant $permission to an account: a super caller
     * (within scope) may grant anything, anyone else only what they hold.
     * The permissions blueprint uses this to mark which toggles Admin2 enables.
     */
    protected function canGrantPermission(ServerRequestInterface $request, string $permission): bool
    {
        return $this->isSuperWithinScope($request)
            || $this->callerHoldsPermission($request, $this->getUser($request), $permission);
    }

    private function callerHoldsPermission(ServerRequestInterface $request, UserInterface $caller, string $permission): bool
    {
        return $this->hasPermission($caller, $permission) && $this->scopeAllows($request, $permission);
    }

    /**
     * Whether an access-map value grants something. Anything that isn't an
     * explicit denial counts, including Grav's compact action strings
     * ('crud', '-c+r'), since those grant child actions.
     */
    private function accessValueGrants(mixed $value): bool
    {
        if ($value === null || $value === '' || is_array($value)) {
            return false;
        }

        // Same denial values as Utils::isNegative().
        return !in_array($value, [false, 0, '0', 'no', 'off', 'false'], true);
    }

    /**
     * Whether the account's own access map already grants $permission with
     * $value. Walks up to parent keys, because Admin2 expands a blanket grant
     * (`api.pages: true`) into its children when one of them is edited.
     *
     * @param array<string, mixed> $existing flattened access map
     */
    private function alreadyGranted(array $existing, string $permission, mixed $value): bool
    {
        if (array_key_exists($permission, $existing)) {
            return $existing[$permission] === $value
                || (Utils::isPositive($existing[$permission]) && Utils::isPositive($value));
        }

        // A parent's blanket grant covers plain boolean children only, not a
        // compact action string, which may grant more than the parent did.
        if (!Utils::isPositive($value)) {
            return false;
        }
        $key = $permission;
        while (($pos = strrpos($key, '.')) !== false) {
            $key = substr($key, 0, $pos);
            if (array_key_exists($key, $existing)) {
                return Utils::isPositive($existing[$key]);
            }
        }

        return false;
    }

    /**
     * Whether a non-empty API-key scope list grants the requested permission.
     *
     * A scope grants its own permission and everything beneath it — scope
     * `api.pages` covers `api.pages.read` — mirroring the parent-key inheritance
     * hasPermission() applies to the account ACL. `*` is an explicit grant-all
     * scope. Callers only invoke this when the scope list is non-empty (an empty
     * list means an unscoped key with full access). See GHSA-x7hm.
     *
     * @param array<int, mixed> $scopes
     */
    private function scopesPermit(array $scopes, string $permission): bool
    {
        foreach ($scopes as $scope) {
            if (!is_string($scope) || $scope === '') {
                continue;
            }
            if ($scope === '*' || $scope === $permission || str_starts_with($permission, $scope . '.')) {
                return true;
            }
        }

        return false;
    }

    /**
     * Check if user is an API super user.
     *
     * API authority is strictly scoped to access.api.super — admin.super
     * (admin-classic's legacy global super) is intentionally NOT honored
     * here. Grav 2.0 separates admin-classic and API/Admin-Next authority
     * so operators can grant one without implicitly granting the other.
     *
     * Resolved through the PermissionResolver so a grant from one of the user's
     * groups counts, exactly like every other api.* permission (admin2#57). A
     * direct `$user->get('access.api.super')` read only ever saw the account's
     * own access map, so a group-based super admin — the normal setup for
     * directory-backed logins such as login-ldap, whose access model is entirely
     * group-driven — was silently demoted to their granular permissions.
     *
     * `resolveExact()` rather than `resolve()`: super must be granted
     * deliberately and must not be inherited from a blanket parent `api` key.
     */
    protected function isSuperAdmin(UserInterface $user): bool
    {
        return $this->getPermissionResolver()->resolveExact($user, 'api.super') === true;
    }

    /**
     * Placeholder substituted for path/secret-revealing values that are hidden
     * from demo accounts (server paths in phpinfo, cron command lines, etc.).
     */
    protected const DEMO_REDACTED = '(hidden in demo mode)';

    /**
     * Whether the request's authenticated user is a demo account
     * (access.api.demo). Demo accounts browse everything but are write-blocked
     * by DemoModeMiddleware and have operational/secret data redacted on read.
     */
    protected function isDemoUser(ServerRequestInterface $request): bool
    {
        $user = $request->getAttribute('api_user');
        return $user instanceof UserInterface && (bool) $user->get('access.api.demo');
    }

    /**
     * Block an endpoint outright for demo accounts. Used for reads that can't be
     * safely redacted field-by-field — raw logs, and backup archives that
     * contain password hashes and config secrets.
     */
    protected function denyIfDemo(ServerRequestInterface $request, string $detail = 'This information is hidden in demo mode.'): void
    {
        if ($this->isDemoUser($request)) {
            throw new DemoModeException($detail);
        }
    }

    /**
     * Whether demo mode blocks the given permission. Reads (`*.read`, and any
     * request that is not a POST, PUT, PATCH or DELETE) are always allowed so a
     * demo account can browse everything.
     *
     * A write the router already matched against the demo grants carries the
     * grant it was let through on (see DemoModeMiddleware), and that decision
     * stands for the permission family it was made for: a PATCH on a page let
     * through on `api.pages.update` satisfies this controller's coarser
     * `api.pages.write`. A route the owner opened with `allow_routes` passes a
     * plugin's own permission checks but none of the API's. Anything else
     * needs the permission itself granted.
     */
    protected function demoWriteBlocked(string $permission, ?ServerRequestInterface $request = null): bool
    {
        if (str_ends_with($permission, '.read')) {
            return false;
        }
        // A GET is never a write, whatever permission it asks for: GET /me asks
        // for api.access, and a demo account must still be able to sign in.
        if ($request !== null && !DemoPolicy::isMutating($request->getMethod())) {
            return false;
        }

        $grant = $request?->getAttribute(DemoModeMiddleware::ATTRIBUTE);
        if ($grant === 'allow_routes' && !DemoPolicy::isCorePermission($permission)) {
            return false;
        }
        if (is_string($grant) && self::permissionFamily($grant) === self::permissionFamily($permission)) {
            return false;
        }

        $writable = DemoPolicy::expand((array) $this->config->get('plugins.api.demo.writable', []));

        return !in_array($permission, $writable, true);
    }

    /**
     * Refuse a demo account's write unless $grant is granted. For the writes
     * whose grant is only known once the body is read (a page batch).
     */
    protected function requireDemoGrant(ServerRequestInterface $request, string $grant): void
    {
        if (!$this->isDemoUser($request)) {
            return;
        }
        $writable = DemoPolicy::expand((array) $this->config->get('plugins.api.demo.writable', []));
        if ($grant === DemoPolicy::DENY || !in_array($grant, $writable, true)) {
            throw new DemoModeException();
        }
    }

    /** `api.pages.update` → `api.pages`. */
    private static function permissionFamily(string $permission): string
    {
        $dot = strrpos($permission, '.');

        return $dot === false ? $permission : substr($permission, 0, $dot);
    }

    /**
     * Check user permission with parent-key inheritance.
     *
     * Granting "api.pages" implicitly covers "api.pages.read" via walk-up
     * resolution, matching how Grav's core ACL resolves permissions.
     */
    protected function hasPermission(UserInterface $user, string $permission): bool
    {
        // Super is an explicit tier, never an inherited child permission.
        // A blanket `admin: true` or `api: true` grant must not satisfy it.
        if ($permission === 'admin.super' || $permission === 'api.super') {
            return (bool) $this->getPermissionResolver()->resolveExact($user, $permission);
        }

        return (bool) $this->getPermissionResolver()->resolve($user, $permission);
    }

    /**
     * Check whether a user satisfies an `authorize` requirement attached to a
     * sidebar / menubar / widget item. Mirrors admin-classic's pattern:
     *
     *   - `null` (no requirement) → always allowed.
     *   - string → user must have that permission.
     *   - array  → user must have at least ONE of the listed permissions.
     *
     * Super-admins pass regardless of the requirement, but the API-key scope cap
     * applies to BOTH exits: the super short-circuit and the ACL lookup are
     * independent routes to a "yes", so each has to clear the cap or a scoped key
     * inherits the whole account ACL through the back door (GHSA-p57v-xhv3-mf2w).
     * The request is required for that reason — deriving authority from the
     * account alone is what skipped the cap.
     */
    protected function userPassesAuthorize(UserInterface $user, mixed $authorize, ServerRequestInterface $request): bool
    {
        if ($authorize === null) {
            return true;
        }
        if ($this->isSuperWithinScope($request)) {
            return true;
        }
        if (is_string($authorize)) {
            return $this->hasPermission($user, $authorize) && $this->scopeAllows($request, $authorize);
        }
        if (is_array($authorize)) {
            foreach ($authorize as $perm) {
                if (is_string($perm) && $this->hasPermission($user, $perm) && $this->scopeAllows($request, $perm)) {
                    return true;
                }
            }
            return false;
        }
        // Unknown shape — fail closed.
        return false;
    }

    /**
     * Whether the caller holds $permission AND the API-key scope cap permits it.
     *
     * The non-throwing twin of requirePermission(), for gates that live outside a
     * controller and so cannot see the request themselves. A plain service can be
     * handed the result instead of re-deriving authority from the account ACL,
     * which skips the cap entirely (GHSA-435x-66r2-jwv2).
     */
    protected function hasPermissionWithinScope(ServerRequestInterface $request, string $permission): bool
    {
        return $this->hasPermission($this->getUser($request), $permission)
            && $this->scopeAllows($request, $permission);
    }

    /**
     * Whether the caller may manage a page's own rules (`header.permissions`).
     *
     * The API form of the `security@: {or: [admin.super, admin.configuration.pages]}`
     * gate on the Page Permissions section of the page Security tab. Both the
     * blueprint served to the editor and every page write check this, so what
     * the editor shows and what a save may change always agree.
     */
    protected function canManagePagePermissions(ServerRequestInterface $request): bool
    {
        return $this->getUser($request) !== null
            && ($this->isSuperWithinScope($request)
                || $this->hasPermissionWithinScope($request, 'api.config'));
    }

    /**
     * Whether this request may act on a `users/<someone-else>` blueprint scope.
     *
     * Handed to BlueprintPathResolver, which cannot see the request and so cannot
     * apply the scope cap itself. Both routes to a "yes" run through the cap, so a
     * key scoped to `api.media.write` no longer inherits users-management authority
     * from its owning account (GHSA-435x-66r2-jwv2).
     */
    protected function mayWriteUsersScope(ServerRequestInterface $request): bool
    {
        return $this->isSuperWithinScope($request)
            || $this->hasPermissionWithinScope($request, 'api.users.write');
    }

    private ?PermissionResolver $permissionResolver = null;

    protected function getPermissionResolver(): PermissionResolver
    {
        return $this->permissionResolver ??= new PermissionResolver($this->grav['permissions']);
    }

    private ?PageAcl $pageAcl = null;

    protected function getPageAcl(): PageAcl
    {
        return $this->pageAcl ??= new PageAcl();
    }

    /**
     * Authorize an action against a single page, honoring the rules in its own
     * `header.permissions` frontmatter (getgrav/grav-plugin-admin2#150).
     *
     * The page's verdict, when it has one, replaces the account-wide
     * `api.pages.*` check in BOTH directions — that is the whole point of a
     * page-level rule:
     *
     *   - deny  → refused even for an account that holds `api.pages.write`
     *   - grant → allowed for an account that does not, so "this group may edit
     *             these pages and nothing else" works without handing out
     *             site-wide write access
     *
     * What a page-level grant can never do is widen a credential beyond its own
     * limits: the API-key scope cap, the demo write-lock and the `api.access`
     * gate still run, exactly as requirePermission() applies them. Super admins
     * are unaffected by page rules, matching every other gate in this plugin.
     *
     * @param object|null $page Page being acted on. Anything that isn't a real
     *                          PageInterface (a null parent, a test double)
     *                          carries no frontmatter and falls through to the
     *                          plain permission check.
     * @param string $action  crudl action: create, read, update, delete, publish, list
     * @param string $permission Account-wide permission this action normally needs.
     */
    protected function authorizePageAction(
        ServerRequestInterface $request,
        ?object $page,
        string $action,
        string $permission,
    ): void {
        $user = $this->getUser($request);

        // Super short-circuits inside requirePermission(), but only AFTER the
        // scope cap and demo lock — so route supers through it rather than
        // returning early here. Overriding a page's own deny is super
        // authority too, so a scoped key on a super account only gets that
        // when its scopes carry admin.super (isSuperWithinScope()).
        // @scope-cap-exempt: routes into requirePermission(), which caps, and the
        // page-deny override below is gated on isSuperWithinScope().
        if (!$page instanceof PageInterface || $this->isSuperAdmin($user)) {
            if ($page instanceof PageInterface && !$this->isSuperWithinScope($request)
                && $this->getPageAcl()->authorize($page, $user, $action) === false) {
                throw new ForbiddenException(
                    "Page permissions deny '{$action}' on this page."
                );
            }
            $this->requirePermission($request, $permission);
            return;
        }

        $verdict = $this->getPageAcl()->authorize($page, $user, $action);

        if ($verdict === false) {
            throw new ForbiddenException(
                "Page permissions deny '{$action}' on this page."
            );
        }

        if ($verdict !== true) {
            $this->requirePermission($request, $permission);
            return;
        }

        // Page-level grant. It stands in for the account's `api.pages.*`
        // permission and for nothing else.
        $scopes = $request->getAttribute('api_key_scopes');
        if (is_array($scopes) && $scopes !== [] && !$this->scopesPermit($scopes, $permission)) {
            throw new ForbiddenException("API key is not authorized for: {$permission}");
        }

        if ($this->isDemoUser($request) && $this->demoWriteBlocked($permission, $request)) {
            throw new DemoModeException();
        }

        if (!$this->hasPermission($user, 'api.access')) {
            throw new ForbiddenException('API access is not enabled for this user.');
        }
    }

    /**
     * Refuse an action that a page's own frontmatter explicitly denies, without
     * letting a page-level grant stand in for the account permission.
     *
     * Used by bulk endpoints and by page-media writes, where the caller has
     * already cleared the account-wide gate: those paths honor a page deny but
     * don't try to derive authority from a page grant.
     *
     * Several actions may be listed, in order of specificity — the first one the
     * page has an opinion about decides. `('publish', 'update')` reads as "a
     * publish rule if there is one, otherwise the update rule", which is how a
     * page that simply denies editing also stops a bulk publish.
     */
    protected function assertPageNotDenied(
        ServerRequestInterface $request,
        object $page,
        string ...$actions,
    ): void {
        $user = $this->getUser($request);
        if (!$page instanceof PageInterface || $this->isSuperWithinScope($request)) {
            return;
        }

        foreach ($actions as $action) {
            $verdict = $this->getPageAcl()->authorize($page, $user, $action);
            if ($verdict === null) {
                continue;
            }
            if ($verdict === false) {
                throw new ForbiddenException("Page permissions deny '{$action}' on this page.");
            }

            return;
        }
    }

    /**
     * The caller's effective per-page capabilities, for clients that need to
     * show or hide edit/delete affordances. Keys are PageAcl::ACTIONS, plus
     * `media` (whether the caller may change the page's media, see
     * canChangePageMedia()) unless $withMedia is false.
     *
     * @return array<string, bool>
     */
    protected function pageCapabilities(ServerRequestInterface $request, PageInterface $page, bool $withMedia = true): array
    {
        $policy = $this->pageCapabilityPolicy($request);
        if ($policy['fixed'] !== null) {
            $capabilities = $policy['fixed'];
        } else {
            $capabilities = self::applyPageCapabilityMask(
                $this->getPageAcl()->capabilities($page, $this->getUser($request), $policy['base']),
                $policy['deny'],
            );
        }

        if ($withMedia) {
            $capabilities['media'] = $this->canChangePageMedia($request, $page);
        }

        return $capabilities;
    }

    /**
     * Everything about the caller that goes into a page's capabilities except
     * the page's own rules, worked out once so a listing can apply it to every
     * row without asking the permission resolver again per page.
     *
     *   - fixed: the capabilities of every page, when page rules can't change
     *     them (super admins, accounts without `api.access`); null otherwise
     *   - base:  the account-wide fallback PageAcl uses where a page has no rule
     *   - deny:  actions the credential can never perform, whatever a page
     *            grants (API-key scope cap, demo grants)
     *
     * @return array{fixed: array<string, bool>|null, base: array<string, bool>, deny: list<string>}
     */
    protected function pageCapabilityPolicy(ServerRequestInterface $request): array
    {
        $user = $this->getUser($request);

        if ($this->isSuperWithinScope($request)) {
            return [
                'fixed' => $this->demoCapPageActions($request, array_fill_keys(PageAcl::ACTIONS, true)),
                'base' => [],
                'deny' => [],
            ];
        }

        if (!$this->hasPermission($user, 'api.access')) {
            return ['fixed' => array_fill_keys(PageAcl::ACTIONS, false), 'base' => [], 'deny' => []];
        }

        $read = $this->hasPermissionWithinScope($request, 'api.pages.read');
        $write = $this->hasPermissionWithinScope($request, 'api.pages.write');

        $base = [
            'create' => $write,
            'read' => $read,
            'update' => $write,
            'delete' => $write,
            'publish' => $write,
            'list' => $read,
        ];

        $deny = [];

        // A page grant never escapes the credential's own limits (see
        // authorizePageAction()), so cap writes the same way here — otherwise
        // the UI offers a Save button the server would reject.
        if (!$this->scopeAllows($request, 'api.pages.write')) {
            array_push($deny, 'create', 'update', 'delete', 'publish');
        }
        if (!$this->scopeAllows($request, 'api.pages.read')) {
            array_push($deny, 'read', 'list');
        }

        $demo = $this->demoCapPageActions($request, array_fill_keys(PageAcl::ACTIONS, true));
        foreach ($demo as $action => $allowed) {
            if (!$allowed) {
                $deny[] = $action;
            }
        }

        return ['fixed' => null, 'base' => $base, 'deny' => array_values(array_unique($deny))];
    }

    /**
     * @param array<string, bool> $capabilities
     * @param list<string> $deny
     * @return array<string, bool>
     */
    protected static function applyPageCapabilityMask(array $capabilities, array $deny): array
    {
        foreach ($deny as $action) {
            $capabilities[$action] = false;
        }

        return $capabilities;
    }

    /**
     * Refuse a change to a page's own files (its media, or a file field that
     * saves into its folder) unless the caller may update that page.
     *
     * The account's `api.media.write` decides whether it may touch media at
     * all and is checked by the caller. This decides whether it may touch THIS
     * page (getgrav/grav-plugin-admin2#209). A page whose rules deny `update`
     * to the caller refuses it. A page with rules that grant the caller no
     * `update` (only `rl`, say) needs the account's `api.pages.write`, the
     * same verdict as its `permissions.update`. A page without any rules keeps
     * the account permission alone, so a group that may change media but not
     * page content keeps working there. Super admins pass, as everywhere.
     */
    protected function assertPageUpdatable(ServerRequestInterface $request, PageInterface $page): void
    {
        $refusal = $this->pageUpdateRefusal($request, $page);
        if ($refusal !== null) {
            throw new ForbiddenException($refusal);
        }
    }

    /**
     * Refuse a change to the page's media (upload, delete, metadata, or a file
     * field that saves into its folder) unless the caller may manage it.
     *
     * The page's rules can grant media on its own (`media: true`, letter `m`,
     * getgrav/grav-plugin-api#77); a block that says nothing about media falls
     * back to its own `update` rule, so every existing permission block keeps
     * its current meaning. The account still needs `api.media.write`, which the
     * caller checks.
     */
    protected function assertPageMediaChangeable(ServerRequestInterface $request, PageInterface $page): void
    {
        $refusal = $this->pageUpdateRefusal($request, $page, 'media');
        if ($refusal !== null) {
            throw new ForbiddenException($refusal);
        }
    }

    /**
     * Whether $filename is one of the files that make up a page rather than
     * its media: its Markdown, `frontmatter.yaml` or `media.json`, the names
     * Grav's own Media leaves out of a page's media. Writing or deleting one
     * changes the page (its frontmatter, its `permissions` block), so it never
     * counts as a media change.
     */
    protected static function isPageContentFile(string $filename): bool
    {
        $name = strtolower(basename($filename));

        return str_ends_with($name, '.md') || in_array($name, ['frontmatter.yaml', 'media.json'], true);
    }

    /**
     * Why the caller may not change this page's own files, or null when they
     * may. The one rule behind assertPageUpdatable(),
     * assertPageMediaChangeable() and canChangePageMedia(), so the
     * `permissions.media` flag can't drift from what a media write does.
     *
     * @param string $action `update` for the page's content, `media` for its
     *                       files (which a rule may grant separately).
     */
    private function pageUpdateRefusal(ServerRequestInterface $request, PageInterface $page, string $action = 'update'): ?string
    {
        $user = $this->getUser($request);
        if ($this->isSuperWithinScope($request)) {
            return null;
        }

        $acl = $this->getPageAcl();
        $verdict = $action === 'media'
            ? $acl->authorizeMedia($page, $user)
            : $acl->authorize($page, $user, 'update');
        if ($verdict === false) {
            // Name the rule that did the denying: an explicit `media: false`
            // when the block has one, otherwise the `update` rule that media
            // falls back to.
            $denied = $action === 'media' && $acl->authorize($page, $user, 'media') === false
                ? 'media'
                : 'update';

            return "Page permissions deny '{$denied}' on this page.";
        }
        // The same answer requirePermission($request, 'api.pages.write') gives:
        // the key's scopes first, then super or the account permission. Read
        // off the account alone, a key scoped to api.media.write borrowed the
        // account's api.pages.write here.
        // @scope-cap-exempt: the cap is the scopeAllows() conjunct on this same
        // expression, so the super branch cannot be reached uncapped.
        $mayWritePages = $this->scopeAllows($request, 'api.pages.write')
            && ($this->isSuperAdmin($user) || $this->hasPermission($user, 'api.pages.write'));
        if ($verdict === null && $acl->hasRules($page) && !$mayWritePages) {
            return "Changing this page's media requires permission to update the page.";
        }

        return null;
    }

    /**
     * Whether the caller may change this page's media: the `media` entry of a
     * page's `permissions`, or that block's `update` rule where it says nothing
     * about media (getgrav/grav-plugin-api#77). A super admin always may.
     * Anyone else needs `api.media.write` and that verdict, the same two checks
     * every media write makes (getgrav/grav-plugin-admin2#209).
     */
    protected function canChangePageMedia(ServerRequestInterface $request, PageInterface $page): bool
    {
        try {
            $this->requirePermission($request, 'api.media.write');
        } catch (ApiException) {
            return false;
        }

        return $this->pageUpdateRefusal($request, $page, 'media') === null;
    }

    /**
     * Cap a demo account's page actions at its demo grants, one action at a
     * time, so the editor offers Save but not Delete when only `update` is
     * granted. Applies to super users too: a demo account usually is one.
     *
     * @param array<string, bool> $capabilities
     * @return array<string, bool>
     */
    private function demoCapPageActions(ServerRequestInterface $request, array $capabilities): array
    {
        if (!$this->isDemoUser($request)) {
            return $capabilities;
        }

        $grants = DemoPolicy::expand((array) $this->config->get('plugins.api.demo.writable', []));
        $needs = [
            'create' => 'api.pages.create',
            'update' => 'api.pages.update',
            'publish' => 'api.pages.update',
            'delete' => 'api.pages.delete',
        ];
        foreach ($needs as $action => $grant) {
            if (!in_array($grant, $grants, true)) {
                $capabilities[$action] = false;
            }
        }

        return $capabilities;
    }

    /**
     * Get the parsed JSON request body.
     */
    protected function getRequestBody(ServerRequestInterface $request): array
    {
        $body = $request->getAttribute('json_body');
        if ($body === null) {
            $body = $request->getParsedBody();
        }
        return is_array($body) ? $body : [];
    }

    /**
     * List-aware recursive merge of an incoming patch into existing data.
     *
     * Unlike array_replace_recursive, this never merges into list-shaped
     * nodes: if either side at a given key is a sequential list, the
     * incoming value replaces the existing one wholesale. Prevents the
     * "'0','1','2' keys alongside named entries" YAML corruption that
     * array_replace_recursive produces when a YAML list on disk is sent
     * back as a name-keyed map (or vice versa).
     */
    protected function mergePatch(array $existing, array $incoming): array
    {
        foreach ($incoming as $key => $value) {
            if (
                is_array($value)
                && isset($existing[$key])
                && is_array($existing[$key])
                && !array_is_list($value)
                && !array_is_list($existing[$key])
                && !$this->isFileFieldValue($value)
                && !$this->isFileFieldValue($existing[$key])
            ) {
                $existing[$key] = $this->mergePatch($existing[$key], $value);
            } else {
                $existing[$key] = $value;
            }
        }
        return $existing;
    }

    /**
     * Whether a value is the stored form of a `type: file` field: a map of
     * file entries keyed by path, each carrying at least `name` and `path`.
     *
     * A file field always sends its complete set of files, so it has to replace
     * the stored set rather than merge into it. Merging kept every file the user
     * had removed with the field's remove button, because the removed entry was
     * simply absent from the incoming map and so survived the merge.
     */
    protected function isFileFieldValue(array $value): bool
    {
        if ($value === [] || array_is_list($value)) {
            return false;
        }
        foreach ($value as $entry) {
            if (!is_array($entry) || !isset($entry['name'], $entry['path'])
                || !is_string($entry['name']) || !is_string($entry['path'])) {
                return false;
            }
        }
        return true;
    }

    /**
     * Validate only the fields present in `$changes` against their blueprint
     * definitions, throwing the API's ValidationException (HTTP 422) with
     * per-field messages on failure.
     *
     * We validate the submitted delta — NOT the whole merged object — on
     * purpose. Grav's own stock config doesn't pass a whole-object
     * `$blueprint->validate()`: `system.errors.display` ships as a bool against
     * a `type: int` rule, and the core `list` validator rejects complete
     * security/backups/scheduler list items (required per-item sub-fields are
     * checked at the wrong nesting level). All of those landmines live in
     * fields the request never touches, so validating just the changed fields
     * sidesteps them while still rejecting an invalid value or a required field
     * submitted empty (getgrav/grav-plugin-admin2#30). Completeness — a required
     * field the user never filled — is enforced by the admin UI, which renders
     * the whole form.
     *
     * `$changes` is keyed exactly as the blueprint expects (e.g. `errors.display`
     * nested under `errors`, page fields under `header`); it is flattened to the
     * blueprint's leaf fields here.
     *
     * Some clients (notably admin-next's config form) post the WHOLE form rather
     * than just the edited fields. To keep the "validate only what changed"
     * guarantee in that case, pass the persisted `$existing` baseline: any leaf
     * whose submitted value equals the baseline is skipped. Without this, a
     * single pre-existing invalid value — common after a 1.x→2.0 migration —
     * would fail validation on every save and block edits to unrelated fields,
     * even though the user never touched it (getgrav/grav#4176). When `$existing`
     * is empty (other callers that already send a true delta) every submitted
     * leaf is validated, exactly as before.
     *
     * @param array $changes  Incoming values (possibly nested), as sent by the client.
     * @param array $existing Persisted baseline to diff against; [] validates all of $changes.
     */
    protected function validateChangedFields(array $changes, ?Blueprint $blueprint, array $existing = []): void
    {
        if ($blueprint === null || $changes === []) {
            return;
        }

        $schema = $blueprint->schema();
        $errors = [];

        // Baseline leaves, keyed the same way as the flattened changes, so a
        // field the client echoed back untouched can be recognised and skipped.
        $existingLeaves = $existing === [] ? [] : $blueprint->flattenData($existing);

        foreach ($blueprint->flattenData($changes) as $name => $value) {
            // Skip leaves that match what's already persisted: the client sent
            // them but the user did not change them, so re-validating stored
            // (possibly migration-era) data would be wrong.
            if (array_key_exists($name, $existingLeaves) && $this->isUnchanged($value, $existingLeaves[$name])) {
                continue;
            }

            $field = $schema->getProperty($name);
            if (is_array($field) && isset($field['type'])) {
                $value = $this->coerceForValidation($value, $field);

                foreach (Validation::validate($value, $field) as $messages) {
                    foreach ((array) $messages as $message) {
                        $errors[] = [
                            'field' => $name,
                            'message' => trim(strip_tags((string) $message)),
                        ];
                    }
                }
            } else {
                // Not a blueprint-defined field (extra/legacy key, such as the
                // `form` block in a page header): it has no rules to validate
                // against, but still gets the safety check below, the same as in
                // BlueprintSchema::validate().
                $field = ['name' => $name];
            }

            // XSS safety gate. The full blueprint validator (BlueprintSchema::validate())
            // runs checkSafety() per field, but this partial-field path validates the
            // submitted delta directly and must enforce the same trust boundary itself —
            // otherwise a non-superadmin editor could persist stored XSS (e.g. an
            // `onerror=` handler in page Markdown) that fires in an admin or visitor
            // session. checkSafety() honors security.xss_whitelist (admin.super) and
            // per-field `xss_check: false`, so behaviour matches the classic admin exactly.
            foreach (Validation::checkSafety($value, $field) as $messages) {
                foreach ((array) $messages as $message) {
                    $errors[] = [
                        'field' => $name,
                        'message' => trim(strip_tags((string) $message)),
                    ];
                }
            }
        }

        if ($errors !== []) {
            throw new ValidationException(
                'The submitted data did not pass blueprint validation.',
                $errors,
            );
        }
    }

    /**
     * Whether a submitted value is the stored one sent back. Loose, so that an
     * int/bool round-trip counts as unchanged, which matches Grav's own runtime
     * leniency, but a boolean only equals another way to write that boolean:
     * PHP's `==` finds any text or filled array equal to `true`.
     */
    private function isUnchanged(mixed $value, mixed $stored): bool
    {
        if (is_array($value) && is_array($stored)) {
            if (count($value) !== count($stored)) {
                return false;
            }
            foreach ($value as $key => $item) {
                if (!array_key_exists($key, $stored) || !$this->isUnchanged($item, $stored[$key])) {
                    return false;
                }
            }

            return true;
        }

        if ($value === true || $stored === true) {
            $on = [true, 1, '1'];

            return in_array($value, $on, true) && in_array($stored, $on, true);
        }

        return $value == $stored;
    }

    /**
     * Mirror Grav's runtime leniency between ints and booleans for int-typed
     * fields. `system.errors.display`, for example, is declared `type: int`
     * but Grav's error handler (Errors::resetHandlers) treats `true`/`false`
     * as `1`/`0`. Grav's `typeInt` validator is stricter (`is_numeric(true)`
     * is false), so without this a legitimate boolean value would be rejected.
     */
    private function coerceForValidation(mixed $value, array $field): mixed
    {
        $type = $field['validate']['type'] ?? $field['type'] ?? null;
        if (is_bool($value) && ($type === 'int' || $type === 'number')) {
            return (int) $value;
        }

        // A `checkboxes` field with `use: keys` stores every option as a
        // key => bool map (e.g. page `process: {markdown: true, twig: false}`).
        // Core's typeArray validates the *keys* against the currently available
        // options, so a key whose option has since been gated out of the
        // blueprint — `twig` once twig-in-content is disabled via
        // Security::pageProcessOptions — fails the options diff and blocks the
        // whole save, even though the user never touched it and `false` means
        // "not enabled" anyway (admin2#41). Drop the disabled keys so only the
        // genuinely-enabled options are validated. The stored value is left
        // intact; this affects validation only.
        if (($field['type'] ?? null) === 'checkboxes'
            && ($field['use'] ?? null) === 'keys'
            && is_array($value)
        ) {
            return array_filter($value);
        }

        return $value;
    }

    /**
     * Get route parameters captured by FastRoute.
     */
    protected function getRouteParam(ServerRequestInterface $request, string $name): ?string
    {
        $params = $request->getAttribute('route_params', []);
        return $params[$name] ?? null;
    }

    /**
     * Resolve a page from a route, with awareness of `system.home.hide_in_urls`.
     *
     * Tries the public route first (so canonical routes always win), then falls
     * back to the structural identifier via rawRoute(). When the home route is
     * hidden, a page at `user/pages/home/<child>` has the public route `/<child>`
     * (home stripped) but a rawRoute of `/home/<child>` — the identifier Admin2
     * uses to address the page. Without the fallback, `find('/home/<child>')`
     * returns null and callers 404 on a page that is editable in the admin
     * (getgrav/grav-plugin-api#10).
     */
    protected function resolvePageByRoute(string $route): ?PageInterface
    {
        $pages = $this->grav['pages'];

        // Enable pages if they were disabled (e.g. in admin context).
        if (method_exists($pages, 'enablePages')) {
            $pages->enablePages();
        }

        $needle = '/' . ltrim($route, '/');

        $page = $pages->find($needle);
        if ($page) {
            return $page;
        }

        // Fallback: match the structural route Admin2 uses (e.g. '/home/<child>').
        foreach ($pages->instances() as $candidate) {
            if ($candidate instanceof PageInterface && $candidate->rawRoute() === $needle) {
                return $candidate;
            }
        }

        return null;
    }

    /**
     * Get pagination parameters from query string.
     */
    protected function getPagination(ServerRequestInterface $request, ?int $defaultPerPage = null): array
    {
        $query = $request->getQueryParams();
        $defaultPerPage = $defaultPerPage ?? (int) $this->config->get('plugins.api.pagination.default_per_page', 20);
        $maxPerPage = $this->config->get('plugins.api.pagination.max_per_page', 1000);

        $page = max(1, (int) ($query['page'] ?? 1));
        $perPage = min($maxPerPage, max(1, (int) ($query['per_page'] ?? $defaultPerPage)));

        return [
            'page' => $page,
            'per_page' => $perPage,
            'offset' => ($page - 1) * $perPage,
            'limit' => $perPage,
        ];
    }

    /**
     * Get sort parameters from query string.
     */
    protected function getSorting(ServerRequestInterface $request, array $allowedFields = []): array
    {
        $query = $request->getQueryParams();
        $sort = $query['sort'] ?? null;
        $order = strtolower($query['order'] ?? 'asc');

        if ($sort && $allowedFields && !in_array($sort, $allowedFields, true)) {
            throw new ValidationException("Invalid sort field '{$sort}'. Allowed: " . implode(', ', $allowedFields));
        }

        if (!in_array($order, ['asc', 'desc'], true)) {
            $order = 'asc';
        }

        return [
            'sort' => $sort,
            'order' => $order,
        ];
    }

    /**
     * Get filter parameters from query string.
     */
    protected function getFilters(ServerRequestInterface $request, array $allowedFilters = []): array
    {
        $query = $request->getQueryParams();
        $filters = [];

        foreach ($allowedFilters as $filter) {
            // Support dot notation for nested params (e.g., taxonomy.category)
            if (str_contains($filter, '.')) {
                $parts = explode('.', $filter);
                $value = $query;
                foreach ($parts as $part) {
                    $value = $value[$part] ?? null;
                    if ($value === null) {
                        break;
                    }
                }
                if ($value !== null) {
                    $filters[$filter] = $value;
                }
            } elseif (isset($query[$filter])) {
                $filters[$filter] = $query[$filter];
            }
        }

        return $filters;
    }

    /**
     * Validate ETag for optimistic concurrency control.
     * Returns true if the client's ETag matches the current resource hash.
     */
    protected function validateEtag(ServerRequestInterface $request, string $currentHash): void
    {
        $ifMatch = $request->getHeaderLine('If-Match');
        if ($ifMatch && $this->normalizeEtag($ifMatch) !== $currentHash) {
            throw new \Grav\Plugin\Api\Exceptions\ConflictException(
                'The resource has been modified since you last retrieved it. Please fetch the latest version and try again.'
            );
        }
    }

    /**
     * Strip transport-layer noise from an inbound ETag so comparisons survive
     * reverse proxies that weaken the header.
     *
     * Apache mod_deflate and some nginx builds append `-gzip` (or `;gzip`) to
     * ETags on compressed responses and leave it in place when the client
     * echoes the value back in If-Match. Weak markers (`W/`) and surrounding
     * quotes are also normalized here so the raw md5 hash is what gets
     * compared against generateEtag()'s output.
     */
    private function normalizeEtag(string $etag): string
    {
        $etag = trim($etag);
        if (str_starts_with($etag, 'W/')) {
            $etag = substr($etag, 2);
        }
        $etag = trim($etag, '"');
        // Strip known transport suffixes a compressing front-end appends to the
        // ETag and leaves in place when the client echoes it back in If-Match:
        // mod_deflate `-gzip`/`;gzip`, mod_brotli `-br`, and mod_zstd `-zstd`
        // (the last surfaced as a false 409 in getgrav/grav-plugin-admin2#28).
        $etag = preg_replace('/[-;](?:gzip|br|deflate|zstd)$/i', '', $etag) ?? $etag;
        return $etag;
    }

    /**
     * Generate an ETag hash for a resource.
     */
    protected function generateEtag(mixed $data): string
    {
        return md5(json_encode($data));
    }

    /**
     * Whether an If-None-Match header — possibly a comma-separated list, possibly
     * carrying weak-validator (W/) prefixes — matches our ETag.
     *
     * The read-side counterpart of validateEtag(): that one guards a write with
     * If-Match, this one answers a conditional GET with a 304. Both are here so
     * every endpoint that caches gets the same parsing.
     *
     * Both sides go through normalizeEtag(), so a quoted, unquoted or weak value
     * matches, and so does one a compressing front-end suffixed with `-gzip`
     * and the like (a client echoes back whatever ETag it was sent).
     */
    protected function etagMatches(string $ifNoneMatch, string $etag): bool
    {
        $ifNoneMatch = trim($ifNoneMatch);
        if ($ifNoneMatch === '') {
            return false;
        }
        if ($ifNoneMatch === '*') {
            return true;
        }
        $etag = $this->normalizeEtag($etag);
        if ($etag === '') {
            return false;
        }
        foreach (explode(',', $ifNoneMatch) as $candidate) {
            if ($this->normalizeEtag($candidate) === $etag) {
                return true;
            }
        }
        return false;
    }

    /**
     * Create a response with ETag header, optionally paired with invalidation tags.
     *
     * By default the ETag is hashed from the response body. Pass an explicit
     * $etag when the body and the validator must diverge — e.g. config saves
     * return the full merged config as the body but key the ETag off the
     * persisted delta so it survives the save→reload round-trip.
     *
     * @param array<int, string> $invalidates
     */
    protected function respondWithEtag(mixed $data, int $status = 200, array $invalidates = [], ?string $etag = null, ?array $meta = null): ResponseInterface
    {
        $etag ??= $this->generateEtag($data);
        $headers = ['ETag' => '"' . $etag . '"'];
        if ($invalidates !== []) {
            $headers['X-Invalidates'] = implode(', ', $invalidates);
        }
        return ApiResponse::create($data, $status, $headers, $meta);
    }

    /**
     * Build headers array containing just the X-Invalidates header for a set of tags.
     * Useful when composing responses via ApiResponse::created() / noContent() etc.
     *
     * @param array<int, string> $tags
     * @return array<string, string>
     */
    protected function invalidationHeaders(array $tags): array
    {
        $tags = array_values(array_filter($tags, static fn($t) => is_string($t) && $t !== ''));
        return $tags === [] ? [] : ['X-Invalidates' => implode(', ', $tags)];
    }

    /**
     * Create a response with an X-Invalidates header declaring which client-side
     * caches this mutation should evict. Tags follow `resource:action[:id]` form:
     *
     *   pages:update:/blog/post-1
     *   pages:list
     *   users:create
     *
     * The admin-next client reads this header and emits invalidation events on
     * its pub/sub bus, causing list/detail views to refetch automatically.
     *
     * @param array<int, string> $tags
     */
    protected function respondWithInvalidation(
        mixed $data,
        array $tags,
        int $status = 200,
        array $extraHeaders = [],
    ): ResponseInterface {
        $headers = $extraHeaders;
        if ($tags !== []) {
            $headers['X-Invalidates'] = implode(', ', $tags);
        }
        if ($status === 204) {
            // 204 responses have no body — use a bare Response with headers only.
            $headers['Cache-Control'] = 'no-store, max-age=0';
            return new \Grav\Framework\Psr7\Response(204, $headers);
        }
        return ApiResponse::create($data, $status, $headers);
    }

    /**
     * Build the API base URL for link generation.
     */
    protected function getApiBaseUrl(): string
    {
        $base = $this->config->get('plugins.api.route', '/api');
        $prefix = $this->config->get('plugins.api.version_prefix', 'v1');
        return '/' . trim($base, '/') . '/' . $prefix;
    }

    /**
     * Validate the username for a new account (user create, invitation accept,
     * first-run setup). The character rules come from the core helper
     * (Grav\Common\User\DataUser\User::isValidUsername), so the API accepts
     * what admin-classic does: anything except path traversal (`..`), a leading
     * dot and \ / ? * : ; { } or a line break. On top of that, a username has
     * to survive a round trip through a URL path unchanged, since the account
     * is addressed as /users/{username}: no leading or trailing whitespace, no
     * control characters, and no `#` or `%`. A URL parser drops trailing
     * spaces, tabs and anything after `#`, and the router decodes `%xx`, so
     * such a name would address a different account. The 3-64 length bound
     * gives a friendlier message and matches the admin-next UI hint.
     */
    protected function assertValidNewUsername(string $username): void
    {
        $length = mb_strlen($username);
        if (
            $length < 3 || $length > 64
            || !DataUser::isValidUsername($username)
            || preg_match('/^[\s\p{Z}]|[\s\p{Z}]$|[\p{Cc}#%]/u', $username) !== 0
        ) {
            throw new ValidationException(
                'Invalid username format.',
                [['field' => 'username', 'message' => 'Username must be 3-64 characters, cannot start with a period or contain "..", cannot start or end with a space, and cannot contain \\ / ? * : ; { } # % or a control character.']],
            );
        }
    }

    /**
     * Validate required fields are present in the request body.
     */
    protected function requireFields(array $body, array $fields): void
    {
        $missing = [];
        foreach ($fields as $field) {
            if (!isset($body[$field]) || (is_string($body[$field]) && trim($body[$field]) === '')) {
                $missing[] = $field;
            }
        }

        if ($missing) {
            throw new ValidationException(
                'Missing required fields: ' . implode(', ', $missing),
                array_map(fn($f) => ['field' => $f, 'message' => "The '{$f}' field is required."], $missing)
            );
        }
    }

    /**
     * Fire a Grav event with the given data.
     * Returns the event object so callers can check for modifications.
     */
    protected function fireEvent(string $name, array $data = []): Event
    {
        $event = new Event($data);
        $this->grav->fireEvent($name, $event);
        return $event;
    }

    /**
     * Fire an admin-compatible event alongside the API's own events.
     *
     * Third-party plugins subscribe to onAdmin* events for critical operations
     * (SEO indexing, frontmatter injection, cache busting, etc.). These events
     * are normally only fired by the admin plugin's controllers, so API-driven
     * changes would silently bypass them. This method ensures compatibility by
     * firing the same events with the same data signatures the admin uses.
     */
    protected function issueTokenPair(JwtAuthenticator $jwt, UserInterface $user): ResponseInterface
    {
        return ApiResponse::create($this->buildTokenPairPayload($jwt, $user));
    }

    /**
     * Build the access/refresh token-pair payload for an authenticated user.
     *
     * This is the body `issueTokenPair()` wraps in an ApiResponse, exposed as a
     * raw array so login transports that can't return the response inline — the
     * SSO/OAuth bridge stashes it under a one-time exchange code and replays it
     * later — can reuse the exact same shape the `/auth/token` endpoint returns.
     *
     * @return array<string, mixed>
     */
    protected function buildTokenPairPayload(JwtAuthenticator $jwt, UserInterface $user): array
    {
        return $this->buildTokenPair($jwt, $user) + ['user' => $this->buildUserProfile($user)];
    }

    /**
     * Just the access and refresh tokens, without the profile envelope.
     *
     * @return array{access_token: string, refresh_token: string, token_type: string, expires_in: int}
     */
    protected function buildTokenPair(JwtAuthenticator $jwt, UserInterface $user): array
    {
        return [
            'access_token'  => $jwt->generateAccessToken($user),
            'refresh_token' => $jwt->generateRefreshToken($user),
            'token_type'    => 'Bearer',
            'expires_in'    => (int) $this->config->get('plugins.api.auth.jwt_expiry', 3600),
        ];
    }

    /**
     * Sign an account out everywhere after its password changed. With the
     * Login plugin (3.11.0 or later) this also signs out the account's other
     * browsers and forgets its remember-me cookies; the cutoff that kills
     * every API token issued before now is stamped either way. With
     * `$keepCurrent` the browser session making the change, when it is this
     * account's own, stays signed in. The caller saves the account.
     */
    protected function endOtherSessions(UserInterface $user, bool $keepCurrent): void
    {
        $login = isset($this->grav['login']) ? $this->grav['login'] : null;
        if (is_object($login) && method_exists($login, 'endOtherSessions')) {
            $login->endOtherSessions($user, $keepCurrent);
            return;
        }

        $user->set('api_tokens_valid_after', time());
    }

    /**
     * Hash a plain-text password an account still holds.
     *
     * An account written by hand (the Login plugin's "manual user creation") or
     * brought in by a WordPress or Drupal import keeps its `password:` in plain
     * text until its owner first signs in. Saving the account hashes and removes
     * it, so do that as soon as the API is about to show the account instead of
     * leaving it readable on disk until then. Accounts without one cost a couple
     * of property reads. A failed save is logged and never breaks the response.
     */
    protected function hashPlainPassword(UserInterface $user): void
    {
        $plain = false;
        foreach (['password', 'password1'] as $key) {
            $value = $user->get($key);
            if ($value !== null && $value !== '') {
                $plain = true;
                break;
            }
        }

        if (!$plain || !$user->exists()) {
            return;
        }

        try {
            $user->save();
        } catch (\Throwable $e) {
            if (isset($this->grav['log'])) {
                $this->grav['log']->warning(
                    'api: could not hash the plain-text password of account "' . $user->username . '": ' . $e->getMessage()
                );
            }
        }
    }

    /**
     * The canonical "who am I / what can I do" envelope for a user, shared by
     * every login transport's token-pair response and GET /me so the two never
     * drift. Includes the resolved permission map and the per-account demo_mode
     * block the Admin Next SPA reads to gate writes and show the demo banner.
     *
     * @return array<string, mixed>
     */
    protected function buildUserProfile(UserInterface $user): array
    {
        $this->hashPlainPassword($user);

        // @scope-cap-exempt: describes the account for the client to display;
        // it authorizes nothing, and every write re-checks through the cap.
        $isSuperAdmin = $this->isSuperAdmin($user);
        $resolvedAccess = $this->getPermissionResolver()->resolvedMap($user, $isSuperAdmin);

        return [
            'username'    => $user->username,
            'fullname'    => $user->get('fullname'),
            'email'       => $user->get('email'),
            'avatar_url'  => UserSerializer::resolveAvatarUrl($user),
            'super_admin' => $isSuperAdmin,
            'access'      => $resolvedAccess,
            'content_editor' => $user->get('content_editor', ''),
            'demo_mode'   => $this->buildDemoModePayload($user),
        ];
    }

    /**
     * Per-account demo-mode state for the SPA. `enabled` reflects the account's
     * access.api.demo flag; the writable allowlist and reset countdown are only
     * exposed for a demo account (a normal user gets `writable: []`,
     * `seconds_until_reset: null`). `reset_interval` is harmless config metadata,
     * always present so the client needn't make a second call.
     *
     * @return array{enabled: bool, writable: list<string>, reset_interval: int, seconds_until_reset: int|null}
     */
    protected function buildDemoModePayload(UserInterface $user): array
    {
        $enabled = (bool) $user->get('access.api.demo');
        $manager = new DemoManager($this->grav, $this->config);

        return [
            'enabled' => $enabled,
            // Shorthand grants included whenever a finer one is, which is what
            // admin2 checks to open an editor at all; `grants` is the full list.
            'writable' => $enabled ? DemoPolicy::coarse((array) $this->config->get('plugins.api.demo.writable', [])) : [],
            'grants' => $enabled ? DemoPolicy::expand((array) $this->config->get('plugins.api.demo.writable', [])) : [],
            'reset_interval' => $manager->resetIntervalMinutes(),
            'seconds_until_reset' => $enabled ? $manager->secondsUntilReset() : null,
        ];
    }

    /**
     * Shared post-authentication gate for every login transport.
     *
     * A user that has just proven their identity (password verified, or an
     * OAuth provider vouched for them) is run through the same API-access and
     * account-state checks here, then either handed a 2FA challenge or a full
     * token pair. Returns the raw payload array — a 2FA challenge
     * (`requires_2fa` / `challenge_token`) or a token pair — matching the shape
     * `/auth/token` returns, so callers can return it inline (password login)
     * or stash and replay it (SSO exchange). Throws ForbiddenException when the
     * user may not use the API or the account is disabled, firing
     * `onApiUserLoginFailure` with the reason first.
     *
     * Note: this does NOT touch the login rate limiter or fire the
     * `onApiUserLogin` success event — those are transport-specific (the
     * password limiter has no meaning for SSO) and stay with each caller.
     *
     * @return array<string, mixed>
     */
    protected function finalizeAuthenticatedUser(UserInterface $user, ServerRequestInterface $request, bool $secondFactorDone = false): array
    {
        // Gate API access AFTER the identity is established, so any onUserLogin
        // handlers (LDAP group→access mapping, etc.) have populated the access
        // matrix. Accepts super-admins, holders of admin.login, and API-only
        // users granted api.access.
        // @scope-cap-exempt: a sign-in, before any credential exists, so there
        // is no API-key scope to apply.
        if (
            !$this->isSuperAdmin($user)
            && !$user->authorize('admin.login')
            && !$this->hasPermission($user, 'api.access')
        ) {
            $this->fireEvent('onApiUserLoginFailure', [
                'username' => $user->username,
                'reason' => 'no_api_access',
                'ip' => $this->getRequestIp($request),
            ]);
            throw new ForbiddenException('API access is not enabled for this user.');
        }

        if ($user->get('state', 'enabled') === 'disabled') {
            $this->fireEvent('onApiUserLoginFailure', [
                'username' => $user->username,
                'reason' => 'disabled',
                'ip' => $this->getRequestIp($request),
            ]);
            throw new ForbiddenException('This user account is disabled.');
        }

        $jwt = new JwtAuthenticator($this->grav, $this->config);

        // A passkey sign-in has proven both factors already.
        if (!$secondFactorDone && $this->userRequiresTwoFactor($user)) {
            // Identity was proven — issue a 2FA challenge. The login only counts
            // as complete once the code verifies in /auth/2fa/verify; callers
            // must NOT reset any rate limiter or fire a success event yet.
            $challengeToken = $jwt->generateChallengeToken($user, self::CHALLENGE_2FA, self::CHALLENGE_TTL);

            return [
                'requires_2fa' => true,
                'challenge_token' => $challengeToken,
                'expires_in' => self::CHALLENGE_TTL,
                'token_type' => 'Challenge',
            ];
        }

        return $this->buildTokenPairPayload($jwt, $user);
    }

    /**
     * Whether an account must clear a 2FA challenge before tokens are issued.
     *
     * 2FA support is provided by the Login plugin's TwoFactorAuth helper. We
     * always honor a per-user configured secret: an account that explicitly
     * enabled 2FA must never be silently downgraded to single-factor —
     * including accounts migrated from Grav 1.7, where the master switch was
     * the admin plugin's `plugins.admin.twofa_enabled` (default true), not the
     * login plugin's `plugins.login.twofa_enabled` (default false) the gate
     * previously keyed off (getgrav/grav#4145). The global flags govern whether
     * enrollment is offered, not whether an existing secret is enforced.
     */
    protected function userRequiresTwoFactor(UserInterface $user): bool
    {
        if (!class_exists(TwoFactorAuth::class)) {
            return false;
        }

        return (bool) $user->get('twofa_enabled') && (bool) $user->get('twofa_secret');
    }

    protected function getRequestIp(ServerRequestInterface $request): string
    {
        $server = $request->getServerParams();
        return (string) ($server['REMOTE_ADDR'] ?? '');
    }

    protected function fireAdminEvent(string $name, array $data = []): Event
    {
        // Ensure $grav['page'] is set when firing page-related admin events.
        // In admin-classic this is always set; with flex-objects via API it may not be,
        // causing plugins that read $grav['page'] (SEO Magic, etc.) to get null.
        $page = $data['page'] ?? $data['object'] ?? null;
        if ($page instanceof PageInterface) {
            // Use offsetUnset first to clear any Pimple frozen state, then set.
            unset($this->grav['page']);
            $this->grav['page'] = $page;
        }

        $event = new Event($data);
        $this->grav->fireEvent($name, $event);
        return $event;
    }

    /**
     * JSON-safe debug dump for the API path (admin2#66).
     *
     * `dump($var)` writes into the output stream, which corrupts the JSON
     * response body when called from an `onApi*` hook or a controller. Use this
     * instead: it routes the value into Grav's debugger (Clockwork), where it
     * appears in the Clockwork browser DevTools panel and in admin-next's
     * built-in API Debug panel — without touching the response body. No-op when
     * the debugger is disabled, so it's safe to leave in place.
     *
     * @param mixed  $value Any value — scalars logged as-is, arrays/objects JSON-encoded.
     * @param string $label Short label shown beside the entry.
     */
    protected function debug(mixed $value, string $label = 'api'): void
    {
        $debugger = $this->grav['debugger'] ?? null;
        if ($debugger === null) {
            return;
        }
        $message = is_scalar($value) || $value === null
            ? (string) $value
            : json_encode($value, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR);
        // Grav's addMessage() forwards its 2nd argument to Clockwork as the log
        // *level* (not a label), and Clockwork silently drops entries with an
        // unknown level. So fold our label into the message text and log at the
        // standard 'info' level — exactly how Grav's own boot messages register,
        // which guarantees the entry shows in Clockwork and the debug panel.
        $debugger->addMessage('[' . $label . '] ' . $message, 'info');
    }
}
