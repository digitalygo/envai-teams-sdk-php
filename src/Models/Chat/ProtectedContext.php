<?php

declare(strict_types=1);

namespace Digitalygo\Envai\Models\Chat;

use Digitalygo\Envai\Models\Common\ArrayHydratable;
use Digitalygo\Envai\Models\Internal\Wire;

/** Canonical protected model history returned by Teams; the client must preserve it exactly. */
final readonly class ProtectedContext implements ArrayHydratable
{
    /** @param array<mixed> $messages */
    public function __construct(
        public string $turnId,
        #[\SensitiveParameter] public array $messages,
        public int $dictionaryRevision,
        public int $sourceSeq,
        #[\SensitiveParameter] public string $receipt,
    ) {
        if (preg_match('/^cmpl_[0-7][0-9a-hjkmnp-tv-zA-HJKMNP-TV-Z]{25}$/D', $turnId) !== 1 || $dictionaryRevision < 1 || $sourceSeq < 1 || $sourceSeq > 9007199254740991 || $receipt === '' || strlen($receipt) > 256 || ! array_is_list($messages) || count($messages) < 1 || count($messages) > 8192) {
            throw new \InvalidArgumentException('Malformed protected context.');
        }
        foreach ($messages as $message) {
            if (! is_array($message) || ! isset($message['role'], $message['content'])
                || ! is_string($message['role']) || ! in_array($message['role'], ['user', 'assistant', 'tool', 'system'], true)
                || ! is_string($message['content']) || array_diff(array_keys($message), ['role', 'content', 'compact', 'attachment', 'tool_calls', 'tool_call_id']) !== []) {
                throw new \InvalidArgumentException('Malformed protected context message.');
            }
            foreach (['compact', 'attachment'] as $key) {
                if (array_key_exists($key, $message) && ! is_bool($message[$key])) {
                    throw new \InvalidArgumentException('Malformed protected context flag.');
                }
            }
            if ($message['role'] === 'system' && ($message['compact'] ?? false) !== true) {
                throw new \InvalidArgumentException('Invalid protected system message.');
            }
            if (array_key_exists('tool_call_id', $message) && ! is_string($message['tool_call_id'])) {
                throw new \InvalidArgumentException('Malformed protected tool call link.');
            }
            if (array_key_exists('tool_calls', $message)) {
                if (! is_array($message['tool_calls']) || ! array_is_list($message['tool_calls'])) {
                    throw new \InvalidArgumentException('Malformed protected tool calls.');
                }
                foreach ($message['tool_calls'] as $call) {
                    if (! is_array($call) || count($call) !== 3 || ! isset($call['id'], $call['name'], $call['arguments']) || ! is_string($call['id']) || ! is_string($call['name']) || ! is_string($call['arguments'])) {
                        throw new \InvalidArgumentException('Malformed protected tool call.');
                    }
                }
            }
        }
    }

    /** @param array<string, mixed> $data */
    public static function fromArray(#[\SensitiveParameter] array $data): static
    {
        $messages = $data['messages'] ?? null;
        if (! is_array($messages) || ! array_is_list($messages)) {
            throw new \InvalidArgumentException('Malformed protected context messages.');
        }

        /** @var array<mixed> $messages */
        return new self(Wire::string($data, 'turn_id', self::class), $messages, Wire::int($data, 'dictionary_revision', self::class), Wire::int($data, 'source_seq', self::class), Wire::string($data, 'receipt', self::class));
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return ['turn_id' => $this->turnId, 'messages' => $this->messages, 'dictionary_revision' => $this->dictionaryRevision, 'source_seq' => $this->sourceSeq, 'receipt' => $this->receipt];
    }
}
