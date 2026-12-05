<?php

declare(strict_types=1);

namespace Revenexx\AppSdk;

/**
 * Safe retries of writes from a device (ADR-0151 §8–§10) — the PHP counterpart
 * of the JavaScript SDK's `retry.ts`.
 *
 *  - {@see idempotencyKeyFrom()} reads the `Idempotency-Key` the gateway passed
 *    on; the router puts it on `$c->idempotencyKey`.
 *  - {@see createOnce()} creates a record named by a device-made `client_id`
 *    once, and answers the existing record on a second create.
 *  - {@see updateAtVersion()} and {@see versionConflict()} apply an edit only at
 *    the version it was based on, else refuse it with `409 version_conflict`
 *    and the current record.
 */
final class Retry
{
    /** The header the gateway passes the caller's key on in (lower case). */
    public const IDEMPOTENCY_HEADER = 'idempotency-key';

    private const UUID = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i';

    /** The caller's key, or null when there is none or the gateway would refuse it. */
    public static function idempotencyKeyFrom(?string $value): ?string
    {
        $raw = trim((string) $value);

        return $raw !== '' && \strlen($raw) <= 255 && preg_match('/^[\x21-\x7e]+$/', $raw) === 1 ? $raw : null;
    }

    /** Whether a value is a device-made id: a UUID in its canonical text form. */
    public static function isClientId(mixed $value): bool
    {
        return \is_string($value) && preg_match(self::UUID, $value) === 1;
    }

    /**
     * Create a record named by a device-made id, once. When a record with that
     * id exists — found first, or created by a concurrent call that won the
     * unique index — it is answered with `created: false` and nothing is
     * written. The column must be unique per tenant in the App's schema.
     * $match is what an existing record must also match to be answered (the
     * acting person as owner); one that does not is never returned, and the
     * create fails on the unique index instead.
     *
     * @param array<string, mixed> $data
     * @param array<string, mixed> $match
     * @return array{row: array<string, mixed>, created: bool}
     *
     * @throws HttpError 400 invalid_client_id for an id that is not a UUID
     */
    public static function createOnce(Client $client, Entity $entity, mixed $clientId, array $data, string $column = 'client_id', array $match = []): array
    {
        if (! self::isClientId($clientId)) {
            throw new HttpError(400, "{$column} must be a UUID made by the device", ['field' => $column], 'invalid_client_id');
        }
        $find = static fn (): ?array => $client->list($entity, ['where' => [...$match, $column => $clientId], 'limit' => 1])[0] ?? null;
        $existing = $find();
        if ($existing !== null) {
            return ['row' => $existing, 'created' => false];
        }
        try {
            return ['row' => $client->create($entity, [...$data, $column => $clientId]), 'created' => true];
        } catch (HttpError $e) {
            if ($e->status === 409 && $e->errorCode === 'unique_violation') {
                $winner = $find();
                if ($winner !== null) {
                    return ['row' => $winner, 'created' => false];
                }
            }
            throw $e;
        }
    }

    /** `409 version_conflict`, with the record as the server holds it in `details.current`. */
    public static function versionConflict(mixed $current, string $message = 'the record was changed since this edit was made'): HttpError
    {
        return new HttpError(409, $message, ['current' => $current], 'version_conflict');
    }

    /**
     * Apply an edit only while the record is still at the version it was based
     * on, in one write (`updateIf`). The App bumps the version itself in $patch.
     *
     * @param array<string, mixed> $patch
     * @return array<string, mixed>
     *
     * @throws HttpError 409 version_conflict with the current record, 404 when it is gone,
     *                   400 version_required without a base version
     */
    public static function updateAtVersion(Client $client, Entity $entity, int|string $id, mixed $baseVersion, array $patch, string $column = 'version'): array
    {
        if ($baseVersion === null || $baseVersion === '') {
            throw new HttpError(400, "the edit names no {$column} it was based on", ['field' => $column], 'version_required');
        }
        $row = $client->updateIf($entity, $id, [$column => $baseVersion], $patch);
        if ($row !== null) {
            return $row;
        }
        $current = $client->get($entity, $id);
        if ($current === null) {
            throw HttpError::notFound();
        }
        throw self::versionConflict($current);
    }
}
