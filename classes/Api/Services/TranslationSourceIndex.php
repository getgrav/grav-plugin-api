<?php

declare(strict_types=1);

namespace Grav\Plugin\Api\Services;

use DirectoryIterator;
use Grav\Common\Grav;
use Grav\Common\Utils;
use Grav\Common\Yaml;
use RocketTheme\Toolbox\Event\Event;

/**
 * Provenance index for translation strings: which source shipped which key, in
 * which language, with what value.
 *
 * Grav's compiled `$grav['languages']` object is a single flattened merge with
 * no record of where anything came from, so nothing downstream can answer
 * "is this string the theme's, or did this site override it?". This service
 * rebuilds that attribution by walking each source's own language files:
 *
 *   - `system://languages/<lang>.yaml`                  → `system:core`
 *   - `user/plugins/<slug>/languages/<lang>.yaml`       → `plugin:<slug>`
 *   - `user/themes/<slug>/languages/<lang>.yaml`        → `theme:<slug>`
 *   - `user://languages/<lang>.yaml`                    → `user:overrides`
 *
 * Each source is also read in the single-file `languages.yaml` form (a
 * multi-language map keyed by code), which older plugins and themes still use.
 *
 * ## Contributed strings
 *
 * A plugin whose strings don't live in a language file (labels derived from
 * its own blueprints, say) adds them on `onApiTranslationSources`, see
 * {@see contributions()}. They join the plugin's own `plugin:<slug>`
 * provider (created when the plugin ships no language files) and rank exactly
 * like strings from that plugin's files: `shippedValue()`, `isKnownKey()`,
 * diff-only overrides and AI translation treat them the same. They never enter
 * `$grav['languages']`, so at runtime the plugin's own fallback text applies
 * until the site saves an override.
 *
 * ## Precedence
 *
 * The order in `PRECEDENCE` mirrors what actually happens at runtime, which is
 * not the order the stream definitions suggest. Compile-time merging
 * (`ConfigServiceProvider::languages()` → `CompiledBase::loadFiles()`) covers
 * only `languages://` and `plugins://`, giving user > system > plugins. Themes
 * are not in that scan at all — `Themes::loadLanguages()` merges them
 * separately at theme-init time, which is *after* the compiled object is built,
 * so a theme string beats `user/languages`. The site's own overrides only win
 * because {@see TranslationOverrideStore} re-merges them later still.
 *
 * `shippedValue()` deliberately excludes `user:overrides`, so callers can show
 * "what this would say if you hadn't changed it" next to the current value.
 *
 * Results are cached per language against a fingerprint of every scanned file's
 * mtime, so an edit to any language file invalidates the entry immediately.
 *
 * The provider list and the language file inventory are cached too, keyed on
 * {@see metaFingerprint()}: a stat-only signature of every extension's
 * blueprints and language files, the enabled flags, the active theme and the
 * core and site language folders. Without it every request re-parsed every
 * plugin's `blueprints.yaml` and `languages.yaml`, which was about half the
 * server time of `/translations`, `/sidebar/items` and every blueprint
 * endpoint. Use {@see shared()} so one request builds that state once, however
 * many controllers, traits and language codes ask for it.
 */
final class TranslationSourceIndex
{
    public const KIND_SYSTEM = 'system';
    public const KIND_PLUGIN = 'plugin';
    public const KIND_THEME = 'theme';
    public const KIND_USER = 'user';

    public const PROVIDER_SYSTEM = 'system:core';
    public const PROVIDER_USER = 'user:overrides';

    /**
     * Highest precedence last, matching the runtime merge order documented above.
     *
     * @var array<int, string>
     */
    private const PRECEDENCE = [self::KIND_PLUGIN, self::KIND_SYSTEM, self::KIND_USER, self::KIND_THEME];

    private const CACHE_TTL = 604800; // 7 days; entries are keyed by mtime fingerprint anyway

