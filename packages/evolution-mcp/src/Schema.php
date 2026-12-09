<?php

namespace EvolutionCMS\Mcp;

/** Validates exactly the JSON Schema keywords emitted by this package. */
final class Schema
{
    public static function validate(mixed $value, array $schema, string $path = 'arguments'): void
    {
        $type = $schema['type'] ?? null;
        $valid = match ($type) {
            'object' => $value instanceof \stdClass,
            'array' => is_array($value),
            'integer' => is_int($value),
            'boolean' => is_bool($value),
            'string' => is_string($value),
            default => false,
        };
        if (!$valid) {
            throw new \InvalidArgumentException("$path must be $type");
        }
        if (isset($schema['enum']) && !in_array($value, $schema['enum'], true)) {
            throw new \InvalidArgumentException("$path has an unsupported value");
        }
        if ($type === 'object') {
            foreach ($schema['required'] ?? [] as $key) {
                if (!property_exists($value, $key)) {
                    throw new \InvalidArgumentException("$path.$key is required");
                }
            }
            foreach ((array) $value as $key => $item) {
                $child = ((array)($schema['properties'] ?? []))[$key] ?? ($schema['additionalProperties'] ?? false);
                if (!is_array($child)) {
                    throw new \InvalidArgumentException("$path.$key is not allowed");
                }
                self::validate($item, $child, "$path.$key");
            }
            if (count((array) $value) > ($schema['maxProperties'] ?? 100)) {
                throw new \InvalidArgumentException("$path has too many properties");
            }
        }
        if ($type === 'string') {
            $length = mb_strlen($value);
            if ($length < ($schema['minLength'] ?? 0) || $length > ($schema['maxLength'] ?? 300000)) {
                throw new \InvalidArgumentException("$path has invalid length");
            }
            if (isset($schema['pattern']) && !preg_match('~' . $schema['pattern'] . '~uD', $value)) {
                throw new \InvalidArgumentException("$path has invalid format");
            }
            if (str_contains($value, "\0")) {
                throw new \InvalidArgumentException("$path contains a null byte");
            }
        }
        if ($type === 'integer' && ($value < ($schema['minimum'] ?? PHP_INT_MIN) || $value > ($schema['maximum'] ?? PHP_INT_MAX))) {
            throw new \InvalidArgumentException("$path is out of range");
        }
        if ($type === 'array') {
            if (count($value) > ($schema['maxItems'] ?? 100)) {
                throw new \InvalidArgumentException("$path has too many items");
            }
            foreach ($value as $key => $item) {
                self::validate($item, $schema['items'], "$path.$key");
            }
        }
    }
}
