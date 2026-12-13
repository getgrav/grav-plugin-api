<?php

declare(strict_types=1);

namespace Grav\Plugin\Api\Controllers;

use Grav\Plugin\Api\Response\ApiResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use RocketTheme\Toolbox\Event\Event;

/**
 * Markdown editor toolbar buttons — lets plugins contribute buttons to the
 * admin-next default (CodeMirror) markdown editor toolbar, the same way
 * Editor Pro exposes `registerEditorProPlugin` for its own toolbar.
 *
 * Plugins listen for `onApiMarkdownEditorButtons` and append button defs.
 * A button either opens a plugin modal (which builds and inserts content
 * itself, e.g. via the `grav:editor:insert-content` window event) or carries
 * an `insert` payload the editor applies directly.
 *
 * Button format:
 *   [
 *     'id'        => 'youtube',                 // unique identifier
 *     'plugin'    => 'youtube',                 // owning plugin slug
 *     'label'     => 'YouTube Video',           // tooltip / aria-label
 *     'icon'      => '<svg ...>',               // inline SVG markup, or an FA class
 *     'modal'     => [                          // optional — open a plugin modal
 *         'component' => 'youtube-insert',      //   admin-next/modals/{component}.js
 *         'title'     => 'Insert YouTube Video',
 *         'size'      => 'md',
 *     ],
 *     'insert'    => [                          // optional — insert directly (no modal)
 *         'content' => '---',
 *         'mode'    => 'insert-at-cursor',      //   insert-at-cursor | append | replace
 *     ],
 *     'authorize' => 'api.pages.write',         // optional — string or any-of array
 *   ]
 *
 * `authorize` follows the same string-or-array semantics as the menubar and
 * sidebar APIs. Buttons without `authorize` are visible to every authenticated
 * user.
 *
 * Text highlights (admin2#243) work the same way through
 * `onApiMarkdownEditorDecorations`: plugins append entries to
 * `$event['highlights']` and the editor tints every match of each pattern with
 * a CodeMirror mark decoration. See decorations() for the entry format.
 */
class EditorButtonsController extends AbstractApiController
{
    /** Most highlights one request returns; anything past this is dropped. */
    public const MAX_HIGHLIGHTS = 50;

    /** Longest pattern accepted, in characters. */
    public const MAX_PATTERN_LENGTH = 500;

    /**
     * Built-in looks a highlight can ask for. Admin2 maps each to a
     * `cm-plugin-token-<token>` class styled for light and dark mode.
     */
    public const HIGHLIGHT_TOKENS = ['tag', 'keyword', 'meta', 'string', 'comment', 'number'];

    /** RegExp flags a pattern may carry. `g` is always added by the editor. */
    private const HIGHLIGHT_FLAGS = ['i', 'm', 's', 'u'];

    private const HIGHLIGHT_ID_PATTERN = '/^[A-Za-z0-9][A-Za-z0-9_.:-]{0,63}\z/';

    /**
     * GET /editor/toolbar-buttons — Collect markdown editor toolbar buttons
     * from plugins, filtered by the current user's permissions.
     */
    public function items(ServerRequestInterface $request): ResponseInterface
    {
        $this->requirePermission($request, 'api.access');

        $user = $this->getUser($request);
        $event = new Event(['buttons' => [], 'user' => $user]);
        $this->grav->fireEvent('onApiMarkdownEditorButtons', $event);
        $filtered = [];
        foreach ($event['buttons'] as $button) {
            if (!$this->userPassesAuthorize($user, $button['authorize'] ?? null, $request)) {
                continue;
            }
            // Strip the authorize field — it's a server-side annotation, not client data
            unset($button['authorize']);
            $filtered[] = $button;
        }

        return ApiResponse::create($filtered);
    }

