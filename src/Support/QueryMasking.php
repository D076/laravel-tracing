<?php

namespace D076\Tracing\Support;

/**
 * Masks query parameters inside a URL the way the body lists mask fields: a
 * listed name is matched whole and case-sensitively, dot notation reaches into
 * bracket syntax (`a.token` is `a[token]`), and a match masks everything under
 * it, so `token` covers `token[]` and `token[x]` too.
 *
 * The query string is rewritten pair by pair rather than parsed and rebuilt.
 * A rebuild through http_build_query would re-encode every parameter, collapse
 * repeated keys to their last value and give valueless ones an `=` — the stored
 * URL would stop being the one that went on the wire, which is what an audit
 * record is for. Only the value of a matching pair changes; every other byte,
 * the matching key's own encoding and the fragment included, is kept.
 *
 * Which parameter a pair names is decided by parse_str, one pair at a time, so
 * the URL and the parsed query_params agree on it: percent-encoded names are
 * decoded, and dots and spaces in a top-level name become underscores, exactly
 * as they do when PHP fills $_GET.
 */
final class QueryMasking
{
    public const PLACEHOLDER = '[REDACTED]';

    /** @param array<mixed> $maskedKeys */
    public static function url(string $url, array $maskedKeys): string
    {
        if ($maskedKeys === []) {
            return $url;
        }

        $fragmentAt = strpos($url, '#');
        $beforeFragment = $fragmentAt === false ? $url : substr($url, 0, $fragmentAt);
        $queryAt = strpos($beforeFragment, '?');

        if ($queryAt === false) {
            return $url;
        }

        return substr($url, 0, $queryAt + 1)
            . self::queryString(substr($beforeFragment, $queryAt + 1), $maskedKeys)
            . ($fragmentAt === false ? '' : substr($url, $fragmentAt));
    }

    /**
     * A raw query string — what follows `?`, without the fragment.
     *
     * The list comes straight from the config, and the outbound service also
     * calls this from the catch block that logs a failed write, so an entry
     * that is not a string is skipped rather than allowed to throw there.
     *
     * @param array<mixed> $maskedKeys
     */
    public static function queryString(string $query, array $maskedKeys): string
    {
        $masked = [];

        foreach ($maskedKeys as $key) {
            if (is_string($key) && $key !== '') {
                $masked[] = explode('.', $key);
            }
        }

        if ($masked === [] || $query === '') {
            return $query;
        }

        $pairs = explode('&', $query);

        foreach ($pairs as $i => $pair) {
            $rawName = explode('=', $pair, 2)[0];
            $path = self::pathOf($rawName);

            if ($path !== null && self::isMasked($path, $masked)) {
                $pairs[$i] = $rawName . '=' . self::PLACEHOLDER;
            }
        }

        return implode('&', $pairs);
    }

    /**
     * The same masking applied to a URL quoted inside free text — an exception
     * message, which for a failed outbound call names the URL it was calling.
     * The query string is replaced wherever it occurs, so a URL whose user info
     * the HTTP client redacted before quoting it is still caught.
     *
     * @param array<mixed> $maskedKeys
     */
    public static function inText(string $text, string $query, array $maskedKeys): string
    {
        $masked = self::queryString($query, $maskedKeys);

        return $masked === $query ? $text : str_replace($query, $masked, $text);
    }

    /**
     * The key path parse_str files a pair under: `a%5Btoken%5D` is
     * ['a', 'token'], `token[]` is ['token', '0']. Null for a name parse_str
     * ignores, such as an empty one.
     *
     * @return list<string>|null
     */
    private static function pathOf(string $rawName): ?array
    {
        if ($rawName === '') {
            return null;
        }

        parse_str($rawName . '=', $parsed);

        $path = [];
        $node = $parsed;

        while (is_array($node) && $node !== []) {
            $key = array_key_first($node);
            $path[] = (string) $key;
            $node = $node[$key];
        }

        return $path === [] ? null : $path;
    }

    /**
     * @param list<string> $path
     * @param list<list<string>> $maskedPaths
     */
    private static function isMasked(array $path, array $maskedPaths): bool
    {
        foreach ($maskedPaths as $masked) {
            if (array_slice($path, 0, count($masked)) === $masked) {
                return true;
            }
        }

        return false;
    }
}
