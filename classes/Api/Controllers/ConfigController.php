<?php

declare(strict_types=1);

namespace Grav\Plugin\Api\Controllers;

use Grav\Common\Data\Blueprints;
use Grav\Common\Data\Data;
use Grav\Common\Yaml;
use Grav\Plugin\Api\Exceptions\ForbiddenException;
use Grav\Plugin\Api\Exceptions\NotFoundException;
use Grav\Plugin\Api\Exceptions\ValidationException;
use Grav\Plugin\Api\Response\ApiResponse;
use Grav\Plugin\Api\Services\BackupJobSwitch;
use Grav\Plugin\Api\Services\BlueprintLoader;
use Grav\Plugin\Api\Services\ConfigDiffer;
use Grav\Plugin\Api\Services\ConfigScopes;
use Grav\Plugin\Api\Services\ConfigSecretMasker;
use Grav\Plugin\Api\Services\ConfigShadows;
use Grav\Plugin\Api\Services\ConfigStore;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

class ConfigController extends AbstractApiController
{
    /**
     * Tool-managed scopes that carry execution- or security-sensitive sinks and
     * must never be reachable through the generic api.config.read/write
     * permissions a non-super "configuration admin" can hold.
     *
     * `scheduler` is the critical case: scheduler.custom_jobs[].command is fed
     * straight into a Symfony Process by Job::run(), so write access to this
     * scope is arbitrary command execution. The Scheduler tool is super-only in
     * admin-classic, and these scopes are already excluded from index() listing
     * because they "belong to tools" — but resolveConfigKey()/ConfigStore::filePath()
     * still accept them, so without this guard a user holding only
     * api.config.write could escalate to RCE (GHSA-wx62). Require API super
     * authority for these scopes regardless of the generic config permission.
     */
    private const PRIVILEGED_SCOPES = ['scheduler', 'backups'];

    /**
     * Core scopes index() lists as config tabs. It's {@see ConfigScopes::CORE}
     * minus `scheduler` (tool-managed: `custom_jobs[].command` is a command sink,
     * so it's never a generic config tab). `streams` isn't a CORE scope and is
     * likewise never listed. `backups` is listed for super users only (see
     * index()). Anything not here and not {@see ConfigScopes::isCustom()} is
     * omitted, so the list mirrors exactly what show()/update() accept.
     */
    private const LISTABLE_CORE_SCOPES = ['system', 'site', 'media', 'security', 'backups'];

    /**
     * Security-sensitive scopes that any config reader may VIEW but only an API
     * super user may WRITE. Unlike PRIVILEGED_SCOPES (tool-managed, fully
     * hidden from index() and blocked for read+write), these stay listed and
     * readable (a non-super "configuration admin" can still inspect them), but
     * must not persist changes, because they steer site-wide execution and
     * security behavior: `system` carries `twig.safe_functions` (PHP functions
     * callable from trusted templates) and `security` owns the Twig content
     * sandbox and XSS/CSP settings. The inheritable `admin.configuration`
     * permission would otherwise let a non-super admin weaken these
     * (GHSA-9wg2-prc3-vx89). Write-only gate; reads are intentionally left open.
     */
    private const SUPER_WRITE_SCOPES = ['system', 'security'];

    /**
     * GET /config - List available configuration sections.
     */
    public function index(ServerRequestInterface $request): ResponseInterface
    {
        $this->requirePermission($request, 'api.config.read');

        // `backups` is a PRIVILEGED_SCOPE: read+write are already gated to API
        // super users (assertScopeAllowed). Unlike `scheduler` — whose
        // custom_jobs[].command is a command-execution sink and stays
        // tool-only — the backups config (purge thresholds, profiles, schedule,
        // exclude paths) is safe to edit through the generic config form, so we
        // surface it in the scope list for supers. Non-supers never see it here
        // and would get a 403 from show()/update() regardless.
        $isSuper = $this->isSuperWithinScope($request);

        /** @var \RocketTheme\Toolbox\ResourceLocator\UniformResourceIterator $iterator */
        $iterator = $this->grav['locator']->getIterator('blueprints://config');

        $configurations = [];
        foreach ($iterator as $file) {
            if ($file->isDir() || !preg_match('/^[^.].*.yaml$/', $file->getFilename())) {
                continue;
            }
            $name = pathinfo($file->getFilename(), PATHINFO_FILENAME);
            // Only list scopes show()/update() will actually accept: the core
            // scopes this endpoint handles, plus site/plugin/theme-authored
            // custom scopes (the same gate resolveConfigKey() uses). Anything
            // else the merged stream yields — scheduler, streams, or a future
            // core system blueprint — would 404 on open, so it's not listed.
            if (!in_array($name, self::LISTABLE_CORE_SCOPES, true)
                && !ConfigScopes::isCustom($this->grav, $name)) {
                continue;
            }
            // backups is listed for super users only (see note above).
            if ($name === 'backups' && !$isSuper) {
                continue;
            }
            $configurations[$name] = true;
        }

        // Sort and enforce canonical ordering: system, site first; info last
        ksort($configurations);
        $configurations = ['system' => true, 'site' => true] + $configurations + ['info' => true];

        return ApiResponse::create(array_keys($configurations));
    }

