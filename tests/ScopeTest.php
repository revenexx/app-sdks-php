<?php

declare(strict_types=1);

namespace Revenexx\AppSdk\Tests;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Revenexx\AppSdk\HttpError;
use Revenexx\AppSdk\Router\Actor;
use Revenexx\AppSdk\Router\App;
use Revenexx\AppSdk\Router\RouteContext;
use Revenexx\AppSdk\Tests\Support\FakeContext;

/** The data scope and limits — the same cases the JavaScript SDK tests. */
final class ScopeTest extends TestCase
{
    private const REP = ['x-revenexx-caller' => 'rep', 'x-revenexx-rep' => 'R-1'];

    /** @param array<string, string> $headers */
    private static function from(array $headers): Actor
    {
        return Actor::fromHeaders(static fn (string $n): string => $headers[$n] ?? '');
    }

    /** @param array<string, string> $keys */
    private static function scopeHeader(array $keys, ?string $team = null): string
    {
        $out = ['keys' => (object) $keys];
        if ($team !== null) {
            $out['team'] = $team;
        }

        return (string) json_encode($out);
    }

    /**
     * An App whose route answers what `$ask` returns, against a gateway that
     * answers `$answer` and records each call in `$calls`.
     *
     * @param callable(string): array{status: int, body: string} $answer
     * @param list<array{url: string, headers: list<string>}>    $calls
     */
    private static function app(callable $answer, array &$calls, callable $ask): App
    {
        $transport = static function (string $url, array $headers) use ($answer, &$calls): array {
            $calls[] = ['url' => $url, 'headers' => $headers];

            return $answer($url);
        };
        $app = new App(['name' => 'scoped', 'scope' => ['endpoint' => 'https://gw.test', 'env' => [], 'transport' => $transport]]);
        $app->get('/things', static fn (RouteContext $c) => $c->json($ask($c)));

        return $app;
    }

    /** @param array<string, string> $headers */
    private static function call(App $app, array $headers): array
    {
        return FakeContext::call($app, 'GET', '/things', ['headers' => ['x-revenexx-context' => 'ctx-token', ...$headers]]);
    }

    private static function ids(mixed $body, int $status = 200): array
    {
        return ['status' => $status, 'body' => \is_string($body) ? $body : (string) json_encode($body)];
    }

    // data-scope AC-1 — The scope and limits the gateway stated are read into the actor
    #[Group('spec:data-scope:AC-1')]
    #[Group('spec:data-scope')]
    public function testReadsEachKeysLevelTheTeamAndTheLimits(): void
    {
        $a = self::from([
            ...self::REP,
            'x-revenexx-scope' => self::scopeHeader(['customers.read' => 'team', 'customers.update' => 'own', 'quotes.read' => 'all'], 'T-NORTH'),
            'x-revenexx-limits' => '{"discount_percent":15}',
        ]);
        $this->assertSame(['keys' => ['customers.read' => 'team', 'customers.update' => 'own', 'quotes.read' => 'all'], 'team' => 'T-NORTH', 'readable' => true], $a->scope);
        $this->assertSame(['discount_percent' => 15], $a->limits);
        $this->assertSame(['team', 'own', 'all', 15], [$a->scopeOf('customers.read'), $a->scopeOf('customers.update'), $a->scopeOf('quotes.read'), $a->limit('discount_percent')]);

        $buyer = self::from(['x-revenexx-contact' => 'c1', 'x-revenexx-scope' => self::scopeHeader(['orders.read' => 'all']), 'x-revenexx-limits' => '{"order_total":2500.5}']);
        $this->assertSame(['contact', 'all', 2500.5], [$buyer->plane, $buyer->scopeOf('orders.read'), $buyer->limit('order_total')]);
    }

    // data-scope AC-2 — No scope header is no scope information
    #[Group('spec:data-scope:AC-2')]
    #[Group('spec:data-scope')]
    public function testNoHeaderIsNullNeverAll(): void
    {
        $a = self::from([...self::REP, 'x-revenexx-permissions' => 'customers.read']);
        $this->assertSame([null, null, null, null], [$a->scope, $a->limits, $a->scopeOf('customers.read'), $a->limit('discount_percent')]);
        $blank = self::from([...self::REP, 'x-revenexx-scope' => '  ', 'x-revenexx-limits' => '']);
        $this->assertSame([null, null], [$blank->scope, $blank->limits]);

        $calls = [];
        $app = self::app(static fn (): array => self::ids(['ids' => ['o1']]), $calls, static fn (RouteContext $c) => $c->scope('orders.read', 'customers'));
        $res = self::call($app, ['x-revenexx-contact' => 'c1']);
        $this->assertSame([200, null], [$res['status'], $res['data']]);
        $this->assertSame([], $calls);
    }

