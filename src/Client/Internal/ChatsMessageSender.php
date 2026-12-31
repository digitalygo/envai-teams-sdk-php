<?php

declare(strict_types=1);

namespace Digitalygo\Envai\Client\Internal;

use Digitalygo\Envai\Client\ChatsService;
use Digitalygo\Envai\Exceptions\ContractCompatibilityException;
use Digitalygo\Envai\Models\Chat\ChatMessageAccepted;
use Digitalygo\Envai\Models\Chat\ChatMessageRequest;
use Digitalygo\Envai\Models\Chat\ProtectedContextSnapshot;
use Digitalygo\Envai\Streaming\Atp\MessageSender;

/**
 * MessageSender adapter over the chat HTTP client: sends a message that
 * opens a turn through ChatsService::sendMessage, returning the accepted
 * acknowledgment. Used by ChatRuntime to drive ChatTurnRuntime.
 */
final readonly class ChatsMessageSender implements MessageSender
{
    /**
     * @param  list<string>  $attachmentIds
     * @param  array<string, string>|null  $dictionary
     * @param  array<string, array{input?: list<string>, output?: list<string>}>|null  $toolPiiFields
     */
    public function __construct(
        private readonly ChatsService $chats,
        private array $attachmentIds = [],
        private ?string $idempotencyKey = null,
        private ?bool $strictModel = null,
        private ?string $model = null,
        private ?bool $anonymize = null,
        #[\SensitiveParameter] private ?array $dictionary = null,
        #[\SensitiveParameter] private ?ProtectedContextSnapshot $protectedContext = null,
        private ?array $toolPiiFields = null,
        private ?int $resumeAfterSeq = null,
    ) {}

    public function send(string $chatId, string $message): ChatMessageAccepted
    {
        $accepted = $this->chats->sendMessage($chatId, new ChatMessageRequest($message, $this->attachmentIds, $this->strictModel, $this->model, $this->anonymize, $this->dictionary, $this->protectedContext, $this->toolPiiFields, $this->resumeAfterSeq), $this->idempotencyKey);

        // This helper drives automatic streaming/wait: when the caller
        // itself chose anonymize=true, the typed acknowledgment must
        // confirm literal true before the caller proceeds. Otherwise
        // fail closed with the same fixed protocol diagnostic as the
        // wire contract. ChatsService::sendMessage already enforces
        // this for direct callers; this is a second check for the
        // streaming/wait path. A false/default choice is unaffected.
        if ($this->anonymize === true && $accepted->anonymize !== true) {
            throw new ContractCompatibilityException('Anonymized message acceptance did not confirm anonymize=true.');
        }

        return $accepted;
    }
}
