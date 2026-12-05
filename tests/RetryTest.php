<?php

declare(strict_types=1);

namespace Revenexx\AppSdk\Tests;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Revenexx\AppSdk\AdapterRegistry;
use Revenexx\AppSdk\Client;
use Revenexx\AppSdk\Entity;
use Revenexx\AppSdk\HttpError;
use Revenexx\AppSdk\Retry;
use Revenexx\AppSdk\Router\App;
use Revenexx\AppSdk\Router\RouteContext;
use Revenexx\AppSdk\Tests\Support\FakeContext;

/**
 * Safe retries from a device (ADR-0151 §8–§10, PE-1775) — the same cases the
 * JavaScript SDK tests.
 */
#[Group('spec:safe-retries')]
final class RetryTest extends TestCase
{
    private const DEVICE_ID = '0193a3f2-6b1e-7c4d-9a2b-1f2e3d4c5b6a';

    private function reports(): Entity
    {
        return new Entity(
            name: 'reports',
            table: 'revenexx__visits__reports',
            pk: 'id',
            columns: [
                'id' => ['type' => 'uuid', 'pk' => true],
                'client_id' => ['type' => 'uuid'],
                'text' => ['type' => 'text'],
                'version' => ['type' => 'integer'],
            ],
            ops: ['list', 'get', 'create', 'update', 'delete'],
        );
    }

    /** @param array<int, array<string, mixed>> $rows */
    private function client(array $rows = []): Client
    {
        return new Client(AdapterRegistry::create('mock', ['seed' => ['reports' => $rows]]), ['reports' => $this->reports()]);
    }

    // AC-1 — The route context carries the caller's key
    #[Group('spec:safe-retries:AC-1')]
    public function test_the_route_context_carries_the_key(): void
    {
        $app = new App(['name' => 'visits']);
        $app->post('/reports', static fn (RouteContext $c) => $c->json(['key' => $c->idempotencyKey]));
        $this->assertSame(['key' => 'outbox-17'], FakeContext::call($app, 'POST', '/reports', ['headers' => ['idempotency-key' => 'outbox-17']])['data']);
        $this->assertSame(['key' => null], FakeContext::call($app, 'POST', '/reports')['data']);
        $this->assertSame('k-1', Retry::idempotencyKeyFrom('  k-1  '));
        $this->assertNull(Retry::idempotencyKeyFrom('has space'));
        $this->assertNull(Retry::idempotencyKeyFrom(str_repeat('k', 256)));
        $this->assertNull(Retry::idempotencyKeyFrom(null));
    }

    // AC-2 — A device-made id is a UUID
    #[Group('spec:safe-retries:AC-2')]
    public function test_a_device_made_id_is_a_uuid(): void
    {
        $this->assertTrue(Retry::isClientId(self::DEVICE_ID));
        $this->assertTrue(Retry::isClientId(strtoupper(self::DEVICE_ID)));
        foreach (['', 'outbox-1', 42, null, self::DEVICE_ID . 'x'] as $v) {
            $this->assertFalse(Retry::isClientId($v));
        }
        try {
            Retry::createOnce($this->client(), $this->reports(), 'outbox-1', ['text' => 'x']);
            $this->fail('no refusal');
        } catch (HttpError $e) {
            $this->assertSame([400, 'invalid_client_id'], [$e->status, $e->errorCode]);
        }
    }

    // AC-3 — The first create with an id writes the record
    #[Group('spec:safe-retries:AC-3')]
    public function test_the_first_create_writes(): void
    {
        $client = $this->client();
        $res = Retry::createOnce($client, $this->reports(), self::DEVICE_ID, ['text' => 'Visit at Acme']);
        $this->assertTrue($res['created']);
        $this->assertSame(self::DEVICE_ID, $res['row']['client_id']);
        $this->assertCount(1, $client->list($this->reports()));
    }

