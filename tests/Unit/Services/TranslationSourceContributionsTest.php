<?php

declare(strict_types=1);

namespace Grav\Plugin\Api\Tests\Unit\Services;

use Grav\Common\Grav;
use Grav\Common\Yaml;
use Grav\Plugin\Api\Services\TranslationOverrideStore;
use Grav\Plugin\Api\Services\TranslationSourceIndex;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RocketTheme\Toolbox\Event\Event;
use Symfony\Component\EventDispatcher\EventDispatcher;

/**
 * Strings a plugin adds on `onApiTranslationSources`: they join the plugin's own provider and rank like its files.
 */
#[CoversClass(TranslationSourceIndex::class)]
class TranslationSourceContributionsTest extends TestCase
{
    private string $tmp = '';

    /** @var array<string, bool> */
    private array $enabledPlugins = [];

    /** @var list<array<string, mixed>> What the listener hands in. */
    private array $contributions = [];

    private int $calls = 0;

    protected function setUp(): void
    {
        $this->tmp = sys_get_temp_dir() . '/grav-i18ncontrib-' . bin2hex(random_bytes(4));
        foreach (['system/languages', 'user/languages', 'user/plugins', 'user/themes', 'cache/compiled/languages'] as $dir) {
            mkdir($this->tmp . '/' . $dir, 0777, true);
        }
    }

    protected function tearDown(): void
    {
        I18nTestFixture::rrmdir($this->tmp);
        Grav::resetInstance();
    }

    #[Test]
    public function contributed_strings_merge_into_the_plugins_existing_provider(): void
    {
        $this->writePlugin('flex-objects', ['PLUGIN_FLEX_OBJECTS' => ['TITLE' => 'Flex Objects']]);
        $this->contribute('plugin:flex-objects', 'v1', ['en' => [
            'FLEX_BOOKS.TITLE' => 'Books',
            'FLEX_BOOKS.FIELDS.TITLE.LABEL' => 'Title',
            'FLEX_AUTHORS.TITLE' => 'Authors',
        ]]);

        $index = $this->index();
        $en = $index->index('en');

        $this->assertSame('Books', $en['FLEX_BOOKS.TITLE']['value']);
        $this->assertSame('plugin:flex-objects', $en['FLEX_BOOKS.TITLE']['owner']);
        $this->assertSame(['plugin:flex-objects'], $en['FLEX_BOOKS.TITLE']['providers']);
        $this->assertSame(
            ['FLEX_AUTHORS' => 1, 'FLEX_BOOKS' => 2, 'PLUGIN_FLEX_OBJECTS' => 1],
            $index->namespacesForProvider('plugin:flex-objects', 'en'),
            'each collection is a namespace of the plugin'
        );
        $this->assertSame('Books', $index->shippedValue('FLEX_BOOKS.TITLE', 'en'));
        $this->assertTrue($index->isKnownKey('FLEX_BOOKS.TITLE'));
        $this->assertCount(1, array_filter(array_keys($index->providers()), static fn(string $id): bool => $id === 'plugin:flex-objects'));
    }

    #[Test]
    public function a_plugin_without_language_files_gets_a_provider(): void
    {
        $this->makeDir($this->tmp . '/user/plugins/library');
        file_put_contents($this->tmp . '/user/plugins/library/blueprints.yaml', "name: Library\n");
        $this->enabledPlugins['library'] = true;
        $this->contribute('plugin:library', 'v1', ['en' => ['FLEX_BOOKS.TITLE' => 'Books']]);

        $index = $this->index();
        $providers = $index->providers();

        $this->assertArrayHasKey('plugin:library', $providers);
        $this->assertSame('plugin', $providers['plugin:library']['kind']);
        $this->assertSame('Library', $providers['plugin:library']['label']);
        $this->assertTrue($providers['plugin:library']['enabled']);
        $this->assertSame(['FLEX_BOOKS.TITLE' => 'Books'], $index->keysForProvider('plugin:library', 'en'));
        $this->assertContains('en', $index->languages());
    }

