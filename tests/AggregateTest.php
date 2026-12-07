<?php

declare(strict_types=1);

namespace Revenexx\AppSdk\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Revenexx\AppSdk\Adapter;
use Revenexx\AppSdk\Adapter\MockAdapter;
use Revenexx\AppSdk\Adapter\RemoteAdapter;
use Revenexx\AppSdk\Client;
use Revenexx\AppSdk\Entity;
use Revenexx\AppSdk\HttpError;
use Revenexx\AppSdk\Query;

/**
 * `Client::aggregate` — counting and grouping in one read (specs/aggregates.md),
 * JSON paths and `cs` in a where (specs/query-language.md AC-10, AC-11) and a
 * read past the time limit (specs/data-plane-errors.md AC-8).
 */
final class AggregateTest extends TestCase
{
    /** @return array<string, Entity> */
    private static function entities(): array
    {
        return [
            'products' => new Entity(
                name: 'products',
                table: 'revenexx__products__products',
                columns: ['id' => ['type' => 'uuid', 'pk' => true], 'sku' => ['type' => 'text']],
                ops: ['list', 'get'],
                trash: true,
            ),
            'classifications' => new Entity(
                name: 'classifications',
                table: 'revenexx__products__product_classifications',
                columns: [
                    'id' => ['type' => 'uuid', 'pk' => true],
                    'product_id' => ['type' => 'uuid', 'references' => ['entity' => 'products', 'column' => 'id']],
                    'system' => ['type' => 'text'],
                    'class_code' => ['type' => 'text'],
                    'position' => ['type' => 'integer'],
                    'tags' => ['type' => 'text[]'],
                    'completeness' => ['type' => 'jsonb'],
                    'created_at' => ['type' => 'timestamptz'],
                ],
                ops: ['list', 'get'],
            ),
            'hidden' => new Entity(name: 'hidden', table: 't_hidden', columns: ['id' => ['type' => 'uuid']], ops: ['get']),
        ];
    }

    /** @return array<string, list<array<string, mixed>>> */
    private static function seed(): array
    {
        return [
            'products' => [
                ['id' => 'p1', 'sku' => 'A', 'deleted_at' => null],
                ['id' => 'p2', 'sku' => 'B', 'deleted_at' => null],
                ['id' => 'p3', 'sku' => 'C', 'deleted_at' => '2026-12-01T00:00:00Z'],
            ],
            'classifications' => [
                ['id' => 'c1', 'product_id' => 'p1', 'system' => 'ECLASS', 'class_code' => '27-01', 'position' => 1, 'tags' => ['x', 'y'], 'completeness' => ['ratio' => 0.5], 'created_at' => '2026-01-02'],
                ['id' => 'c2', 'product_id' => 'p2', 'system' => 'ECLASS', 'class_code' => '27-01', 'position' => 3, 'tags' => ['y'], 'completeness' => ['ratio' => 1], 'created_at' => '2026-01-01'],
                ['id' => 'c3', 'product_id' => 'p3', 'system' => 'ECLASS', 'class_code' => '27-02', 'position' => 2, 'tags' => [], 'completeness' => null, 'created_at' => '2026-01-03'],
                ['id' => 'c4', 'product_id' => 'p1', 'system' => 'ETIM', 'class_code' => 'EC01', 'position' => 5, 'tags' => ['x'], 'completeness' => ['ratio' => '0.25'], 'created_at' => '2026-01-04'],
            ],
        ];
    }

    private static function mock(): Client
    {
        return new Client(new MockAdapter(self::seed()), self::entities());
    }

    /** @return array{Client, \ArrayObject<int, string>} */
    private static function remote(string $body = '[]', int $status = 200): array
    {
        $urls = new \ArrayObject();
        $adapter = new RemoteAdapter('http://pgrst:3000', transport: static function (string $method, string $url) use ($urls, $body, $status): array {
            $urls[] = "{$method} {$url}";

            return ['status' => $status, 'body' => $body];
        });

        return [new Client($adapter, self::entities()), $urls];
    }

    /** @return list<array{string, string}> */
    private static function params(string $call): array
    {
        $qs = (string) parse_url(explode(' ', $call, 2)[1], PHP_URL_QUERY);

        return array_map(static fn (string $p): array => array_map('rawurldecode', explode('=', $p, 2)), explode('&', $qs));
    }

