<?php

declare(strict_types=1);

namespace Digitalygo\Envai\Contract;

use Digitalygo\Envai\Exceptions\ProtocolViolationException;
use Digitalygo\Envai\Http\HttpResponse;
use Digitalygo\Envai\Http\MultipartBody;
use Digitalygo\Envai\Http\MultipartFile;
use Opis\JsonSchema\Validator;
use Symfony\Component\Yaml\Yaml;

/** @internal Exact named-operation validation; no caller can supply a URL or authentication header. */
final class ContractSchema
{
    private const ID = 'https://envai.invalid/scoped/openapi.json';

    private const GUEST = ['getAuthCsrf', 'registerUser', 'registerFromInvitation', 'login', 'forgotPassword', 'resetPassword', 'resolveInvitation', 'verifyEmail'];

    private const PUBLIC = ['healthCheck', 'getJwks', 'testGenerateImage', 'downloadArtifact', 'handleProviderWebhook', 'getWikiWebhookJwks', 'acknowledgeImageGenerationNotification', 'receiveStripeBillingWebhook', 'receiveElevenLabsCallback'];

    private const PAID = ['createImageGeneration', 'uploadImage'];

    private const RAW_CALLBACK = ['handleProviderWebhook', 'receiveStripeBillingWebhook', 'receiveElevenLabsCallback'];

    private const OWNED_HEADERS = ['authorization', 'proxy-authorization', 'cookie', 'host', 'content-length', 'content-type', 'accept', 'transfer-encoding', 'connection', 'origin', 'referer', 'x-csrf-token', 'x-xsrf-token', 'x-envai-contract-version', 'x-envai-billing-audience', 'x-envai-billing-timestamp', 'x-envai-billing-nonce', 'x-envai-billing-signature'];

    private \stdClass $document;

    private Validator $validator;

    /** @var array<string, OperationDefinition> */
    private array $operations = [];

    public function __construct()
    {
        $document = Yaml::parseFile(dirname(__DIR__, 2).'/resources/http/openapi.yaml', Yaml::PARSE_OBJECT_FOR_MAP);
        if (! $document instanceof \stdClass || ! ($document->paths ?? null) instanceof \stdClass) {
            throw new \LogicException('Pinned OpenAPI contract unavailable.');
        }
        $components = $document->components ?? null;
        $schemas = $components instanceof \stdClass ? ($components->schemas ?? null) : null;
        $defaults = $schemas instanceof \stdClass ? ($schemas->ModelDefaults ?? null) : null;
        $properties = $defaults instanceof \stdClass ? ($defaults->properties ?? null) : null;
        if ($properties instanceof \stdClass) {
            foreach (['orchestrator', 'subagent'] as $name) {
                $field = $properties->{$name} ?? null;
                if ($field instanceof \stdClass && ($field->type ?? null) === 'string') {
                    $field->type = ['string', 'null'];
                }
            }
        }
        $document->{'$schema'} = 'https://json-schema.org/draft/2020-12/schema';
        $document->{'$id'} = self::ID;
        $this->document = $document;
        $this->validator = new Validator;
        if ($this->validator->resolver()?->registerRaw($document, self::ID) !== true) {
            throw new \LogicException('Pinned OpenAPI schema registration failed.');
        }
        foreach (get_object_vars($document->paths) as $path => $item) {
            if (! $item instanceof \stdClass) {
                continue;
            }
            foreach (get_object_vars($item) as $method => $schema) {
                if (! $schema instanceof \stdClass || ! is_string($schema->operationId ?? null)) {
                    continue;
                }
                $operation = ContractOperation::from($schema->operationId);
                $security = $schema->security ?? $document->security ?? null;
                $schemes = [];
                if (! is_array($security)) {
                    throw new \LogicException('Invalid pinned operation security.');
                }
                foreach ($security as $scheme) {
                    if (! $scheme instanceof \stdClass) {
                        throw new \LogicException('Invalid pinned operation security.');
                    }
                    $schemes = [...$schemes, ...array_keys(get_object_vars($scheme))];
                }
                $guest = in_array($operation->value, self::GUEST, true);
                $scopes = [];
                if ($guest || in_array('session', $schemes, true)) {
                    $scopes[] = ContractScope::HumanSession;
                }
                if (in_array($operation->value, self::PUBLIC, true) && $schemes === []) {
                    $scopes[] = ContractScope::PublicCallback;
                }
                if ($schemes === ['internalServiceBearer']) {
                    $scopes[] = ContractScope::InternalService;
                }
                if ($schemes === ['billingServiceSignature']) {
                    $scopes[] = ContractScope::BillingService;
                }
                $this->operations[$operation->value] = new OperationDefinition($operation, strtoupper($method), $path, $scopes, $schema, '#/paths/'.self::escape($path).'/'.$method, $guest);
            }
        }
        if (count($this->operations) !== 151) {
            throw new \LogicException('Pinned operation inventory mismatch.');
        }
    }