    /**
     * Bump when the shape of a cached index entry or the precedence rules change.
     * The fingerprint only covers the *files*, so without this a code change
     * would keep serving entries built by the previous logic.
     */
    private const CACHE_VERSION = 3;

    /** Fired once per request to collect strings that don't come from language files. */
    public const EVENT_SOURCES = 'onApiTranslationSources';

    /** A contributed key: uppercase, dotted, like `FLEX_BOOKS.TITLE`. */
    private const CONTRIBUTED_KEY = '/^[A-Z][A-Z0-9_]*(?:\.[A-Z0-9_]+)+$/';

    /** A contributed language code: `fr`, `pt-BR`, `zh_Hant`. */
    private const CONTRIBUTED_LANG = '/^[a-zA-Z]{2,3}(?:[-_][a-zA-Z0-9]{2,8})*$/';

    /** @var \WeakMap<Grav, self>|null */
    private static ?\WeakMap $shared = null;

    /** Stands in for the file name of contributed strings in the file inventory. */
    private const CONTRIBUTED_FILE = 'contributed:';

    /** @var array<string, array<string, array{value: string, owner: string, providers: array<int, string>}>> */
    private array $indexCache = [];

    /**
     * Providers without their display label, which only the translations editor
     * reads and which costs a blueprints.yaml parse per extension to build.
     *
     * @var array<string, array{id: string, kind: string, slug: string, enabled: bool, path: string}>|null
     */
    private ?array $providerCache = null;

    /** @var array<string, string>|null provider id => display label */
    private ?array $labelCache = null;

    /** @var array<string, array<int, array{provider: string, file: string, lang_key: string|null}>>|null */
    private ?array $fileMapCache = null;

    private ?string $metaFingerprint = null;

    /** @var array<string, string> lang => fingerprint of that language's files */
    private array $languageFingerprints = [];

    /** @var array<string, array<string, string>> stream => slug => absolute path */
    private array $extensionDirs = [];

    /**
     * What `onApiTranslationSources` listeners handed in, validated but with
     * the strings not read yet: provider id => fingerprints and string sources.
     *
     * @var array<string, array{fingerprints: array<int, string>, strings: array<int, mixed>}>|null
     */
    private ?array $contributions = null;

    /** @var array<string, array<string, array<string, string>>>|null provider id => lang => key => value */
    private ?array $contributedCache = null;

    public function __construct(private readonly Grav $grav)
    {
    }

    /**
     * The request-wide instance for a Grav container.
     *
     * Everything this class memoizes is per request, so separate instances only
     * repeat the same work: the translations endpoint used to build one per
     * language code in the chain, and the label resolver one per label. Keyed
     * weakly on the container so a reset container (tests) gets a fresh one.
     */
    public static function shared(Grav $grav): self
    {
        self::$shared ??= new \WeakMap();

        return self::$shared[$grav] ??= new self($grav);
    }

    /**
     * Every source that contributes at least one language file, keyed by provider id.
     *
     * @return array<string, array{id: string, kind: string, slug: string, label: string, enabled: bool, path: string}>
     */
    public function providers(): array
    {
        $labels = $this->labels();
        $providers = [];
        foreach ($this->providerIndex() as $id => $provider) {
            $providers[$id] = [
                'id' => $provider['id'],
                'kind' => $provider['kind'],
                'slug' => $provider['slug'],
                'label' => $labels[$id] ?? $provider['slug'],
                'enabled' => $provider['enabled'],
                'path' => $provider['path'],
            ];
        }

        return $providers;
    }

    /**
     * Whether a provider counts as enabled: an enabled plugin, the active theme,
     * or core and the site's own overrides. Unknown providers count as enabled,
     * so a key is never dropped on a guess.
     */
    public function isProviderEnabled(string $providerId): bool
    {
        return $this->providerIndex()[$providerId]['enabled'] ?? true;
    }

