<?php

declare(strict_types=1);

namespace Digitalygo\Envai\Models\Chat;

use Digitalygo\Envai\Models\Internal\DictionaryValidator;
use Digitalygo\Envai\Models\Json\JsonObject;
use Digitalygo\Envai\Models\Tool\ToolPiiPolicy;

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
     * @param  array<mixed>|null  $toolPiiFields
     */
    public function __construct(
        public string $message,
        public array $attachmentIds = [],
        public ?bool $strictModel = null,
        public ?string $model = null,
        public ?bool $anonymize = null,
        #[\SensitiveParameter] ?array $dictionary = null,
        #[\SensitiveParameter] public ?ProtectedContextSnapshot $protectedContext = null,
        public ?array $toolPiiFields = null,
        public ?int $resumeAfterSeq = null,
    ) {
        $this->dictionary = self::validateDictionary($dictionary, $anonymize === true);
        if ($protectedContext !== null && $anonymize !== true) {
            throw new \InvalidArgumentException('Protected context requires anonymize=true.');
        }
        if ($protectedContext !== null) {
            foreach ($this->dictionary ?? [] as $placeholder => $original) {
                if (array_key_exists($placeholder, $protectedContext->dictionary) && $protectedContext->dictionary[$placeholder] !== $original) {
                    throw new \InvalidArgumentException('Cannot rebind a certified dictionary placeholder.');
                }
            }
        }
        if ($resumeAfterSeq !== null && ($anonymize !== true || $resumeAfterSeq < 0 || $resumeAfterSeq > 4503599627370495 || ($protectedContext !== null && $resumeAfterSeq < $protectedContext->context->sourceSeq))) {
            throw new \InvalidArgumentException('Invalid protected resume sequence.');
        }
        if ($toolPiiFields !== null) {
            if ($anonymize !== true || count($toolPiiFields) > 256) {
                throw new \InvalidArgumentException('Tool PII selections require anonymize=true and at most 256 tools.');
            }
            foreach ($toolPiiFields as $tool => $selection) {
                if (! is_string($tool) || $tool === '' || ! is_array($selection) || array_diff(array_keys($selection), ['input', 'output']) !== []) {
                    throw new \InvalidArgumentException('Invalid tool PII selections.');
                }
                foreach ($selection as $paths) {
                    if (! is_array($paths)) {
                        throw new \InvalidArgumentException('Invalid tool PII selections.');
                    }
                    ToolPiiPolicy::validateSelection($paths);
                }
            }
        }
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
        return ['message' => $this->message] + ($this->anonymize === null ? [] : ['anonymize' => $this->anonymize]) + ($this->strictModel === null ? [] : ['strict_model' => $this->strictModel]) + ($this->model === null ? [] : ['model' => $this->model]) + ($this->attachmentIds === [] ? [] : ['attachment_ids' => $this->attachmentIds]) + ($this->dictionary === null ? [] : ['dictionary' => (object) $this->dictionary]) + ($this->protectedContext === null ? [] : ['protected_context' => $this->protectedContext->toPayload()]) + ($this->toolPiiFields === null ? [] : ['tool_pii_fields' => new JsonObject(array_map(static fn (mixed $selection): JsonObject => new JsonObject(is_array($selection) ? $selection : throw new \InvalidArgumentException('Invalid tool PII selections.')), $this->toolPiiFields))]) + ($this->resumeAfterSeq === null ? [] : ['resume_after_seq' => $this->resumeAfterSeq]);
    }
}