    /**
     * GET /editor/decorations — Collect markdown editor text highlights from
     * plugins, filtered by the current user's permissions (admin2#243).
     *
     * Plugins listen for `onApiMarkdownEditorDecorations` and append entries
     * to `$event['highlights']`:
     *
     *   [
     *     'id'        => 'figure-shortcode',          // required, unique, slug-like
     *     'pattern'   => '\[/?figure[^\]]*\]',        // JavaScript RegExp source, no delimiters
     *     'flags'     => 'i',                         // optional: any of i, m, s, u (g is implied)
     *     'token'     => 'tag',                       // optional: tag | keyword | meta | string | comment | number
     *     'class'     => 'figure-tag',                // optional: added as `cm-plugin-figure-tag`
     *     'authorize' => 'api.pages.write',           // optional — string or any-of array
     *   ]
     *
     * An entry with neither `token` nor `class` gets `token: tag`. Invalid
     * entries are dropped and logged at debug level rather than failing the
     * request, so one plugin's typo can't take the editor's highlights away
     * from every other plugin.
     */
    public function decorations(ServerRequestInterface $request): ResponseInterface
    {
        $this->requirePermission($request, 'api.access');

        $user = $this->getUser($request);
        $event = new Event(['highlights' => [], 'user' => $user]);
        $this->grav->fireEvent('onApiMarkdownEditorDecorations', $event);

        $highlights = [];
        $seen = [];
        $raw = is_array($event['highlights']) ? $event['highlights'] : [];
        foreach ($raw as $entry) {
            if (!is_array($entry)) {
                $this->logDroppedHighlight(null, 'entry is not an array');
                continue;
            }
            if (!$this->userPassesAuthorize($user, $entry['authorize'] ?? null, $request)) {
                continue;
            }
            $reason = null;
            $highlight = self::normalizeHighlight($entry, $reason);
            if ($highlight === null) {
                $this->logDroppedHighlight($entry['id'] ?? null, (string) $reason);
                continue;
            }
            if (isset($seen[$highlight['id']])) {
                $this->logDroppedHighlight($highlight['id'], 'duplicate id');
                continue;
            }
            if (count($highlights) >= self::MAX_HIGHLIGHTS) {
                $this->logDroppedHighlight($highlight['id'], 'more than ' . self::MAX_HIGHLIGHTS . ' highlights');
                continue;
            }
            $seen[$highlight['id']] = true;
            $highlights[] = $highlight;
        }

        return ApiResponse::create(['highlights' => $highlights]);
    }

    /**
     * Validate one highlight entry and reduce it to the keys the editor reads.
     * Returns null (with $reason set) when the entry can't be used.
     *
     * @param array<string, mixed> $entry
     * @return array{id: string, pattern: string, flags?: string, token?: string, class?: string}|null
     */
    public static function normalizeHighlight(array $entry, ?string &$reason = null): ?array
    {
        $id = $entry['id'] ?? null;
        if (!is_string($id) || !preg_match(self::HIGHLIGHT_ID_PATTERN, $id)) {
            $reason = 'missing or invalid id';
            return null;
        }

        $pattern = $entry['pattern'] ?? null;
        if (!is_string($pattern) || trim($pattern) === '') {
            $reason = 'missing pattern';
            return null;
        }
        if (mb_strlen($pattern, 'UTF-8') > self::MAX_PATTERN_LENGTH) {
            $reason = 'pattern longer than ' . self::MAX_PATTERN_LENGTH . ' characters';
            return null;
        }
        if (str_contains($pattern, "\0") || !mb_check_encoding($pattern, 'UTF-8')) {
            $reason = 'pattern is not valid UTF-8 text';
            return null;
        }

        $out = ['id' => $id, 'pattern' => $pattern];

        $flags = $entry['flags'] ?? '';
        if (!is_string($flags)) {
            $reason = 'flags must be a string';
            return null;
        }
        $kept = [];
        foreach (str_split($flags) as $flag) {
            if ($flag === '' || $flag === 'g') {
                continue;
            }
            if (!in_array($flag, self::HIGHLIGHT_FLAGS, true)) {
                $reason = "unsupported flag '{$flag}'";
                return null;
            }
            $kept[$flag] = true;
        }
        if ($kept !== []) {
            $out['flags'] = implode('', array_keys($kept));
        }

        $token = $entry['token'] ?? null;
        if ($token !== null) {
            if (!is_string($token) || !in_array($token, self::HIGHLIGHT_TOKENS, true)) {
                $reason = 'unknown token (use one of ' . implode(', ', self::HIGHLIGHT_TOKENS) . ')';
                return null;
            }
            $out['token'] = $token;
        }

        $class = $entry['class'] ?? null;
        if ($class !== null) {
            $clean = is_string($class) ? self::sanitizeClassName($class) : '';
            if ($clean === '') {
                $reason = 'invalid class';
                return null;
            }
            $out['class'] = $clean;
        }

        if (!isset($out['token']) && !isset($out['class'])) {
            $out['token'] = 'tag';
        }

        return $out;
    }

    /**
     * Reduce a plugin-supplied class to a safe CSS class suffix: lowercase
     * letters, digits, `-` and `_`, at most 64 characters. Admin2 prefixes it
     * with `cm-plugin-`.
     */
    public static function sanitizeClassName(string $class): string
    {
        $class = strtolower(trim($class));
        $class = (string) preg_replace('/[^a-z0-9_-]+/', '-', $class);
        $class = trim($class, '-_');

        return substr($class, 0, 64);
    }

    private function logDroppedHighlight(mixed $id, string $reason): void
    {
        if (!isset($this->grav['log'])) {
            return;
        }
        $label = is_string($id) ? $id : '(no id)';
        $this->grav['log']->debug("API: dropped markdown editor highlight {$label}: {$reason}");
    }
}
