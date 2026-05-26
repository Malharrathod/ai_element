<?php

declare(strict_types=1);

namespace Malhar\AiElement\Service;

use Malhar\AiElement\Utility\BackendTranslator;
use TYPO3\CMS\Core\Utility\GeneralUtility;

final class AiElementSpecValidator
{
    /**
     * @param array<string, mixed> $spec
     * @return array<int, string>
     */
    public function validate(array $spec, bool $hasDesignImage = false): array
    {
        $schema = $this->loadSchema();
        $errors = [];
        $this->validateBySchema($spec, $schema, '$', $errors);
        $this->validateBusinessRules($spec, $errors, $hasDesignImage);

        return $errors;
    }

    /**
     * @return array<string, mixed>
     */
    private function loadSchema(): array
    {
        $schemaPath = GeneralUtility::getFileAbsFileName('EXT:ai_element/Configuration/AI/element-spec.schema.json');
        if ($schemaPath === '' || !is_file($schemaPath)) {
            throw new \RuntimeException(BackendTranslator::translate('error.validator.schemaMissing'));
        }

        $decoded = json_decode((string)file_get_contents($schemaPath), true);
        if (!is_array($decoded)) {
            throw new \RuntimeException(BackendTranslator::translate('error.validator.schemaInvalid'));
        }

        return $decoded;
    }

    /**
     * @param mixed $data
     * @param array<string, mixed> $schema
     * @param array<int, string> $errors
     */
    private function validateBySchema(mixed $data, array $schema, string $path, array &$errors): void
    {
        $expectedType = (string)($schema['type'] ?? '');
        if ($expectedType !== '' && !$this->isTypeValid($data, $expectedType)) {
            $this->addError($errors, 'validation.schema.type', [
                'path' => $path,
                'type' => $expectedType,
            ]);
            return;
        }

        if (array_key_exists('enum', $schema) && is_array($schema['enum']) && !in_array($data, $schema['enum'], true)) {
            $this->addError($errors, 'validation.schema.enum', [
                'path' => $path,
                'values' => implode(', ', array_map('strval', $schema['enum'])),
            ]);
        }

        if (is_string($data)) {
            $minLength = $schema['minLength'] ?? null;
            $maxLength = $schema['maxLength'] ?? null;
            if (is_int($minLength) && mb_strlen($data) < $minLength) {
                $this->addError($errors, 'validation.schema.minLength', ['path' => $path, 'min' => $minLength]);
            }
            if (is_int($maxLength) && mb_strlen($data) > $maxLength) {
                $this->addError($errors, 'validation.schema.maxLength', ['path' => $path, 'max' => $maxLength]);
            }
        }

        if (is_array($data) && $this->isList($data)) {
            $minItems = $schema['minItems'] ?? null;
            $maxItems = $schema['maxItems'] ?? null;
            if (is_int($minItems) && count($data) < $minItems) {
                $this->addError($errors, 'validation.schema.minItems', ['path' => $path, 'min' => $minItems]);
            }
            if (is_int($maxItems) && count($data) > $maxItems) {
                $this->addError($errors, 'validation.schema.maxItems', ['path' => $path, 'max' => $maxItems]);
            }

            $itemsSchema = $schema['items'] ?? null;
            if (is_array($itemsSchema)) {
                foreach ($data as $index => $item) {
                    $this->validateBySchema($item, $itemsSchema, $path . '[' . $index . ']', $errors);
                }
            }
        }

        if (is_array($data) && !$this->isList($data)) {
            $required = $schema['required'] ?? [];
            if (is_array($required)) {
                foreach ($required as $requiredKey) {
                    if (is_string($requiredKey) && !array_key_exists($requiredKey, $data)) {
                        $this->addError($errors, 'validation.schema.required', [
                            'path' => $path,
                            'field' => $requiredKey,
                        ]);
                    }
                }
            }

            $properties = $schema['properties'] ?? [];
            if (is_array($properties)) {
                foreach ($properties as $propertyName => $propertySchema) {
                    if (!is_string($propertyName) || !is_array($propertySchema) || !array_key_exists($propertyName, $data)) {
                        continue;
                    }
                    $this->validateBySchema(
                        $data[$propertyName],
                        $propertySchema,
                        $path . '.' . $propertyName,
                        $errors
                    );
                }
            }

            $additionalProperties = $schema['additionalProperties'] ?? true;
            if ($additionalProperties === false && is_array($properties)) {
                foreach (array_keys($data) as $existingKey) {
                    if (!is_string($existingKey) || array_key_exists($existingKey, $properties)) {
                        continue;
                    }
                    $this->addError($errors, 'validation.schema.notAllowed', [
                        'path' => $path,
                        'field' => $existingKey,
                    ]);
                }
            }
        }
    }

