<?php

declare(strict_types=1);

namespace Revenexx\AppSdk;

/**
 * PostgREST query helpers. `toParams` serialises a query for the remote adapter;
 * `matches` applies the same `where` semantics in memory for the mock adapter.
 *
 * Query shape (associative array):
 *   where:  ['col' => value]                       // col = eq.value
 *         | ['col' => [a, b]]                       // col = in.(a,b)
 *         | ['col' => ['op' => 'gte', 'value' => 5]]
 *   select: ['id', 'name']
 *   order:  'col' | 'col.asc' | 'col.desc'
 *   limit / offset: int
 */
final class Query
{
    private const OPS = ['eq', 'neq', 'gt', 'gte', 'lt', 'lte', 'like', 'ilike', 'in', 'is', 'cs'];

    /** A column, or a JSON path into one: `completeness->ratio`, `meta->a->>b`. */
    private const PATH = '/^([A-Za-z_][A-Za-z0-9_]{0,62})((?:->[A-Za-z0-9_]{1,63}){0,8})(?:->>([A-Za-z0-9_]{1,63}))?$/D';

    private const JSON_FLAGS = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE;

    /**
     * `$columns` (the entity's column metadata) is optional and only tells a
     * `cs` list on a JSON column (sent as JSON) from one on an array column
     * (sent as `{"a","b"}`). Same as the JavaScript SDK.
     *
     * @param array<string, mixed> $query
     * @param array<string, mixed> $columns
     */
    public static function toParams(array $query, array $columns = []): string
    {
        // Every key and value is percent-encoded, so a value carrying `&`, `=`,
        // a space or a non-ASCII character stays one value — the same answer
        // the JavaScript SDK's URLSearchParams gives. PostgREST decodes it.
        $pairs = [];
        foreach (($query['where'] ?? []) as $col => $cond) {
            $pairs[] = rawurlencode((string) $col) . '=' . rawurlencode(self::encodeCondition($cond, self::isJsonColumn((string) $col, $columns)));
        }

        if (! empty($query['select']) && \is_array($query['select'])) {
            $pairs[] = 'select=' . rawurlencode(implode(',', $query['select']));
        }
        if (! empty($query['order'])) {
            $order = (string) $query['order'];
            $pairs[] = 'order=' . rawurlencode(preg_match('/\.(asc|desc)$/', $order) ? $order : $order . '.asc');
        }
        if (isset($query['limit'])) {
            $pairs[] = 'limit=' . (int) $query['limit'];
        }
        if (isset($query['offset'])) {
            $pairs[] = 'offset=' . (int) $query['offset'];
        }

        return implode('&', $pairs);
    }

    private static function encodeCondition(mixed $cond, bool $json = false): string
    {
        if (\is_array($cond) && isset($cond['op'])) {
            $op = (string) $cond['op'];
            if (! \in_array($op, self::OPS, true)) {
                throw new \InvalidArgumentException("query: unsupported operator '{$op}'");
            }
            $value = $cond['value'] ?? null;
            if ($op === 'cs') {
                return 'cs.' . self::containsValue($value, $json);
            }
            $v = \is_array($value) ? self::inList($value) : self::scalar($value);

            return "{$op}.{$v}";
        }

        if (\is_array($cond)) {
            return 'in.' . self::inList($cond);
        }

        // `eq.null` compares against the string 'null'; a null value means
        // "is null", which is what the mock already matched. Same as the JavaScript SDK.
        if ($cond === null) {
            return 'is.null';
        }

        return 'eq.' . self::scalar($cond);
    }

    /**
     * A value list as PostgREST reads it: `("a","b")`. Every value is
     * double-quoted with `\` and `"` escaped, so a comma, a parenthesis, a
     * quote or a backslash inside a value stays part of that value instead of
     * splitting the list or breaking the filter. `null` stays the bare word
     * `null`. Same as the JavaScript SDK.
     *
     * @param array<mixed> $values
     */
    private static function inList(array $values): string
    {
        $quoted = array_map(
            static fn (mixed $v): string => $v === null
                ? 'null'
                : '"' . addcslashes(self::scalar($v), '\\"') . '"',
            array_values($values),
        );

        return '(' . implode(',', $quoted) . ')';
    }

    private static function scalar(mixed $v): string
    {
        if (\is_bool($v)) {
            return $v ? 'true' : 'false';
        }
        // `['op' => 'is', 'value' => null]` is PostgREST's `is.null`; an empty
        // string here sent `is.`, which PostgREST refuses. Same as the JavaScript SDK.
        if ($v === null) {
            return 'null';
        }

        return (string) $v;
    }

    /**
     * The value of a `cs` (contains) filter. A list becomes an array literal
     * `{"a","b"}` for an array column and JSON for a JSON column (or a JSON
     * path); an object is always JSON; a string is sent as written.
     */
    private static function containsValue(mixed $value, bool $json): string
    {
        if (\is_array($value) && array_is_list($value)) {
            if ($json) {
                return (string) json_encode($value, self::JSON_FLAGS);
            }
            $quoted = array_map(
                static fn (mixed $v): string => $v === null ? 'NULL' : '"' . addcslashes(self::scalar($v), '\\"') . '"',
                $value,
            );

            return '{' . implode(',', $quoted) . '}';
        }
        if (\is_array($value)) {
            return (string) json_encode($value, self::JSON_FLAGS);
        }

        return self::scalar($value);
    }

