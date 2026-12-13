<?php

declare(strict_types=1);

namespace Grav\Plugin\Api\Tests\Unit\Controllers;

use Grav\Common\Config\Config;
use Grav\Common\Grav;
use Grav\Framework\Acl\Permissions;
use Grav\Plugin\Api\Controllers\EditorButtonsController;
use Grav\Plugin\Api\Tests\Unit\TestHelper;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ServerRequestInterface;
use RocketTheme\Toolbox\Event\Event;

/**
 * /editor/decorations collects plugin text highlights for the markdown editor
 * (admin2#243): it honors `authorize` like the toolbar buttons do, validates
 * every entry and drops the ones it can't use instead of failing.
 */
#[CoversClass(EditorButtonsController::class)]
class EditorDecorationsControllerTest extends TestCase
{
    protected function tearDown(): void
    {
        Grav::resetInstance();
    }

    #[Test]
    public function highlights_are_filtered_by_authorize_and_reduced_to_known_keys(): void
    {
        $highlights = $this->collect([
            ['id' => 'figure', 'pattern' => '\[/?figure[^\]]*\]', 'token' => 'tag', 'extra' => 'dropped'],
            ['id' => 'secret', 'pattern' => 'x', 'authorize' => 'api.system.write'],
            ['id' => 'editors', 'pattern' => 'TODO', 'class' => 'todo', 'authorize' => 'api.pages.read'],
            ['id' => 'any-of', 'pattern' => 'y', 'token' => 'meta', 'authorize' => ['api.system.write', 'api.pages.read']],
        ]);

        self::assertSame(['figure', 'editors', 'any-of'], array_column($highlights, 'id'));
        self::assertSame(['id' => 'figure', 'pattern' => '\[/?figure[^\]]*\]', 'token' => 'tag'], $highlights[0]);
        self::assertSame(['id' => 'editors', 'pattern' => 'TODO', 'class' => 'todo'], $highlights[1]);
    }

    #[Test]
    public function invalid_entries_are_dropped_without_failing_the_request(): void
    {
        $highlights = $this->collect([
            'not an array',
            ['pattern' => 'no id'],
            ['id' => 'has space', 'pattern' => 'x'],
            ['id' => 'no-pattern'],
            ['id' => 'blank-pattern', 'pattern' => '   '],
            ['id' => 'too-long', 'pattern' => str_repeat('a', EditorButtonsController::MAX_PATTERN_LENGTH + 1)],
            ['id' => 'bad-flag', 'pattern' => 'x', 'flags' => 'iy'],
            ['id' => 'bad-token', 'pattern' => 'x', 'token' => 'rainbow'],
            ['id' => 'bad-class', 'pattern' => 'x', 'class' => '!!!'],
            ['id' => 'ok', 'pattern' => 'x'],
            ['id' => 'ok', 'pattern' => 'duplicate id'],
        ]);

        self::assertSame([['id' => 'ok', 'pattern' => 'x', 'token' => 'tag']], $highlights);
    }

    #[Test]
    public function flags_are_deduplicated_and_g_is_implied(): void
    {
        $highlights = $this->collect([
            ['id' => 'a', 'pattern' => 'x', 'flags' => 'gimi'],
            ['id' => 'b', 'pattern' => 'x', 'flags' => 'g'],
        ]);

        self::assertSame('im', $highlights[0]['flags']);
        self::assertArrayNotHasKey('flags', $highlights[1]);
    }

    #[Test]
    public function a_class_is_reduced_to_a_safe_class_name(): void
    {
        self::assertSame('figure-tag', EditorButtonsController::sanitizeClassName('  Figure Tag '));
        self::assertSame('a-script-b-script-c', EditorButtonsController::sanitizeClassName('a"><script>b</script>c'));
        self::assertSame('x_y', EditorButtonsController::sanitizeClassName('x_y'));
        self::assertSame('', EditorButtonsController::sanitizeClassName('---'));
        self::assertSame(64, strlen(EditorButtonsController::sanitizeClassName(str_repeat('a', 100))));

        $highlights = $this->collect([['id' => 'c', 'pattern' => 'x', 'class' => 'My Shortcode', 'token' => 'keyword']]);
        self::assertSame(['id' => 'c', 'pattern' => 'x', 'token' => 'keyword', 'class' => 'my-shortcode'], $highlights[0]);
    }

    #[Test]
    public function an_id_with_a_trailing_newline_is_dropped(): void
    {
        self::assertSame([], $this->collect([['id' => "figure\n", 'pattern' => 'x']]));
    }

    #[Test]
    public function the_pattern_limit_counts_characters_not_bytes(): void
    {
        $cyrillic = str_repeat('я', EditorButtonsController::MAX_PATTERN_LENGTH);
        self::assertCount(1, $this->collect([['id' => 'ru', 'pattern' => $cyrillic]]));
        self::assertSame([], $this->collect([['id' => 'ru', 'pattern' => $cyrillic . 'я']]));
    }

    #[Test]
    public function the_list_is_capped(): void
    {
        $entries = [];
        for ($i = 0; $i < EditorButtonsController::MAX_HIGHLIGHTS + 5; $i++) {
            $entries[] = ['id' => "h{$i}", 'pattern' => 'x'];
        }

        self::assertCount(EditorButtonsController::MAX_HIGHLIGHTS, $this->collect($entries));
    }

    #[Test]
    public function no_listeners_means_no_highlights(): void
    {
        self::assertSame([], $this->collect(null));
    }

    /**
     * @param list<mixed>|null $entries what the plugin listener sets, or null for no listener
     * @return list<array<string, mixed>>
     */
    private function collect(?array $entries): array
    {
        $user = TestHelper::createMockUser('editor', [
            'access' => ['api' => ['access' => true, 'pages' => ['read' => true]]],
        ]);

        $config = new Config(['plugins' => ['api' => ['route' => '/api', 'version_prefix' => 'v1']]]);
        $grav = TestHelper::createMockGrav([
            'config' => $config,
            'permissions' => new Permissions(),
        ]);
        if ($entries !== null) {
            $grav->addListener('onApiMarkdownEditorDecorations', static function (Event $event) use ($entries): void {
                $highlights = $event['highlights'];
                foreach ($entries as $entry) {
                    $highlights[] = $entry;
                }
                $event['highlights'] = $highlights;
            });
        }

        $controller = new EditorButtonsController(Grav::instance(), $config);

        $request = $this->createMock(ServerRequestInterface::class);
        $request->method('getAttribute')->willReturnCallback(
            static fn (string $name, $default = null) => $name === 'api_user' ? $user : $default
        );

        $body = json_decode((string) $controller->decorations($request)->getBody(), true);

        return $body['data']['highlights'];
    }
}
