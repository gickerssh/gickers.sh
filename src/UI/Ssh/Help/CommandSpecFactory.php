<?php

declare(strict_types=1);

namespace App\UI\Ssh\Help;

/**
 * Shared factory helpers for constructing CommandSpec trees across modular catalog builders.
 */
final class CommandSpecFactory
{
    /**
     * @param list<string>   $aliases
     * @param list<FlagSpec> $flags
     */
    public function leaf(string $use, string $short, string $long = '', array $aliases = [], array $flags = [], string $example = ''): CommandSpec
    {
        $name = explode(' ', $use)[0];

        return new CommandSpec($name, $use, $short, $long, $aliases, $flags, true, false, $example);
    }

    public function hiddenLeaf(string $use, string $short): CommandSpec
    {
        $name = explode(' ', $use)[0];

        return new CommandSpec($name, $use, $short, '', [], [], true, true);
    }

    /**
     * @param list<string> $aliases
     */
    public function group(string $name, string $short, array $aliases = [], string $long = '', string $example = ''): CommandSpec
    {
        return new CommandSpec($name, $name, $short, $long, $aliases, [], false, false, $example);
    }

    /**
     * @return list<FlagSpec>
     */
    public function repoWriteFlags(): array
    {
        return [
            new FlagSpec('p', 'private', '', 'make the repository private'),
            new FlagSpec('d', 'description', 'string', 'set the repository description'),
            new FlagSpec('n', 'name', 'string', 'set the project name'),
            new FlagSpec('H', 'hidden', '', 'hide the repository from the UI'),
        ];
    }
}
