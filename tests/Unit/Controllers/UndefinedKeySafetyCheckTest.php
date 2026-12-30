<?php

declare(strict_types=1);

namespace Grav\Plugin\Api\Tests\Unit\Controllers;

use Grav\Common\Config\Config;
use Grav\Common\Data\Blueprint;
use Grav\Framework\Acl\Permissions;
use Grav\Plugin\Api\Controllers\AbstractApiController;
use Grav\Plugin\Api\Controllers\PagesController;
use Grav\Plugin\Api\Exceptions\ValidationException;
use Grav\Plugin\Api\Tests\Unit\TestHelper;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Keys a blueprint doesn't define, such as the `form` block of a page header,
 * get the same safety check on save as the fields it does define. Core's own
 * validator (BlueprintSchema::validate()) has always covered them.
 */
#[CoversClass(AbstractApiController::class)]
class UndefinedKeySafetyCheckTest extends TestCase
{
    protected function setUp(): void
    {
        if (!class_exists(Blueprint::class)) {
            $this->markTestSkipped('Grav core (Data\\Blueprint) not available in the stub test environment.');
        }

        TestHelper::createMockGrav([
            'config' => new Config(['security' => [
                'xss_whitelist' => ['admin.super'],
                'xss_enabled' => [
                    'on_events' => true,
                    'invalid_protocols' => true,
                    'moz_binding' => true,
                    'html_inline_styles' => true,
                    'dangerous_tags' => true,
                ],
                'xss_invalid_protocols' => ['javascript', 'vbscript', 'data'],
                'xss_dangerous_tags' => ['script', 'iframe', 'object', 'embed'],
            ]]),
            'language' => new class {
                public function translate($key, $index = null): string
                {
                    return is_array($key) ? (string) ($key[0] ?? '') : (string) $key;
                }
            },
            'plugins' => new class {
                public array $formFieldTypes = [];
            },
            'permissions' => new Permissions(),
        ]);
    }

    /**
     * @param array<string, mixed> $header
     * @param array<string, mixed> $stored
     * @return list<string> Names of the fields that were refused.
     */
    private function refused(array $header, array $stored = []): array
    {
        $blueprint = new Blueprint('pages/form', ['form' => ['validation' => 'loose', 'fields' => [
            'header.title' => ['type' => 'text'],
            'header.embed' => ['type' => 'text', 'xss_check' => false],
        ]]]);
        $controller = (new \ReflectionClass(PagesController::class))->newInstanceWithoutConstructor();

        try {
            (new \ReflectionMethod($controller, 'validateChangedFields'))->invoke(
                $controller,
                ['header' => $header],
                $blueprint,
                $stored === [] ? [] : ['header' => $stored]
            );
        } catch (ValidationException $e) {
            return array_column($e->getValidationErrors(), 'field');
        }

        return [];
    }

    /**
     * @param array<string, mixed> $field
     * @return array<string, mixed>
     */
    private function form(array $field): array
    {
        return ['form' => ['name' => 'contact', 'fields' => [$field + ['name' => 'one', 'type' => 'text']]]];
    }

    #[Test]
    public function flagged_markup_in_a_form_block_is_refused(): void
    {
        $markup = '<img src=x onerror="document.title=1">';

        self::assertSame(['header.title'], $this->refused(['title' => $markup]));
        foreach (['label', 'description', 'text', 'content', 'prepend'] as $key) {
            self::assertSame(['header.form'], $this->refused($this->form([$key => $markup])), $key);
        }
        self::assertSame(['header.gallery'], $this->refused(['gallery' => [['desc' => $markup]]]));
    }

    #[Test]
    public function ordinary_html_in_a_form_block_is_saved(): void
    {
        self::assertSame([], $this->refused($this->form([
            'label' => 'I accept the <a href="/terms" target="_blank">terms</a>',
            'description' => '<strong>Required</strong>, see <em>below</em>',
            'content' => "## Hello\n<p class=\"note\">Text</p>",
        ])));
    }

    #[Test]
    public function a_stored_value_sent_back_unchanged_is_not_checked_again(): void
    {
        $stored = $this->form(['type' => 'display', 'content' => '<iframe src="https://example.com/map"></iframe>']);

        self::assertSame([], $this->refused($stored + ['title' => 'New title'], $stored + ['title' => 'Old title']));
        self::assertSame(['header.form'], $this->refused($stored));
    }

    #[Test]
    public function a_stored_true_is_not_taken_for_the_text_that_replaces_it(): void
    {
        $markup = '<img src=x onerror="document.title=1">';

        self::assertSame(['header.featured'], $this->refused(['featured' => $markup], ['featured' => true]));
        self::assertSame(['header.title'], $this->refused(['title' => $markup], ['title' => true]));
        self::assertSame(['header.form'], $this->refused($this->form(['label' => $markup]), $this->form(['label' => true])));
        self::assertSame([], $this->refused(['featured' => '1'], ['featured' => true]));
    }

    #[Test]
    public function a_field_that_opts_out_of_the_check_still_accepts_markup(): void
    {
        self::assertSame([], $this->refused(['embed' => '<iframe src="https://example.com/map"></iframe>']));
    }
}
