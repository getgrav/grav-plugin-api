<?php

declare(strict_types=1);

namespace Grav\Plugin\Api\Services;

use Grav\Common\Grav;

/**
 * Decides which config scopes the generic /config and /blueprints/config
 * endpoints accept.
 *
 * Core scopes (system, site, media, security, scheduler, backups) are handled
 * by explicit arms in ConfigController / BlueprintController. Beyond those,
 * site authors can drop a top-level config in via the cookbook "add a custom
 * yaml file" recipe — a `user/blueprints/config/<scope>.yaml` paired with a
 * `user/config/<scope>.yaml`. Admin-classic showed those as config tabs
 * automatically; admin2's API used to reject them because every downstream
 * handler hardcoded the 6-scope whitelist.
 *
 * {@see isCustom()} is the single gate those handlers now share. It accepts any
 * scope whose config blueprint is contributed from outside core's system://
 * tree — a site-authored `user://blueprints/config/<scope>.yaml` (the cookbook
 * recipe), an environment override, or a third-party plugin/theme that ships
 * `blueprints/config/<scope>.yaml` (admin-classic showed those as config tabs
 * automatically). Core ships its own system blueprints in the same merged
 * `blueprints://config` stream (e.g. `streams.yaml`), and those must never
 * become writable through the generic config permission — so any scope core
 * ships under system:// is rejected first, which also blocks a plugin from
 * shadowing a core scope name to unlock it (plugin blueprint paths rank above
 * system:// in the merged stream).
 */
final class ConfigScopes
{
    /**
     * Config scopes the API handles with explicit, individually-guarded arms.
     * Custom scopes can never collide with these — the explicit arms win first.
     */
    public const CORE = ['system', 'site', 'media', 'security', 'scheduler', 'backups'];

    /**
     * Plugins whose settings decide what access accounts get or name a program
     * the server runs, so only an API super user may change them:
     *
     * - `api`: the API's own auth toggles, CORS and rate limits (GHSA-4pqv-2qj5-38fp)
     * - `admin2`: the admin itself
     * - `login` and its `login-*` providers: the groups and access that new,
     *   OAuth and LDAP accounts get, and the host password reset links use
     * - `email` and its `email-*` providers: the sendmail command runs in a shell
     * - `git-sync`: the git binary path runs in a shell
     */
    private const SUPER_WRITE_PLUGINS = ['api', 'admin2', 'login', 'email', 'git-sync'];

    /** Plugin name prefixes that belong to one of the families above. */
    private const SUPER_WRITE_PLUGIN_FAMILIES = ['login-', 'email-'];

    /**
     * True when $scope is a site- or extension-authored top-level config: the
     * cookbook custom-yaml recipe (`user://blueprints/config/<scope>.yaml`), an
     * environment override, or a third-party plugin/theme that ships
     * `blueprints/config/<scope>.yaml`.
     *
     * A valid custom scope is a flat slug (no slashes or dots — this also blocks
     * path traversal through the `/config/{scope:.+}` route) and is not one of
     * the explicitly-handled CORE scopes. Beyond that it must have at least one
     * blueprint provider OUTSIDE core's system:// tree and NONE inside it: the
     * first admits genuine custom tabs, the second keeps core-shipped system
     * blueprints (e.g. `streams.yaml`) locked and stops a plugin shadowing a
     * core scope name to make it writable.
     */
    public static function isCustom(Grav $grav, ?string $scope): bool
    {
        if ($scope === null || !preg_match('/^[a-z0-9][a-z0-9_-]*$/', $scope)) {
            return false;
        }

        if (in_array($scope, self::CORE, true)) {
            return false;
        }

        $locator = $grav['locator'];

        // Core ships a blueprint for this scope? Then it's never a generic
        // custom scope — this keeps core system blueprints (e.g. `streams`)
        // locked AND stops a plugin from shadowing a core scope name to make it
        // writable (plugin blueprint paths sit above system:// in the merged
        // stream, so without this guard a shadowing file would win the lookup).
        if ($locator->findResource('system://blueprints/config/' . $scope . '.yaml', true)) {
            return false;
        }

        // Otherwise it's custom iff a blueprint for it exists anywhere in the
        // merged stream: the cookbook recipe (user://blueprints/config), an
        // environment override, or a plugin/theme that ships
        // blueprints/config/<scope>.yaml. findResource() is existence-checked
        // and returns false when nothing provides it.
        return $locator->findResource('blueprints://config/' . $scope . '.yaml', true) !== false;
    }

    /**
     * True when $scope is a `plugins/<name>` scope that only an API super user
     * may write. See SUPER_WRITE_PLUGINS.
     */
    public static function isSuperWritePlugin(string $scope): bool
    {
        if (!str_starts_with($scope, 'plugins/')) {
            return false;
        }

        $name = substr($scope, 8);
        if (in_array($name, self::SUPER_WRITE_PLUGINS, true)) {
            return true;
        }
        foreach (self::SUPER_WRITE_PLUGIN_FAMILIES as $prefix) {
            if (str_starts_with($name, $prefix)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Path to the blueprints.yaml of the plugin or theme $scope names, or null
     * when the scope is not an extension (or ships no blueprint).
     *
     * Plugins and themes describe their config in their own blueprints.yaml,
     * which the `blueprints://` stream does not carry: asking Blueprints for
     * `plugins/<name>` yields an empty schema, so every caller that needs the
     * fields of an extension scope has to load this file instead.
     */
    public static function extensionBlueprintFile(Grav $grav, string $scope): ?string
    {
        $path = match (true) {
            str_starts_with($scope, 'plugins/') => $grav['locator']->findResource('plugin://' . substr($scope, 8)),
            str_starts_with($scope, 'themes/') => $grav['locator']->findResource('themes://' . substr($scope, 7)),
            default => null,
        };

        if (!is_string($path) || $path === '') {
            return null;
        }

        $file = $path . '/blueprints.yaml';

        return is_file($file) ? $file : null;
    }

    /**
     * The Blueprints key that describes $scope, or null when the scope has no
     * blueprint to load. Shared by every caller that needs the scope's field
     * definitions — form filtering, validation, and the blueprint-aware
     * merge/diff in {@see ConfigDiffer}.
     */
    public static function blueprintKey(Grav $grav, string $scope): ?string
    {
        return match (true) {
            in_array($scope, self::CORE, true) => 'config/' . $scope,
            str_starts_with($scope, 'plugins/') => 'plugins/' . substr($scope, 8),
            str_starts_with($scope, 'themes/') => 'themes/' . substr($scope, 7),
            self::isCustom($grav, $scope) => 'config/' . $scope,
            default => null,
        };
    }
}
