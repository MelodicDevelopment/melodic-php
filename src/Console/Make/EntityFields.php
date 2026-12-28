<?php

declare(strict_types=1);

namespace Melodic\Console\Make;

/**
 * Field definitions for make:entity (`name:string price:float? soldAt:datetime`),
 * rendered into the generated DTOs and SQL.
 *
 * @internal
 */
final class EntityFields
{
    private const TYPES = [
        'string' => 'string',
        'int' => 'int',
        'float' => 'float',
        'bool' => 'bool',
        'datetime' => '\DateTimeImmutable',
    ];

    /** @param array<string, array{type: string, nullable: bool}> $fields */
    private function __construct(private readonly array $fields)
    {
    }

    /**
     * @param string[] $definitions
     * @throws \InvalidArgumentException
     */
    public static function parse(array $definitions): self
    {
        $fields = [];

        foreach ($definitions as $definition) {
            if (preg_match('/^([A-Za-z][A-Za-z0-9_]*):([a-z]+)(\?)?$/D', $definition, $m) !== 1 || !isset(self::TYPES[$m[2]])) {
                throw new \InvalidArgumentException(
                    "Invalid field '{$definition}': use name:type, or name:type? for nullable. Types: "
                    . implode(', ', array_keys(self::TYPES)) . '.'
                );
            }

            $lower = strtolower($m[1]);

            if ($lower === 'id' || $lower === 'this' || in_array($lower, array_map(strtolower(...), array_keys($fields)), true)) {
                throw new \InvalidArgumentException("Field '{$m[1]}' is reserved or defined twice (id is always generated).");
            }

            $fields[$m[1]] = ['type' => self::TYPES[$m[2]], 'nullable' => isset($m[3])];
        }

        return new self($fields);
    }

    public function isEmpty(): bool
    {
        return $this->fields === [];
    }

    /** @return array<string, string> Stub placeholders. */
    public function replacements(): array
    {
        $model = $create = $update = $params = [];

        foreach ($this->fields as $name => ['type' => $type, 'nullable' => $nullable]) {
            $optional = "    public ?{$type} \${$name} = null;";

            $model[] = $nullable ? $optional : "    public {$type} \${$name};";
            $create[] = $nullable ? $optional : "    #[Required]\n    public {$type} \${$name};";
            $update[] = $optional;
            $params[] = "            '{$name}' => \$this->request->{$name},";
        }

        $names = array_keys($this->fields);

        return [
            'modelProperties' => implode("\n", $model),
            'createProperties' => implode("\n\n", $create),
            'updateProperties' => implode("\n", $update),
            'columns' => implode(', ', $names),
            'placeholders' => ':' . implode(', :', $names),
            'insertParams' => implode("\n", $params),
        ];
    }
}