    public function show(ServerRequestInterface $request): ResponseInterface
    {
        $this->requirePermission($request, 'api.config.read');

        $scope = $this->getRouteParam($request, 'scope');
        $this->assertScopeAllowed($request, $scope);
        $configKey = $this->resolveConfigKey($scope);

        if ($this->config->get($configKey) === null) {
            throw new NotFoundException("Configuration scope '{$scope}' not found.");
        }

        // Body is the full merged config resolved for the requested target, so
        // base/"Default" shows base config rather than the active env overlay.
        // The ETag keys off the persisted delta for the same write target a
        // subsequent PATCH would resolve, so the client's stored ETag still
        // validates on the next save.
        $targetEnv = $this->resolveTargetEnv($request);
        $etag = $this->generateEtag($this->configEtagBasis($scope, $targetEnv));

        // meta.overrides / meta.fallback drive the per-field override indicators
        // and the revert affordance in admin2 (see docs/config-overrides-revert).
        $meta = $this->overrideMeta($scope, $targetEnv);

        // Mask secret values (passwords, API keys, tokens) before the config
        // leaves the server. Applies to every caller, not just demo mode — a
        // plain api.config.read must not expose SMTP passwords or licence keys.
        $body = ConfigSecretMasker::mask($this->viewConfig($scope, $targetEnv), $this->loadBlueprint($scope));

        return $this->respondWithEtag($body, 200, [], $etag, $meta);
    }

    /**
     * POST /config/{scope}/revert — drop one or more overridden keys from the
     * active layer's file (or reset the whole scope), letting the value beneath
     * take over. Body: `{"keys": ["pages.theme", ...]}` or `{"reset": true}`.
     *
     * The active layer is the same write target show()/update() resolve from
     * X-Config-Environment: base `user/config/<scope>.yaml`, or the configured
     * environment stream's `<env>/config/<scope>.yaml`. Reverting a key there
     * falls back to the layer beneath (base → core/plugin defaults; env → base).
     */
    public function revert(ServerRequestInterface $request): ResponseInterface
    {
        $this->requirePermission($request, 'api.config.write');

        $scope = $this->getRouteParam($request, 'scope');
        $this->assertScopeAllowed($request, $scope);
        $this->assertScopeWritable($request, $scope);
        $configKey = $this->resolveConfigKey($scope);

        if ($this->config->get($configKey) === null) {
            throw new NotFoundException("Configuration scope '{$scope}' not found.");
        }

        $targetEnv = $this->resolveTargetEnv($request);

        // Same ETag basis as show()/update(), so the client's stored If-Match validates.
        $this->validateEtag($request, $this->generateEtag($this->configEtagBasis($scope, $targetEnv)));

        $body = $this->getRequestBody($request);
        $reset = !empty($body['reset']);
        $keys = $body['keys'] ?? [];
        if (!$reset && (!is_array($keys) || $keys === [])) {
            throw new ValidationException('Provide a non-empty "keys" array or "reset": true.');
        }

        $filePath = $this->resolveConfigFile($scope, $targetEnv);

        // Whether anything on disk actually changed. Reverting a layer that has
        // no file (or keys it doesn't override) is a harmless no-op, but it must
        // not fire onApiConfigUpdated: webhooks and audit listeners would record
        // a config change that never happened.
        $changed = false;

        if ($reset) {
            // Nuke the active layer's file entirely → falls back to the parent layer.
            if ($filePath && is_file($filePath)) {
                unlink($filePath);
                $changed = true;
            }
        } elseif ($filePath) {
            // The file already IS the persisted delta — drop each requested key,
            // prune empties, and rewrite, or remove the file if nothing remains.
            $original = is_file($filePath) ? Yaml::parse((string) file_get_contents($filePath)) : [];
            if (!is_array($original)) {
                $original = [];
            }
            $delta = $original;
            $differ = new ConfigDiffer($this->grav);
            foreach ($keys as $key) {
                if (is_string($key) && $key !== '') {
                    $delta = $differ->unsetDotPath($delta, $key);
                }
            }
            if ($delta === []) {
                if (is_file($filePath)) {
                    unlink($filePath);
                    $changed = true;
                }
            } elseif ($delta !== $original) {
                $dir = dirname($filePath);
                if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
                    throw new \RuntimeException(sprintf('Unable to create directory "%s"', $dir));
                }
                file_put_contents($filePath, Yaml::dump($delta));
                $changed = true;
            }
        }