    private static function e(string $name): Entity
    {
        return self::entities()[$name];
    }

    // aggregates AC-1 — One row per group, with its count
    #[Group('spec:aggregates:AC-1')]
    #[Group('spec:aggregates')]
    public function testAnswersOneRowPerGroupWithItsCount(): void
    {
        self::assertSame([
            ['system' => 'ECLASS', 'class_code' => '27-01', 'count' => 2],
            ['system' => 'ECLASS', 'class_code' => '27-02', 'count' => 1],
            ['system' => 'ETIM', 'class_code' => 'EC01', 'count' => 1],
        ], self::mock()->aggregate(self::e('classifications'), ['group' => ['system', 'class_code']]));

        [$db, $urls] = self::remote('[{"system":"ECLASS","class_code":"27-01","count":2}]');
        self::assertSame([['system' => 'ECLASS', 'class_code' => '27-01', 'count' => 2]], $db->aggregate(self::e('classifications'), ['group' => ['system', 'class_code']]));
        self::assertCount(1, $urls);
        self::assertStringStartsWith('GET http://pgrst:3000/revenexx__products__product_classifications?', $urls[0]);
        self::assertSame([['select', 'system,class_code,count()']], self::params($urls[0]));
    }

    // aggregates AC-2 — A measure answers under its function and path
    #[Group('spec:aggregates:AC-2')]
    #[Group('spec:aggregates')]
    public function testAnswersEachMeasureUnderItsFunctionAndPath(): void
    {
        $rows = self::mock()->aggregate(self::e('classifications'), [
            'group' => ['class_code'],
            'count' => true,
            'avg' => ['completeness->ratio'],
            'sum' => ['position'],
            'max' => ['position', 'created_at'],
            'min' => ['completeness->>ratio'],
        ]);
        self::assertEquals([
            ['class_code' => '27-01', 'count' => 2, 'sum_position' => 4, 'avg_completeness_ratio' => 0.75, 'min_completeness_ratio' => 0.5, 'max_position' => 3, 'max_created_at' => '2026-01-02'],
            ['class_code' => '27-02', 'count' => 1, 'sum_position' => 2, 'avg_completeness_ratio' => null, 'min_completeness_ratio' => null, 'max_position' => 2, 'max_created_at' => '2026-01-03'],
            ['class_code' => 'EC01', 'count' => 1, 'sum_position' => 5, 'avg_completeness_ratio' => 0.25, 'min_completeness_ratio' => 0.25, 'max_position' => 5, 'max_created_at' => '2026-01-04'],
        ], $rows);

        [$db, $urls] = self::remote('[{"class_code":"27-01","count":"2","avg_completeness_ratio":"0.75","sum_position":4},{"class_code":"x","count":1,"avg_completeness_ratio":null,"sum_position":null}]');
        $rows = $db->aggregate(self::e('classifications'), ['group' => ['class_code'], 'count' => true, 'avg' => ['completeness->ratio'], 'sum' => ['position']]);
        self::assertSame([['select', 'class_code,count(),sum_position:position.sum(),avg_completeness_ratio:completeness->>ratio::numeric.avg()']], self::params($urls[0]));
        self::assertSame([
            ['class_code' => '27-01', 'count' => 2, 'sum_position' => 4, 'avg_completeness_ratio' => 0.75],
            ['class_code' => 'x', 'count' => 1, 'sum_position' => null, 'avg_completeness_ratio' => null],
        ], $rows);
    }

    // aggregates AC-2 — A measure answers under its function and path
    #[Group('spec:aggregates:AC-2')]
    #[Group('spec:aggregates')]
    public function testAJsonValueThatIsNotANumberFailsLikeTheCast(): void
    {
        $db = new Client(new MockAdapter(['classifications' => [['id' => 'x', 'completeness' => ['ratio' => 'n/a']]]]), self::entities());
        try {
            $db->aggregate(self::e('classifications'), ['avg' => ['completeness->ratio']]);
            self::fail('expected a refusal');
        } catch (HttpError $e) {
            self::assertSame([400, 'invalid_value'], [$e->status, $e->errorCode]);
        }
    }