    /** @return list<ContractOperation> */
    public function operations(ContractScope $scope): array
    {
        $operations = [];
        foreach ($this->operations as $definition) {
            if (in_array($scope, $definition->scopes, true)) {
                $operations[] = $definition->operation;
            }
        }

        return $operations;
    }

    public function definition(ContractOperation $operation, ContractScope $scope): OperationDefinition
    {
        $definition = $this->operations[$operation->value] ?? null;
        if ($definition === null || ! in_array($scope, $definition->scopes, true) || ($scope === ContractScope::HumanSession && in_array($operation->value, self::PAID, true))) {
            throw new \LogicException('Operation is unavailable for this credential scope.');
        }

        return $definition;
    }

    public function prepare(OperationDefinition $definition, #[\SensitiveParameter] ContractRequest $request, ScopedOrigin $origin): PreparedContractRequest
    {
        $accepted = [];
        $responses = $definition->schema->responses ?? null;
        if ($responses instanceof \stdClass) {
            foreach (get_object_vars($responses) as $status => $response) {
                if (str_starts_with((string) $status, '2') && $response instanceof \stdClass) {
                    [$response] = $this->resolve($response, $definition->pointer.'/responses/'.$status);
                    if (($response->content ?? null) instanceof \stdClass) {
                        $accepted = [...$accepted, ...array_keys(get_object_vars($response->content))];
                    }
                }
            }
        }
        $headers = ['accept' => $accepted === [] ? 'application/json' : implode(', ', array_unique($accepted))];
        $providedHeaders = [];
        foreach ($request->headers as $name => $value) {
            $key = strtolower($name);
            if (isset($providedHeaders[$key]) || in_array($key, self::OWNED_HEADERS, true) || preg_match('/\A[a-z0-9!#$%&\x27*+.^_`|~-]+\z/D', $key) !== 1 || preg_match('/[\x00-\x1f\x7f]/', $value) === 1) {
                throw new \InvalidArgumentException('Invalid or controlled scoped request header.');
            }
            $providedHeaders[$key] = $value;
        }
        $remainingPath = $request->path;
        $remainingQuery = $request->query;
        $queryPairs = [];
        $path = $definition->path;
        $parameters = $definition->schema->parameters ?? [];
        if (! is_array($parameters)) {
            throw new \LogicException('Invalid pinned parameters.');
        }
        foreach (array_values($parameters) as $index => $parameter) {
            [$parameter, $pointer] = $this->resolve($parameter, $definition->pointer.'/parameters/'.$index);
            if (! is_string($parameter->in ?? null) || ! is_string($parameter->name ?? null) || ! ($parameter->schema ?? null) instanceof \stdClass) {
                throw new \LogicException('Invalid pinned parameter.');
            }
            $name = $parameter->name;
            if ($parameter->in === 'path') {
                $value = $remainingPath[$name] ?? null;
                if (! is_string($value) || $value === '' || in_array($value, ['.', '..'], true) || preg_match('/[\x00-\x20\x7f\/\\\\%]/', $value) === 1) {
                    throw new \InvalidArgumentException('Invalid scoped path parameter.');
                }
                $this->check($value, $pointer.'/schema', true);
                $path = str_replace('{'.$name.'}', rawurlencode($value), $path);
                unset($remainingPath[$name]);
            } elseif ($parameter->in === 'query') {
                if (! array_key_exists($name, $remainingQuery)) {
                    if ($parameter->required ?? false) {
                        throw new \InvalidArgumentException('Required scoped query parameter missing.');
                    }

                    continue;
                }
                $value = $remainingQuery[$name];
                $this->check($value, $pointer.'/schema', true);
                foreach (is_array($value) ? $value : [$value] as $entry) {
                    if (! is_scalar($entry)) {
                        throw new \InvalidArgumentException('Invalid scoped query value.');
                    }
                    $wire = is_bool($entry) ? ($entry ? 'true' : 'false') : (string) $entry;
                    $queryPairs[] = rawurlencode($name).'='.rawurlencode($wire);
                }
                unset($remainingQuery[$name]);
            } elseif ($parameter->in === 'header') {
                $key = strtolower($name);
                if (str_starts_with($key, 'x-envai-billing-')) {
                    // The billing client alone generates and verifies the canonical signature inputs.
                    continue;
                }
                $value = $key === 'x-envai-contract-version' ? '3' : ($providedHeaders[$key] ?? null);
                if ($value === null) {
                    if ($parameter->required ?? false) {
                        throw new \InvalidArgumentException('Required scoped header missing.');
                    }

                    continue;
                }
                $this->check(self::scalar($value, $parameter->schema), $pointer.'/schema', true);
                $headers[$key] = $value;
                unset($providedHeaders[$key]);
            } else {
                throw new \LogicException('Unsupported pinned parameter location.');
            }
        }
        if ($remainingPath !== [] || $remainingQuery !== [] || $providedHeaders !== [] || str_contains($path, '{')) {
            throw new \InvalidArgumentException('Unexpected scoped path, query or header parameter.');
        }
        if ($definition->operation === ContractOperation::GetProjectLogs) {
            $this->checkProjectLogs($request->query);
        }
        $body = $this->requestBody($definition, $request, $headers);
        $wirePath = str_starts_with($path, '/.well-known/') || str_starts_with($path, '/internal/v1/billing/') ? $path : '/api/v1'.$path;
        $uri = $origin->origin.$wirePath.($queryPairs === [] ? '' : '?'.implode('&', $queryPairs));

        return new PreparedContractRequest($definition->method, $uri, $wirePath, $headers, $body);
    }

    /** @param array<string, string> $headers */
    private function requestBody(OperationDefinition $definition, #[\SensitiveParameter] ContractRequest $request, array &$headers): string|MultipartBody|null
    {
        $schema = $definition->schema->requestBody ?? null;
        if ($schema === null) {
            if ($request->body !== null) {
                throw new \InvalidArgumentException('Unexpected scoped request body.');
            }

            return null;
        }
        [$schema, $pointer] = $this->resolve($schema, $definition->pointer.'/requestBody');
        if ($request->body === null) {
            if ($schema->required ?? false) {
                throw new \InvalidArgumentException('Required scoped request body missing.');
            }

            return null;
        }
        $media = match (true) {
            $request->body instanceof MultipartBody => 'multipart/form-data',
            $definition->operation === ContractOperation::ReceiveElevenLabsCallback => 'application/octet-stream',
            default => 'application/json',
        };
        if (in_array($definition->operation->value, self::RAW_CALLBACK, true) && ! $request->body instanceof RawCallbackBody) {
            throw new \InvalidArgumentException('Signed provider callback requires exact raw body bytes.');
        }
        if (! in_array($definition->operation->value, self::RAW_CALLBACK, true) && $request->body instanceof RawCallbackBody) {
            throw new \InvalidArgumentException('Raw callback body not supported for this operation.');
        }
        $content = $schema->content ?? null;
        $entry = $content instanceof \stdClass ? ($content->{$media} ?? null) : null;
        if (! $entry instanceof \stdClass || ! ($entry->schema ?? null) instanceof \stdClass) {
            throw new \InvalidArgumentException('Unsupported scoped request media type.');
        }
        $schemaPointer = $pointer.'/content/'.self::escape($media).'/schema';
        $headers['content-type'] = $media;
        if ($request->body instanceof MultipartBody) {
            $this->checkMultipart($request->body, $entry->schema, $schemaPointer);

            return $request->body;
        }
        $bytes = $request->body->bytes();
        if ($media === 'application/json') {
            try {
                $value = json_decode($bytes, false, 512, JSON_THROW_ON_ERROR);
            } catch (\JsonException) {
                throw new \InvalidArgumentException('Malformed scoped JSON request.');
            }
            $this->check($value, $schemaPointer, true);
        } elseif ($bytes === '' && ($schema->required ?? false)) {
            throw new \InvalidArgumentException('Required raw callback body is empty.');
        }

        return $bytes;
    }

    private function checkMultipart(MultipartBody $body, \stdClass $schema, string $pointer): void
    {
        [$schema] = $this->resolve($schema, $pointer);
        $properties = ($schema->properties ?? null) instanceof \stdClass ? $schema->properties : new \stdClass;
        $values = [];
        $seen = [];
        foreach ($body->parts as $part) {
            if (isset($seen[$part->name]) || preg_match('/[\x00-\x20\x7f"\\\\]/', $part->name) === 1) {
                throw new \InvalidArgumentException('Invalid or duplicate multipart field.');
            }
            $seen[$part->name] = true;
            $array = preg_match('/\[([0-9]+)\]\z/D', $part->name, $matches) === 1;
            $name = $array ? substr($part->name, 0, -strlen($matches[0])) : $part->name;
            $property = $properties->{$name} ?? null;
            if (! $property instanceof \stdClass) {
                throw new \InvalidArgumentException('Unexpected multipart field.');
            }
            $valueSchema = $array && ($property->items ?? null) instanceof \stdClass ? $property->items : $property;
            if ($part instanceof MultipartFile) {
                if (($valueSchema->format ?? null) !== 'binary' || preg_match('/[\x00-\x1f\x7f"\\\\]/', $part->filename.$part->mimeType) === 1) {
                    throw new \InvalidArgumentException('Invalid multipart file.');
                }
                $value = 'binary';
            } else {
                if (($valueSchema->format ?? null) === 'binary') {
                    throw new \InvalidArgumentException('Multipart file field requires file bytes.');
                }
                $value = self::scalar($part->value, $valueSchema);
            }
            if ($array) {
                $values[$name] ??= [];
                if (! is_array($values[$name]) || $matches[1] !== (string) count($values[$name])) {
                    throw new \InvalidArgumentException('Invalid multipart array index.');
                }
                $values[$name][] = $value;
            } else {
                if (array_key_exists($name, $values)) {
                    throw new \InvalidArgumentException('Duplicate multipart field.');
                }
                $values[$name] = $value;
            }
        }
        $this->check((object) $values, $pointer, true);
    }

    public function validateResponse(OperationDefinition $definition, #[\SensitiveParameter] HttpResponse $response): ContractResponse
    {
        if (! $response->isSuccess()) {
            throw new ProtocolViolationException('Scoped operation returned HTTP '.$response->status.'.');
        }
        $responses = $definition->schema->responses ?? null;
        $entry = $responses instanceof \stdClass ? ($responses->{(string) $response->status} ?? null) : null;
        if (! $entry instanceof \stdClass) {
            throw new ProtocolViolationException('Unexpected scoped success status.');
        }
        [$entry, $pointer] = $this->resolve($entry, $definition->pointer.'/responses/'.$response->status);
        $content = $entry->content ?? null;
        $bytes = $response->body ?? '';
        if (! $content instanceof \stdClass || get_object_vars($content) === []) {
            if ($bytes !== '') {
                throw new ProtocolViolationException('Unexpected scoped response body.');
            }

            return new ContractResponse($definition->operation, $response->status, null, '');
        }
        $types = $response->headerValues('content-type');
        if (count($types) !== 1) {
            throw new ProtocolViolationException('Scoped response media type missing or ambiguous.');
        }
        $media = strtolower(trim(explode(';', $types[0], 2)[0]));
        $mediaSchema = $content->{$media} ?? null;
        if (! $mediaSchema instanceof \stdClass || ! ($mediaSchema->schema ?? null) instanceof \stdClass) {
            throw new ProtocolViolationException('Unexpected scoped response media type.');
        }
        if ($media === 'application/json') {
            try {
                $value = json_decode($bytes, false, 512, JSON_THROW_ON_ERROR);
            } catch (\JsonException) {
                throw new ProtocolViolationException('Malformed scoped JSON response.');
            }
            if ($definition->operation === ContractOperation::GetProjectLogs && $value instanceof \stdClass && is_array($value->data ?? null)) {
                foreach ($value->data as $log) {
                    if ($log instanceof \stdClass) {
                        foreach (['agent', 'data'] as $field) {
                            if (($log->{$field} ?? null) === []) {
                                $log->{$field} = new \stdClass;
                            }
                        }
                    }
                }
            }
            $this->check($value, $pointer.'/content/'.self::escape($media).'/schema', false);
        }

        return new ContractResponse($definition->operation, $response->status, $media, $bytes);
    }

    /** @return array{\stdClass, string} */
    private function resolve(mixed $value, string $pointer): array
    {
        $seen = [];
        while ($value instanceof \stdClass && isset($value->{'$ref'})) {
            $ref = $value->{'$ref'};
            if (! is_string($ref) || ! str_starts_with($ref, '#/') || isset($seen[$ref])) {
                throw new \LogicException('Invalid pinned reference.');
            }
            $seen[$ref] = true;
            $pointer = $ref;
            $value = $this->document;
            foreach (explode('/', substr($ref, 2)) as $segment) {
                $segment = str_replace(['~1', '~0'], ['/', '~'], $segment);
                $value = $value instanceof \stdClass ? ($value->{$segment} ?? null) : null;
            }
        }
        if (! $value instanceof \stdClass) {
            throw new \LogicException('Invalid pinned definition.');
        }

        return [$value, $pointer];
    }

    private function check(mixed $value, string $pointer, bool $isRequest): void
    {
        try {
            $valid = $this->validator->validate($value, self::ID.'#'.implode('/', array_map('rawurlencode', explode('/', substr($pointer, 1)))))->isValid();
        } catch (\Throwable) {
            $valid = false;
        }
        if (! $valid) {
            if ($isRequest) {
                throw new \InvalidArgumentException('Scoped request violates pinned schema.');
            }
            throw new ProtocolViolationException('Scoped response violates pinned schema.');
        }
    }

    private static function escape(string $value): string
    {
        return str_replace(['~', '/'], ['~0', '~1'], $value);
    }

    private static function scalar(string $value, \stdClass $schema): mixed
    {
        if (($schema->type ?? null) === 'integer' && preg_match('/\A-?(?:0|[1-9][0-9]*)\z/D', $value) === 1 && filter_var($value, FILTER_VALIDATE_INT) !== false) {
            return (int) $value;
        }
        if (($schema->type ?? null) === 'boolean' && in_array($value, ['true', 'false', '0', '1'], true)) {
            return in_array($value, ['true', '1'], true);
        }

        return $value;
    }

    /** @param array<string, mixed> $query */
    private function checkProjectLogs(array $query): void
    {
        if ((isset($query['type']) && isset($query['types[]'])) || (isset($query['api_key_id']) && isset($query['api_key_ids[]']))) {
            throw new \InvalidArgumentException('Conflicting project logs filters.');
        }
        $forbidden = match ($query['view'] ?? null) {
            'analytics' => ['type', 'types[]', 'workspace_ids[]', 'api_key_ids[]', 'page', 'per_page'],
            'filters' => ['type', 'api_key_id', 'chat_id', 'types[]', 'workspace_ids[]', 'api_key_ids[]', 'page', 'per_page'],
            default => [],
        };
        foreach ($forbidden as $key) {
            if (array_key_exists($key, $query)) {
                throw new \InvalidArgumentException('Project log view filter prohibited.');
            }
        }
    }
}