    /**
     * Stat-only signature of everything the provider list and the file
     * inventory are built from: each extension's folder, `blueprints.yaml`,
     * `languages/` folder and `languages.yaml` mtimes, its enabled flag, the
     * active theme, and the core and site language folders. A folder's mtime
     * moves when a file inside it is added, removed or renamed, which is what
     * changes the inventory; edits to existing files are covered per language
     * by {@see languageFingerprint()}.
     */
    public function metaFingerprint(): string
    {
        if ($this->metaFingerprint !== null) {
            return $this->metaFingerprint;
        }

        $config = $this->grav['config'];
        $parts = [self::CACHE_VERSION, 'theme=' . (string) $config->get('system.pages.theme', '')];

        foreach (['plugins://', 'themes://'] as $stream) {
            foreach ($this->scanExtensionDirs($stream) as $slug => $dir) {
                $parts[] = $stream . $slug . '=' . $dir
                    . ':' . (@filemtime("{$dir}/blueprints.yaml") ?: 0)
                    . ':' . (@filemtime("{$dir}/languages") ?: 0)
                    . ':' . (@filemtime("{$dir}/languages.yaml") ?: 0)
                    . ':' . (int) (bool) $config->get("plugins.{$slug}.enabled", false);
            }
        }

        foreach (['system://languages', 'user://languages'] as $stream) {
            foreach ((array) $this->grav['locator']->findResources($stream) as $path) {
                $parts[] = $stream . '=' . $path . ':' . (is_dir($path) ? (@filemtime($path) ?: 0) : 'none');
            }
        }

        // Contributed strings have no file to stat: each contribution's own
        // fingerprint stands in for it, so the meta entry, and with it every
        // per-language fingerprint, changes when the contributor says so.
        foreach ($this->contributions() as $id => $contribution) {
            $parts[] = 'contributed:' . $id . '=' . implode(',', $contribution['fingerprints']);
        }

        return $this->metaFingerprint = md5(implode('|', $parts));
    }

    /**
     * Signature of one language: the provider inventory plus the mtime of every
     * file that ships strings in it. Changes whenever any string in that
     * language can have changed, so it is safe to key derived results on it.
     */
    public function languageFingerprint(string $lang): string
    {
        return $this->languageFingerprints[$lang] ??= md5(
            self::CACHE_VERSION . '|' . $lang . '|' . $this->metaFingerprint() . '|' . $this->fingerprint($this->fileMap()[$lang] ?? [])
        );
    }

    /**
     * Providers without labels, from the Grav cache when the fingerprint still
     * matches.
     *
     * @return array<string, array{id: string, kind: string, slug: string, enabled: bool, path: string}>
     */
    private function providerIndex(): array
    {
        if ($this->providerCache === null) {
            $this->loadMeta();
        }

        return $this->providerCache;
    }

    /**
     * Fill the provider list and the file inventory, from the cache or by
     * walking the extension folders.
     */
    private function loadMeta(): void
    {
        $cache = $this->grav['cache'];
        $cacheKey = 'api-i18n-meta-' . $this->metaFingerprint();
        $cached = $cache->fetch($cacheKey);
        if (is_array($cached) && is_array($cached['providers'] ?? null) && is_array($cached['files'] ?? null)) {
            $this->providerCache = $cached['providers'];
            $this->fileMapCache = $cached['files'];
            // An entry without contributed strings (written before there were any) still holds a good inventory:
            // the strings then come from this request's contributions, which the cache key already covers.
            $this->contributedCache = is_array($cached['contributed'] ?? null) ? $cached['contributed'] : null;

            return;
        }

        $this->providerCache = $this->buildProviders();
        $this->fileMapCache = $this->buildFileMap($this->providerCache);

        $cache->save($cacheKey, [
            'providers' => $this->providerCache,
            'files' => $this->fileMapCache,
            'contributed' => $this->contributedStrings(),
        ], self::CACHE_TTL);
    }