    // aggregates AC-3 — Without a group, one row in all
    #[Group('spec:aggregates:AC-3')]
    #[Group('spec:aggregates')]
    public function testAnswersOneRowWithoutAGroup(): void
    {
        $db = self::mock();
        self::assertSame([['count' => 4]], $db->aggregate(self::e('classifications')));
        self::assertSame([['count' => 0, 'avg_position' => null]], $db->aggregate(self::e('classifications'), ['where' => ['system' => 'NONE'], 'count' => true, 'avg' => ['position']]));
    }

    // aggregates AC-4 — Count is on unless a measure is asked for
    #[Group('spec:aggregates:AC-4')]
    #[Group('spec:aggregates')]
    public function testCountsUnlessAMeasureIsAskedFor(): void
    {
        $db = self::mock();
        self::assertSame([['system' => 'ECLASS', 'count' => 3], ['system' => 'ETIM', 'count' => 1]], $db->aggregate(self::e('classifications'), ['group' => ['system']]));
        self::assertSame([['system' => 'ECLASS', 'sum_position' => 6], ['system' => 'ETIM', 'sum_position' => 5]], $db->aggregate(self::e('classifications'), ['group' => ['system'], 'sum' => ['position']]));
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function refused(): iterable
    {
        yield 'a select fragment' => [['group' => ['status,tenant_id']]];
        yield 'a function call' => [['group' => ['count()']]];
        yield 'a cast' => [['sum' => ['n::text']]];
        yield 'a text hop before the end' => [['avg' => ['a->b->>c->d']]];
        yield 'an alias' => [['max' => ['x:y']]];
        yield 'a group that is no list' => [['group' => 'status']];
        yield 'an unknown option' => [['select' => ['id']]];
        yield 'nothing to compute' => [['count' => false]];
        yield 'a key twice' => [['group' => ['completeness->ratio', 'completeness_ratio']]];
        yield 'an inner name that is no entity' => [['inner' => ['nope' => ['where' => []]]]];
        yield 'an inner without where' => [['inner' => ['products' => []]]];
    }

    /** @param array<string, mixed> $query */
    // aggregates AC-5 — A name that is not a column or a JSON path is refused
    #[Group('spec:aggregates:AC-5')]
    #[Group('spec:aggregates')]
    #[DataProvider('refused')]
    public function testRefusesWhatIsNotAColumnOrAJsonPath(array $query): void
    {
        [$db, $urls] = self::remote();
        try {
            $db->aggregate(self::e('classifications'), $query);
            self::fail('expected a refusal');
        } catch (HttpError $e) {
            self::assertSame([400, 'invalid_aggregate'], [$e->status, $e->errorCode]);
        }
        self::assertCount(0, $urls);
    }

    // aggregates AC-6 — The where filters as a list does
    #[Group('spec:aggregates:AC-6')]
    #[Group('spec:aggregates')]
    public function testFiltersWithTheWhereAListTakes(): void
    {
        $db = self::mock();
        $e = self::e('classifications');
        self::assertSame([['count' => 1]], $db->aggregate($e, ['where' => ['completeness' => ['op' => 'cs', 'value' => ['ratio' => 1]]]]));
        self::assertSame([['count' => 1]], $db->aggregate($e, ['where' => ['completeness->>ratio' => '0.5']]));
        self::assertSame(
            [['system' => 'ECLASS', 'count' => 1], ['system' => 'ETIM', 'count' => 1]],
            $db->aggregate($e, ['where' => ['tags' => ['op' => 'cs', 'value' => ['x']]], 'group' => ['system']]),
        );

        $where = ['system' => 'ECLASS', 'completeness->>ratio' => ['op' => 'gte', 'value' => 0.5], 'tags' => ['op' => 'cs', 'value' => ['x']]];
        [$remote, $urls] = self::remote();
        $remote->aggregate($e, ['where' => $where]);
        $remote->list($e, ['where' => $where]);
        $agg = array_values(array_filter(self::params($urls[0]), static fn (array $p): bool => $p[0] !== 'select'));
        self::assertSame(self::params($urls[1]), $agg);
        self::assertSame([['system', 'eq.ECLASS'], ['completeness->>ratio', 'gte.0.5'], ['tags', 'cs.{"x"}']], $agg);
    }

    // aggregates AC-7 — An inner filter keeps rows with a matching related row
    #[Group('spec:aggregates:AC-7')]
    #[Group('spec:aggregates')]
    public function testAnInnerFilterKeepsRowsWithAMatchingRelatedRow(): void
    {
        $db = self::mock();
        self::assertSame(
            [['class_code' => '27-01', 'count' => 2], ['class_code' => 'EC01', 'count' => 1]],
            $db->aggregate(self::e('classifications'), ['group' => ['class_code'], 'inner' => ['products' => ['where' => ['deleted_at' => null]]]]),
        );
        self::assertSame([['count' => 1]], $db->aggregate(self::e('products'), ['inner' => ['classifications' => ['where' => ['system' => 'ETIM']]]]));

        [$remote, $urls] = self::remote('[{"count":3}]');
        $remote->aggregate(self::e('classifications'), ['group' => ['system'], 'inner' => ['products' => ['where' => ['deleted_at' => null]]]]);
        self::assertSame([
            ['revenexx__products__products.deleted_at', 'is.null'],
            ['select', 'system,count(),...revenexx__products__products!inner()'],
        ], self::params($urls[0]));
        $remote->aggregate(self::e('classifications'), ['inner' => ['products' => ['on' => 'product_id', 'where' => ['sku' => ['A', 'B']]]]]);
        self::assertSame([
            ['revenexx__products__products.sku', 'in.("A","B")'],
            ['select', 'count(),...revenexx__products__products!product_id!inner()'],
        ], self::params($urls[1]));

        try {
            $db->aggregate(self::e('classifications'), ['inner' => ['orders' => ['where' => ['id' => 1]]]]);
            self::fail('expected a refusal');
        } catch (HttpError $e) {
            self::assertSame([400, 'invalid_aggregate'], [$e->status, $e->errorCode]);
        }
    }

    // aggregates AC-8 — It needs the list permission
    #[Group('spec:aggregates:AC-8')]
    #[Group('spec:aggregates')]
    public function testNeedsTheListPermission(): void
    {
        try {
            self::mock()->aggregate(self::e('hidden'));
            self::fail('expected a refusal');
        } catch (HttpError $e) {
            self::assertSame([403, 'not_permitted'], [$e->status, $e->errorCode]);
        }
    }

    // aggregates AC-9 — An adapter without aggregates says so
    #[Group('spec:aggregates:AC-9')]
    #[Group('spec:aggregates')]
    public function testAnAdapterWithoutAggregatesSaysSo(): void
    {
        $adapter = new class () implements Adapter {
            public int $listed = 0;

            public function kind(): string
            {
                return 'no-aggregate';
            }

            public function list(Entity $entity, array $query = []): array
            {
                ++$this->listed;

                return [];
            }

            public function get(Entity $entity, int|string $id): ?array
            {
                return null;
            }

            public function create(Entity $entity, array $data): array
            {
                return $data;
            }

            public function update(Entity $entity, int|string $id, array $patch): array
            {
                return $patch;
            }

            public function remove(Entity $entity, int|string $id): void
            {
            }
        };
        $db = new Client($adapter, self::entities());
        try {
            $db->aggregate(self::e('classifications'));
            self::fail('expected a refusal');
        } catch (\RuntimeException $e) {
            self::assertSame("classifications.aggregate() is not supported by the 'no-aggregate' adapter", $e->getMessage());
        }
        self::assertSame(0, $adapter->listed);
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function unknownColumns(): iterable
    {
        yield 'a group' => [['group' => ['stauts']]];
        yield 'a measure on a path' => [['avg' => ['quality->ratio']]];
        yield 'a where' => [['where' => ['stauts' => 'x']]];
        yield 'an inner where' => [['inner' => ['products' => ['where' => ['delted_at' => null]]]]];
    }

    /** @param array<string, mixed> $query */
    // aggregates AC-10 — The mock refuses a column the entity does not have
    #[Group('spec:aggregates:AC-10')]
    #[Group('spec:aggregates')]
    #[DataProvider('unknownColumns')]
    public function testTheMockRefusesAColumnTheEntityDoesNotHave(array $query): void
    {
        try {
            self::mock()->aggregate(self::e('classifications'), $query);
            self::fail('expected a refusal');
        } catch (HttpError $e) {
            self::assertSame([400, 'bad_request'], [$e->status, $e->errorCode]);
        }
    }

    /**
     * @param array<string, mixed> $where
     * @return list<string>
     */
    private static function docIds(array $where): array
    {
        $docs = new Entity(name: 'docs', table: 't_docs', columns: ['id' => ['type' => 'text'], 'meta' => ['type' => 'jsonb'], 'tags' => ['type' => 'text[]']], ops: ['list']);
        $db = new Client(new MockAdapter(['docs' => [
            ['id' => '1', 'meta' => ['colour' => 'red', 'size' => ['w' => 3], 'labels' => ['new', 'sale'], 'n' => 2], 'tags' => ['x', 'y']],
            ['id' => '2', 'meta' => ['colour' => 'blue', 'labels' => ['new']], 'tags' => ['y']],
            ['id' => '3', 'meta' => null, 'tags' => []],
        ]]), ['docs' => $docs]);

        return array_column($db->list($docs, ['where' => $where, 'order' => 'id.asc']), 'id');
    }

    // query-language AC-10 — A JSON path reads into a column
    #[Group('spec:query-language:AC-10')]
    #[Group('spec:query-language')]
    public function testAJsonPathReadsIntoAColumn(): void
    {
        self::assertSame(['1'], self::docIds(['meta->>colour' => 'red']));
        self::assertSame(['1'], self::docIds(['meta->size->>w' => '3']));
        self::assertSame(['1'], self::docIds(['meta->n' => ['op' => 'gte', 'value' => 2]]));
        self::assertSame(['3'], self::docIds(['meta->>colour' => null]));
        self::assertTrue(Query::matches(['meta' => ['a' => ['b' => true]]], ['meta->a->>b' => 'true']));
        self::assertSame('meta-%3Esize-%3E%3Ew=gt.2', Query::toParams(['where' => ['meta->size->>w' => ['op' => 'gt', 'value' => 2]]]));
    }

    // query-language AC-11 — `cs` keeps rows that contain the value
    #[Group('spec:query-language:AC-11')]
    #[Group('spec:query-language')]
    public function testCsKeepsRowsThatContainTheValue(): void
    {
        self::assertSame(['1'], self::docIds(['tags' => ['op' => 'cs', 'value' => ['x', 'y']]]));
        self::assertSame(['1', '2'], self::docIds(['tags' => ['op' => 'cs', 'value' => ['y']]]));
        self::assertSame(['1', '2', '3'], self::docIds(['tags' => ['op' => 'cs', 'value' => []]]));
        self::assertSame(['1'], self::docIds(['meta' => ['op' => 'cs', 'value' => ['size' => ['w' => 3]]]]));
        self::assertSame(['1', '2'], self::docIds(['meta->labels' => ['op' => 'cs', 'value' => ['new']]]));
        self::assertSame(['2'], self::docIds(['meta' => ['op' => 'cs', 'value' => '{"colour":"blue"}']]));

        $qs = Query::toParams(['where' => [
            'tags' => ['op' => 'cs', 'value' => ['x', 'say "hi"']],
            'meta' => ['op' => 'cs', 'value' => ['x']],
            'meta->labels' => ['op' => 'cs', 'value' => ['new']],
            'other' => ['op' => 'cs', 'value' => ['a' => 1]],
        ]], ['meta' => ['type' => 'jsonb'], 'tags' => ['type' => 'text[]']]);
        self::assertSame(
            [['tags', 'cs.{"x","say \"hi\""}'], ['meta', 'cs.["x"]'], ['meta->labels', 'cs.["new"]'], ['other', 'cs.{"a":1}']],
            array_map(static fn (string $p): array => array_map('rawurldecode', explode('=', $p, 2)), explode('&', $qs)),
        );
    }

    // data-plane-errors AC-8 — A read past the time limit is a 503
    #[Group('spec:data-plane-errors:AC-8')]
    #[Group('spec:data-plane-errors')]
    public function testAReadPastTheTimeLimitIsA503(): void
    {
        [$db] = self::remote('{"code":"57014","message":"canceling statement due to statement timeout"}', 500);
        $e = self::e('classifications');
        foreach ([static fn () => $db->list($e), static fn () => $db->aggregate($e, ['group' => ['system']])] as $read) {
            try {
                $read();
                self::fail('expected a refusal');
            } catch (HttpError $err) {
                self::assertSame(
                    [503, 'query_timeout', 'the query took too long; narrow it and try again', '57014'],
                    [$err->status, $err->errorCode, $err->getMessage(), $err->serverDetail['sqlstate']],
                );
            }
        }
    }
}
