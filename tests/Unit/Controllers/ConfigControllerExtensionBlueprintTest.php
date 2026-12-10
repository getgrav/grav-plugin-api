<?php

declare(strict_types=1);

namespace Grav\Plugin\Api\Tests\Unit\Controllers;

use Grav\Common\Config\Config;
use Grav\Common\Config\Setup;
use Grav\Common\Data\Blueprint;
use Grav\Common\Grav;
use Grav\Common\Yaml;
use Grav\Plugin\Api\Controllers\ConfigController;
use Grav\Plugin\Api\Exceptions\ValidationException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * A plugin or theme config save is validated against that extension's own
 * blueprints.yaml. Blueprints() can't find those files and returned an empty
 * schema for `plugins/<name>`, so no field rule ever applied to a plugin save.
 */
#[CoversClass(ConfigController::class)]
class ConfigControllerExtensionBlueprintTest extends TestCase
{
    private ?string $tmp = null;
    private ?string $savedSetupEnv = null;

    protected function setUp(): void
    {
        $this->tmp = sys_get_temp_dir() . '/grav-ext-blueprint-' . bin2hex(random_bytes(4));
        mkdir($this->tmp . '/user/plugins/demo', 0777, true);
        mkdir($this->tmp . '/user/config/plugins', 0777, true);
        file_put_contents($this->tmp . '/user/plugins/demo/demo.yaml', Yaml::dump([
            'enabled' => true,
            'colors' => ['border' => '#316dca'],
        ]));
        file_put_contents($this->tmp . '/user/plugins/demo/blueprints.yaml', Yaml::dump([
            'name' => 'Demo',
            'form' => ['fields' => [
                'enabled' => ['type' => 'toggle'],
                'colors.border' => ['type' => 'colorpicker', 'validate' => ['type' => 'color']],
            ]],
        ]));
        $this->savedSetupEnv = Setup::$environment;
        Setup::$environment = null;
    }

    protected function tearDown(): void
    {
        Setup::$environment = $this->savedSetupEnv;
        if ($this->tmp !== null) {
            foreach (new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($this->tmp, \FilesystemIterator::SKIP_DOTS),
                \RecursiveIteratorIterator::CHILD_FIRST,
            ) as $file) {
                $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
            }
            rmdir($this->tmp);
        }
        Grav::resetInstance();
    }

    #[Test]
    public function plugin_scope_loads_the_plugin_blueprint(): void
    {
        $blueprint = $this->loadBlueprint($this->controller(), 'plugins/demo');

        self::assertNotNull($blueprint);
        self::assertSame('color', $blueprint->schema()->getProperty('colors.border')['validate']['type'] ?? null);
    }

    #[Test]
    public function invalid_value_for_a_plugin_field_is_rejected(): void
    {
        $controller = $this->controller();
        $blueprint = $this->loadBlueprint($controller, 'plugins/demo');

        $this->expectException(ValidationException::class);
        $this->validate($controller, ['colors' => ['border' => '#316dca;}</style><b>x</b><style>']], $blueprint);
    }

    #[Test]
    public function valid_value_for_a_plugin_field_is_accepted(): void
    {
        $controller = $this->controller();
        $blueprint = $this->loadBlueprint($controller, 'plugins/demo');

        $this->validate($controller, ['colors' => ['border' => '#abcdef']], $blueprint);
        $this->addToAssertionCount(1);
    }

    private function loadBlueprint(ConfigController $controller, string $scope): ?Blueprint
    {
        return (new \ReflectionMethod($controller, 'loadBlueprint'))->invoke($controller, $scope);
    }

    /**
     * @param array<string, mixed> $body
     */
    private function validate(ConfigController $controller, array $body, ?Blueprint $blueprint): void
    {
        (new \ReflectionMethod($controller, 'validateChangedFields'))
            ->invoke($controller, $body, $blueprint, ['enabled' => true, 'colors' => ['border' => '#316dca']]);
    }

    private function controller(): ConfigController
    {
        Grav::resetInstance();
        $grav = Grav::instance();
        $root = $this->tmp;
        $grav['locator'] = new class ($root) {
            public function __construct(private readonly string $root) {}

            public function findResource(string $uri, bool $absolute = true, bool $first = false): string|false
            {
                $map = [
                    'user://config' => $this->root . '/user/config',
                    'user://' => $this->root . '/user',
                    'plugins://' => $this->root . '/user/plugins',
                    'plugin://' => $this->root . '/user/plugins',
                ];
                foreach ($map as $prefix => $base) {
                    if ($uri === $prefix) {
                        return is_dir($base) || $first ? $base : false;
                    }
                    if (str_starts_with($uri, $prefix)) {
                        $sub = ltrim(substr($uri, strlen($prefix)), '/');
                        $full = $base . ($sub !== '' ? '/' . $sub : '');
                        return file_exists($full) || $first ? $full : false;
                    }
                }
                return false;
            }

            public function isStream(string $uri): bool
            {
                return false;
            }

            /** @return array<int, string> */
            public function findResources(string $uri, bool $absolute = true, bool $all = false): array
            {
                return [];
            }
        };
        $grav['plugins'] = new class {
            public mixed $formFieldTypes = null;
        };
        $grav['log'] = new \Monolog\Logger('test');
        $grav['language'] = new class {
            public function translate(mixed $key): string
            {
                return is_array($key) ? (string) reset($key) : (string) $key;
            }
        };

        // Core's stock security config, which the XSS check reads.
        $security = Yaml::parse((string) file_get_contents(
            dirname((string) (new \ReflectionClass(\Grav\Common\Data\Validation::class))->getFileName(), 5) . '/config/security.yaml'
        ));
        $config = new Config(['security' => $security, 'plugins' => ['demo' => [
            'enabled' => true,
            'colors' => ['border' => '#316dca'],
        ]]]);
        $grav['config'] = $config;

        return new ConfigController($grav, $config);
    }
}
