<?php

namespace App\Support;

/**
 * What IconUsage found: every icon the code uses, the ones used but not
 * registered, the names used as icons that the font family does not have,
 * and the registered ones nothing uses.
 */
final class IconUsageReport
{
    /**
     * @param  array<string, list<string>>  $used  icon name => where it was found, sorted by name
     * @param  array<string, list<string>>  $invalid  names used as icons that the font family does not have
     * @param  array<string, list<string>>  $missing  icons used but not registered
     * @param  list<string>  $unused  registered but not found
     * @param  bool  $validatesNames  whether the font family's catalog was there to tell an icon's name from any other word
     */
    public function __construct(
        public readonly array $used,
        public readonly array $invalid,
        public readonly array $missing,
        public readonly array $unused,
        public readonly bool $validatesNames,
    ) {}

    /**
     * Every icon the code uses, sorted.
     *
     * @return list<string>
     */
    public function names(): array
    {
        return array_keys($this->used);
    }

    /** Would every icon the code uses render? Only when none is missing and none is an invented name. */
    public function inSync(): bool
    {
        return $this->invalid === [] && $this->missing === [];
    }
}