    /**
     * @return array<string, array{id: string, kind: string, slug: string, enabled: bool, path: string}>
     */
    private function buildProviders(): array
    {
        $locator = $this->grav['locator'];
        $config = $this->grav['config'];
        $providers = [];

        foreach ((array) $locator->findResources('system://languages') as $path) {
            if (is_dir($path)) {
                $providers[self::PROVIDER_SYSTEM] = [
                    'id' => self::PROVIDER_SYSTEM,
                    'kind' => self::KIND_SYSTEM,
                    'slug' => 'core',
                    'enabled' => true,
                    'path' => $path,
                ];
                break;
            }
        }

        foreach ($this->scanExtensionDirs('plugins://') as $slug => $dir) {
            if (!$this->hasLanguageFiles($dir)) {
                continue;
            }
            $providers["plugin:{$slug}"] = [
                'id' => "plugin:{$slug}",
                'kind' => self::KIND_PLUGIN,
                'slug' => $slug,
                'enabled' => (bool) $config->get("plugins.{$slug}.enabled", false),
                'path' => $dir,
            ];
        }

        // A plugin that contributes strings but ships no language file gets
        // its provider here, so the panel lists it like any other plugin.
        $pluginDirs = $this->scanExtensionDirs('plugins://');
        foreach (array_keys($this->contributedStrings()) as $id) {
            $slug = substr($id, strlen('plugin:'));
            if (!isset($providers[$id]) && isset($pluginDirs[$slug])) {
                $providers[$id] = [
                    'id' => $id,
                    'kind' => self::KIND_PLUGIN,
                    'slug' => $slug,
                    'enabled' => (bool) $config->get("plugins.{$slug}.enabled", false),
                    'path' => $pluginDirs[$slug],
                ];
            }
        }

        $activeTheme = (string) $config->get('system.pages.theme', '');
        foreach ($this->scanExtensionDirs('themes://') as $slug => $dir) {
            if (!$this->hasLanguageFiles($dir)) {
                continue;
            }
            $providers["theme:{$slug}"] = [
                'id' => "theme:{$slug}",
                'kind' => self::KIND_THEME,
                'slug' => $slug,
                'enabled' => $slug === $activeTheme,
                'path' => $dir,
            ];
        }

        foreach ((array) $locator->findResources('user://languages') as $path) {
            if (is_dir($path)) {
                $providers[self::PROVIDER_USER] = [
                    'id' => self::PROVIDER_USER,
                    'kind' => self::KIND_USER,
                    'slug' => 'overrides',
                    'enabled' => true,
                    'path' => $path,
                ];
                break;
            }
        }

        return $providers;
    }

    /**
     * Display label per provider. Only the translations editor shows these, so
     * they are resolved on first use and cached apart from the provider list.
     *
     * @return array<string, string>
     */
    private function labels(): array
    {
        if ($this->labelCache !== null) {
            return $this->labelCache;
        }

        $cache = $this->grav['cache'];
        $cacheKey = 'api-i18n-labels-' . $this->metaFingerprint();
        $cached = $cache->fetch($cacheKey);
        if (is_array($cached)) {
            return $this->labelCache = $cached;
        }

        $labels = [];
        foreach ($this->providerIndex() as $id => $provider) {
            $labels[$id] = match ($provider['kind']) {
                self::KIND_SYSTEM => 'Grav Core',
                self::KIND_USER => 'This Site',
                default => $this->extensionLabel($provider['path'], $provider['slug']),
            };
        }

        $cache->save($cacheKey, $labels, self::CACHE_TTL);

        return $this->labelCache = $labels;
    }

    /**
     * Language codes any source ships a file for.
     *
     * Codes are returned exactly as they appear on disk. Grav core, plugins and
     * themes use short codes (`en`, `fr`); admin2 uses BCP 47 (`en-US`,
     * `fr-FR`). Both are real, separate top-level keys in the compiled language
     * set, so neither is normalized away here.
     *
     * @return array<int, string>
     */
    public function languages(): array
    {
        $langs = array_keys($this->fileMap());
        sort($langs);

        return $langs;
    }

