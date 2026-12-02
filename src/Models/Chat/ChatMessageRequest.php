<?php

declare(strict_types=1);

namespace Digitalygo\Envai\Models\Chat;

use Digitalygo\Envai\Models\Internal\DictionaryValidator;

/**
 * Payload to send a user message to a chat. The message opens a turn and
 * becomes the turn input.
 *
 * `anonymize` is a strict opt-in boolean (default false). It is always
 * emitted on the wire, including when omitted by the caller, so the
 * gateway never has to guess the caller's intent from an absent key.
 */
final readonly class ChatMessageRequest
{
    /** @var array<string, string>|null */
    public ?array $dictionary;

    /**
     * @param  array<mixed>  $attachmentIds
     * @param  array<string, string>|null  $dictionary
     */
    public function __construct(
        public string $message,
        public array $attachmentIds = [],
        public ?bool $strictModel = null,
        public ?string $model = null,
        public bool $anonymize = false,
        #[\SensitiveParameter] ?array $dictionary = null,
    ) {
        $this->dictionary = self::validateDictionary($dictionary, $anonymize);
        if (! array_is_list($attachmentIds)) {
            throw new \InvalidArgumentException('Attachment IDs must be a list.');
        }
        $seen = [];
        foreach ($attachmentIds as $id) {
            if (! is_string($id) || $id === '' || isset($seen[$id])) {
                throw new \InvalidArgumentException('Attachment IDs must be distinct nonempty strings.');
            }
            $seen[$id] = true;
        }
    }

    /**
     * @param  array<string, string>|null  $dictionary
     * @return array<string, string>|null
     *
     * @internal
     */
    public static function validateDictionary(#[\SensitiveParameter] ?array $dictionary, bool $anonymize): ?array
    {
        if ($dictionary === null) {
            return null;
        }
        if ($dictionary !== [] && ! $anonymize) {
            throw new \InvalidArgumentException('A non-empty initial dictionary requires anonymize=true.');
        }

        return DictionaryValidator::validate($dictionary, self::class);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return ['message' => $this->message, 'anonymize' => $this->anonymize] + ($this->strictModel === null ? [] : ['strict_model' => $this->strictModel]) + ($this->model === null ? [] : ['model' => $this->model]) + ($this->attachmentIds === [] ? [] : ['attachment_ids' => $this->attachmentIds]) + ($this->dictionary === null ? [] : ['dictionary' => (object) $this->dictionary]);
    }
}