    #[Test]
    public function the_plugins_own_files_win_a_key_both_define(): void
    {
        $this->writePlugin('flex-objects', ['FLEX_BOOKS' => ['TITLE' => 'From the file']]);
        $this->contribute('plugin:flex-objects', 'v1', ['en' => ['FLEX_BOOKS.TITLE' => 'Contributed']]);

        $index = $this->index();

        $this->assertSame('From the file', $index->index('en')['FLEX_BOOKS.TITLE']['value']);
        $this->assertSame('From the file', $index->keysForProvider('plugin:flex-objects', 'en')['FLEX_BOOKS.TITLE']);
    }

    #[Test]
    public function invalid_contributions_are_dropped(): void
    {
        $this->writePlugin('flex-objects', ['PLUGIN_FLEX_OBJECTS' => ['TITLE' => 'Flex Objects']]);
        $this->contribute('theme:quark', 'v1', ['en' => ['THEME_QUARK.X' => 'theme ids are not accepted']]);
        $this->contribute('plugin:not-installed', 'v1', ['en' => ['NOT.INSTALLED' => 'no such plugin']]);
        $this->contribute('user:overrides', 'v1', ['en' => ['USER.X' => 'no']]);
        $this->contributions[] = ['provider' => 'plugin:flex-objects', 'strings' => ['en' => ['NO.FINGERPRINT' => 'x']]];
        $this->contributions[] = 'not an array';
        $this->contribute('plugin:flex-objects', 'v1', [
            'en' => [
                'FLEX_BOOKS.TITLE' => 'Books',
                'lowercase.key' => 'x',
                'NODOT' => 'x',
                'FLEX_BOOKS.EMPTY' => '',
                'FLEX_BOOKS.NUMBER' => 42,
                'FLEX_BOOKS.LIST' => ['a'],
                0 => 'numeric key',
            ],
            '../etc' => ['FLEX_BAD.LANG' => 'x'],
            'fr' => 'not a map',
        ]);

        $index = $this->index();

        $this->assertSame(['plugin:flex-objects'], array_keys($index->contributions()));
        $this->assertSame(
            ['FLEX_BOOKS.TITLE' => 'Books', 'PLUGIN_FLEX_OBJECTS.TITLE' => 'Flex Objects'],
            $this->sorted($index->keysForProvider('plugin:flex-objects', 'en'))
        );
        $this->assertSame(['en'], $index->languages());
        $this->assertArrayNotHasKey('theme:quark', $index->providers());
        $this->assertArrayNotHasKey('plugin:not-installed', $index->providers());
    }

    #[Test]
    public function the_fingerprint_invalidates_the_cached_index(): void
    {
        $this->writePlugin('flex-objects', ['PLUGIN_FLEX_OBJECTS' => ['TITLE' => 'Flex Objects']]);
        $cache = new I18nMemoryCache();
        $this->contributeLazily('v1', 'Books');

        $first = $this->index($cache);
        $meta = $first->metaFingerprint();
        $lang = $first->languageFingerprint('en');
        $this->assertSame('Books', $first->index('en')['FLEX_BOOKS.TITLE']['value']);
        $this->assertSame(1, $this->calls);

        // Same fingerprint: the next request reads the cache and never builds the strings.
        $this->contributions = [];
        $this->contributeLazily('v1', 'Changed without a new fingerprint');
        $second = $this->index($cache);
        $this->assertSame('Books', $second->index('en')['FLEX_BOOKS.TITLE']['value']);
        $this->assertSame(1, $this->calls, 'the strings callable runs only when the cache is stale');

        // A new fingerprint (an edited blueprint) rebuilds.
        $this->contributions = [];
        $this->contributeLazily('v2', 'Library');
        $third = $this->index($cache);
        $this->assertNotSame($meta, $third->metaFingerprint());
        $this->assertNotSame($lang, $third->languageFingerprint('en'));
        $this->assertSame('Library', $third->index('en')['FLEX_BOOKS.TITLE']['value']);
        $this->assertSame(2, $this->calls);
    }

