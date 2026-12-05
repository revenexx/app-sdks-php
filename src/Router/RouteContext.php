<?php

declare(strict_types=1);

namespace Revenexx\AppSdk\Router;

use Revenexx\AppSdk\Settings;

/**
 * What a handler gets: the request, parsed, and the answer it can give — the
 * PHP counterpart of the JavaScript SDK's `RouteContext`.
 */
final class RouteContext
{
    /**
     * @param array<string, string> $params  path parameters, the gateway's over the router's
     * @param array<string, string> $query   decoded exactly once
     * @param array<string, mixed>  $body    the parsed JSON body (empty when none)
     * @param array<string, string> $headers lower-cased
     */
    public function __construct(
        public readonly mixed $ctx,
        public readonly string $method,
        public readonly string $path,
        public readonly array $params,
        public readonly array $query,
        public readonly array $body,
        public readonly array $headers,
        public readonly ?string $tenant,
        public readonly string $contextToken,
        public readonly Actor $actor,
        private readonly Settings $settingsReader,
        private readonly \Closure $respond,
        private readonly \Closure $logger,
        private readonly ?Scope $scopeReader = null,
        /** The caller's `Idempotency-Key` as the gateway passed it on, or null (ADR-0151 §8). */
        public readonly ?string $idempotencyKey = null,
    ) {
    }

    /** @var array<string, DataScope> memberships asked this request, by dimension and level */
    private array $scopes = [];

    /**
     * The records this permission reaches for the acting person in one
     * dimension (`'customers'`), the same for every subject (ADR-0148 §24).
     *
     * Null: the gateway stated no scope for this caller — keep the rule the
     * App has for that plane, never read it as "all". Otherwise a `DataScope`:
     * `all`, or the membership the gateway serves, asked at most once per
     * request and level. A scope that cannot be determined throws
     * `503 scope_unavailable`. Pass null as the permission for a capability
     * with no key for the caller's subject (§14b).
     */
    public function scope(?string $permission, string $dimension): ?DataScope
    {
        $dimension = trim($dimension);
        if ($dimension === '') {
            throw new \InvalidArgumentException('scope: a dimension is required, e.g. $c->scope($permission, \'customers\')');
        }
        $level = $this->actor->scopeOf($permission);
        if ($level === null) {
            return null;
        }
        if ($level === 'all') {
            return DataScope::all();
        }
        $key = $dimension . "\0" . $level;

        return $this->scopes[$key] ??= ($this->scopeReader ?? new Scope())->members($this, $level, $dimension);
    }

    public function header(string $name): string
    {
        return $this->headers[strtolower($name)] ?? '';
    }

    /**
     * Answer with JSON. Use this, not `$context->res->json()`: the runtime's
     * own `json()` encodes with JSON_FORCE_OBJECT, which turns every list into
     * an object (`{"0":…}`).
     */
    public function json(mixed $data, int $status = 200): mixed
    {
        return ($this->respond)($data, $status);
    }

    public function log(string $message): void
    {
        ($this->logger)($message);
    }

    /**
     * The tenant's settings for this App, resolved for the request's market.
     *
     * @return array<string, mixed>
     */
    public function settings(?string $market = null): array
    {
        return $this->settingsReader->get($this, $market);
    }

    /** @return array<string, mixed> */
    public function settingsSnapshot(?string $market = null): array
    {
        return $this->settingsReader->load($this, $market);
    }

    /**
     * Store this App's OWN tenant-level settings for the request's tenant —
     * `ifAbsent: true` for defaults, so a merchant's choice is never
     * overwritten. Never throws; see Settings::set().
     *
     * @param array<string, mixed> $values
     * @return array{ok: bool, status: int, written: list<string>, kept: list<string>, ignored: list<string>, error?: string}
     */
    public function setSettings(array $values, bool $ifAbsent = false): array
    {
        return $this->settingsReader->set($this, $values, $ifAbsent);
    }
}
