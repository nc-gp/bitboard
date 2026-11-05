<?php

declare(strict_types=1);

namespace App\Classes;

use InvalidArgumentException;
use ReflectionNamedType;
use ReflectionObject;
use ReflectionType;

/**
 * Base class for data structs built from associative arrays.
 *
 * Values are cast to the declared property type, so database strings can be
 * assigned safely under strict types. Unknown keys are ignored by default and
 * rejected when a struct opts into strict input handling.
 */
abstract class Struct
{
    protected bool $rejectUnknownKeys = false;

    public function __construct(array $data)
    {
        $reflection = new ReflectionObject($this);

        foreach ($data as $key => $value)
        {
            if (!is_string($key) || !$reflection->hasProperty($key))
            {
                if ($this->rejectUnknownKeys)
                    throw new InvalidArgumentException('Unknown ' . static::class . ' key: ' . (string) $key);

                continue;
            }

            $property = $reflection->getProperty($key);

            if ($property->isStatic())
                continue;

            $this->{$key} = self::Cast($value, $property->getType());
        }
    }

    private static function Cast(mixed $value, ?ReflectionType $type): mixed
    {
        if (!$type instanceof ReflectionNamedType)
            return $value;

        if ($value === null)
            return $type->allowsNull() ? null : self::DefaultFor($type->getName());

        return match ($type->getName())
        {
            'bool' => filter_var($value, FILTER_VALIDATE_BOOLEAN),
            'int' => (int) $value,
            'float' => (float) $value,
            'string' => (string) $value,
            'array' => is_array($value) ? $value : [],
            default => $value,
        };
    }

    private static function DefaultFor(string $type): mixed
    {
        return match ($type)
        {
            'bool' => false,
            'int' => 0,
            'float' => 0.0,
            'string' => '',
            'array' => [],
            default => null,
        };
    }
}

?>