    // AC-4 — A second create with the same id answers the record that exists
    #[Group('spec:safe-retries:AC-4')]
    public function test_a_second_create_answers_the_existing_record(): void
    {
        $client = $this->client([['id' => 'r1', 'client_id' => self::DEVICE_ID, 'text' => 'first', 'version' => 1]]);
        $res = Retry::createOnce($client, $this->reports(), self::DEVICE_ID, ['text' => 'second']);
        $this->assertFalse($res['created']);
        $this->assertSame(['r1', 'first'], [$res['row']['id'], $res['row']['text']]);
        $this->assertCount(1, $client->list($this->reports()));
    }

    // AC-8 — A record of another owner is never answered
    #[Group('spec:safe-retries:AC-8')]
    public function test_a_record_of_another_owner_is_never_answered(): void
    {
        $entity = new Entity(
            name: 'reports',
            table: 'revenexx__visits__reports',
            pk: 'id',
            columns: [
                'id' => ['type' => 'uuid', 'pk' => true],
                'client_id' => ['type' => 'uuid'],
                'owner' => ['type' => 'text'],
                'text' => ['type' => 'text'],
            ],
            ops: ['list', 'get', 'create', 'update', 'delete'],
        );
        $client = new Client(AdapterRegistry::create('mock', ['seed' => ['reports' => [['id' => 'r1', 'client_id' => self::DEVICE_ID, 'owner' => 'R1', 'text' => 'theirs']]]]), ['reports' => $entity]);
        $res = Retry::createOnce($client, $entity, self::DEVICE_ID, ['text' => 'mine', 'owner' => 'R2'], match: ['owner' => 'R2']);
        $this->assertNotSame('theirs', $res['row']['text']);
    }

    // AC-5 — An edit at the current version applies
    #[Group('spec:safe-retries:AC-5')]
    public function test_an_edit_at_the_current_version_applies(): void
    {
        $client = $this->client([['id' => 'r1', 'client_id' => self::DEVICE_ID, 'text' => 'server', 'version' => 3]]);
        $row = Retry::updateAtVersion($client, $this->reports(), 'r1', 3, ['text' => 'device', 'version' => 4]);
        $this->assertSame(['device', 4], [$row['text'], $row['version']]);
    }

    // AC-6 — An edit at an outdated version is refused with 409 and the current record
    #[Group('spec:safe-retries:AC-6')]
    public function test_an_outdated_edit_is_a_version_conflict(): void
    {
        $client = $this->client([['id' => 'r1', 'client_id' => self::DEVICE_ID, 'text' => 'server', 'version' => 3]]);
        try {
            Retry::updateAtVersion($client, $this->reports(), 'r1', 2, ['text' => 'device', 'version' => 3]);
            $this->fail('no refusal');
        } catch (HttpError $e) {
            $this->assertSame([409, 'version_conflict'], [$e->status, $e->errorCode]);
            $this->assertSame('server', $e->details['current']['text']);
        }
        $this->assertSame('server', $client->get($this->reports(), 'r1')['text']);
        $this->assertSame(['current' => ['id' => 'x']], Retry::versionConflict(['id' => 'x'])->details);
    }

    // AC-7 — A gone record or a missing base version is not a conflict
    #[Group('spec:safe-retries:AC-7')]
    public function test_a_gone_record_or_no_base_version(): void
    {
        $client = $this->client([['id' => 'r1', 'client_id' => self::DEVICE_ID, 'text' => 'server', 'version' => 3]]);
        foreach ([['nope', 3, 404, 'not_found'], ['r1', null, 400, 'version_required']] as [$id, $base, $status, $code]) {
            try {
                Retry::updateAtVersion($client, $this->reports(), $id, $base, ['text' => 'x']);
                $this->fail('no refusal');
            } catch (HttpError $e) {
                $this->assertSame([$status, $code], [$e->status, $e->errorCode]);
            }
        }
    }
}
