<?php

declare(strict_types=1);

namespace Revenexx\AppSdk\Adapter;

use Revenexx\AppSdk\Adapter;
use Revenexx\AppSdk\Aggregate;
use Revenexx\AppSdk\AggregatesRows;
use Revenexx\AppSdk\CountsRows;
use Revenexx\AppSdk\HttpError;
use Revenexx\AppSdk\EmitsEvents;
use Revenexx\AppSdk\EmitTarget;
use Revenexx\AppSdk\Entity;
use Revenexx\AppSdk\Query;
use Revenexx\AppSdk\RecordsEvents;
use Revenexx\AppSdk\RoundTrip;
use Revenexx\AppSdk\CreatesMany;
use Revenexx\AppSdk\UpdatesConditionally;

/**
 * In-memory adapter. Zero infrastructure: develop + unit-test App logic against
 * fixtures. Does NOT enforce RLS, constraints, triggers or PostgREST semantics —
 * run the `remote` adapter against a dev tenant for that fidelity before deploy.
 */
final class MockAdapter implements Adapter, AggregatesRows, CountsRows, CreatesMany, EmitsEvents, RecordsEvents, UpdatesConditionally
{
    /** @var array<string, array<array-key, array<string, mixed>>> */
    private array $store = [];

    /** @var array<int, array<string, mixed>> */
    private array $events = [];

    /** @param array<string, array<int, array<string, mixed>>> $seed */
    public function __construct(private readonly array $seed = [])
    {
    }

    public function kind(): string
    {
        return 'mock';
    }

    /** @return array<array-key, array<string, mixed>> */
    private function &table(Entity $entity): array
    {
        if (! isset($this->store[$entity->name])) {
            $rows = [];
            foreach ($this->seed[$entity->name] ?? [] as $r) {
                $rows[$r[$entity->pk]] = $r;
            }
            $this->store[$entity->name] = $rows;
        }

        return $this->store[$entity->name];
    }

    public function list(Entity $entity, array $query = []): array
    {
        return self::shape($this->filter($entity, $query), $query);
    }

    public function page(Entity $entity, array $query = []): array
    {
        $rows = $this->filter($entity, $query);

        return [
            'items' => self::shape($rows, $query),
            'total' => \count($rows),
            'limit' => isset($query['limit']) ? (int) $query['limit'] : null,
            'offset' => isset($query['offset']) ? (int) $query['offset'] : null,
        ];
    }

    /**
     * @param array<string, mixed> $query
     * @return array<int, array<string, mixed>>
     */
    private function filter(Entity $entity, array $query): array
    {
        self::assertWhereColumns($entity, $query['where'] ?? []);

        return array_values(array_filter(
            $this->table($entity),
            static fn (array $r): bool => Query::matches($r, $query['where'] ?? []),
        ));
    }

    /**
     * The plan computed in memory: filtered as `list` filters, narrowed by each
     * inner join to rows with a matching related row, then grouped. A column
     * the entity does not have is the data plane's 400, as for `list`.
     */
    public function aggregate(Entity $entity, array $plan): array
    {
        self::assertWhereColumns($entity, $plan['where']);
        self::assertWhereColumns($entity, array_fill_keys(array_column([...$plan['group'], ...$plan['measures']], 'path'), true));
        $rows = $this->filter($entity, ['where' => $plan['where']]);
        foreach ($plan['inner'] as $join) {
            self::assertWhereColumns($join['entity'], $join['where']);
            ['local' => $local, 'remote' => $remote] = Aggregate::joinColumns($entity, $join['entity'], $join['on']);
            $keys = [];
            foreach ($this->filter($join['entity'], ['where' => $join['where']]) as $r) {
                if (isset($r[$remote])) {
                    $keys[] = $r[$remote];
                }
            }
            $rows = array_values(array_filter(
                $rows,
                static fn (array $r): bool => isset($r[$local]) && \in_array($r[$local], $keys, true),
            ));
        }

        return Aggregate::inMemory($rows, $plan);
    }

    /**
     * Apply order → offset → limit → select to an already-filtered row set.
     *
     * @param array<int, array<string, mixed>> $rows
     * @param array<string, mixed>             $query
     * @return array<int, array<string, mixed>>
     */
    private static function shape(array $rows, array $query): array
    {

        if (! empty($query['order'])) {
            [$col, $dir] = array_pad(explode('.', (string) $query['order']), 2, 'asc');
            usort($rows, static fn (array $a, array $b): int => ($a[$col] ?? null) <=> ($b[$col] ?? null));
            if ($dir === 'desc') {
                $rows = array_reverse($rows);
            }
        }
        if (! empty($query['offset'])) {
            $rows = \array_slice($rows, (int) $query['offset']);
        }
        if (isset($query['limit'])) {
            $rows = \array_slice($rows, 0, (int) $query['limit']);
        }
        if (! empty($query['select']) && \is_array($query['select'])) {
            $cols = $query['select'];
            $rows = array_map(
                static fn (array $r): array => array_intersect_key($r, array_flip($cols)),
                $rows,
            );
        }

        return $rows;
    }

