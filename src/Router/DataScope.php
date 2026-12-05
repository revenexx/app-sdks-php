<?php

declare(strict_types=1);

namespace Revenexx\AppSdk\Router;

/**
 * The records a permission reaches for the acting person in one dimension — the
 * answer of `$c->scope()`, and the counterpart of `DataScope` in the JavaScript
 * SDK.
 *
 * `all` is every record (`ids` is null). `own` and `team` are a membership:
 * only the records whose id is in `ids` exist for the caller.
 */
final class DataScope
{
    /** @var array<string, true> */
    private array $set;

    /**
     * @param 'own'|'team'|'all' $level
     * @param list<string>|null  $ids
     */
    private function __construct(
        public readonly string $level,
        public readonly bool $all,
        public readonly ?array $ids,
    ) {
        $this->set = $ids === null ? [] : array_fill_keys($ids, true);
    }

    public static function all(): self
    {
        return new self('all', true, null);
    }

    /**
     * @param 'own'|'team' $level
     * @param list<string> $ids
     */
    public static function members(string $level, array $ids): self
    {
        return new self($level, false, array_values(array_unique($ids)));
    }

    /** Is this id in scope? Always true for `all`. */
    public function has(mixed $id): bool
    {
        if ($this->all) {
            return true;
        }
        if (\is_int($id) || \is_float($id)) {
            $id = (string) $id;
        }

        return \is_string($id) && isset($this->set[$id]);
    }
}
