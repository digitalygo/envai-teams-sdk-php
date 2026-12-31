<?php

declare(strict_types=1);

namespace Digitalygo\Envai\Models\Tool;

use Digitalygo\Envai\Models\Json\JsonObject;

final readonly class ToolPiiPolicy
{
    /** @param array<array-key, mixed> $input
     * @param  array<array-key, mixed>  $output
     */
    public function __construct(public array $input = [], public array $output = [])
    {
        foreach ([$input, $output] as $fields) {
            if (count($fields) > 256) {
                throw new \InvalidArgumentException('Too many tool PII fields.');
            }
            foreach ($fields as $path => $mode) {
                if (! is_string($path) || ! is_string($mode) || ! self::validPath($path) || ! in_array($mode, ['none', 'required', 'optional'], true)) {
                    throw new \InvalidArgumentException('Invalid tool PII field policy.');
                }
            }
        }
    }

    /** @param array<array-key, mixed> $data */
    public static function fromArray(array $data): self
    {
        if (array_diff(array_keys($data), ['input', 'output']) !== []) {
            throw new \InvalidArgumentException('Invalid tool PII policy fields.');
        }
        foreach ($data as $fields) {
            if (! is_array($fields)) {
                throw new \InvalidArgumentException('Invalid tool PII field map.');
            }
            foreach ($fields as $path => $mode) {
                if (! is_string($path) || ! is_string($mode)) {
                    throw new \InvalidArgumentException('Invalid tool PII field map.');
                }
            }
        }
        /** @var array<array-key, mixed> $input */
        $input = $data['input'] ?? [];
        /** @var array<array-key, mixed> $output */
        $output = $data['output'] ?? [];

        return new self($input, $output);
    }

    /** @return array{input: array<array-key, mixed>, output: array<array-key, mixed>} */
    public function toArray(): array
    {
        return ['input' => $this->input, 'output' => $this->output];
    }

    public function toPayload(): JsonObject
    {
        return new JsonObject($this->input === [] && $this->output === [] ? [] : ['input' => new JsonObject($this->input), 'output' => new JsonObject($this->output)]);
    }

    public static function validPath(string $path): bool
    {
        return strlen($path) <= 512 && substr_count($path, '/') <= 32 && preg_match('#^/(?:[^/~]|~[01])+(?:/(?:[^/~]|~[01])+)*$#D', $path) === 1 && mb_check_encoding($path, 'UTF-8');
    }

    /** @param array<mixed> $paths */
    public static function validateSelection(array $paths): void
    {
        if (count($paths) > 256 || ! array_is_list($paths) || count(array_unique($paths, SORT_REGULAR)) !== count($paths)) {
            throw new \InvalidArgumentException('Invalid tool PII field selection.');
        }
        foreach ($paths as $path) {
            if (! is_string($path) || ! self::validPath($path)) {
                throw new \InvalidArgumentException('Invalid tool PII field selection.');
            }
        }
    }
}