    /**
     * Attribution for one language: key => shipped value, owning provider, and
     * every provider that contributes the key.
     *
     * The `value` is the winning value under {@see PRECEDENCE}, and `owner` the
     * provider it came from. `providers` is ordered lowest to highest precedence.
     *
     * @return array<string, array{value: string, owner: string, providers: array<int, string>}>
     */
    public function index(string $lang): array
    {
        if (isset($this->indexCache[$lang])) {
            return $this->indexCache[$lang];
        }

        $sources = $this->fileMap()[$lang] ?? [];
        if ($sources === []) {
            return $this->indexCache[$lang] = [];
        }

        // Keyed on the provider inventory as well as the files: the sort below
        // ranks by enabled state, so enabling a plugin or switching theme changes
        // which source wins even though no language file moved.
        $cache = $this->grav['cache'];
        $cacheKey = 'api-i18n-index-' . $this->languageFingerprint($lang);
        $cached = $cache->fetch($cacheKey);
        if (is_array($cached)) {
            return $this->indexCache[$lang] = $cached;
        }

        $providers = $this->providerIndex();
        $index = [];

        // Sort sources so that higher-precedence ones are applied last, and a
        // source's own value simply overwrites what came before it.
        //
        // Enabled-ness outranks kind. Only the *active* theme's languages are
        // merged at runtime (`Themes::loadLanguages()` reads `theme://languages`,
        // which resolves to the active theme alone) and a disabled plugin's
        // strings are filtered out of the dictionary downstream — so an inactive
        // theme must never win the value, even though it outranks plugins by kind.
        // Disabled sources stay in the index because callers need to know they
        // contribute the key at all; they just lose every precedence contest.
        usort($sources, function (array $a, array $b) use ($providers): int {
            $rank = static function (array $source) use ($providers): array {
                $provider = $providers[$source['provider']] ?? null;
                $kindRank = array_search($provider['kind'] ?? '', self::PRECEDENCE, true);

                return [(int) ($provider['enabled'] ?? false), $kindRank === false ? -1 : $kindRank];
            };

            return $rank($a) <=> $rank($b);
        });

        foreach ($sources as $source) {
            foreach ($this->readSource($source, $lang) as $key => $value) {
                if (isset($index[$key])) {
                    $index[$key]['value'] = $value;
                    $index[$key]['owner'] = $source['provider'];
                    if (!in_array($source['provider'], $index[$key]['providers'], true)) {
                        $index[$key]['providers'][] = $source['provider'];
                    }
                    continue;
                }

                $index[$key] = [
                    'value' => $value,
                    'owner' => $source['provider'],
                    'providers' => [$source['provider']],
                ];
            }
        }

        $cache->save($cacheKey, $index, self::CACHE_TTL);

        return $this->indexCache[$lang] = $index;
    }

    /**
     * The value a key would have without this site's overrides, or null if no
     * source other than `user:overrides` ships it.
     */
    public function shippedValue(string $key, string $lang): ?string
    {
        $entry = $this->index($lang)[$key] ?? null;
        if ($entry === null) {
            return null;
        }

        if ($entry['owner'] !== self::PROVIDER_USER) {
            return $entry['value'];
        }

        // The site overrode it in the compile-time file as well; fall back to the
        // highest-precedence provider that isn't us.
        $others = array_values(array_filter(
            $entry['providers'],
            static fn(string $id): bool => $id !== self::PROVIDER_USER
        ));

        return $others === [] ? null : $this->valueFromProvider($key, $lang, end($others));
    }

    /**
     * Keys a given provider contributes for a language, as key => value.
     *
     * @return array<string, string>
     */
    public function keysForProvider(string $providerId, string $lang): array
    {
        $out = [];
        foreach ($this->fileMap()[$lang] ?? [] as $source) {
            if ($source['provider'] !== $providerId || $this->isContributed($source)) {
                continue;
            }
            $out += $this->readFile($source['file'], $source['lang_key']);
        }

        // The provider's own files win a key they also define, as in index().
        return $out + ($this->contributedStrings()[$providerId][$lang] ?? []);
    }

