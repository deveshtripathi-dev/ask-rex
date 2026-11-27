<?php

namespace AskRex\Support;

/**
 * The service configuration (config.php), read with dotted keys like REX's config service ($config->get('ai.provider')),
 * so the engine moved from REX reads it unchanged.
 */
class Config
{
    /** @var array<string, mixed> */
    private array $values;

    /**
     * @param array<string, mixed> $values
     */
    public function __construct(array $values)
    {
        $this->values = $values;
    }

    public static function load(string $file): self
    {
        if (!is_file($file)) {
            throw new \RuntimeException("Configuration file $file not found; copy config.sample.php to config.php.");
        }
        $values = require $file;
        return new self(is_array($values) ? $values : []);
    }

    /**
     * A value by dotted key, or null.
     *
     * @return mixed
     */
    public function get(string $key)
    {
        $value = $this->values;
        foreach (explode('.', $key) as $part) {
            if (!is_array($value) || !array_key_exists($part, $value)) {
                return null;
            }
            $value = $value[$part];
        }
        return $value;
    }
}
