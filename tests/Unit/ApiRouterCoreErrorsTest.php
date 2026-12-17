<?php

declare(strict_types=1);

namespace Grav\Plugin\Api\Tests\Unit;

use Grav\Common\Config\Config;
use Grav\Framework\Flex\FlexRelation;
use Grav\Framework\Flex\FlexRestrictException;
use Grav\Plugin\Api\ApiRouter;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

final class ApiRouterCoreErrorsTest extends TestCase
{
    public function testYamlMergeKeyErrorIsAValidationResponse(): void
    {
        $response = $this->responseFor(new \RuntimeException("Encoding YAML failed: '<<' cannot be used as a key"));
        self::assertSame(422, $response->getStatusCode());
        self::assertSame('Unprocessable Entity', json_decode((string) $response->getBody(), true)['title']);
        self::assertSame('https://example.com', $response->getHeaderLine('Access-Control-Allow-Origin'));
    }

    public function testStaleAccountSaveIsAConflictResponse(): void
    {
        $response = $this->responseFor(new \RuntimeException('User account has been changed since it was loaded', 409));
        self::assertSame(409, $response->getStatusCode());
        self::assertSame('Conflict', json_decode((string) $response->getBody(), true)['title']);
        self::assertSame('https://example.com', $response->getHeaderLine('Access-Control-Allow-Origin'));
    }

    public function testAFlexDeleteBlockedByRelationsIsTheFlexConflictWithCountsOnly(): void
    {
        $relation = new FlexRelation('author', 'books', 'author', 'authors', false, 'restrict', 'books');
        $flex = new class {
            public function getDirectory(string $type): ?object
            {
                return $type === 'books' ? new class { public function getTitle(): string { return 'Books'; } } : null;
            }
        };
        $response = $this->responseFor(
            new FlexRestrictException("Tolkien can't be deleted while other items point to it.", [['relation' => $relation, 'keys' => ['hobbit', 'lotr'], 'count' => 2]]),
            ['flex' => $flex],
        );

        self::assertSame(409, $response->getStatusCode());
        self::assertSame('application/problem+json', $response->getHeaderLine('Content-Type'));
        self::assertSame('https://example.com', $response->getHeaderLine('Access-Control-Allow-Origin'));
        self::assertSame([
            'status' => 409,
            'title' => 'Conflict',
            'detail' => "Tolkien can't be deleted while other items point to it.",
            'code' => 'flex_restricted',
            'blockers' => [['relation' => 'books', 'type' => 'books', 'field' => 'author', 'title' => 'Books', 'count' => 2, 'items' => []]],
        ], json_decode((string) $response->getBody(), true));
    }

    public function testBlockerTitlesAreInTheCallersAdminLanguage(): void
    {
        $relation = new FlexRelation('author', 'books', 'author', 'authors', false, 'restrict', 'books');
        $flex = new class {
            public function getDirectory(string $type): ?object
            {
                return $type === 'books' ? new class {
                    public function getTitle(): string { return 'Books'; }
                    public function getTranslatedTitle(?array $languages = null): string { return ($languages[0] ?? null) === 'fr' ? 'Livres' : 'Books'; }
                } : null;
            }
        };
        $user = TestHelper::createMockUser('editor', ['admin_next' => ['preferences' => ['adminLanguage' => 'fr']]]);
        $locator = new class {
            public function findResource(string $uri, bool $absolute = true, bool $first = false): string|false { return false; }
            public function findResources(string $uri, bool $absolute = true): array { return []; }
        };
        $response = $this->responseFor(
            new FlexRestrictException('Blocked.', [['relation' => $relation, 'keys' => ['hobbit'], 'count' => 1]]),
            ['flex' => $flex, 'locator' => $locator],
            ['api_user' => $user],
        );

        self::assertSame('Livres', json_decode((string) $response->getBody(), true)['blockers'][0]['title']);
    }

    public function testATooLargeFlexDeleteIsAConflictWithTheWriteCount(): void
    {
        $response = $this->responseFor(new FlexRestrictException('Too many.', [], FlexRestrictException::TOO_LARGE, 612));
        $body = json_decode((string) $response->getBody(), true);

        self::assertSame(409, $response->getStatusCode());
        self::assertSame(['flex_delete_too_large', 612], [$body['code'], $body['writes']]);
    }

    public function testOtherRuntimeErrorsRemainServerErrors(): void
    {
        self::assertSame(500, $this->responseFor(new \RuntimeException('Storage unavailable'))->getStatusCode());
    }

    /**
     * @param array<string, mixed> $services
     */
    private function responseFor(\Throwable $error, array $services = [], array $attributes = []): ResponseInterface
    {
        $config = new Config(['plugins' => ['api' => ['cors' => ['origins' => ['https://example.com']]]]]);
        $log = new class {
            public function error(...$args): void {}
            public function debug(...$args): void {}
        };
        $grav = TestHelper::createMockGrav(['config' => $config, 'log' => $log] + $services);
        $router = new class ($grav, $config) extends ApiRouter {
            public \Throwable $error;
            protected function startTimer($id = null, $title = null): void {}
            protected function stopTimer($id = null): void {}
            protected function applyEnvironment(ServerRequestInterface $request): void { throw $this->error; }
        };
        $router->error = $error;
        $handler = new class implements RequestHandlerInterface {
            public function handle(ServerRequestInterface $request): ResponseInterface { throw new \LogicException('Unexpected fallback.'); }
        };

        return $router->process(TestHelper::createMockRequest(headers: ['Origin' => 'https://example.com'], attributes: $attributes), $handler);
    }
}