    /**
     * Every key any source ships in any language — the universe a "missing in
     * &lt;lang&gt;" check is measured against.
     *
     * @return array<int, string>
     */
    public function allKeys(?string $sourceLang = null): array
    {
        if ($sourceLang !== null) {
            return array_keys($this->index($sourceLang));
        }

        $keys = [];
        foreach ($this->languages() as $lang) {
            $keys += $this->index($lang);
        }

        return array_keys($keys);
    }

    /**
     * True if no source ships this key in any language — i.e. an override for it
     * is almost certainly a typo.
     */
    public function isKnownKey(string $key, ?string $sourceLang = null): bool
    {
        foreach ($sourceLang !== null ? [$sourceLang] : $this->languages() as $lang) {
            $entry = $this->index($lang)[$key] ?? null;
            if ($entry === null) {
                continue;
            }
            // An override-only key is not evidence that anything ships it.
            if ($entry['providers'] !== [self::PROVIDER_USER]) {
                return true;
            }
        }

        return false;
    }

    /**
     * Namespaces (first dot-notation segment) a provider contributes, with counts.
     *
     * @return array<string, int>
     */
    public function namespacesForProvider(string $providerId, string $lang): array
    {
        $namespaces = [];
        foreach (array_keys($this->keysForProvider($providerId, $lang)) as $key) {
            $ns = strpos($key, '.') === false ? $key : substr($key, 0, strpos($key, '.'));
            $namespaces[$ns] = ($namespaces[$ns] ?? 0) + 1;
        }
        ksort($namespaces);

        return $namespaces;
    }

    /**
     * Drop memoized state so a write is reflected without a new request.
     */
    public function flush(): void
    {
        $this->indexCache = [];
        $this->providerCache = null;
        $this->labelCache = null;
        $this->fileMapCache = null;
        $this->metaFingerprint = null;
        $this->languageFingerprints = [];
        $this->extensionDirs = [];
        $this->contributions = null;
        $this->contributedCache = null;
        // A write earlier in this request must be visible to the mtime checks.
        clearstatcache();
    }

    /**
     * Language file inventory: lang => list of {provider, file, lang_key}.
     *
     * `lang_key` is null for a per-language file and the language code for the
     * single-file `languages.yaml` form, where the language is a top-level key.
     *
     * @return array<string, array<int, array{provider: string, file: string, lang_key: string|null}>>
     */
    private function fileMap(): array
    {
        if ($this->fileMapCache === null) {
            $this->loadMeta();
        }

        return $this->fileMapCache;
    }

    /**
     * @param array<string, array{id: string, kind: string, slug: string, enabled: bool, path: string}> $providers
     * @return array<string, array<int, array{provider: string, file: string, lang_key: string|null}>>
     */
    private function buildFileMap(array $providers): array
    {
        $map = [];

        $contributed = $this->contributedStrings();

        foreach ($providers as $id => $provider) {
            // Contributed strings come first, so the provider's own files,
            // applied after them, win a key both define.
            foreach ($contributed[$id] ?? [] as $lang => $strings) {
                if ($strings !== []) {
                    $map[$lang][] = ['provider' => $id, 'file' => self::CONTRIBUTED_FILE . $id, 'lang_key' => null];
                }
            }

            $base = $provider['path'];
            // The system and user providers point at the languages folder itself;
            // plugins and themes point at the extension root.
            $langDir = in_array($provider['kind'], [self::KIND_SYSTEM, self::KIND_USER], true)
                ? $base
                : "{$base}/languages";

            if (is_dir($langDir)) {
                foreach (new DirectoryIterator($langDir) as $file) {
                    if ($file->isDot() || $file->isDir() || $file->getExtension() !== 'yaml') {
                        continue;
                    }
                    $lang = $file->getBasename('.yaml');
                    $map[$lang][] = ['provider' => $id, 'file' => $file->getPathname(), 'lang_key' => null];
                }
            }

            // The single-file multi-language form only exists for plugins and
            // themes; core and `user://languages` are per-language files only.
            $single = "{$base}/languages.yaml";

            if (!in_array($provider['kind'], [self::KIND_SYSTEM, self::KIND_USER], true) && is_file($single)) {
                $data = $this->safeParseYaml($single);
                foreach (is_array($data) ? array_keys($data) : [] as $lang) {
                    if (is_string($lang) && is_array($data[$lang])) {
                        $map[$lang][] = ['provider' => $id, 'file' => $single, 'lang_key' => $lang];
                    }
                }
            }
        }

        return $map;
    }

