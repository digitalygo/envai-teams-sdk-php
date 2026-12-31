<?php

declare(strict_types=1);

use Symfony\Component\Yaml\Yaml;

require dirname(__DIR__).'/vendor/autoload.php';

$root = dirname(__DIR__);
$document = Yaml::parseFile($root.'/resources/http/openapi.yaml');
$guest = ['getAuthCsrf', 'registerUser', 'registerFromInvitation', 'login', 'forgotPassword', 'resetPassword', 'resolveInvitation', 'verifyEmail'];
$public = ['healthCheck', 'getJwks', 'testGenerateImage', 'downloadArtifact', 'handleProviderWebhook', 'getWikiWebhookJwks', 'acknowledgeImageGenerationNotification', 'receiveStripeBillingWebhook', 'receiveElevenLabsCallback'];
$paid = ['createImageGeneration', 'uploadImage'];
$raw = ['handleProviderWebhook', 'receiveStripeBillingWebhook', 'receiveElevenLabsCallback'];
$generated = [];
$operations = [];
foreach ($document['paths'] as $path => $item) {
    foreach ($item as $method => $operation) {
        if (! is_array($operation) || ! isset($operation['operationId'])) {
            continue;
        }
        $id = $operation['operationId'];
        $operations[$id] = [$method, $path, $operation];
        $security = $operation['security'] ?? $document['security'];
        $schemes = array_merge(...array_map('array_keys', $security));
        $scope = match (true) {
            in_array($id, $guest, true), in_array('session', $schemes, true) => 'HumanSession',
            in_array($id, $public, true) => 'PublicCallback',
            in_array('internalServiceBearer', $schemes, true) => 'InternalService',
            in_array('billingServiceSignature', $schemes, true) => 'BillingService',
            default => null,
        };
        if ($scope === null) {
            continue;
        }
        $parameters = [];
        $pathArgs = [];
        preg_match_all('/\{([^}]+)\}/', $path, $matches);
        foreach ($matches[1] as $name) {
            $var = lcfirst(str_replace(' ', '', ucwords(str_replace('_', ' ', $name))));
            $parameters[] = '#[\\SensitiveParameter] string $'.$var;
            $pathArgs[] = var_export($name, true).' => $'.$var;
        }
        $bodyKind = null;
        $body = $operation['requestBody'] ?? null;
        $bodyRequired = (bool) ($body['required'] ?? false);
        if ($body !== null) {
            $bodyKind = in_array($id, $raw, true) ? 'RawCallbackBody' : (isset($body['content']['multipart/form-data']) ? 'MultipartBody' : 'JsonBody');
            if ($bodyRequired) {
                $parameters[] = '#[\\SensitiveParameter] '.$bodyKind.' $body';
            }
        }
        $hasQuery = $hasHeaders = false;
        foreach ($operation['parameters'] ?? [] as $parameter) {
            if (isset($parameter['$ref'])) {
                $parameter = $document['components']['parameters'][basename($parameter['$ref'])];
            }
            $hasQuery = $hasQuery || $parameter['in'] === 'query';
            $hasHeaders = $hasHeaders || ($parameter['in'] === 'header' && ! in_array(strtolower($parameter['name']), ['x-envai-contract-version', 'x-envai-billing-audience', 'x-envai-billing-timestamp', 'x-envai-billing-nonce', 'x-envai-billing-signature'], true));
        }
        if ($bodyKind !== null && ! $bodyRequired) {
            $parameters[] = '#[\\SensitiveParameter] ?'.$bodyKind.' $body = null';
        }
        $doc = [];
        if ($hasQuery) {
            $parameters[] = '#[\\SensitiveParameter] array $query = []';
            $doc[] = '     * @param  array<string, mixed>  $query';
        }
        if ($hasHeaders) {
            $parameters[] = '#[\\SensitiveParameter] array $headers = []';
            $doc[] = '     * @param  array<string, string>  $headers';
        }
        $arguments = [];
        if ($pathArgs !== []) {
            $arguments[] = 'path: ['.implode(', ', $pathArgs).']';
        }
        if ($bodyKind !== null) {
            $arguments[] = 'body: $body';
        }
        if ($hasQuery) {
            $arguments[] = 'query: $query';
        }
        if ($hasHeaders) {
            $arguments[] = 'headers: $headers';
        }
        $definition = ($doc === [] ? '' : "    /**\n".implode("\n", $doc)."\n     */\n");
        $definition .= '    public function '.$id.'('.implode(', ', $parameters).'): ContractResponse'."\n    {\n";
        $definition .= in_array($id, $paid, true) ? "        throw new \\LogicException('This paid operation requires an explicitly configured project API key client.');\n" : '        return $this->invoke(ContractOperation::'.ucfirst($id).', new ContractRequest('.implode(', ', $arguments).'));'."\n";
        $definition .= "    }\n";
        $generated[$scope][] = $definition;
    }
}
if (count($operations) !== 151 || count($generated['HumanSession']) !== 100 || count($generated['PublicCallback']) !== 9 || count($generated['InternalService']) !== 2 || count($generated['BillingService']) !== 4) {
    throw new LogicException('Pinned operation scope inventory changed; review the explicit credential boundaries.');
}
$header = "<?php\n\ndeclare(strict_types=1);\n\n// Generated by tools/generate-scoped-contract-api.php from the pinned OpenAPI contract.\n";
$enum = $header."\nnamespace Digitalygo\\Envai\\Contract;\n\nenum ContractOperation: string\n{\n";
foreach (array_keys($operations) as $id) {
    $enum .= '    case '.ucfirst($id).' = '.var_export($id, true).";\n";
}
$enum .= "}\n";
file_put_contents($root.'/src/Contract/ContractOperation.php', $enum);
foreach ($generated as $scope => $methods) {
    $imports = "use Digitalygo\\Envai\\Contract\\ContractOperation;\nuse Digitalygo\\Envai\\Contract\\ContractRequest;\nuse Digitalygo\\Envai\\Contract\\ContractResponse;\n";
    $text = implode("\n", $methods);
    foreach (['JsonBody', 'RawCallbackBody'] as $class) {
        if (str_contains($text, $class.' $body')) {
            $imports .= 'use Digitalygo\\Envai\\Contract\\'.$class.";\n";
        }
    }
    if (str_contains($text, 'MultipartBody $body')) {
        $imports .= "use Digitalygo\\Envai\\Http\\MultipartBody;\n";
    }
    $source = $header."\nnamespace Digitalygo\\Envai\\Contract\\Generated;\n\n".$imports."\ntrait {$scope}Operations\n{\n".$text."}\n";
    file_put_contents($root.'/src/Contract/Generated/'.$scope.'Operations.php', $source);
}
