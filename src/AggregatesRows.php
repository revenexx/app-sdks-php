<?php

declare(strict_types=1);

namespace Revenexx\AppSdk;

/**
 * An adapter that can count and group in one read ({@see Client::aggregate()}).
 *
 * Separate from {@see Adapter} for the reason {@see CountsRows} is: PHP
 * interfaces have no optional members, and the JavaScript SDK makes
 * `aggregate` optional on `Adapter`. An adapter without it makes the call fail
 * rather than read every row in its place.
 */
interface AggregatesRows
{
    /**
     * @param array<string, mixed> $plan as {@see Aggregate::plan()} builds it
     * @return list<array<string, mixed>> one row per group
     */
    public function aggregate(Entity $entity, array $plan): array;
}
