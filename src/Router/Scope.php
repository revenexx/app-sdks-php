<?php

declare(strict_types=1);

namespace Revenexx\AppSdk\Router;

use Revenexx\AppSdk\HttpError;
use Revenexx\AppSdk\Settings;

/**
 * The data scope and the limits of the acting person (ADR-0148) — the
 * counterpart of the JavaScript SDK's scope readers and `c.scope()`.
 *
 * The gateway injects, for every subject:
 *
 *   x-revenexx-scope:  {"keys":{"customers.read":"team"},"team":"T-NORTH"}
 *   x-revenexx-limits: {"discount_percent":15}
 *
 * `Actor` reads both. `all` needs no lookup; `own` and `team` are a membership
 * the gateway serves at `GET /v1/scope/{dimension}?scope=<level>`, asked once per
 * request and level. An absent header is no scope information (`null`, never
 * "all"); a header that cannot be read, or a membership that cannot be
 * fetched, is `503 scope_unavailable` (ADR-0148 §17). A level the SDK does not
 * know reads as `own`, the narrowest.
 *
 * Options: `endpoint` (default REVENEXX_GATEWAY_ENDPOINT or the platform
 * gateway), `timeoutMs` (5000), `env`, `transport` (tests).
 */
final class Scope
{
    public const HEADERS = [
        'scope' => 'x-revenexx-scope',
        'limits' => 'x-revenexx-limits',
    ];

    public const PATH = '/v1/scope';

    public const DEFAULT_TIMEOUT_MS = 5000;

    /** Narrowest first. */
    private const LEVELS = ['own', 'team', 'all'];

    private string $endpoint;
    private int $timeoutMs;
    /** @var callable(string, array<int, string>, int): array{status: int, body: string} */
    private $transport;

    /** @param array{endpoint?: string, timeoutMs?: int, env?: array<string, string|false|null>, transport?: callable} $options */
    public function __construct(array $options = [])
    {
        $read = Trash::envReader($options['env'] ?? null);
        $this->endpoint = rtrim((string) (($options['endpoint'] ?? '') ?: ($read('REVENEXX_GATEWAY_ENDPOINT') ?: Settings::DEFAULT_GATEWAY_ENDPOINT)), '/');
        $this->timeoutMs = (int) ($options['timeoutMs'] ?? self::DEFAULT_TIMEOUT_MS);
        $this->transport = $options['transport'] ?? Trash::curlTransport();
    }

    /**
     * Read `x-revenexx-scope`. Blank is null; anything that is not
     * `{keys: {<key>: <level>}, team?}` is unreadable.
     *
     * @return array{keys: array<string, 'own'|'team'|'all'>, team: ?string, readable: bool}|null
     */
    public static function read(string $raw): ?array
    {
        $text = trim($raw);
        if ($text === '') {
            return null;
        }
        // Decoded as objects, so `{}` and `[]` stay apart the way they do in
        // JavaScript.
        $parsed = json_decode($text, false);
        if (!$parsed instanceof \stdClass || !(($parsed->keys ?? null) instanceof \stdClass)) {
            return ['keys' => [], 'team' => null, 'readable' => false];
        }
        $keys = [];
        foreach (get_object_vars($parsed->keys) as $key => $level) {
            $name = trim((string) $key);
            if ($name === '') {
                continue;
            }
            // A level this SDK does not know degrades to the narrowest.
            $keys[$name] = \is_string($level) && \in_array($level, self::LEVELS, true) ? $level : 'own';
        }
        $team = $parsed->team ?? null;
        $team = \is_string($team) && trim($team) !== '' ? trim($team) : null;

        return ['keys' => $keys, 'team' => $team, 'readable' => true];
    }

