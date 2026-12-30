<?php

declare(strict_types=1);

namespace Grav\Plugin\Api\Services;

/**
 * Makes a front-end page work in the Admin2 page preview.
 *
 * The preview is an iframe that is kept apart from the admin: the page in it runs its scripts, but has
 * no origin of its own (`sandbox` without `allow-same-origin`). A browser gives such a page no storage
 * or cookies, where many themes keep the light or dark mode, and refuses it the site's web fonts. So the
 * page gets storage that lasts as long as it is open, and its fonts as part of the page.
 */
final class PreviewDocument
{
    /** Fonts beyond this many bytes in total are left out, the page then shows its fallback fonts. */
    private const MAX_FONT_BYTES = 4194304;

    private const FONT_TYPES = ['woff2' => 'font/woff2', 'woff' => 'font/woff', 'ttf' => 'font/ttf', 'otf' => 'font/otf'];

    /** Does nothing where storage works, as when the preview is opened in a tab. */
    private const STORAGE_SCRIPT = <<<'JS'
<script>(function(w,d){function store(){var m=new Map();return{getItem:function(k){k=String(k);return m.has(k)?m.get(k):null},setItem:function(k,v){m.set(String(k),String(v))},removeItem:function(k){m.delete(String(k))},clear:function(){m.clear()},key:function(i){return Array.from(m.keys())[i]||null},get length(){return m.size}}}['localStorage','sessionStorage'].forEach(function(n){try{w[n]}catch(e){Object.defineProperty(w,n,{value:store(),configurable:true})}});try{d.cookie}catch(e){Object.defineProperty(d,'cookie',{get:function(){return''},set:function(){},configurable:true})}})(window,document);</script>
JS;

    private int $budget = self::MAX_FONT_BYTES;

    /**
     * @param string $root The folder the site is served from (GRAV_ROOT)
     * @param string $base The site's base path, '' when it is not in a subfolder
     * @param string $host The site's host name
     */
    public function __construct(
        private readonly string $root,
        private readonly string $base = '',
        private readonly string $host = '',
    ) {
    }

    public function prepare(string $html): string
    {
        if (!preg_match('/<head(?:\s[^>]*)?>/i', $html, $head, PREG_OFFSET_CAPTURE)) {
            return $html;
        }

        $fonts = $this->fontFaces($html);
        if ($fonts !== '' && ($end = stripos($html, '</head>', $head[0][1])) !== false) {
            // After the theme's stylesheets: of two rules for the same font, the browser tries the last one first.
            $html = substr_replace($html, '<style>' . $fonts . '</style>', $end, 0);
        }

        return substr_replace($html, self::STORAGE_SCRIPT, $head[0][1] + strlen($head[0][0]), 0);
    }

    /** The page's own `@font-face` rules, with the font in the rule. */
    private function fontFaces(string $html): string
    {
        $fonts = '';
        preg_match_all('/<link\s[^>]*>/i', $html, $links);
        foreach ($links[0] as $link) {
            if (!preg_match('/\srel\s*=\s*["\']?stylesheet\b/i', $link)
                || !preg_match('/\shref\s*=\s*(?:"([^"]*)"|\'([^\']*)\')/i', $link, $href)
            ) {
                continue;
            }

            $path = $this->resolve(html_entity_decode($href[2] ?? $href[1], ENT_QUOTES | ENT_HTML5), null);
            $css = $path !== null && str_ends_with($path, '.css') ? $this->read($path) : null;
            if ($css === null) {
                continue;
            }

            $css = (string) preg_replace('#/\*.*?\*/#s', '', $css);
            preg_match_all('/@font-face\s*\{[^{}]*\}/i', $css, $rules);
            foreach ($rules[0] as $rule) {
                $fonts .= $this->embed($rule, substr($path, 0, (int) strrpos($path, '/')));
            }
        }

        return $fonts;
    }

    /** The rule with its font file in place of the address, or '' to leave the original alone. */
    private function embed(string $rule, string $folder): string
    {
        if (stripos($rule, 'data:') !== false || str_contains($rule, '<')) {
            return '';
        }

        preg_match_all('/url\(\s*(?:"([^"]*)"|\'([^\']*)\'|([^)\s"\']+))\s*\)/i', $rule, $urls, PREG_SET_ORDER);
        foreach (array_keys(self::FONT_TYPES) as $type) {
            foreach ($urls as $url) {
                $path = $this->resolve(end($url), $folder);
                if ($path === null || strtolower(pathinfo($path, PATHINFO_EXTENSION)) !== $type) {
                    continue;
                }
                $data = $this->read($path, $this->budget);
                if ($data === null || !$this->isFont($data)) {
                    continue;
                }

                $this->budget -= strlen($data);
                $src = sprintf('src:url(data:%s;base64,%s)', self::FONT_TYPES[$type], base64_encode($data));
                $rule = (string) preg_replace('/(?<![\w-])src\s*:[^;}]*;?/i', '', $rule);

                return rtrim(substr($rule, 0, -1), "; \t\r\n") . ';' . $src . '}';
            }
        }

        return '';
    }

    /**
     * The path below the site root of an address in the page or a stylesheet, or null when it is not one of
     * this site's files. $folder is the folder of the stylesheet it is in, null for an address in the page.
     */
    private function resolve(string $url, ?string $folder): ?string
    {
        $parts = parse_url(trim($url));
        $path = $parts['path'] ?? '';
        if ($parts === false || $path === '' || (isset($parts['scheme']) && !in_array(strtolower($parts['scheme']), ['http', 'https'], true))
            || (isset($parts['host']) && strcasecmp($parts['host'], $this->host) !== 0)
        ) {
            return null;
        }

        $path = rawurldecode($path);
        if ($path[0] !== '/') {
            if ($folder === null) {
                return null;
            }
            $path = $folder . '/' . $path;
        } elseif ($this->base !== '') {
            $base = rawurldecode($this->base);
            if (!str_starts_with($path, $base . '/')) {
                return null;
            }
            $path = substr($path, strlen($base));
        }

        $names = [];
        foreach (explode('/', $path) as $name) {
            if ($name === '..') {
                if (!$names) {
                    return null;
                }
                array_pop($names);
            } elseif ($name !== '' && $name !== '.') {
                $names[] = $name;
            }
        }
        $path = '/' . implode('/', $names);

        return strpbrk($path, "\0\\") === false ? $path : null;
    }

    /** By its first bytes, as a file's name can say anything. */
    private function isFont(string $data): bool
    {
        return in_array(substr($data, 0, 4), ['wOF2', 'wOFF', 'OTTO', 'true', 'ttcf', "\0\1\0\0"], true);
    }

    private function read(string $path, int $limit = 2097152): ?string
    {
        $file = $this->root . $path;
        if (!is_file($file) || !is_readable($file) || filesize($file) > $limit) {
            return null;
        }

        $data = file_get_contents($file);

        return $data === false ? null : $data;
    }
}
