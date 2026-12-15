<?php

namespace NativePdf\Support;

use Illuminate\Contracts\Config\Repository;

/**
 * Typed read access to config/native-pdf.php.
 */
final class Config
{
    /** @param array<string, mixed> $values */
    public function __construct(private readonly array $values) {}

    public static function fromRepository(Repository $config): self
    {
        return new self((array) $config->get('native-pdf', []));
    }

    public function get(string $key, mixed $default = null): mixed
    {
        return data_get($this->values, $key, $default);
    }

    public function string(string $key, string $default = ''): string
    {
        $v = $this->get($key);

        return is_scalar($v) && (string) $v !== '' ? (string) $v : $default;
    }

    public function nullableString(string $key): ?string
    {
        $v = $this->get($key);

        return is_scalar($v) && (string) $v !== '' ? (string) $v : null;
    }

    public function int(string $key, int $default = 0): int
    {
        $v = $this->get($key);

        return is_numeric($v) ? (int) $v : $default;
    }

    public function nullableInt(string $key): ?int
    {
        $v = $this->get($key);

        return is_numeric($v) ? (int) $v : null;
    }

    public function bool(string $key, bool $default = false): bool
    {
        $v = $this->get($key);

        return $v === null ? $default : (bool) $v;
    }

    /** @return list<string> */
    public function list(string $key): array
    {
        $v = $this->get($key, []);

        return array_values(array_filter(array_map('strval', (array) $v), fn (string $s) => $s !== ''));
    }
}