        $effective = $this->effectiveConfig($scope, $targetEnv);
        if ($changed) {
            // Refresh in-memory config + clear cache so the next read is correct.
            $this->config->set($configKey, $effective);
            $this->grav['cache']->clearCache('standard');
            $this->fireEvent('onApiConfigUpdated', ['scope' => $scope, 'data' => $effective]);
        }

        $tags = ['config:update:' . $scope];
        if (str_starts_with($scope, 'plugins/')) {
            $pluginName = substr($scope, 8);
            $tags[] = 'plugins:update:' . $pluginName;
            $tags[] = 'plugins:list';
        }

        $etag = $this->generateEtag($this->configEtagBasis($scope, $targetEnv));
        $meta = $this->overrideMeta($scope, $targetEnv) + ['reverted' => $changed];
        return $this->respondWithEtag(
            ConfigSecretMasker::mask($this->viewConfig($scope, $targetEnv, $effective), $this->loadBlueprint($scope)),
            200,
            $tags,
            $etag,
            $meta
        );
    }

    /**
     * Override metadata for the active layer: which dotted leaf paths the
     * target's file actually overrides, and the value each would revert to.
     *
     * `shadowed` is the other direction: leaves a layer ABOVE the target sets
     * (the booted env overlay over base, or a GRAV_CONFIG__* server variable
     * over anything), so a value saved to the target is not what the site uses.
     *
     * @return array{overrides: list<string>, fallback: array<string, mixed>, shadowed: list<array<string, mixed>>}
     */
    private function overrideMeta(string $scope, ?string $targetEnv): array
    {
        $differ = new ConfigDiffer($this->grav);
        $parent = $differ->parent($scope, $targetEnv);
        $delta = $differ->diff($this->effectiveConfig($scope, $targetEnv), $parent, $scope);

        $overrides = ConfigDiffer::flattenLeaves($delta);
        $fallback = [];
        foreach ($overrides as $path) {
            $fallback[$path] = ConfigDiffer::valueAtPath($parent, $path);
        }

        $shadowed = (new ConfigShadows($this->grav))->forScope($scope, $targetEnv, $this->loadBlueprint($scope));

        return ['overrides' => $overrides, 'fallback' => $fallback, 'shadowed' => $shadowed];
    }

    public function update(ServerRequestInterface $request): ResponseInterface
    {
        $this->requirePermission($request, 'api.config.write');

        $scope = $this->getRouteParam($request, 'scope');
        $this->assertScopeAllowed($request, $scope);
        $this->assertScopeWritable($request, $scope);
        $configKey = $this->resolveConfigKey($scope);

        if ($this->config->get($configKey) === null) {
            throw new NotFoundException("Configuration scope '{$scope}' not found.");
        }

        // Write target: X-Config-Environment selects an existing Grav
        // environment; empty/default = base.
        $targetEnv = $this->resolveTargetEnv($request);

        // Edit against the baseline for THIS target, not the live (boot-env)
        // config — otherwise a save under base/"Default" would diff the active
        // env overlay against defaults and copy the overlay into user/config.
        $existing = $this->effectiveConfig($scope, $targetEnv);

        // ETag validation — key off the persisted delta, the same basis show()
        // and the previous save's response used, so If-Match matches.
        $this->validateEtag($request, $this->generateEtag($this->configEtagBasis($scope, $targetEnv)));

        $body = $this->getRequestBody($request);

        if (empty($body)) {
            throw new ValidationException('Request body must contain configuration values to update.');
        }


        // Load the blueprint and apply field-type filtering (e.g., commalist → array)
        $blueprint = $this->loadBlueprint($scope);

        $merged = $this->mergeUpdate($scope, $existing, $body, $blueprint);

        // Restore any masked secret that round-tripped back unchanged. show()
        // returns secrets as a sentinel (ConfigSecretMasker), and the form posts
        // the whole scope back on save — so a password the user never touched
        // arrives as the literal sentinel. Without this, the next unrelated save
        // would persist the sentinel and destroy the real secret. A genuine
        // change (empty, or any non-sentinel value) still passes through.
        if ($blueprint !== null && is_array($existing) && is_array($merged)) {
            $merged = ConfigSecretMasker::restoreSentinels($merged, $existing, $blueprint);
        }

        // Validate the submitted fields against the blueprint before persisting
        // (getgrav/grav-plugin-admin2#30). A `validate.required` field sent
        // empty now returns 422 instead of silently saving. The admin-next form
        // posts the whole config, not just edited fields, so pass $existing as
        // the baseline: only leaves that actually changed are validated. This
        // stops one pre-existing invalid value (e.g. a migrated system.yaml
        // setting) from blocking every save of the scope (getgrav/grav#4176).
        $this->validateChangedFields($body, $blueprint, is_array($existing) ? $existing : []);

        $obj = new Data($merged, $blueprint);
        $obj->filter(true, true);

        // Set the config file on the Data object so plugins (e.g., revisions-pro)
        // can read the file path for revision tracking.
        $configFile = $this->resolveConfigFile($scope, $targetEnv);
        if ($configFile) {
            $obj->file(\RocketTheme\Toolbox\File\YamlFile::instance($configFile));
        }

        // Set the AdminProxy route so plugins that detect context from the admin
        // route (e.g., revisions-pro getDataType) work correctly in API context.
        $admin = $this->grav['admin'] ?? null;
        if ($admin && property_exists($admin, 'route')) {
            $admin->route = $this->scopeToAdminRoute($scope);
        }

        // Allow plugins to modify config before save
        $this->fireAdminEvent('onAdminSave', ['object' => &$obj]);

        // Extract (potentially modified) data back from the Data object
        $merged = $obj->toArray();

        // A backup job's on/off switch is its profile's `schedule` flag. The
        // Scheduler page's switch for it arrives as a `scheduler.status` entry:
        // move it onto the profile and never store it (grav#4397).
        if ($scope === 'scheduler') {
            $merged = $this->moveBackupSwitches($body['status'] ?? null, $merged, $targetEnv);
        }

        // Update in-memory config
        $this->config->set($configKey, $merged);

        // Persist only the delta to the target's YAML file and clear the
        // config cache (ConfigStore::save()).
        $this->configStore()->save($scope, $merged, $targetEnv);

        $this->fireAdminEvent('onAdminAfterSave', ['object' => $obj]);
        $this->fireEvent('onApiConfigUpdated', ['scope' => $scope, 'data' => $merged]);

        // Saving the backups drops any stale Scheduler entry for their jobs, so
        // the profile's Scheduled Backup switch is the only state left.
        if ($scope === 'backups') {
            $this->dropStaleBackupEntries((array) ($merged['profiles'] ?? []), $targetEnv);
        }

        // Emit invalidations — plugin config changes also invalidate the plugins list.
        $tags = ['config:update:' . $scope];
        if (str_starts_with($scope, 'plugins/')) {
            $pluginName = substr($scope, 8);
            $tags[] = 'plugins:update:' . $pluginName;
            $tags[] = 'plugins:list';
        }

        // Response body is the full merged config for the target (re-resolved
        // from disk so it matches a subsequent show()); the ETag keys off the
        // persisted delta, so the client's stored ETag stays valid for the
        // next save even though default-equal values aren't written to disk.
        $etag = $this->generateEtag($this->configEtagBasis($scope, $targetEnv));
        $meta = $this->overrideMeta($scope, $targetEnv);
        return $this->respondWithEtag(
            ConfigSecretMasker::mask($this->viewConfig($scope, $targetEnv), $blueprint),
            200,
            $tags,
            $etag,
            $meta
        );
    }

    /**
     * The config a client sees for a scope: the effective config, minus the
     * `scheduler.status` entries for backup jobs, whose switch is the backup
     * profile's `schedule` flag (see BackupJobSwitch).
     *
     * @param array<mixed>|null $effective already-resolved effective config
     * @return array<mixed>
     */
    private function viewConfig(string $scope, ?string $targetEnv, ?array $effective = null): array
    {
        $effective ??= $this->effectiveConfig($scope, $targetEnv);
        if ($scope !== 'scheduler') {
            return $effective;
        }

        $backups = $this->effectiveConfig('backups', $targetEnv);

        return BackupJobSwitch::withoutBackupEntries($effective, (array) ($backups['profiles'] ?? []));
    }

    /**
     * Copy the backup jobs' entries in a submitted `scheduler.status` onto the
     * backup profiles (saving the backups config when one changed), and return
     * the scheduler config without them.
     *
     * @param array<mixed> $scheduler merged scheduler config about to be saved
     * @return array<mixed>
     */
    private function moveBackupSwitches(mixed $status, array $scheduler, ?string $targetEnv): array
    {
        $backups = $this->effectiveConfig('backups', $targetEnv);
        $profiles = (array) ($backups['profiles'] ?? []);

        [$profiles, $changed] = BackupJobSwitch::applyToProfiles($status, $profiles);
        if ($changed) {
            $backups['profiles'] = $profiles;
            $this->configStore()->save('backups', $backups, $targetEnv);
            $this->fireEvent('onApiConfigUpdated', ['scope' => 'backups', 'data' => $backups]);
        }

        return BackupJobSwitch::withoutBackupEntries($scheduler, $profiles);
    }

    /**
     * Remove `scheduler.status` entries for backup jobs from the scheduler
     * config of the target, if it has any.
     *
     * @param array<mixed> $profiles `backups.profiles` as just saved
     */
    private function dropStaleBackupEntries(array $profiles, ?string $targetEnv): void
    {
        $scheduler = $this->effectiveConfig('scheduler', $targetEnv);
        $clean = BackupJobSwitch::withoutBackupEntries($scheduler, $profiles);
        if ($clean !== $scheduler) {
            $this->configStore()->save('scheduler', $clean, $targetEnv);
        }
    }

    /**
     * Full merged config for a scope, resolved for the requested write target —
     * the response body for show()/update() and the baseline a save edits.
     *
     * The live config->get() snapshot only ever represents the ONE environment
     * Grav booted under, and Grav resolves that once at boot and can't switch
     * mid-request. Any request can target a different env via X-Config-Environment
     * (most importantly base/"Default" while a hostname overlay is active), so we
     * always recompute the merge from YAML files (ConfigDiffer::effective). That
     * keeps "Default" showing — and saving against — base config, not the env
     * overlay, and stays correct for any other named target too.
     */
    private function effectiveConfig(string $scope, ?string $targetEnv): array
    {
        // Always resolve from YAML files for the requested target. We must NOT
        // shortcut to the live config->get() snapshot even when the target looks
        // like the booted environment: behind a reverse proxy Grav loads its
        // config overlay from the REAL connection host (e.g. `localhost` via
        // SERVER_NAME), which need not match the requested target. (Note
        // EnvironmentService::activeEnvironment() now reports that booted host,
        // not the forwarded one — but $targetEnv may still be any other env.)
        // ConfigDiffer::effective() is target-exact regardless of which host
        // booted the request, and already re-applies GRAV_CONFIG__* env-var
        // overrides; blueprint field defaults are filled client-side from the
        // blueprint, so the form stays complete.
        return $this->configStore()->effective($scope, $targetEnv);
    }

    /**
     * Representation the ETag is hashed from: the *persisted delta* (values
     * that override the parent), NOT the full merged config.
     *
     * The delta is the only representation that survives the save→reload round-trip.
     * ConfigStore::save() stores only the delta, so a value equal to its default
     * (e.g. `system.pages.events.twig: true`) is present in the in-memory
     * config right after config->set() but absent once the file is reloaded
     * from disk on the next request. Hashing the full config therefore yielded
     * a different ETag on the following save and broke If-Match with a 409
     * (getgrav/grav-plugin-admin2#28). The delta is invariant because it is
     * defined relative to the parent: a default-equal value is stripped on
     * both sides of the round-trip. Canonicalized so key order can't shift the
     * hash either.
     */
    private function configEtagBasis(string $scope, ?string $targetEnv): array
    {
        $current = $this->effectiveConfig($scope, $targetEnv);

        $differ = new ConfigDiffer($this->grav);
        $delta = $differ->diff($current, $differ->parent($scope, $targetEnv), $scope);

        return ConfigDiffer::canonicalize($delta);
    }

    /**
     * Resolve the scope route parameter to a Grav config key.
     *
     * Supported scopes:
     *   - system          -> 'system'
     *   - site            -> 'site'
     *   - plugins/{name}  -> 'plugins.{name}'
     *   - themes/{name}   -> 'themes.{name}'
     */
    /**
     * Map a config scope to the admin route format that plugins expect.
     */
    private function scopeToAdminRoute(string $scope): string
    {
        return match (true) {
            str_starts_with($scope, 'plugins/') => '/' . $scope,
            str_starts_with($scope, 'themes/') => '/' . $scope,
            default => '/config/' . $scope,
        };
    }

    /**
     * Resolve the config file path for a given scope.
     *
     * Writes land in base user/config/ unless $targetEnv is a non-empty string
     * matching an existing environment resolved by EnvironmentService. We use
     * the dedicated environment:// stream only for the active environment and
     * never use the merged config:// stream, whose first path can be a lookup
     * location rather than the explicit write target.
     */
    private function resolveConfigFile(string $scope, ?string $targetEnv = null): ?string
    {
        try {
            return $this->configStore()->filePath($scope, $targetEnv);
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Merge provided values with existing config. Prefer Grav's blueprint-aware
     * merge: it REPLACES map values at blueprint-defined leaf fields instead of
     * deep-merging them, which is what we want for e.g. `type: file` fields
     * whose keys are file paths: when the user removes a file the client drops
     * that key, and a blind deep-merge would revive it from $existing. Fall
     * back to our list-aware mergePatch only when no blueprint is available
     * (rare, mostly test fixtures); plain array_replace_recursive would corrupt
     * YAML lists.
     *
     * The rules come from the blueprint the form is built from: loadBlueprint()
     * gets an empty schema for a plugin or theme (the `blueprints://` stream
     * doesn't carry their blueprints.yaml), and with no rules every nested
     * block is replaced, so a PATCH of `magic_link.ttl` dropped
     * `magic_link.enabled`.
     *
     * @param array<mixed>|mixed $existing
     * @param array<mixed> $body
     * @return array<mixed>
     */
    private function mergeUpdate(string $scope, mixed $existing, array $body, ?\Grav\Common\Data\Blueprint $blueprint): array
    {
        $blueprint = (new ConfigDiffer($this->grav))->blueprintFor($scope) ?? $blueprint;
        if ($blueprint !== null && is_array($existing)) {
            return $blueprint->mergeData($existing, $body);
        }

        return is_array($existing) ? $this->mergePatch($existing, $body) : $body;
    }

    /**
     * Load the blueprint for the given config scope.
     *
     * Blueprints define field types (e.g., commalist) that determine how
     * values are coerced — without this, arrays may be saved as strings.
     */
    private function loadBlueprint(string $scope): ?\Grav\Common\Data\Blueprint
    {
        try {
            // A plugin or theme scope is described by the extension's own
            // blueprints.yaml. Blueprints() can't find those (it searches the
            // `blueprints://` stream) and returns an empty schema, which would
            // skip validation, XSS checks and field filtering for every
            // plugin and theme save.
            $file = ConfigScopes::extensionBlueprintFile($this->grav, $scope);
            if ($file !== null) {
                return (new BlueprintLoader($this->grav))->config($file);
            }

            $blueprintKey = ConfigScopes::blueprintKey($this->grav, $scope);

            if ($blueprintKey === null) {
                return null;
            }

            $blueprints = new Blueprints();
            return $blueprints->get($blueprintKey);
        } catch (\Exception) {
            // If blueprint can't be loaded, save without filtering
            return null;
        }
    }

    /**
     * Reject access to execution- or security-sensitive, tool-managed scopes
     * unless the caller is an API super user. See PRIVILEGED_SCOPES (GHSA-wx62).
     */
    private function assertScopeAllowed(ServerRequestInterface $request, ?string $scope): void
    {
        // isSuperWithinScope() applies the API-key scope cap before the super
        // check, so a key scoped below super on a super account cannot reach these
        // tool-managed scopes (scheduler config → command execution). See
        // GHSA-2x29-3mjq-2pvx; a bare isSuperAdmin() skipped the cap.
        if ($scope !== null && in_array($scope, self::PRIVILEGED_SCOPES, true)
            && !$this->isSuperWithinScope($request)) {
            throw new ForbiddenException(
                "Configuration scope '{$scope}' is tool-managed and restricted to API super users."
            );
        }
    }

    /**
     * Reject WRITES to security-sensitive scopes unless the caller is an API
     * super user. Reads/listing remain open. See SUPER_WRITE_SCOPES
     * (GHSA-9wg2-prc3-vx89).
     */
    private function assertScopeWritable(ServerRequestInterface $request, ?string $scope): void
    {
        if ($scope === null) {
            return;
        }

        // Plugins whose settings hand out authority or run commands (api,
        // login, email, git-sync, ...) are write-gated to API super users,
        // like the core SUPER_WRITE_SCOPES. See ConfigScopes::isSuperWritePlugin().
        if ((in_array($scope, self::SUPER_WRITE_SCOPES, true) || ConfigScopes::isSuperWritePlugin($scope))
            && !$this->isSuperWithinScope($request)) {
            throw new ForbiddenException(
                "Configuration scope '{$scope}' can only be modified by an API super user."
            );
        }
    }

    private function resolveConfigKey(?string $scope): string
    {
        if ($scope === null || $scope === '') {
            throw new ValidationException('Configuration scope is required.');
        }

        return match (true) {
            $scope === 'system' => 'system',
            $scope === 'site' => 'site',
            $scope === 'media' => 'media',
            $scope === 'security' => 'security',
            $scope === 'scheduler' => 'scheduler',
            $scope === 'backups' => 'backups',
            str_starts_with($scope, 'plugins/') => 'plugins.' . substr($scope, 8),
            str_starts_with($scope, 'themes/') => 'themes.' . substr($scope, 7),
            // Site-authored top-level config (cookbook custom yaml): the scope
            // name is its own config key (user/config/<scope>.yaml).
            ConfigScopes::isCustom($this->grav, $scope) => $scope,
            default => throw new NotFoundException("Unknown configuration scope '{$scope}'."),
        };
    }

    /**
     * Where config writes land.
     *
     * Base user/config/ by default. When $targetEnv is set, EnvironmentService
     * resolves the matching Grav environment stream — but only if it already
     * exists; we never implicitly create environment folders.
     */
    private function resolveWriteDir(?string $targetEnv = null): string
    {
        return $this->configStore()->writeDir($targetEnv);
    }

    /**
     * Where a write should land for this request.
     *
     *   header present + env name      → that env (validated, must exist on disk)
     *   header present + `default`/base → explicit base write (the admin-next
     *                                     sentinel; non-empty so proxies/FPM
     *                                     can't strip it the way empty values
     *                                     get dropped)
     *   header present + empty          → explicit base write (legacy opt-out)
     *   header absent                   → Grav's currently-active env if it has
     *                                     a config dir on disk; otherwise base
     *
     * The auto-detect branch keeps writes consistent with reads: config is
     * loaded with `user/<active-env>/config` overlaid on `user/config`, so
     * persisting to base when an env overlay exists lets the env file silently
     * shadow the write. (See: enabling a plugin that's pinned `enabled: false`
     * in a hostname-derived env folder.)
     */
    private function resolveTargetEnv(ServerRequestInterface $request): ?string
    {
        return $this->configStore()->targetFor($request);
    }

    /**
     * Shared target/read/write logic, public so plugins with their own
     * settings endpoints save to the same layer this controller does.
     */
    private function configStore(): ConfigStore
    {
        return new ConfigStore($this->grav);
    }
}