    // data-scope AC-3 — A level the SDK does not know reads as `own`
    #[Group('spec:data-scope:AC-3')]
    #[Group('spec:data-scope')]
    public function testAnUnknownLevelReadsAsOwn(): void
    {
        $a = self::from([...self::REP, 'x-revenexx-scope' => self::scopeHeader(['customers.read' => 'region', 'quotes.read' => 'ALL'])]);
        $this->assertSame(['own', 'own'], [$a->scopeOf('customers.read'), $a->scopeOf('quotes.read')]);
    }

    // data-scope AC-4 — A key the person does not hold reaches the narrowest of their levels
    #[Group('spec:data-scope:AC-4')]
    #[Group('spec:data-scope')]
    public function testAKeyNotHeldReachesTheNarrowestLevel(): void
    {
        $a = self::from([...self::REP, 'x-revenexx-scope' => self::scopeHeader(['customers.read' => 'all', 'quotes.read' => 'team'])]);
        $this->assertSame(['team', 'team', 'team'], [$a->scopeOf('orders.read'), $a->scopeOf(null), $a->scopeOf('')]);
        $none = self::from([...self::REP, 'x-revenexx-scope' => '{"keys":{}}']);
        $this->assertSame('own', $none->scopeOf('customers.read'));
    }

    // data-scope AC-5 — A scope header that cannot be read answers 503
    #[Group('spec:data-scope:AC-5')]
    #[Group('spec:data-scope')]
    public function testAnUnreadableScopeHeaderAnswers503(): void
    {
        $calls = [];
        $app = self::app(static fn (): array => self::ids(['ids' => ['o1']]), $calls, static fn (RouteContext $c) => $c->scope('customers.read', 'customers'));
        foreach (['team', '["customers.read"]', '{"keys":["customers.read"]}', '{"customers.read":"team"}'] as $raw) {
            $res = self::call($app, [...self::REP, 'x-revenexx-scope' => $raw]);
            $this->assertSame([503, 'scope_unavailable'], [$res['status'], $res['data']['code']], $raw);
            try {
                self::from([...self::REP, 'x-revenexx-scope' => $raw])->scopeOf('customers.read');
                $this->fail("scopeOf answered for {$raw}");
            } catch (HttpError $e) {
                $this->assertSame([503, 'scope_unavailable'], [$e->status, $e->errorCode]);
            }
        }
        $this->assertSame([], $calls);
    }

    // data-scope AC-6 — Scope `all` reaches every record without asking the gateway
    #[Group('spec:data-scope:AC-6')]
    #[Group('spec:data-scope')]
    public function testAllReachesEveryRecordWithoutAskingTheGateway(): void
    {
        $calls = [];
        $app = self::app(static fn (): array => self::ids(['ids' => []]), $calls, static function (RouteContext $c): array {
            $s = $c->scope('customers.read', 'customers');

            return [$s?->level, $s?->all, $s?->ids, $s?->has('anything')];
        });
        $res = self::call($app, [...self::REP, 'x-revenexx-scope' => self::scopeHeader(['customers.read' => 'all'])]);
        $this->assertSame(['all', true, null, true], $res['data']);
        $this->assertSame([], $calls);
    }

    // data-scope AC-7 — `own` or `team` answers the membership the gateway serves
    #[Group('spec:data-scope:AC-7')]
    #[Group('spec:data-scope')]
    public function testOwnOrTeamAnswersTheGatewaysMembership(): void
    {
        $calls = [];
        $app = self::app(
            static fn (string $url): array => self::ids(['ids' => str_contains($url, 'scope=team') ? ['o1', 'o2', 'o2', 7] : ['o1']]),
            $calls,
            static function (RouteContext $c): array {
                $read = $c->scope('customers.read', 'customers');
                $update = $c->scope('customers.update', 'customers');

                return [
                    'read' => [$read?->level, $read?->ids],
                    'update' => [$update?->level, $update?->ids],
                    'has' => [$read?->has('o2'), $read?->has(7), $read?->has('o9'), $update?->has('o2')],
                ];
            },
        );
        $res = self::call($app, [
            ...self::REP,
            'x-revenexx-rep' => 'M%C3%9CLLER-01',
            'x-revenexx-app-context' => 'app-ctx',
            'x-revenexx-scope' => self::scopeHeader(['customers.read' => 'team', 'customers.update' => 'own'], 'T-1'),
        ]);
        $this->assertSame([
            'read' => ['team', ['o1', 'o2', '7']],
            'update' => ['own', ['o1']],
            'has' => [true, true, false, false],
        ], $res['data']);
        $this->assertSame(
            ['https://gw.test/v1/scope/customers?scope=team', 'https://gw.test/v1/scope/customers?scope=own'],
            array_column($calls, 'url'),
        );
        foreach (['X-Revenexx-Tenant: acme', 'X-Revenexx-Principal: rep:M%C3%9CLLER-01', 'Authorization: Bearer ctx-token', 'X-Revenexx-App-Context: app-ctx'] as $header) {
            $this->assertContains($header, $calls[0]['headers']);
        }

        // A buyer is named as a contact, and a bare id list is an id list.
        $calls = [];
        $app = self::app(static fn (): array => self::ids([]), $calls, static fn (RouteContext $c) => $c->scope('orders.read', 'orders')?->ids);
        $res = self::call($app, ['x-revenexx-contact' => 'c 1', 'x-revenexx-scope' => self::scopeHeader(['orders.read' => 'own'])]);
        $this->assertSame([], $res['data']);
        $this->assertContains('X-Revenexx-Principal: contact:c%201', $calls[0]['headers']);
    }

