<?php

declare(strict_types=1);

namespace Revenexx\AppSdk\Router;

/**
 * Who is acting behind a call, and how far each part of that was established —
 * the counterpart of `c.actor` in the JavaScript SDK.
 *
 * `trust` is the load-bearing field: a storefront server naming a contact and a
 * person proving themselves arrive in the same headers. Today the platform
 * verifies no person itself, so `authenticated()` answers false for every
 * caller — the honest answer.
 *
 * A sales user (subject `sales_user`, ADR-0132 §9, ADR-0148) arrives as
 * `x-revenexx-caller: rep` with `x-revenexx-rep` (the rep code) and never with
 * the contact headers. Plane `rep`, trust always `asserted`: the caller kind
 * keeps its name. Both halves are needed for a rep; a call that says `rep`
 * ignores the contact headers even without a code (the narrower reading). The
 * record-history envelope `x-revenexx-audit` is not read here — the adapters
 * forward it to the data plane unchanged.
 *
 * The data scope and limits (ADR-0148 §21) arrive the same way for every
 * subject, in `x-revenexx-scope` and `x-revenexx-limits`; see `Scope`.
 */
final class Actor
{
    public const HEADERS = [
        'user' => 'x-revenexx-actor',
        'email' => 'x-revenexx-actor-email',
        'trust' => 'x-revenexx-actor-trust',
        'contact' => 'x-revenexx-contact',
        'organization' => 'x-revenexx-organization',
        'permissions' => 'x-revenexx-permissions',
        'caller' => 'x-revenexx-caller',
        'rep' => 'x-revenexx-rep',
        'scope' => Scope::HEADERS['scope'],
        'limits' => Scope::HEADERS['limits'],
    ];

    /**
     * @param list<string> $permissions
     * @param 'authenticated'|'asserted'|'none' $trust
     * @param 'rep'|'contact'|'operator'|'system' $plane
     * @param array{keys: array<string, 'own'|'team'|'all'>, team: ?string, readable: bool}|null $scope
     *        the data scope the gateway stated, or null when it stated none — never "all"
     * @param array<string, int|float>|null $limits the limits the gateway stated, or null
     */
    private function __construct(
        public readonly ?string $user,
        public readonly ?string $email,
        public readonly ?string $contact,
        public readonly ?string $organization,
        public readonly array $permissions,
        public readonly string $trust,
        public readonly string $plane,
        public readonly ?string $rep,
        public readonly ?array $scope = null,
        public readonly ?array $limits = null,
    ) {
    }

    /** @param callable(string): (string|null) $header reads one header by lower-case name */
    public static function fromHeaders(callable $header): self
    {
        $read = static function (string $name) use ($header): string {
            $value = $header($name);

            return \is_string($value) ? $value : '';
        };
        $nullIfEmpty = static fn (string $v): ?string => trim($v) === '' ? null : trim($v);

        $user = $nullIfEmpty($read(self::HEADERS['user']));
        // A rep needs the caller kind AND the code. The contact headers are
        // gated on the caller kind, not on the code: a call that says `rep` is
        // never read as a contact, with or without a code.
        $isRepCall = strtolower(trim($read(self::HEADERS['caller']))) === 'rep';
        $rep = $isRepCall ? self::decodeRep($nullIfEmpty($read(self::HEADERS['rep']))) : null;
        $contact = $isRepCall ? null : $nullIfEmpty($read(self::HEADERS['contact']));
        $organization = $isRepCall ? null : $nullIfEmpty($read(self::HEADERS['organization']));
        // The permissions belong to the principal the gateway resolved. A rep
        // call without a code resolved nobody, so it holds nothing.
        $permissions = $isRepCall && $rep === null ? [] : array_values(array_filter(
            array_map('trim', explode(',', $read(self::HEADERS['permissions']))),
            static fn (string $p): bool => $p !== '',
        ));

        // Nobody acting is `none`, whatever a stray header says. A trust value
        // the SDK does not know — or `authenticated` beside no user — degrades
        // to `asserted`, never upwards.
        $raw = strtolower(trim($read(self::HEADERS['trust'])));
        // A rep is asserted by the Sales Portal's server, so a rep call is never
        // authenticated — with or without a code.
        $trust = $user === null && $contact === null && $rep === null
            ? 'none'
            : (!$isRepCall && $user !== null && $raw === 'authenticated' ? 'authenticated' : 'asserted');
        $plane = $rep !== null
            ? 'rep'
            : ($contact !== null ? 'contact' : ($user !== null ? 'operator' : 'system'));

        // Scope and limits belong to the same resolved principal as the
        // permissions: a rep call without a code states neither.
        $nobody = $isRepCall && $rep === null;

        return new self(
            $user,
            $nullIfEmpty($read(self::HEADERS['email'])),
            $contact,
            $organization,
            $permissions,
            $trust,
            $plane,
            $rep,
            $nobody ? null : Scope::read($read(self::HEADERS['scope'])),
            $nobody ? null : Scope::readLimits($read(self::HEADERS['limits'])),
        );
    }

    public function holds(string $permission): bool
    {
        return $permission !== '' && \in_array($permission, $this->permissions, true);
    }

    /**
     * The level this permission applies at (`own`, `team`, `all`): the key's
     * own, else the narrowest of the person's (ADR-0148 §14b). Null when no
     * scope was stated; throws `503 scope_unavailable` when it could not be
     * read. For the records behind `own` / `team`, use `$c->scope()`.
     */
    public function scopeOf(?string $permission): ?string
    {
        return Scope::levelOf($this->scope, $permission);
    }

    /** A limit by name, or null when none was stated. Null is not "unlimited". */
    public function limit(string $name): int|float|null
    {
        return $this->limits[trim($name)] ?? null;
    }

    public function authenticated(): bool
    {
        return $this->trust === 'authenticated';
    }

    /**
     * The rep header carries the code percent-encoded as UTF-8 (RFC 3986), the
     * way `encodeURIComponent` writes it. A value that does not decode — a `%`
     * without two hex digits, or bytes that are not UTF-8 — is no rep, exactly
     * where JavaScript's `decodeURIComponent` throws.
     */
    private static function decodeRep(?string $v): ?string
    {
        if ($v === null || preg_match('/%(?![0-9A-Fa-f]{2})/', $v) === 1) {
            return null;
        }
        $decoded = rawurldecode($v);
        if (preg_match('//u', $decoded) !== 1) {
            return null;
        }

        return trim($decoded) === '' ? null : trim($decoded);
    }
}