    /** @param array<string, mixed> $columns */
    private static function isJsonColumn(string $col, array $columns): bool
    {
        $path = self::parsePath($col);
        if ($path !== null && $path['keys'] !== []) {
            return true;
        }
        $type = $columns[$path['column'] ?? $col]['type'] ?? null;

        return \is_string($type) && preg_match('/^jsonb?$/i', trim($type)) === 1;
    }

    /**
     * Parse a column name or a JSON path; null when it is neither — anything
     * beyond letters, digits, `_` and the `->` / `->>` arrows.
     *
     * @return array{column: string, keys: list<string>, text: bool}|null
     */
    public static function parsePath(string $path): ?array
    {
        if (preg_match(self::PATH, $path, $m) !== 1) {
            return null;
        }
        $keys = ($m[2] ?? '') === '' ? [] : array_values(array_filter(explode('->', $m[2]), static fn (string $k): bool => $k !== ''));
        $text = isset($m[3]) && $m[3] !== '';
        if ($text) {
            $keys[] = $m[3];
        }

        return ['column' => $m[1], 'keys' => $keys, 'text' => $text];
    }

    /** JSON's text form, as Postgres' `->>` answers it. */
    public static function jsonText(mixed $v): ?string
    {
        return match (true) {
            $v === null => null,
            \is_string($v) => $v,
            \is_bool($v) => $v ? 'true' : 'false',
            \is_int($v) => (string) $v,
            default => (string) json_encode($v, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
        };
    }

    /**
     * Read a column or a JSON path off a row, as Postgres would: a missing
     * column or key is null, `->` keeps the JSON value, `->>` its text.
     *
     * @param array<string, mixed> $row
     */
    public static function readPath(array $row, string $col): mixed
    {
        $path = str_contains($col, '->') ? self::parsePath($col) : null;
        if ($path === null) {
            return $row[$col] ?? null;
        }
        $val = $row[$path['column']] ?? null;
        foreach ($path['keys'] as $key) {
            if (! \is_array($val)) {
                return null;
            }
            if (array_is_list($val) && $val !== []) {
                $val = ctype_digit($key) ? ($val[(int) $key] ?? null) : null;
            } else {
                $val = $val[$key] ?? null;
            }
            if ($val === null) {
                return null;
            }
        }

        return $path['text'] ? self::jsonText($val) : $val;
    }

    /**
     * @param array<string, mixed> $row
     * @param array<string, mixed> $where
     */
    public static function matches(array $row, array $where): bool
    {
        foreach ($where as $col => $cond) {
            // A JSON path (`col->key`, `col->>key`) reads into the column.
            $val = self::readPath($row, (string) $col);
            if (\is_array($cond) && isset($cond['op'])) {
                if (! self::compare($val, (string) $cond['op'], $cond['value'] ?? null)) {
                    return false;
                }
            } elseif (\is_array($cond)) {
                if (! \in_array($val, $cond, true)) {
                    return false;
                }
            } elseif ($val !== $cond) {
                return false;
            }
        }

        return true;
    }

    private static function compare(mixed $a, string $op, mixed $b): bool
    {
        return match ($op) {
            'eq', 'is' => $a === $b,
            'neq' => $a !== $b,
            'gt' => $a > $b,
            'gte' => $a >= $b,
            'lt' => $a < $b,
            'lte' => $a <= $b,
            'in' => \is_array($b) && \in_array($a, $b, true),
            'cs' => self::contains($a, self::containsOperand($b)),
            'like', 'ilike' => self::likeMatch((string) $a, (string) $b, $op === 'ilike'),
            default => false,
        };
    }

    private static function likeMatch(string $a, string $pattern, bool $insensitive): bool
    {
        $re = '/^' . str_replace(['%', '_'], ['.*', '.'], preg_quote($pattern, '/')) . '$/' . ($insensitive ? 'i' : '');

        return (bool) preg_match($re, $a);
    }

    /** A `cs` value as the mock compares it: a string is read as JSON or as `{a,b}`. */
    private static function containsOperand(mixed $b): mixed
    {
        if (! \is_string($b)) {
            return $b;
        }
        $decoded = json_decode($b, true);
        if (json_last_error() === JSON_ERROR_NONE) {
            return $decoded;
        }
        if (preg_match('/^\{(.*)\}$/s', trim($b), $m) !== 1) {
            return $b;
        }
        if ($m[1] === '') {
            return [];
        }

        return array_map(
            static fn (string $v): string => (string) preg_replace('/\\\\(.)/', '$1', (string) preg_replace('/^"(.*)"$/s', '$1', trim($v))),
            explode(',', $m[1]),
        );
    }

    /**
     * Postgres' `@>`: a list holds every value of the other list (or the one
     * value), an object holds every key of the other with a value that holds
     * it in turn, and a scalar holds only itself. Same as the JavaScript SDK.
     */
    private static function contains(mixed $a, mixed $b): bool
    {
        if ($a === null) {
            return false;
        }
        if (\is_array($a) && array_is_list($a)) {
            $wanted = \is_array($b) && array_is_list($b) ? $b : [$b];
            foreach ($wanted as $w) {
                $found = false;
                foreach ($a as $x) {
                    if (self::contains($x, $w)) {
                        $found = true;
                        break;
                    }
                }
                if (! $found) {
                    return false;
                }
            }

            return true;
        }
        if (\is_array($a)) {
            if (! \is_array($b) || (array_is_list($b) && $b !== [])) {
                return false;
            }
            foreach ($b as $k => $v) {
                if (! \array_key_exists($k, $a) || ! self::contains($a[$k], $v)) {
                    return false;
                }
            }

            return true;
        }

        return $a === $b;
    }
}