    /**
     * A `where` on a column the entity does not have. PostgREST answers that
     * with 400 (SQLSTATE 42703), which the remote adapter maps to `400
     * bad_request`; the mock used to filter every row out and return [],
     * so a test passed against a call that fails in production. Mirrors the JavaScript SDK's
     * mock. `tenant_id` exists on every table without being declared, and so
     * do the columns the entity's `trash` / `external_id` flags add; an
     * entity without column metadata is not checked.
     *
     * @param array<string, mixed> $where
     */
    private static function assertWhereColumns(Entity $entity, array $where): void
    {
        if ($entity->columns === [] || $where === []) {
            return;
        }
        $unknown = array_values(array_filter(
            array_keys($where),
            static function (string|int $key) use ($entity): bool {
                // A JSON path (`completeness->>ratio`) names the column it reads into.
                $k = str_contains((string) $key, '->') ? (Query::parsePath((string) $key)['column'] ?? (string) $key) : $key;

                return ! \array_key_exists($k, $entity->columns)
                    && ! \in_array($k, Entity::IMPLICIT_COLUMNS, true)
                    && ! \in_array((string) $k, $entity->flagColumns(), true);
            },
        ));
        if ($unknown !== []) {
            // Same status, code and message as the remote adapter; the offending
            // key travels on serverDetail (logged, not returned).
            throw new HttpError(400, 'the request could not be processed', null, 'bad_request', [
                'source' => 'mock',
                'entity' => $entity->name,
                'unknownColumns' => $unknown,
            ]);
        }
    }

    public function get(Entity $entity, int|string $id): ?array
    {
        return $this->table($entity)[$id] ?? null;
    }

    /**
     * A key that is not a declared column is the same 400 `unknown_field` the
     * remote adapter raises, so a test cannot pass on a write production refuses.
     */
    public function create(Entity $entity, array $data): array
    {
        $entity->assertKnownFields($data);
        // A row of defaults from nothing is what production refuses too.
        Entity::assertCreatable($data);
        self::assertInsertableColumns($entity, [$data]);
        $row = $this->applyDefaults($entity, $data);
        if (! isset($row[$entity->pk])) {
            $row[$entity->pk] = self::uuid();
        }
        // Through table(), so a seed not yet read is not lost.
        $table = &$this->table($entity);
        $table[$row[$entity->pk]] = $row;

        return $row;
    }

    /**
     * One statement in Postgres: a primary key twice in the batch, or one the
     * table already holds, is the 409 the remote adapter maps from 23505, and
     * nothing is stored.
     */
    public function createMany(Entity $entity, array $rows): array
    {
        $out = [];
        $records = $entity->bulkRecords($rows);
        self::assertInsertableColumns($entity, $records);
        foreach ($records as $record) {
            $row = $this->applyDefaults($entity, $record);
            if (! isset($row[$entity->pk])) {
                $row[$entity->pk] = self::uuid();
            }
            $out[] = $row;
        }
        $table = &$this->table($entity);
        $seen = [];
        foreach ($out as $row) {
            $id = $row[$entity->pk];
            if (isset($seen[$id]) || \array_key_exists($id, $table)) {
                throw new HttpError(409, 'a record with this value already exists', null, 'unique_violation', [
                    'source' => 'mock',
                    'entity' => $entity->name,
                    'duplicate' => $id,
                ]);
            }
            $seen[$id] = true;
        }
        foreach ($out as $row) {
            $table[$row[$entity->pk]] = $row;
        }

        return $out;
    }

    public function update(Entity $entity, int|string $id, array $patch): array
    {
        $entity->assertKnownFields($patch);
        self::assertUpdatableColumns($entity, $patch);
        $cur = $this->table($entity)[$id] ?? null;
        if ($cur === null) {
            throw HttpError::notFound("mock: {$entity->name}/{$id} not found");
        }

        return $this->write($entity, $id, $cur, $patch);
    }

    /**
     * A condition on a column the entity does not have is PostgREST's 400, not
     * a lost race: answering null would read as "somebody else moved it".
     */
    public function updateIf(Entity $entity, int|string $id, array $where, array $patch): ?array
    {
        self::assertWhereColumns($entity, $where);
        $entity->assertKnownFields($patch);
        self::assertUpdatableColumns($entity, $patch);
        $cur = $this->table($entity)[$id] ?? null;
        if ($cur === null || ! Query::matches($cur, $where)) {
            return null;
        }

        return $this->write($entity, $id, $cur, $patch);
    }

