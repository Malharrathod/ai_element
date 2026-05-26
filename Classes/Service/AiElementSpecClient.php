<?php

declare(strict_types=1);

namespace Malhar\AiElement\Service;

use Malhar\AiElement\Utility\BackendTranslator;
use TYPO3\CMS\Core\Configuration\ExtensionConfiguration;
use TYPO3\CMS\Core\Http\RequestFactory;

final class AiElementSpecClient
{
    public function __construct(
        private readonly RequestFactory $requestFactory,
        private readonly ExtensionConfiguration $extensionConfiguration,
        private readonly AiElementPromptBuilder $promptBuilder
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function generateSpec(
        string $elementName,
        string $elementDescription,
        string $aiPrompt,
        string $ctype,
        ?array $designImageInput = null
    ): array {
        $provider = strtolower($this->getConfigValue('provider'));
        if ($provider === '') {
            $provider = strtolower((string)getenv('AI_ELEMENT_PROVIDER'));
        }
        if ($provider === '') {
            $provider = 'openai';
        }

        $prompt = $this->promptBuilder->build(
            $elementName,
            $elementDescription,
            $aiPrompt,
            $ctype,
            is_array($designImageInput)
        );
        $modelResponse = match ($provider) {
            'gemini' => $this->callGemini($prompt, $designImageInput),
            default => $this->callOpenAi($prompt, $designImageInput),
        };

        $decoded = json_decode($modelResponse, true);
        if (!is_array($decoded)) {
            throw new \RuntimeException(BackendTranslator::translate('error.specClient.invalidJson'));
        }

        return $this->normalizeDecodedSpec($decoded);
    }

    private function callOpenAi(string $prompt, ?array $designImageInput = null): string
    {
        $apiKey = $this->getConfigValue('openaiApiKey');
        if ($apiKey === '') {
            $apiKey = trim((string)getenv('AI_ELEMENT_OPENAI_API_KEY'));
        }
        if ($apiKey === '') {
            throw new \RuntimeException(BackendTranslator::translate('error.specClient.openAiKeyMissing'));
        }

        $model = $this->getConfigValue('openaiModel');
        if ($model === '') {
            $model = trim((string)getenv('AI_ELEMENT_OPENAI_MODEL'));
        }
        if ($model === '') {
            $model = 'gpt-4.1-mini';
        }

        $userMessageContent = $this->buildOpenAiContentParts($prompt, $designImageInput);

        $response = $this->requestFactory->request(
            'https://api.openai.com/v1/chat/completions',
            'POST',
            [
                'headers' => [
                    'Authorization' => 'Bearer ' . $apiKey,
                    'Content-Type' => 'application/json',
                ],
                'json' => [
                    'model' => $model,
                    'temperature' => 0.2,
                    'response_format' => ['type' => 'json_object'],
                    'messages' => [
                        [
                            'role' => 'system',
                            'content' => 'Return strict JSON only. Code is allowed only inside JSON string values.',
                        ],
                        [
                            'role' => 'user',
                            'content' => $userMessageContent,
                        ],
                    ],
                ],
            ]
        );

        $statusCode = $response->getStatusCode();
        if ($statusCode >= 400) {
            $errorMessage = $this->extractErrorMessage((string)$response->getBody());
            if ($statusCode === 401 || $statusCode === 403) {
                throw new \RuntimeException(BackendTranslator::translate('error.specClient.openAiUnauthorized'));
            }
            if (($statusCode === 400 || $statusCode === 422) && $designImageInput !== null) {
                throw new \RuntimeException(BackendTranslator::translate('error.specClient.openAiImageUnsupported'));
            }
            throw new \RuntimeException(BackendTranslator::translate('error.specClient.openAiRequestFailed', [
                'statusCode' => $statusCode,
                'details' => $errorMessage !== '' ? ' ' . $errorMessage : '',
            ]));
        }

        $decoded = json_decode((string)$response->getBody(), true);
        $content = $decoded['choices'][0]['message']['content'] ?? '';
        $content = $this->extractJsonString((string)$content);
        if ($content === '') {
            throw new \RuntimeException(BackendTranslator::translate('error.specClient.openAiEmptyResponse'));
        }

        return $content;
    }

    private function callGemini(string $prompt, ?array $designImageInput = null): string
    {
        $apiKey = $this->getConfigValue('geminiApiKey');
        if ($apiKey === '') {
            $apiKey = trim((string)getenv('AI_ELEMENT_GEMINI_API_KEY'));
        }
        if ($apiKey === '') {
            throw new \RuntimeException(BackendTranslator::translate('error.specClient.geminiKeyMissing'));
        }

        $model = $this->getConfigValue('geminiModel');
        if ($model === '') {
            $model = trim((string)getenv('AI_ELEMENT_GEMINI_MODEL'));
        }
        if ($model === '') {
            $model = 'gemini-3-flash-preview';
        }

        $parts = [['text' => $prompt]];
        if ($designImageInput !== null) {
            $parts[] = [
                'inlineData' => [
                    'mimeType' => (string)($designImageInput['mimeType'] ?? ''),
                    'data' => (string)($designImageInput['dataBase64'] ?? ''),
                ],
            ];
        }

        $url = 'https://generativelanguage.googleapis.com/v1beta/models/'
            . rawurlencode($model)
            . ':generateContent?key='
            . rawurlencode($apiKey);
        $response = $this->requestFactory->request(
            $url,
            'POST',
            [
                'headers' => [
                    'Content-Type' => 'application/json',
                ],
                'json' => [
                    'generationConfig' => [
                        'temperature' => 0.2,
                        'responseMimeType' => 'application/json',
                    ],
                    'contents' => [
                        [
                            'parts' => $parts,
                        ],
                    ],
                ],
            ]
        );

        $statusCode = $response->getStatusCode();
        if ($statusCode >= 400) {
            $errorMessage = $this->extractErrorMessage((string)$response->getBody());
            if ($statusCode === 401 || $statusCode === 403) {
                throw new \RuntimeException(BackendTranslator::translate('error.specClient.geminiUnauthorized'));
            }
            if (($statusCode === 400 || $statusCode === 422) && $designImageInput !== null) {
                throw new \RuntimeException(BackendTranslator::translate('error.specClient.geminiImageUnsupported'));
            }
            throw new \RuntimeException(BackendTranslator::translate('error.specClient.geminiRequestFailed', [
                'statusCode' => $statusCode,
                'details' => $errorMessage !== '' ? ' ' . $errorMessage : '',
            ]));
        }

        $decoded = json_decode((string)$response->getBody(), true);
        $content = $decoded['candidates'][0]['content']['parts'][0]['text'] ?? '';
        $content = $this->extractJsonString((string)$content);
        if ($content === '') {
            throw new \RuntimeException(BackendTranslator::translate('error.specClient.geminiEmptyResponse'));
        }

        return $content;
    }

    private function extractJsonString(string $raw): string
    {
        $raw = trim($raw);
        if ($raw === '') {
            return '';
        }

        if (str_starts_with($raw, '```')) {
            $raw = preg_replace('/^```(?:json)?\s*/', '', $raw) ?? $raw;
            $raw = preg_replace('/\s*```$/', '', $raw) ?? $raw;
            $raw = trim($raw);
        }

        return $raw;
    }

    /**
     * @return array<int, array<string, mixed>>|string
     */
    private function buildOpenAiContentParts(string $prompt, ?array $designImageInput): array|string
    {
        if ($designImageInput === null) {
            return $prompt;
        }

        $mimeType = (string)($designImageInput['mimeType'] ?? '');
        $dataBase64 = (string)($designImageInput['dataBase64'] ?? '');
        if ($mimeType === '' || $dataBase64 === '') {
            return $prompt;
        }

        return [
            ['type' => 'text', 'text' => $prompt],
            [
                'type' => 'image_url',
                'image_url' => [
                    'url' => 'data:' . $mimeType . ';base64,' . $dataBase64,
                ],
            ],
        ];
    }

    private function extractErrorMessage(string $body): string
    {
        $decoded = json_decode($body, true);
        if (!is_array($decoded)) {
            return '';
        }

        $message = $decoded['error']['message'] ?? $decoded['message'] ?? '';
        if (!is_string($message)) {
            return '';
        }

        return trim($message);
    }

    /**
     * @return array<string, mixed>
     */
    private function getExtensionSettings(): array
    {
        try {
            return (array)$this->extensionConfiguration->get('ai_element');
        } catch (\Throwable) {
            return [];
        }
    }

    private function getConfigValue(string $key): string
    {
        $settings = $this->getExtensionSettings();
        return trim((string)($settings[$key] ?? ''));
    }

    /**
     * Normalize AI output into schema-safe values to avoid avoidable validation failures.
     *
     * @param array<string, mixed> $decoded
     * @return array<string, mixed>
     */
    private function normalizeDecodedSpec(array $decoded): array
    {
        if (!isset($decoded['version'])) {
            $decoded['version'] = '2.1';
        }

        $fields = $decoded['fields'] ?? [];
        if (!is_array($fields)) {
            $fields = [];
        }
        $normalizedFields = [];
        foreach ($fields as $field) {
            if (!is_array($field)) {
                continue;
            }
            $name = trim((string)($field['name'] ?? ''));
            $storage = trim((string)($field['storage'] ?? ''));
            $type = trim((string)($field['type'] ?? ''));
            $label = trim((string)($field['label'] ?? ''));
            if ($name === '' || $storage === '' || $type === '' || $label === '') {
                continue;
            }

            $normalizedField = [
                'name' => mb_substr($name, 0, 60),
                'storage' => $storage,
                'type' => $type,
                'label' => mb_substr($label, 0, 80),
                'required' => (bool)($field['required'] ?? false),
            ];

            $dbColumn = trim((string)($field['dbColumn'] ?? ''));
            if ($dbColumn !== '') {
                $normalizedField['dbColumn'] = mb_substr($dbColumn, 0, 64);
            }
            if (isset($field['maxLength']) && is_numeric($field['maxLength'])) {
                $normalizedField['maxLength'] = (int)$field['maxLength'];
            }
            if (isset($field['minItems']) && is_numeric($field['minItems'])) {
                $normalizedField['minItems'] = max(0, (int)$field['minItems']);
            }
            if (isset($field['maxItems']) && is_numeric($field['maxItems'])) {
                $normalizedField['maxItems'] = max(1, (int)$field['maxItems']);
            }
            $collectionMode = trim((string)($field['collectionMode'] ?? ''));
            if ($collectionMode !== '') {
                $normalizedField['collectionMode'] = mb_substr($collectionMode, 0, 20);
            }
            if (($normalizedField['collectionMode'] ?? '') === 'single') {
                $normalizedField['maxItems'] = 1;
                $minItems = (int)($normalizedField['minItems'] ?? 0);
                $normalizedField['minItems'] = max(0, min(1, $minItems));
            }
            if (is_array($field['options'] ?? null)) {
                $options = [];
                foreach ((array)$field['options'] as $option) {
                    $option = trim((string)$option);
                    if ($option !== '') {
                        $options[] = mb_substr($option, 0, 120);
                    }
                }
                if ($options !== []) {
                    $normalizedField['options'] = array_slice($options, 0, 20);
                }
            }
            if (is_array($field['itemFields'] ?? null)) {
                $itemFields = [];
                foreach ((array)$field['itemFields'] as $itemField) {
                    if (!is_array($itemField)) {
                        continue;
                    }
                    $itemName = trim((string)($itemField['name'] ?? ''));
                    $itemType = trim((string)($itemField['type'] ?? ''));
                    $itemLabel = trim((string)($itemField['label'] ?? ''));
                    if ($itemName === '' || $itemType === '' || $itemLabel === '') {
                        continue;
                    }
                    $normalizedItem = [
                        'name' => mb_substr($itemName, 0, 60),
                        'type' => $itemType,
                        'label' => mb_substr($itemLabel, 0, 80),
                        'required' => (bool)($itemField['required'] ?? false),
                    ];
                    $itemDbColumn = trim((string)($itemField['dbColumn'] ?? ''));
                    if ($itemDbColumn !== '') {
                        $normalizedItem['dbColumn'] = mb_substr($itemDbColumn, 0, 64);
                    }
                    if (isset($itemField['maxLength']) && is_numeric($itemField['maxLength'])) {
                        $normalizedItem['maxLength'] = (int)$itemField['maxLength'];
                    }
                    if (is_array($itemField['options'] ?? null)) {
                        $itemOptions = [];
                        foreach ((array)$itemField['options'] as $itemOption) {
                            $itemOption = trim((string)$itemOption);
                            if ($itemOption !== '') {
                                $itemOptions[] = mb_substr($itemOption, 0, 120);
                            }
                        }
                        if ($itemOptions !== []) {
                            $normalizedItem['options'] = array_slice($itemOptions, 0, 20);
                        }
                    }
                    $itemFields[] = $normalizedItem;
                }
                if ($itemFields !== []) {
                    $normalizedField['itemFields'] = array_slice($itemFields, 0, 20);
                }
            }

            $normalizedFields[] = $normalizedField;
        }
        $decoded['fields'] = array_slice($normalizedFields, 0, 12);

        $bindings = $decoded['bindings'] ?? [];
        if (!is_array($bindings)) {
            $bindings = [];
        }
        $normalizedBindings = [];
        foreach ($bindings as $key => $value) {
            if (!is_string($key)) {
                continue;
            }
            $bindValue = trim((string)$value);
            if ($bindValue === '') {
                continue;
            }
            $normalizedBindings[mb_substr($key, 0, 50)] = mb_substr($bindValue, 0, 80);
        }
        $decoded['bindings'] = $normalizedBindings;

        $template = $decoded['template'] ?? [];
        if (!is_array($template)) {
            $template = [];
        }
        $decoded['template'] = [
            'html' => trim((string)($template['html'] ?? '')),
            'css' => trim((string)($template['css'] ?? '')),
            'js' => trim((string)($template['js'] ?? '')),
        ];

        $design = $decoded['design'] ?? [];
        if (is_array($design)) {
            $jsRequired = (bool)($design['jsRequired'] ?? false);
            $hasJs = trim((string)($decoded['template']['js'] ?? '')) !== '';
            if ($hasJs && !$jsRequired) {
                $design['jsRequired'] = true;
            }
            if (!$hasJs && $jsRequired) {
                $design['jsRequired'] = false;
            }
            $decoded['design'] = $design;
        }

        return $decoded;
    }
}
