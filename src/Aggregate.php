<?php

declare(strict_types=1);

namespace Revenexx\AppSdk;

/**
 * Counting and grouping in one read ({@see Client::aggregate()}).
 *
 * The client turns the App's request into a plan here: every name is checked
 * against the column / JSON-path pattern, so nothing but a column or a path
 * ever reaches the data plane's `select`. The remote adapter writes the plan
 * as PostgREST aggregates (`select=status,count()`); the mock computes the
 * same rows in memory. Mirrors the JavaScript SDK.
 *
 * A plan is an array:
 *   group:    list<array{path: string, key: string}>
 *   count:    bool
 *   measures: list<array{fn: string, path: string, key: string}>
 *   where:    array<string, mixed>
 *   inner:    list<array{name: string, entity: Entity, on: ?string, where: array<string, mixed>}>
 */
final class Aggregate
{
    public const FNS = ['sum', 'avg', 'min', 'max'];

    private const QUERY_KEYS = ['group', 'count', 'where', 'inner', 'sum', 'avg', 'min', 'max'];

    private const NAME = '/^[A-Za-z_][A-Za-z0-9_]{0,62}$/D';

    private static function refuse(string $message): HttpError
    {
        return new HttpError(400, "aggregate: {$message}", null, 'invalid_aggregate');
    }

    /** The key a column or a path answers under: `completeness->ratio` → `completeness_ratio`. */
    public static function key(string $path): string
    {
        return (string) preg_replace('/->>?/', '_', $path);
    }

    /**
     * @param array<string, mixed> $query
     * @return list<string>
     */
    private static function names(array $query, string $field): array
    {
        if (! \array_key_exists($field, $query)) {
            return [];
        }
        $value = $query[$field];
        if (! \is_array($value) || ! array_is_list($value)) {
            throw self::refuse("'{$field}' takes a list of columns");
        }
        foreach ($value as $name) {
            if (! \is_string($name) || Query::parsePath($name) === null) {
                $shown = \is_scalar($name) ? (string) $name : get_debug_type($name);
                throw self::refuse("'{$shown}' in '{$field}' is not a column or a JSON path");
            }
        }

        return $value;
    }

    /**
     * Check an App's aggregate request and fix its answer keys. `$resolve`
     * finds another entity of the same client by name, for an inner join.
     *
     * @param array<string, mixed>          $query
     * @param callable(string): ?Entity     $resolve
     * @return array<string, mixed> the plan
     */
    public static function plan(Entity $entity, array $query, callable $resolve): array
    {
        if ($query !== [] && array_is_list($query)) {
            throw self::refuse('takes an object');
        }
        $unknown = array_values(array_diff(array_map('strval', array_keys($query)), self::QUERY_KEYS));
        if ($unknown !== []) {
            throw self::refuse("unknown option '{$unknown[0]}'");
        }

        $group = array_map(
            static fn (string $path): array => ['path' => $path, 'key' => self::key($path)],
            self::names($query, 'group'),
        );
        $measures = [];
        foreach (self::FNS as $fn) {
            foreach (self::names($query, $fn) as $path) {
                $measures[] = ['fn' => $fn, 'path' => $path, 'key' => "{$fn}_" . self::key($path)];
            }
        }
        if (\array_key_exists('count', $query) && ! \is_bool($query['count'])) {
            throw self::refuse("'count' is true or false");
        }
        $count = $query['count'] ?? $measures === [];
        if (! $count && $measures === []) {
            throw self::refuse('needs count or a measure');
        }

        $keys = [...array_column($group, 'key'), ...($count ? ['count'] : []), ...array_column($measures, 'key')];
        foreach ($keys as $i => $k) {
            if (array_search($k, $keys, true) !== $i) {
                throw self::refuse("'{$k}' is asked for twice");
            }
        }

        $inner = [];
        if (\array_key_exists('inner', $query)) {
            if (! \is_array($query['inner']) || ($query['inner'] !== [] && array_is_list($query['inner']))) {
                throw self::refuse("'inner' takes an object keyed by entity");
            }
            foreach ($query['inner'] as $name => $filter) {
                $name = (string) $name;
                $related = preg_match(self::NAME, $name) === 1 ? $resolve($name) : null;
                if ($related === null) {
                    throw self::refuse("'{$name}' in 'inner' is not an entity of this client");
                }
                if (! \is_array($filter) || ! isset($filter['where']) || ! \is_array($filter['where'])) {
                    throw self::refuse("'inner.{$name}' needs a where");
                }
                $on = $filter['on'] ?? null;
                if ($on !== null && (! \is_string($on) || preg_match(self::NAME, $on) !== 1)) {
                    throw self::refuse("'inner.{$name}.on' is not a column");
                }
                $inner[] = ['name' => $name, 'entity' => $related, 'on' => $on, 'where' => $filter['where']];
            }
        }

        return ['group' => $group, 'count' => $count, 'measures' => $measures, 'where' => $query['where'] ?? [], 'inner' => $inner];
    }