    // data-scope AC-8 — A membership that cannot be fetched answers 503
    #[Group('spec:data-scope:AC-8')]
    #[Group('spec:data-scope')]
    public function testAMembershipThatCannotBeFetchedAnswers503(): void
    {
        $answers = [
            static fn (): array => self::ids(['error' => 'down'], 503),
            static fn (): array => self::ids([], 404),
            static fn (): array => throw new \RuntimeException('gateway: ECONNRESET'),
            static fn (): array => self::ids('not json'),
            static fn (): array => self::ids(['items' => ['o1']]),
            static fn (): array => self::ids('{}'),
        ];
        foreach ($answers as $i => $answer) {
            $calls = [];
            $app = self::app($answer, $calls, static fn (RouteContext $c) => $c->scope('customers.read', 'customers'));
            $res = self::call($app, [...self::REP, 'x-revenexx-scope' => self::scopeHeader(['customers.read' => 'own'])]);
            $this->assertSame([503, 'scope_unavailable'], [$res['status'], $res['data']['code']], "answer {$i}");
            $this->assertCount(1, $calls);
        }

        // No person to resolve a membership for: an operator.
        $calls = [];
        $app = self::app(static fn (): array => self::ids(['ids' => ['o1']]), $calls, static fn (RouteContext $c) => $c->scope('customers.read', 'customers'));
        $res = self::call($app, ['x-revenexx-actor' => 'op-1', 'x-revenexx-scope' => self::scopeHeader(['customers.read' => 'team'])]);
        $this->assertSame([503, 'scope_unavailable'], [$res['status'], $res['data']['code']]);
        $this->assertSame([], $calls);
    }

    // data-scope AC-9 — A membership is asked once per request
    #[Group('spec:data-scope:AC-9')]
    #[Group('spec:data-scope')]
    public function testAMembershipIsAskedOncePerRequest(): void
    {
        $calls = [];
        $app = self::app(static fn (): array => self::ids(['ids' => ['o1']]), $calls, static function (RouteContext $c): array {
            return [
                $c->scope('customers.read', 'customers')?->ids,
                $c->scope('customers.read', 'customers')?->ids,
                $c->scope('quotes.read', 'customers')?->ids,
            ];
        });
        $headers = [...self::REP, 'x-revenexx-scope' => self::scopeHeader(['customers.read' => 'own', 'quotes.read' => 'own'])];
        self::call($app, $headers);
        $this->assertCount(1, $calls);
        self::call($app, $headers);
        $this->assertCount(2, $calls);
    }

    // data-scope AC-10 — A rep with no code states no scope and no limits
    #[Group('spec:data-scope:AC-10')]
    #[Group('spec:data-scope')]
    public function testARepWithNoCodeStatesNoScopeAndNoLimits(): void
    {
        $a = self::from(['x-revenexx-caller' => 'rep', 'x-revenexx-scope' => self::scopeHeader(['customers.read' => 'all']), 'x-revenexx-limits' => '{"discount_percent":15}']);
        $this->assertSame([null, null, null, null], [$a->rep, $a->scope, $a->limits, $a->scopeOf('customers.read')]);
    }

    // data-scope AC-11 — A limit that is not a number is left out
    #[Group('spec:data-scope:AC-11')]
    #[Group('spec:data-scope')]
    public function testALimitThatIsNotANumberIsLeftOut(): void
    {
        $a = self::from(['x-revenexx-contact' => 'c1', 'x-revenexx-limits' => '{"discount_percent":"15","order_total":null,"credit":1000}']);
        $this->assertSame(['credit' => 1000], $a->limits);
        $this->assertSame([null, null], [$a->limit('discount_percent'), $a->limit('order_total')]);
        foreach (['[15]', 'fifteen', '15'] as $raw) {
            $b = self::from(['x-revenexx-contact' => 'c1', 'x-revenexx-limits' => $raw]);
            $this->assertSame([[], null], [$b->limits, $b->limit('discount_percent')], $raw);
        }
    }
}