    /**
     * Key => value for one entry of the file inventory: a language file, or
     * the strings a plugin contributed for that language.
     *
     * @param array{provider: string, file: string, lang_key: string|null} $source
     * @return array<string, string>
     */
    private function readSource(array $source, string $lang): array
    {
        if ($this->isContributed($source)) {
            return $this->contributedStrings()[$source['provider']][$lang] ?? [];
        }

        return $this->readFile($source['file'], $source['lang_key']);
    }

    /**
     * @param array{provider: string, file: string, lang_key: string|null} $source
     */
    private function isContributed(array $source): bool
    {
        return str_starts_with($source['file'], self::CONTRIBUTED_FILE);
    }

    /**
     * Strings that plugins add on `onApiTranslationSources`, for providers that
     * don't (only) ship them in language files.
     *
     * A listener appends one entry per provider to the event's `contributions`:
     *
     *     $list = $event['contributions'];
     *     $list[] = [
     *         'provider' => 'plugin:my-plugin',     // the plugin's own provider id
     *         'fingerprint' => $fingerprint,        // changes whenever the strings can have changed
     *         'strings' => ['en' => ['MY_PLUGIN.SOME.KEY' => 'Some text']],
     *     ];
     *     $event['contributions'] = $list;
     *
     * The event fires on every request that reads the index, so keep the
     * fingerprint cheap (file mtimes, not file contents). `strings` may be a
     * callable returning that array: it is called only when the cached index
     * is stale.
     *
     * Entries are checked: the provider has to be `plugin:<slug>` of an
     * installed plugin, the fingerprint a string, keys uppercase dotted
     * (`FLEX_BOOKS.TITLE`), values non-empty strings. Anything else is dropped.
     *
     * @return array<string, array{fingerprints: array<int, string>, strings: array<int, mixed>}>
     */
    public function contributions(): array
    {
        if ($this->contributions !== null) {
            return $this->contributions;
        }

        $this->contributions = [];
        try {
            if (!isset($this->grav['events'])) {
                return $this->contributions;
            }
            $event = new Event(['contributions' => []]);
            $this->grav['events']->dispatch($event, self::EVENT_SOURCES);
            $entries = $event['contributions'];
        } catch (\Throwable) {
            return $this->contributions;
        }

        $plugins = $this->scanExtensionDirs('plugins://');
        foreach (is_array($entries) ? $entries : [] as $entry) {
            $id = is_array($entry) ? ($entry['provider'] ?? null) : null;
            $fingerprint = is_array($entry) ? ($entry['fingerprint'] ?? null) : null;
            $strings = is_array($entry) ? ($entry['strings'] ?? null) : null;
            if (!is_string($id) || !preg_match('/^plugin:([a-z0-9][a-z0-9_-]*)$/i', $id, $m) || !isset($plugins[$m[1]])) {
                continue;
            }
            if (!is_string($fingerprint) || !(is_array($strings) || is_callable($strings))) {
                continue;
            }

            $this->contributions[$id]['fingerprints'][] = $fingerprint;
            $this->contributions[$id]['strings'][] = $strings;
        }
        ksort($this->contributions);

        return $this->contributions;
    }

