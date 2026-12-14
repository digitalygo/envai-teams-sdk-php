<?php

declare(strict_types=1);

namespace Digitalygo\Envai\Models\Chat;

use Digitalygo\Envai\Models\Internal\DictionaryValidator;

/**
 * Payload to send a user message to a chat. The message opens a turn and
 * becomes the turn input.
 *
 * `anonymize` is a strict opt-in boolean with a server default of false.
 * A caller that does not choose it leaves the field off the wire, which is
 * exactly the contract default; an explicit `true` or `false` is always
 * sent. A non-empty seed dictionary requires `anonymize=true`: the request
 * is refused locally, before any wire, so no dictionary value is ever
 * transmitted when the caller did not affirm anonymize.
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
        public ?bool $anonymize = null,
        #[\SensitiveParameter] ?array $dictionary = null,
    ) {
        $this->dictionary = self::validateDictionary($dictionary, $anonymize === true);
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
            throw new \InvalidArgumentException('A dictionary requires anonymize=true.');
        }

        return DictionaryValidator::validate($dictionary, self::class);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return ['message' => $this->message] + ($this->anonymize === null ? [] : ['anonymize' => $this->anonymize]) + ($this->strictModel === null ? [] : ['strict_model' => $this->strictModel]) + ($this->model === null ? [] : ['model' => $this->model]) + ($this->attachmentIds === [] ? [] : ['attachment_ids' => $this->attachmentIds]) + ($this->dictionary === null ? [] : ['dictionary' => (object) $this->dictionary]);
    }
}