    /**
     * A path as PostgREST reads it, the last hop as text: `completeness->>ratio`.
     *
     * @param array{column: string, keys: list<string>, text: bool} $p
     */
    private static function textPath(array $p): string
    {
        if ($p['keys'] === []) {
            return $p['column'];
        }
        $keys = $p['keys'];
        $last = array_pop($keys);

        return $p['column'] . implode('', array_map(static fn (string $k): string => "->{$k}", $keys)) . "->>{$last}";
    }

    /**
     * The plan as a PostgREST querystring: the filters, the inner joins'
     * filters, and `select` of the group columns and the aggregates, each
     * under its answer key.
     *
     * @param array<string, mixed> $plan
     */
    public static function params(Entity $entity, array $plan): string
    {
        $pairs = [];
        $where = Query::toParams(['where' => $plan['where']], $entity->columns);
        if ($where !== '') {
            $pairs[] = $where;
        }
        $select = [];
        foreach ($plan['group'] as $g) {
            $p = Query::parsePath($g['path']);
            $select[] = $p['keys'] !== [] ? "{$g['key']}:" . self::textPath($p) : $p['column'];
        }
        if ($plan['count']) {
            $select[] = 'count()';
        }
        foreach ($plan['measures'] as $m) {
            $p = Query::parsePath($m['path']);
            // A JSON value is read as text and cast, so a JSON null is no value
            // rather than a failed cast.
            $select[] = $p['keys'] !== []
                ? "{$m['key']}:" . self::textPath($p) . "::numeric.{$m['fn']}()"
                : "{$m['key']}:{$p['column']}.{$m['fn']}()";
        }
        // An empty spread (`...table!inner()`): an embed PostgREST would add to
        // the GROUP BY, which an empty one cannot carry; a spread adds no
        // column. A spread takes no alias, so its filters name the table.
        foreach ($plan['inner'] as $j) {
            $select[] = "...{$j['entity']->table}" . ($j['on'] !== null ? "!{$j['on']}" : '') . '!inner()';
            $filters = Query::toParams(['where' => $j['where']], $j['entity']->columns);
            if ($filters !== '') {
                foreach (explode('&', $filters) as $pair) {
                    $pairs[] = rawurlencode($j['entity']->table . '.') . $pair;
                }
            }
        }
        $pairs[] = 'select=' . rawurlencode(implode(',', $select));

        return implode('&', $pairs);
    }

    private static function toNumber(mixed $v): mixed
    {
        return \is_string($v) && trim($v) !== '' && is_numeric($v) ? $v + 0 : $v;
    }

    /**
     * The data plane's rows with `count` and the measures as numbers, each key
     * present, null for no value.
     *
     * @param array<int, array<string, mixed>> $rows
     * @param array<string, mixed>             $plan
     * @return list<array<string, mixed>>
     */
    public static function answer(array $rows, array $plan): array
    {
        $out = [];
        foreach ($rows as $row) {
            $r = [];
            foreach ($plan['group'] as $g) {
                $r[$g['key']] = $row[$g['key']] ?? null;
            }
            if ($plan['count']) {
                $r['count'] = self::toNumber($row['count'] ?? 0);
            }
            foreach ($plan['measures'] as $m) {
                $r[$m['key']] = isset($row[$m['key']]) ? self::toNumber($row[$m['key']]) : null;
            }
            $out[] = $r;
        }

        return $out;
    }

    /** A JSON value cast to numeric, as `::numeric` would: a non-number is a 400. */
    private static function numeric(string $v): int|float
    {
        if (trim($v) === '' || ! is_numeric($v)) {
            throw new HttpError(400, 'a value in the request has the wrong format', null, 'invalid_value', [
                'source' => 'mock',
                'sqlstate' => '22P02',
                'value' => $v,
            ]);
        }

        return $v + 0;
    }