    /**
     * The contributed strings, checked: provider id => lang => key => value.
     *
     * @return array<string, array<string, array<string, string>>>
     */
    private function contributedStrings(): array
    {
        if ($this->contributedCache !== null) {
            return $this->contributedCache;
        }

        $out = [];
        foreach ($this->contributions() as $id => $contribution) {
            foreach ($contribution['strings'] as $strings) {
                if (is_callable($strings)) {
                    try {
                        $strings = $strings();
                    } catch (\Throwable) {
                        continue;
                    }
                }
                foreach (is_array($strings) ? $strings : [] as $lang => $values) {
                    if (!is_string($lang) || !preg_match(self::CONTRIBUTED_LANG, $lang) || !is_array($values)) {
                        continue;
                    }
                    foreach ($values as $key => $value) {
                        if (is_string($key) && preg_match(self::CONTRIBUTED_KEY, $key) && is_string($value) && $value !== '') {
                            $out[$id][$lang][$key] = $value;
                        }
                    }
                }
            }
        }

        return $this->contributedCache = $out;
    }

    /**
     * Flat dot-notation key => value for one language file.
     *
     * Only scalar leaves are kept. A lang file that nests a list under a key
     * flattens to numeric segments, which no translation lookup would ever hit.
     *
     * @param string|null $langKey Top-level language key for the single-file form, null for per-language files.
     * @return array<string, string>
     */
    private function readFile(string $file, ?string $langKey): array
    {
        $data = $this->safeParseYaml($file);
        if (!is_array($data)) {
            return [];
        }

        if ($langKey !== null) {
            $data = $data[$langKey] ?? null;
            if (!is_array($data)) {
                return [];
            }
        }

        $out = [];
        foreach (Utils::arrayFlattenDotNotation($data) as $key => $value) {
            if (is_string($key) && (is_string($value) || is_numeric($value))) {
                $out[$key] = (string) $value;
            }
        }

        return $out;
    }

    /**
     * Value of a key as shipped by one specific provider.
     */
    private function valueFromProvider(string $key, string $lang, string $providerId): ?string
    {
        return $this->keysForProvider($providerId, $lang)[$key] ?? null;
    }

    /**
     * @param array<int, array{provider: string, file: string, lang_key: string|null}> $sources
     */
    private function fingerprint(array $sources): string
    {
        $parts = [];
        foreach ($sources as $source) {
            // Contributed strings have no file; their fingerprint is part of metaFingerprint().
            $parts[] = $source['file'] . ':' . ($this->isContributed($source) ? 0 : (@filemtime($source['file']) ?: 0));
        }
        sort($parts);

        return md5(implode('|', $parts));
    }

    /**
     * Extension slug => absolute path, across every resolved stream location.
     *
     * @return array<string, string>
     */
    private function scanExtensionDirs(string $stream): array
    {
        if (isset($this->extensionDirs[$stream])) {
            return $this->extensionDirs[$stream];
        }

        $dirs = [];
        foreach ((array) $this->grav['locator']->findResources($stream) as $path) {
            if (!is_dir($path)) {
                continue;
            }
            foreach (new DirectoryIterator($path) as $dir) {
                if ($dir->isDot() || !$dir->isDir()) {
                    continue;
                }
                // First stream location wins, matching locator precedence.
                $dirs[$dir->getFilename()] ??= $dir->getPathname();
            }
        }
        ksort($dirs);

        return $this->extensionDirs[$stream] = $dirs;
    }

    private function hasLanguageFiles(string $dir): bool
    {
        return is_dir("{$dir}/languages") || is_file("{$dir}/languages.yaml");
    }

    /**
     * Human-readable name from the extension's blueprints, falling back to the slug.
     */
    private function extensionLabel(string $dir, string $slug): string
    {
        $blueprint = "{$dir}/blueprints.yaml";
        if (is_file($blueprint)) {
            $data = $this->safeParseYaml($blueprint);
            $name = is_array($data) ? ($data['name'] ?? null) : null;
            if (is_string($name) && $name !== '') {
                return $name;
            }
        }

        return ucwords(str_replace('-', ' ', $slug));
    }

    private function safeParseYaml(string $file): mixed
    {
        try {
            return Yaml::parse(file_get_contents($file) ?: '');
        } catch (\Throwable) {
            return null;
        }
    }
}