    /**
     * Baseline grants no INSERT on `tenant_id` — the data plane writes the
     * tenant — nor on a key the store assigns (serial, or default
     * gen_random_uuid()), so PostgREST answers a POST naming either, even as
     * null, with SQLSTATE 42501. The mock refuses them as the remote adapter
     * reports it, and the client names the field (`400 store_owned_field`) for
     * both adapters alike. A key the caller assigns is granted and written.
     * Seeded rows are not writes. Same rule as the JavaScript mock.
     *
     * @param list<array<string, mixed>> $records
     */
    private static function assertInsertableColumns(Entity $entity, array $records): void
    {
        $pk = $entity->pk !== '' ? $entity->pk : 'id';
        $candidates = RoundTrip::storeAssignsKey($pk, $entity->columns) ? ['tenant_id', $pk] : ['tenant_id'];
        $refused = [];
        foreach (array_unique($candidates) as $k) {
            foreach ($records as $record) {
                if (\is_array($record) && \array_key_exists($k, $record)) {
                    $refused[] = $k;
                    break;
                }
            }
        }
        if ($refused === []) {
            return;
        }
        sort($refused, SORT_STRING);

        throw new HttpError(401, 'unauthenticated', null, 'bad_request', [
            'source' => 'mock',
            'entity' => $entity->name,
            'sqlstate' => '42501',
            'columns' => $refused,
        ]);
    }

    /**
     * Baseline grants no UPDATE on the primary key or on `tenant_id`, so
     * PostgREST answers a PATCH naming either — even with the value the row
     * holds — with SQLSTATE 42501, which the remote adapter answers 401
     * (`bad_request`, `unauthenticated`). The client drops a key or tenant that
     * repeats the record before an adapter sees it; this is the backstop that
     * keeps a test from passing on a write production refuses. Same rule as
     * the JavaScript mock.
     *
     * @param array<string|int, mixed> $patch
     */
    private static function assertUpdatableColumns(Entity $entity, array $patch): void
    {
        $refused = array_values(array_filter(
            array_unique([$entity->pk !== '' ? $entity->pk : 'id', 'tenant_id']),
            static fn (string $k): bool => \array_key_exists($k, $patch),
        ));
        if ($refused === []) {
            return;
        }
        sort($refused, SORT_STRING);

        throw new HttpError(401, 'unauthenticated', null, 'bad_request', [
            'source' => 'mock',
            'entity' => $entity->name,
            'sqlstate' => '42501',
            'columns' => $refused,
        ]);
    }

    /**
     * @param array<string, mixed> $cur
     * @param array<string, mixed> $patch
     * @return array<string, mixed>
     */
    private function write(Entity $entity, int|string $id, array $cur, array $patch): array
    {
        $row = [...$cur, ...$patch];
        // Baseline's trigger stamps updated_at when the row changes; a write of
        // the values the row already holds stamps nothing.
        $changed = false;
        foreach ($patch as $k => $v) {
            if (! \array_key_exists($k, $cur) || json_encode($v) !== json_encode($cur[$k])) {
                $changed = true;
                break;
            }
        }
        if (isset($entity->columns['updated_at']) && $changed) {
            $row['updated_at'] = gmdate('c');
        }
        $this->store[$entity->name][$id] = $row;

        return $row;
    }

    public function remove(Entity $entity, int|string $id): void
    {
        // Through table(), so a seed not yet read is not brought back later.
        $table = &$this->table($entity);
        unset($table[$id]);
    }

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    private function applyDefaults(Entity $entity, array $data): array
    {
        $row = $data;
        foreach ($entity->columns as $col => $def) {
            if (isset($row[$col]) || ! \is_array($def)) {
                continue;
            }
            $d = $def['default'] ?? null;
            if ($d === null) {
                continue;
            }
            if (preg_match('/gen_random_uuid/i', (string) $d)) {
                $row[$col] = self::uuid();
            } elseif (preg_match('/now\(\)|current_timestamp/i', (string) $d)) {
                $row[$col] = gmdate('c');
            } elseif (preg_match("/^'(.*)'$/", trim((string) $d), $m)) {
                $row[$col] = $m[1];
            }
        }

        return $row;
    }

    /**
     * Record instead of publish, so an App can assert what it fired without any
     * infrastructure. The signature and the answer are the remote adapter's,
     * deliberately: a double that drifts from the real surface is how a test
     * passes while production breaks.
     *
     * @param array<string, mixed> $data
     * @param array{topicId?: ?string, metadata?: array<string, mixed>, id?: ?string} $options
     * @return array{id: string, topic: string}
     */
    public function emit(EmitTarget $target, array $data = [], array $options = []): array
    {
        $result = [
            'id' => $options['id'] ?? 'evt_' . str_replace('-', '', self::uuid()),
            'topic' => $target->descriptor->topic,
        ];

        // Idempotency the way the outbox gives it: a second emit under an id
        // already used is a no-op and the FIRST payload stands. A mock that
        // recorded both would let a test pass that production silently drops.
        foreach ($this->events as $recorded) {
            if (($recorded['result']['id'] ?? null) === $result['id']) {
                return $result;
            }
        }

        $this->events[] = [
            'event' => $target->name,
            'topic' => $result['topic'],
            'data' => $data,
            'options' => $options,
            'result' => $result,
        ];

        return $result;
    }

    /** @return array<int, array<string, mixed>> */
    public function emitted(): array
    {
        // PHP arrays are copied on assignment, so callers cannot rewrite what
        // the next assertion reads.
        return $this->events;
    }

    private static function uuid(): string
    {
        $b = random_bytes(16);
        $b[6] = \chr((\ord($b[6]) & 0x0F) | 0x40);
        $b[8] = \chr((\ord($b[8]) & 0x3F) | 0x80);

        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($b), 4));
    }
}
