<?php

declare(strict_types=1);

namespace Grav\Plugin\Api;

use FastRoute\DataGenerator\GroupCountBased;
use FastRoute\RouteCollector;
use FastRoute\RouteParser\Std;

/**
 * Collects the route table as plain rows without compiling it, so the table's identity can be taken on every request
 * and FastRoute compiles it only when that identity has no cache file yet.
 */
final class RouteRecorder extends RouteCollector
{
    /** @var list<array{0: string, 1: string, 2: mixed}> */
    private array $rows = [];

    public function __construct()
    {
        parent::__construct(new Std(), new GroupCountBased());
    }

    /**
     * @param string|string[] $httpMethod
     * @param string $route
     * @param mixed $handler
     */
    public function addRoute($httpMethod, $route, $handler)
    {
        foreach ((array) $httpMethod as $method) {
            $this->rows[] = [(string) $method, $this->currentGroupPrefix . $route, $handler];
        }
    }

    /**
     * The table's identity: every method, route and handler, in the order they were added (FastRoute matches
     * variable routes in that order, so it is part of the table).
     */
    public function fingerprint(): string
    {
        $parts = [];
        foreach ($this->rows as [$method, $route, $handler]) {
            $parts[] = $method . ' ' . $route . ' ' . self::describe($handler);
        }

        return substr(hash('sha256', implode("\n", $parts)), 0, 16);
    }

    public function replay(RouteCollector $collector): void
    {
        foreach ($this->rows as [$method, $route, $handler]) {
            $collector->addRoute($method, $route, $handler);
        }
    }

    private static function describe(mixed $handler): string
    {
        if (is_array($handler)) {
            return implode('::', array_map(static fn ($part): string => is_object($part) ? $part::class : (string) $part, $handler));
        }

        return is_object($handler) ? $handler::class : (string) $handler;
    }
}
