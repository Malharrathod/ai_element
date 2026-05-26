<?php

declare(strict_types=1);

namespace Malhar\AiElement\Utility;

use TYPO3\CMS\Core\Localization\LanguageService;

final class BackendTranslator
{
    private const LABEL_PREFIX = 'LLL:EXT:ai_element/Resources/Private/Language/locallang_be.xlf:';

    /**
     * @param array<string, int|float|string|bool> $arguments
     */
    public static function translate(string $key, array $arguments = [], ?string $fallback = null): string
    {
        $label = self::getLanguageService()?->sL(self::LABEL_PREFIX . $key) ?? '';
        if ($label === '' || str_starts_with($label, self::LABEL_PREFIX)) {
            $label = $fallback ?? $key;
        }

        if ($arguments === []) {
            return $label;
        }

        $replacements = [];
        foreach ($arguments as $name => $value) {
            $replacements['{' . $name . '}'] = (string)$value;
        }

        return strtr($label, $replacements);
    }

    private static function getLanguageService(): ?LanguageService
    {
        return $GLOBALS['LANG'] ?? null;
    }
}
