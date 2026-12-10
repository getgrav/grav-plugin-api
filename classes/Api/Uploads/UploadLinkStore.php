<?php

declare(strict_types=1);

namespace Grav\Plugin\Api\Uploads;

use Grav\Common\Grav;
use RocketTheme\Toolbox\File\YamlFile;

/**
 * Short-lived upload links: a URL that lets whoever opens it add files to one
 * page's media for a few minutes, on behalf of the account that asked for it.
 *
 * Made for assistants in chat clients (claude.ai, ChatGPT) that can see an
 * attached image but can't hand its bytes to a tool. The assistant asks for a
 * link, the person opens it and drops the file in, and the upload runs as the
 * account that issued the link, through the same media code as Admin2.
 *
 * Links live in user-data://api/upload-links.yaml, keyed by the SHA-256 of the
 * token, so the file never holds a usable link. Every change happens under an
 * exclusive lock on a sidecar `.lock` file (as InviteStore does), so two
 * uploads can't both take the last slot. Expired links are dropped whenever a
 * new one is issued.
 *
 * Record shape:
 *   user      string    account the uploads run as
 *   route     string    page route, without leading slash
 *   scopes    string[]  the issuing API key's scopes ([] for full access)
 *   key_id    ?string   the issuing API key, checked again on every use
 *   created   int       unix timestamp
 *   expires   int       unix timestamp
 *   max_files int       how many files the link accepts in total
 *   files     string[]  names stored so far
 *   pending   int       slots taken by uploads still in progress
 */
class UploadLinkStore
{
    private const FILE = 'user-data://api/upload-links.yaml';

    public static function hash(string $token): string
    {
        return hash('sha256', $token);
    }

    public static function generateToken(): string
    {
        return bin2hex(random_bytes(24));
    }

    /**
     * @param array<string, mixed> $record
     */
    public function add(string $token, array $record): void
    {
        $now = time();
        $this->mutate(static function (array &$items) use ($token, $record, $now): void {
            foreach ($items as $hash => $item) {
                if (!is_array($item) || (int) ($item['expires'] ?? 0) < $now) {
                    unset($items[$hash]);
                }
            }
            $items[self::hash($token)] = $record;
        });
    }

    /**
     * The live record for a token, or null when it's unknown or expired.
     *
     * @return array<string, mixed>|null
     */
    public function get(string $token): ?array
    {
        if (!self::wellFormed($token)) {
            return null;
        }
        $record = $this->read()[self::hash($token)] ?? null;
        if (!is_array($record) || (int) ($record['expires'] ?? 0) < time()) {
            return null;
        }
        return $record;
    }

    /**
     * Take $count upload slots, or return null when the link is gone, expired
     * or has fewer slots left. Release them with finish().
     *
     * @return array<string, mixed>|null the record as it was before reserving
     */
    public function reserve(string $token, int $count): ?array
    {
        if (!self::wellFormed($token) || $count < 1) {
            return null;
        }
        $hash = self::hash($token);
        $now = time();

        return $this->mutate(static function (array &$items) use ($hash, $count, $now): ?array {
            $record = $items[$hash] ?? null;
            if (!is_array($record) || (int) ($record['expires'] ?? 0) < $now) {
                return null;
            }
            if (self::remaining($record) < $count) {
                return null;
            }
            $items[$hash]['pending'] = (int) ($record['pending'] ?? 0) + $count;
            return $record;
        });
    }

    /**
     * Give back $count reserved slots and record the names that were stored.
     *
     * @param string[] $stored
     */
    public function finish(string $token, int $count, array $stored): void
    {
        $hash = self::hash($token);
        $this->mutate(static function (array &$items) use ($hash, $count, $stored): void {
            if (!is_array($items[$hash] ?? null)) {
                return;
            }
            $items[$hash]['pending'] = max(0, (int) ($items[$hash]['pending'] ?? 0) - $count);
            $items[$hash]['files'] = array_values(array_merge((array) ($items[$hash]['files'] ?? []), $stored));
        });
    }

    /**
     * @param array<string, mixed> $record
     */
    public static function remaining(array $record): int
    {
        return max(0, (int) ($record['max_files'] ?? 0)
            - count((array) ($record['files'] ?? []))
            - (int) ($record['pending'] ?? 0));
    }

    private static function wellFormed(string $token): bool
    {
        return preg_match('/^[a-f0-9]{48}$/', $token) === 1;
    }

    private function path(): string
    {
        return (string) Grav::instance()['locator']->findResource(self::FILE, true, true);
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function read(): array
    {
        $file = YamlFile::instance($this->path());
        $file->free();
        $content = $file->content();
        $file->free();

        return is_array($content) ? $content : [];
    }

    /**
     * @param callable(array<string, array<string, mixed>>&): mixed $change
     */
    private function mutate(callable $change): mixed
    {
        $path = $this->path();
        $dir = dirname($path);
        if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
            throw new \RuntimeException(sprintf('Unable to create directory "%s"', $dir));
        }

        $handle = @fopen($path . '.lock', 'c');
        if ($handle === false) {
            throw new \RuntimeException(sprintf('Unable to open "%s.lock"', $path));
        }

        try {
            if (!flock($handle, LOCK_EX)) {
                throw new \RuntimeException(sprintf('Unable to lock "%s.lock"', $path));
            }

            $items = $this->read();
            $before = $items;
            $result = $change($items);

            if ($items !== $before) {
                $file = YamlFile::instance($path);
                $file->save($items);
                $file->free();
            }

            return $result;
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }
}