    private function isTypeValid(mixed $value, string $type): bool
    {
        return match ($type) {
            'object' => is_array($value) && !$this->isList($value),
            'array' => is_array($value) && $this->isList($value),
            'string' => is_string($value),
            'boolean' => is_bool($value),
            'integer' => is_int($value),
            'number' => is_int($value) || is_float($value),
            default => true,
        };
    }

    /**
     * @param array<int|string, mixed> $value
     */
    private function isList(array $value): bool
    {
        if (function_exists('array_is_list')) {
            return array_is_list($value);
        }

        $index = 0;
        foreach (array_keys($value) as $key) {
            if ($key !== $index) {
                return false;
            }
            $index++;
        }

        return true;
    }

    /**
     * @param array<string, mixed> $spec
     * @param array<int, string> $errors
     */
    private function validateBusinessRules(array $spec, array &$errors, bool $hasDesignImage): void
    {
        $design = $spec['design'] ?? [];
        if (!is_array($design)) {
            return;
        }

        $mode = (string)($design['mode'] ?? '');
        if ($hasDesignImage && $mode !== 'image_reference') {
            $this->addError($errors, 'validation.design.modeRequiresImage');
        }
        if (!$hasDesignImage && $mode === 'image_reference') {
            $this->addError($errors, 'validation.design.modeWithoutImage');
        }

        $fields = $spec['fields'] ?? [];
        if (!is_array($fields)) {
            return;
        }

        $fieldNames = [];
        $dbColumns = [];
        foreach ($fields as $index => $field) {
            if (!is_array($field)) {
                continue;
            }
            $name = (string)($field['name'] ?? '');
            $type = (string)($field['type'] ?? '');
            if ($name !== '') {
                if (in_array($name, $fieldNames, true)) {
                    $this->addError($errors, 'validation.fields.nameUnique', ['index' => $index]);
                }
                $fieldNames[] = $name;
            }

            $storage = (string)($field['storage'] ?? '');
            $dbColumn = (string)($field['dbColumn'] ?? '');
            if ($storage === 'custom') {
                if ($dbColumn === '') {
                    $this->addError($errors, 'validation.fields.dbColumnRequired', ['index' => $index]);
                } elseif (!str_starts_with($dbColumn, 'tx_aielement_')) {
                    $this->addError($errors, 'validation.fields.dbColumnPrefix', ['index' => $index]);
                }
            }
            if ($dbColumn !== '') {
                if (in_array($dbColumn, $dbColumns, true)) {
                    $this->addError($errors, 'validation.fields.dbColumnUnique', ['index' => $index]);
                }
                $dbColumns[] = $dbColumn;
            }

            $minItems = isset($field['minItems']) ? (int)$field['minItems'] : 0;
            $maxItems = isset($field['maxItems']) ? (int)$field['maxItems'] : null;
            if ($maxItems !== null && $maxItems < 1) {
                $this->addError($errors, 'validation.fields.maxItemsMin', ['index' => $index]);
            }
            if ($maxItems !== null && $minItems > $maxItems) {
                $this->addError($errors, 'validation.fields.minItemsGreaterThanMax', ['index' => $index]);
            }

            $collectionMode = (string)($field['collectionMode'] ?? '');
            if ($collectionMode !== '' && !in_array($collectionMode, ['single', 'gallery'], true)) {
                $this->addError($errors, 'validation.fields.collectionMode', ['index' => $index]);
            }
            if ($collectionMode === 'gallery' && !($storage === 'core' && $name === 'assets')) {
                $this->addError($errors, 'validation.fields.galleryOnlyForAssets', ['index' => $index]);
            }
            if ($collectionMode === 'single' && $maxItems !== null && $maxItems !== 1) {
                $this->addError($errors, 'validation.fields.singleMaxItems', ['index' => $index]);
            }

            if ($type === 'inline') {
                if ($storage !== 'custom') {
                    $this->addError($errors, 'validation.fields.inlineStorage', ['index' => $index]);
                }
                $itemFields = $field['itemFields'] ?? null;
                if (!is_array($itemFields) || $itemFields === []) {
                    $this->addError($errors, 'validation.fields.inlineItemFieldsRequired', ['index' => $index]);
                    continue;
                }
                $childFieldNames = [];
                foreach ($itemFields as $itemIndex => $itemField) {
                    if (!is_array($itemField)) {
                        $this->addError($errors, 'validation.fields.inlineItemObject', [
                            'fieldIndex' => $index,
                            'itemIndex' => $itemIndex,
                        ]);
                        continue;
                    }
                    $itemName = (string)($itemField['name'] ?? '');
                    $itemType = (string)($itemField['type'] ?? '');
                    $itemLabel = (string)($itemField['label'] ?? '');
                    if ($itemName === '' || $itemType === '' || $itemLabel === '') {
                        $this->addError($errors, 'validation.fields.inlineItemRequires', [
                            'fieldIndex' => $index,
                            'itemIndex' => $itemIndex,
                        ]);
                        continue;
                    }
                    if (in_array($itemName, $childFieldNames, true)) {
                        $this->addError($errors, 'validation.fields.inlineItemNameUnique', [
                            'fieldIndex' => $index,
                            'itemIndex' => $itemIndex,
                        ]);
                    }
                    $childFieldNames[] = $itemName;
                    if (!in_array($itemType, ['input', 'link', 'text', 'richtext', 'media', 'checkbox', 'select'], true)) {
                        $this->addError($errors, 'validation.fields.inlineItemTypeUnsupported', [
                            'fieldIndex' => $index,
                            'itemIndex' => $itemIndex,
                        ]);
                    }
                }
            }
        }

        $bindings = $spec['bindings'] ?? [];
        if (is_array($bindings)) {
            $allowedCoreFields = ['header', 'subheader', 'bodytext', 'header_link', 'assets'];
            foreach ($bindings as $bindKey => $bindValue) {
                if (!is_string($bindValue)) {
                    continue;
                }
                if (!str_starts_with($bindValue, 'field:')) {
                    $this->addError($errors, 'validation.bindings.mustStartWithField', ['bindKey' => $bindKey]);
                    continue;
                }
                $fieldRef = substr($bindValue, 6);
                if ($fieldRef === '') {
                    $this->addError($errors, 'validation.bindings.emptyFieldReference', ['bindKey' => $bindKey]);
                    continue;
                }
                if (!in_array($fieldRef, $allowedCoreFields, true) && !in_array($fieldRef, $dbColumns, true)) {
                    $this->addError($errors, 'validation.bindings.undefinedField', [
                        'bindKey' => $bindKey,
                        'fieldRef' => $fieldRef,
                    ]);
                }
            }
        }

        $template = $spec['template'] ?? [];
        if (!is_array($template)) {
            return;
        }
        $html = (string)($template['html'] ?? '');
        $css = (string)($template['css'] ?? '');
        $js = (string)($template['js'] ?? '');

        if (preg_match('/<script\\b/i', $html) === 1) {
            $this->addError($errors, 'validation.template.noScript');
        }
        if (preg_match('/\\son[a-z]+\\s*=/i', $html) === 1) {
            $this->addError($errors, 'validation.template.noInlineHandlers');
        }
        if (preg_match('/javascript\\s*:/i', $html) === 1) {
            $this->addError($errors, 'validation.template.noJavascriptUrls');
        }
        if (preg_match('/@import\\s+/i', $css) === 1) {
            $this->addError($errors, 'validation.template.noCssImport');
        }
        if (preg_match('/url\\(\\s*[\'"]?\\s*javascript\\s*:/i', $css) === 1) {
            $this->addError($errors, 'validation.template.noCssJavascriptUrls');
        }

        if (preg_match('/\\beval\\s*\\(/i', $js) === 1
            || preg_match('/\\bnew\\s+Function\\s*\\(/i', $js) === 1
            || preg_match('/document\\.write\\s*\\(/i', $js) === 1
        ) {
            $this->addError($errors, 'validation.template.unsafeJs');
        }

        $jsRequired = (bool)($design['jsRequired'] ?? false);
        if ($jsRequired && trim($js) === '') {
            $this->addError($errors, 'validation.template.jsRequired');
        }
        if (!$jsRequired && trim($js) !== '') {
            $this->addError($errors, 'validation.template.jsMustBeEmpty');
        }
    }

    /**
     * @param array<int, string> $errors
     * @param array<string, int|float|string|bool> $arguments
     */
    private function addError(array &$errors, string $key, array $arguments = []): void
    {
        $errors[] = BackendTranslator::translate($key, $arguments);
    }
}
