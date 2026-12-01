<?php

declare(strict_types=1);

namespace Digitalygo\Envai\Models\Chat;

use Digitalygo\Envai\Models\Common\ArrayHydratable;
use Digitalygo\Envai\Models\Internal\DictionaryValidator;
use Digitalygo\Envai\Models\Internal\Wire;

/**
 * Cumulative PII dictionary delta allocated during a single turn,
 * recovered from `GET /atp/v3/chats/{chat_id}/dictionary?turn_id=...`.
 *
 * The delta maps canonical placeholders (`[LABEL_N]`) to original values
 * allocated after the turn's effective seed. Callers must treat it as
 * sensitive: it is never included in exception messages or log output
 * by this SDK.
 */
final readonly class TurnDictionaryResponse implements ArrayHydratable
{
    /**
     * @param  array<string, string>  $dictionaryDelta
     * @param  array<string, mixed>  $extra  Unknown payload keys preserved for forward compatibility.
     */
    public function __construct(
        public string $chatId,
        public string $turnId,
        public array $dictionaryDelta,
        public int $dictionaryRevision,
        public array $extra = [],
    ) {
        if ($this->chatId === '' || $this->turnId === '') {
            throw new \InvalidArgumentException('TurnDictionaryResponse requires a chat id and a turn id.');
        }
        if ($this->dictionaryRevision < 1) {
            throw new \InvalidArgumentException('TurnDictionaryResponse dictionary_revision must be at least 1.');
        }
        DictionaryValidator::validate($this->dictionaryDelta, 'TurnDictionaryResponse');
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): static
    {
        $context = 'TurnDictionaryResponse';
        $revision = Wire::int($data, 'dictionary_revision', $context);

        return new self(
            chatId: Wire::string($data, 'chat_id', $context),
            turnId: Wire::string($data, 'turn_id', $context),
            dictionaryDelta: Wire::dictionary($data, 'dictionary_delta', $context),
            dictionaryRevision: $revision,
            extra: Wire::extra($data, ['chat_id', 'turn_id', 'dictionary_delta', 'dictionary_revision']),
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return array_merge([
            'chat_id' => $this->chatId,
            'turn_id' => $this->turnId,
            'dictionary_delta' => $this->dictionaryDelta,
            'dictionary_revision' => $this->dictionaryRevision,
        ], $this->extra);
    }
}
