<?php

declare(strict_types=1);

namespace Digitalygo\Envai\Models\Chat;

use Digitalygo\Envai\Models\Common\ArrayHydratable;
use Digitalygo\Envai\Models\Internal\DictionaryValidator;
use Digitalygo\Envai\Models\Internal\Wire;

/**
 * Full authoritative PII dictionary for a chat, recovered from
 * `GET /atp/v3/chats/{chat_id}/dictionary` without a turn id.
 *
 * The dictionary maps canonical placeholders (`[LABEL_N]`) to original
 * values. Callers must treat it as sensitive: it is never included in
 * exception messages or log output by this SDK.
 */
final readonly class ChatDictionaryResponse implements ArrayHydratable
{
    /**
     * @param  array<string, string>  $dictionary
     * @param  array<string, mixed>  $extra  Unknown payload keys preserved for forward compatibility.
     */
    public function __construct(
        public string $chatId,
        public array $dictionary,
        public int $dictionaryRevision,
        public array $extra = [],
    ) {
        if ($this->chatId === '') {
            throw new \InvalidArgumentException('ChatDictionaryResponse requires a chat id.');
        }
        if ($this->dictionaryRevision < 1) {
            throw new \InvalidArgumentException('ChatDictionaryResponse dictionary_revision must be at least 1.');
        }
        DictionaryValidator::validate($this->dictionary, 'ChatDictionaryResponse');
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): static
    {
        $context = 'ChatDictionaryResponse';
        $revision = Wire::int($data, 'dictionary_revision', $context);

        return new self(
            chatId: Wire::string($data, 'chat_id', $context),
            dictionary: Wire::dictionary($data, 'dictionary', $context),
            dictionaryRevision: $revision,
            extra: Wire::extra($data, ['chat_id', 'dictionary', 'dictionary_revision']),
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return array_merge([
            'chat_id' => $this->chatId,
            'dictionary' => $this->dictionary,
            'dictionary_revision' => $this->dictionaryRevision,
        ], $this->extra);
    }
}