    #[Test]
    public function an_override_equal_to_the_contributed_text_is_reverted(): void
    {
        $this->writePlugin('flex-objects', ['PLUGIN_FLEX_OBJECTS' => ['TITLE' => 'Flex Objects']]);
        $this->contribute('plugin:flex-objects', 'v1', ['en' => ['FLEX_BOOKS.TITLE' => 'Books']]);
        $store = $this->store();

        $written = $store->patch('fr', ['FLEX_BOOKS.TITLE' => 'Livres']);
        $this->assertSame(['FLEX_BOOKS.TITLE' => 'Livres'], $written['written']);
        $this->assertSame([], $written['unknown'] ?? [], 'a contributed key is a known key');

        $store->patch('en', ['FLEX_BOOKS.TITLE' => 'Library']);
        $reverted = $store->patch('en', ['FLEX_BOOKS.TITLE' => 'Books']);
        $this->assertSame(['FLEX_BOOKS.TITLE'], $reverted['reverted']);
        $this->assertSame([], $store->overrides('en'));
        $this->assertSame(['FLEX_BOOKS.TITLE' => 'Livres'], $store->overrides('fr'));
    }

    #[Test]
    public function no_event_dispatcher_means_no_contributions(): void
    {
        $this->writePlugin('flex-objects', ['PLUGIN_FLEX_OBJECTS' => ['TITLE' => 'Flex Objects']]);
        Grav::resetInstance();
        $grav = Grav::instance();
        $grav['locator'] = new I18nFakeLocator($this->tmp);
        $grav['config'] = new I18nFakeConfig($this->enabledPlugins, '');
        $grav['cache'] = new I18nFakeCache();

        $index = new TranslationSourceIndex($grav);

        $this->assertSame([], $index->contributions());
        $this->assertSame(['PLUGIN_FLEX_OBJECTS.TITLE'], array_keys($index->index('en')));
    }

    // ─── fixture helpers ──────────────────────────────────────────────

    private function index(?object $cache = null): TranslationSourceIndex
    {
        return new TranslationSourceIndex($this->grav($cache));
    }

    private function store(): TranslationOverrideStore
    {
        $grav = $this->grav();
        $grav['setup'] = new I18nFakeSetup('localhost');
        $grav['language'] = new I18nFakeLanguage('en');
        $grav['languages'] = new I18nFakeLanguages();

        return new TranslationOverrideStore($grav, new TranslationSourceIndex($grav));
    }

    private function grav(?object $cache = null): Grav
    {
        Grav::resetInstance();
        $grav = Grav::instance();
        $grav['locator'] = new I18nFakeLocator($this->tmp);
        $grav['config'] = new I18nFakeConfig($this->enabledPlugins, '', ['system.languages.default_lang' => 'en']);
        $grav['cache'] = $cache ?? new I18nFakeCache();

        $events = new EventDispatcher();
        $events->addListener(TranslationSourceIndex::EVENT_SOURCES, function (Event $event): void {
            $list = $event['contributions'];
            foreach ($this->contributions as $contribution) {
                $list[] = $contribution;
            }
            $event['contributions'] = $list;
        });
        $grav['events'] = $events;

        return $grav;
    }

    /** @param array<mixed> $strings */
    private function contribute(string $provider, string $fingerprint, array $strings): void
    {
        $this->contributions[] = ['provider' => $provider, 'fingerprint' => $fingerprint, 'strings' => $strings];
    }

    private function contributeLazily(string $fingerprint, string $title): void
    {
        $this->contributions[] = [
            'provider' => 'plugin:flex-objects',
            'fingerprint' => $fingerprint,
            'strings' => function () use ($title): array {
                $this->calls++;

                return ['en' => ['FLEX_BOOKS.TITLE' => $title]];
            },
        ];
    }

    /** @param array<mixed> $data */
    private function writePlugin(string $slug, array $data): void
    {
        $dir = $this->makeDir($this->tmp . "/user/plugins/{$slug}/languages");
        file_put_contents("{$dir}/en.yaml", Yaml::dump($data));
        file_put_contents(dirname($dir) . '/blueprints.yaml', 'name: ' . ucwords(str_replace('-', ' ', $slug)) . "\n");
        $this->enabledPlugins[$slug] = true;
    }

    private function makeDir(string $path): string
    {
        if (!is_dir($path)) {
            mkdir($path, 0777, true);
        }

        return $path;
    }

    /**
     * @param array<string, string> $list
     * @return array<string, string>
     */
    private function sorted(array $list): array
    {
        ksort($list);

        return $list;
    }
}