    /**
     * @param list<array<string, mixed>>                         $rows
     * @param array{fn: string, path: string, key: string}       $m
     */
    private static function measure(array $rows, array $m): mixed
    {
        $p = Query::parsePath($m['path']);
        $json = $p['keys'] !== [];
        $values = [];
        foreach ($rows as $r) {
            $v = $json ? Query::readPath($r, self::textPath($p)) : Query::readPath($r, $p['column']);
            if ($v === null) {
                continue;
            }
            $values[] = $json ? self::numeric((string) $v) : $v;
        }
        if ($values === []) {
            return null;
        }
        if ($m['fn'] === 'sum' || $m['fn'] === 'avg') {
            $sum = 0;
            foreach ($values as $v) {
                $sum += $v + 0;
            }

            return $m['fn'] === 'sum' ? $sum : $sum / \count($values);
        }
        // min / max: numbers as numbers, anything else (a date) as stored.
        $numbers = array_filter($values, static fn (mixed $v): bool => \is_int($v) || \is_float($v));
        if (\count($numbers) === \count($values)) {
            usort($values, static fn (mixed $a, mixed $b): int => $a <=> $b);
        } else {
            usort($values, static fn (mixed $a, mixed $b): int => strcmp((string) $a, (string) $b));
        }

        return $m['fn'] === 'min' ? $values[0] : $values[\count($values) - 1];
    }

    /**
     * The plan computed over rows already filtered: one row per group in the
     * order the groups first appear, one row in all without a group (even
     * over none).
     *
     * @param list<array<string, mixed>> $rows
     * @param array<string, mixed>       $plan
     * @return list<array<string, mixed>>
     */
    public static function inMemory(array $rows, array $plan): array
    {
        $groups = [];
        foreach ($rows as $row) {
            $values = [];
            foreach ($plan['group'] as $g) {
                $p = Query::parsePath($g['path']);
                $values[] = $p['keys'] !== [] ? Query::readPath($row, self::textPath($p)) : Query::readPath($row, $p['column']);
            }
            $id = json_encode($values);
            $groups[$id] ??= ['values' => $values, 'rows' => []];
            $groups[$id]['rows'][] = $row;
        }
        if ($plan['group'] === [] && $groups === []) {
            $groups['[]'] = ['values' => [], 'rows' => []];
        }

        $out = [];
        foreach ($groups as $bucket) {
            $r = [];
            foreach ($plan['group'] as $i => $g) {
                $r[$g['key']] = $bucket['values'][$i] ?? null;
            }
            if ($plan['count']) {
                $r['count'] = \count($bucket['rows']);
            }
            foreach ($plan['measures'] as $m) {
                $r[$m['key']] = self::measure($bucket['rows'], $m);
            }
            $out[] = $r;
        }

        return $out;
    }

    /**
     * How two entities are linked, for the mock's inner join: the column on
     * each side. `$on` names the foreign-key column on either side; without it
     * the one declared `references` between the two is used.
     *
     * @return array{local: string, remote: string}
     */
    public static function joinColumns(Entity $entity, Entity $related, ?string $on = null): array
    {
        $outward = static function (string $col) use ($entity, $related): ?array {
            $r = $entity->columns[$col]['references'] ?? null;

            return \is_array($r) && ($r['entity'] ?? null) === $related->name
                ? ['local' => $col, 'remote' => \is_string($r['column'] ?? null) ? $r['column'] : $related->pk]
                : null;
        };
        $inward = static function (string $col) use ($entity, $related): ?array {
            $r = $related->columns[$col]['references'] ?? null;

            return \is_array($r) && ($r['entity'] ?? null) === $entity->name
                ? ['local' => \is_string($r['column'] ?? null) ? $r['column'] : $entity->pk, 'remote' => $col]
                : null;
        };
        if ($on !== null) {
            $link = $outward($on) ?? $inward($on);
            if ($link !== null) {
                return $link;
            }
        } else {
            $links = array_values(array_filter([
                ...array_map($outward, array_map('strval', array_keys($entity->columns))),
                ...array_map($inward, array_map('strval', array_keys($related->columns))),
            ]));
            if (\count($links) === 1) {
                return $links[0];
            }
        }

        throw new \RuntimeException(
            "mock: cannot tell how '{$entity->name}' and '{$related->name}' are linked — declare one column `references` between them, or name it in inner.{$related->name}.on",
        );
    }
}