    /**
     * Read `x-revenexx-limits`. Blank is null; entries that are not a finite
     * number are left out; a value that is not a JSON object states none.
     *
     * @return array<string, int|float>|null
     */
    public static function readLimits(string $raw): ?array
    {
        $text = trim($raw);
        if ($text === '') {
            return null;
        }
        $parsed = json_decode($text, false);
        if (!$parsed instanceof \stdClass) {
            return [];
        }
        $out = [];
        foreach (get_object_vars($parsed) as $name => $value) {
            $name = trim((string) $name);
            if ($name !== '' && (\is_int($value) || (\is_float($value) && is_finite($value)))) {
                $out[$name] = $value;
            }
        }

        return $out;
    }

    /**
     * The level a permission applies at: the key's own, else the narrowest of
     * the person's (ADR-0148 §14b), `own` when they hold none. Null when no
     * scope was stated; `503 scope_unavailable` when it could not be read.
     *
     * @param array{keys: array<string, string>, team: ?string, readable: bool}|null $scope
     */
    public static function levelOf(?array $scope, ?string $permission): ?string
    {
        if ($scope === null) {
            return null;
        }
        if (!$scope['readable']) {
            throw self::unavailable('the x-revenexx-scope header could not be read');
        }
        $key = trim((string) $permission);
        if ($key !== '' && isset($scope['keys'][$key])) {
            return $scope['keys'][$key];
        }
        $narrowest = null;
        foreach ($scope['keys'] as $level) {
            if ($narrowest === null || array_search($level, self::LEVELS, true) < array_search($narrowest, self::LEVELS, true)) {
                $narrowest = $level;
            }
        }

        return $narrowest ?? 'own';
    }

    public static function unavailable(string $detail): HttpError
    {
        return new HttpError(
            503,
            'the data scope of this caller could not be determined, so nothing is answered rather than everything',
            null,
            'scope_unavailable',
            $detail,
        );
    }

    /**
     * The membership the gateway serves for this request's person.
     *
     * @param 'own'|'team' $level
     */
    public function members(RouteContext $c, string $level, string $dimension): DataScope
    {
        $actor = $c->actor;
        $principal = match (true) {
            $actor->plane === 'rep' && $actor->rep !== null => 'rep:' . rawurlencode($actor->rep),
            $actor->plane === 'contact' && $actor->contact !== null => 'contact:' . rawurlencode($actor->contact),
            default => null,
        };
        if ($principal === null) {
            throw self::unavailable("no person to resolve a '{$level}' scope for");
        }
        $tenant = (string) ($c->tenant ?? '');
        if ($tenant === '') {
            throw self::unavailable('no tenant on the request');
        }
        $headers = ['Accept: application/json', 'X-Revenexx-Tenant: ' . $tenant, 'X-Revenexx-Principal: ' . $principal];
        if ($c->contextToken !== '') {
            $headers[] = 'Authorization: Bearer ' . $c->contextToken;
        }
        $appContext = $c->header('x-revenexx-app-context');
        if ($appContext !== '') {
            $headers[] = 'X-Revenexx-App-Context: ' . $appContext;
        }

        $where = self::PATH . '/' . $dimension;
        try {
            $answer = ($this->transport)($this->endpoint . self::PATH . '/' . rawurlencode($dimension) . '?scope=' . $level, $headers, $this->timeoutMs);
        } catch (\Throwable $e) {
            throw self::unavailable("GET {$where}: {$e->getMessage()}");
        }
        $status = (int) ($answer['status'] ?? 0);
        if ($status < 200 || $status >= 300) {
            throw self::unavailable("GET {$where}: HTTP {$status}");
        }
        // Decoded as objects: `{}` is no id list, `[]` is an empty one.
        $body = json_decode((string) ($answer['body'] ?? ''), false);
        $list = \is_array($body) ? $body : ($body instanceof \stdClass && \is_array($body->ids ?? null) ? $body->ids : null);
        if ($list === null) {
            throw self::unavailable("GET {$where}: no id list");
        }
        $ids = [];
        foreach ($list as $id) {
            if (\is_string($id) && $id !== '') {
                $ids[] = $id;
            } elseif (\is_int($id) || (\is_float($id) && is_finite($id))) {
                $ids[] = (string) $id;
            }
        }

        return DataScope::members($level, $ids);
    }
}
