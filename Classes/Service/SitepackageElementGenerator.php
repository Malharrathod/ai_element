<?php

declare(strict_types=1);

namespace Malhar\AiElement\Service;

use Psr\Log\LoggerInterface;
use TYPO3\CMS\Core\Core\Environment;
use TYPO3\CMS\Core\Utility\ExtensionManagementUtility;
use TYPO3\CMS\Core\Utility\GeneralUtility;

final class SitepackageElementGenerator
{
    public const TARGET_EXTENSION_KEY = 'ai_element_sitepackage';
    private const INLINE_CHILD_FALLBACK_ICON = 'EXT:ai_element/Resources/Public/Icons/Extension.svg';
    private const CTYPE_GROUP = 'ai_element';

    public function __construct(
        private readonly LoggerInterface $logger,
        private readonly CssAssetLocalizer $cssAssetLocalizer
    ) {}

    /**
     * @param array<string, mixed> $spec
     * @return array{targetExtensionPath:string, files:array<int, string>}
     */
    public function generate(
        array $spec,
        string $elementName,
        string $elementDescription,
        string $identifier,
        string $ctype,
        string $templateName
    ): array {
        $basePath = $this->resolveTargetExtensionBasePath();
        $this->ensureTargetExtensionSkeleton($basePath);

        $fieldDefinitions = $this->normalizeFieldDefinitions((array)($spec['fields'] ?? []));
        $iconIdentifier = 'content-' . str_replace('_', '-', $identifier);
        $design = is_array($spec['design'] ?? null) ? $spec['design'] : [];
        $designMode = (string)($design['mode'] ?? 'auto_default');
        $layout = (string)($design['layout'] ?? 'custom');
        $jsRequired = (bool)($design['jsRequired'] ?? false);
        $bindings = is_array($spec['bindings'] ?? null) ? $spec['bindings'] : [];
        $template = is_array($spec['template'] ?? null) ? $spec['template'] : [];
        $templateHtml = (string)($template['html'] ?? '');
        $templateCss = (string)($template['css'] ?? '');
        $templateJs = (string)($template['js'] ?? '');
        $fieldDefinitions = $this->syncMissingCoreFieldsWithTemplate($fieldDefinitions, $templateHtml);
        $inlineChildTableMap = $this->resolveInlineChildTableMap($basePath, $identifier, $fieldDefinitions);
        foreach ($inlineChildTableMap as $fieldIndex => $childTableName) {
            if (isset($fieldDefinitions[$fieldIndex]) && is_array($fieldDefinitions[$fieldIndex])) {
                $fieldDefinitions[$fieldIndex]['inlineChildTable'] = $childTableName;
            }
        }
        $contentFields = $this->extractCoreContentFields($fieldDefinitions);
        $requiresImages = in_array('assets', $contentFields, true);

        $columnResolution = $this->resolveCustomFieldColumnCollisions($basePath, $identifier, $fieldDefinitions, $bindings, $templateHtml);
        $fieldDefinitions = $columnResolution['fieldDefinitions'];
        $bindings = $columnResolution['bindings'];
        $templateHtml = $columnResolution['templateHtml'];
        $cssLocalization = $this->cssAssetLocalizer->localizeExternalUrls($templateCss, $identifier, $basePath);
        $templateCss = (string)($cssLocalization['css'] ?? $templateCss);

        $writtenFiles = [];

        $this->migrateLegacyTcaFragments($basePath, $writtenFiles);

        $tcaPath = 'Configuration/TCA/Elements/' . $identifier . '.php';
        $this->writeRelativeFile(
            $basePath,
            $tcaPath,
            $this->buildTcaFileContent($identifier, $ctype, $fieldDefinitions, $iconIdentifier),
            $writtenFiles
        );
        $this->removeLegacyTcaTableFile($basePath, $identifier, $writtenFiles);
        $this->ensureExtTablesSqlFromFields($basePath, $identifier, $fieldDefinitions, $writtenFiles);

        $this->ensureAutoloadOverrideFile($basePath);

        $tsConfigPath = 'Configuration/TsConfig/Page/NewContentElement.tsconfig';
        $this->migrateLegacyWizardItemBlocks($basePath . '/' . $tsConfigPath, $writtenFiles, $tsConfigPath);
        $this->upsertBlock(
            $basePath . '/' . $tsConfigPath,
            'ai-element:' . $ctype,
            $this->buildTsConfigBlock($ctype, $iconIdentifier),
            $writtenFiles,
            $tsConfigPath
        );

        $setupPath = 'Configuration/TypoScript/setup.typoscript';
        $importLine = "@import 'EXT:" . self::TARGET_EXTENSION_KEY . '/Configuration/TypoScript/ContentElements/' . $identifier . ".typoscript'";
        $this->appendUniqueLine($basePath . '/' . $setupPath, $importLine, $writtenFiles, $setupPath);

        $contentTypoScriptPath = 'Configuration/TypoScript/ContentElements/' . $identifier . '.typoscript';
        $this->writeRelativeFile(
            $basePath,
            $contentTypoScriptPath,
            $this->buildTypoScriptContent($identifier, $ctype, $templateName, $fieldDefinitions),
            $writtenFiles
        );

        $templatePath = 'Resources/Private/Templates/ContentElements/' . $templateName . '.html';
        $this->writeRelativeFile(
            $basePath,
            $templatePath,
            $this->buildTemplateContent(
                $identifier,
                $layout,
                $jsRequired,
                $templateHtml,
                $bindings,
                $fieldDefinitions
            ),
            $writtenFiles
        );

        $this->writeInlineChildTcaFiles($basePath, $identifier, $fieldDefinitions, $writtenFiles);

        $cssPath = 'Resources/Public/Css/ContentElements/' . $identifier . '.css';
        $this->writeRelativeFile(
            $basePath,
            $cssPath,
            $this->buildCssContent($identifier, $layout, $templateCss),
            $writtenFiles
        );

        if ($jsRequired) {
            $jsPath = 'Resources/Public/JavaScript/ContentElements/' . $identifier . '.js';
            $this->writeRelativeFile(
                $basePath,
                $jsPath,
                $this->buildJsContent($identifier, $templateJs),
                $writtenFiles
            );
        }

        $labelsPath = 'Resources/Private/Language/locallang_db.xlf';
        $this->upsertLabels(
            $basePath . '/' . $labelsPath,
            $ctype,
            (string)($spec['element']['title'] ?? $elementName),
            (string)($spec['element']['description'] ?? $elementDescription),
            $writtenFiles,
            $labelsPath
        );

        $iconRelativePath = 'Resources/Public/Icons/ContentElements/' . $identifier . '.svg';
        $this->writeRelativeFile(
            $basePath,
            $iconRelativePath,
            $this->buildIconSvg((string)($spec['element']['title'] ?? $elementName)),
            $writtenFiles
        );

        $iconsConfigPath = 'Configuration/Icons.php';
        $this->upsertIconRegistration(
            $basePath . '/' . $iconsConfigPath,
            $iconIdentifier,
            $iconRelativePath,
            $writtenFiles,
            $iconsConfigPath
        );
        $this->backfillInlineChildTcaIcons($basePath, $writtenFiles);

        $this->logger->info('AI element generated into sitepackage.', [
            'targetExtension' => self::TARGET_EXTENSION_KEY,
            'ctype' => $ctype,
            'designMode' => $designMode,
            'layout' => $layout,
            'jsRequired' => $jsRequired,
            'fieldCount' => count($fieldDefinitions),
            'localizedCssAssets' => [
                'downloaded' => count((array)($cssLocalization['downloaded'] ?? [])),
                'failed' => count((array)($cssLocalization['failed'] ?? [])),
                'skipped' => count((array)($cssLocalization['skipped'] ?? [])),
            ],
            'files' => $writtenFiles,
        ]);

        return [
            'targetExtensionPath' => $basePath,
            'files' => $writtenFiles,
        ];
    }

    private function resolveTargetExtensionBasePath(): string
    {
        try {
            $extensionPath = rtrim(ExtensionManagementUtility::extPath(self::TARGET_EXTENSION_KEY), '/');
            if ($extensionPath !== '' && is_dir($extensionPath)) {
                return $extensionPath;
            }
        } catch (\Throwable) {
        }

        $resolvedPath = rtrim((string)GeneralUtility::getFileAbsFileName('EXT:' . self::TARGET_EXTENSION_KEY . '/'), '/');
        if ($resolvedPath !== '' && is_dir($resolvedPath)) {
            return $resolvedPath;
        }

        $baseDirectory = $this->resolveExtensionBaseDirectoryDynamically();
        $targetPath = $baseDirectory . '/' . self::TARGET_EXTENSION_KEY;
        $this->ensureDirectory($targetPath);

        $this->logger->info('Created target sitepackage directory from dynamic extension parent path.', [
            'baseDirectory' => $baseDirectory,
            'targetPath' => $targetPath,
        ]);

        return $targetPath;
    }

    private function resolveExtensionBaseDirectoryDynamically(): string
    {
        $candidates = [];

        if (Environment::isComposerMode()) {
            $candidates = array_merge($candidates, $this->resolveComposerLocalExtensionDirectories());
        }

        try {
            $sourceExtensionPath = rtrim((string)ExtensionManagementUtility::extPath('ai_element'), '/');
            if ($sourceExtensionPath !== '' && is_dir($sourceExtensionPath)) {
                $candidates[] = $this->resolveParentDirectory($sourceExtensionPath);
            }
        } catch (\Throwable) {
        }

        $fallbackPath = rtrim((string)GeneralUtility::getFileAbsFileName('EXT:ai_element/'), '/');
        if ($fallbackPath !== '' && is_dir($fallbackPath)) {
            $candidates[] = $this->resolveParentDirectory($fallbackPath);
        }

        $candidates = array_values(array_unique(array_filter($candidates)));
        foreach ($candidates as $candidate) {
            if ($this->isUsableTargetBaseDirectory($candidate)) {
                return $candidate;
            }
        }

        throw new \RuntimeException('Unable to resolve dynamic extension base directory for target sitepackage.');
    }

    private function resolveParentDirectory(string $absoluteExtensionPath): string
    {
        $parentDirectory = rtrim((string)dirname($absoluteExtensionPath), '/');
        if ($parentDirectory === '' || !is_dir($parentDirectory)) {
            throw new \RuntimeException('Unable to resolve writable parent directory: ' . $absoluteExtensionPath);
        }
        if (!is_writable($parentDirectory)) {
            throw new \RuntimeException('Parent directory is not writable: ' . $parentDirectory);
        }

        return $parentDirectory;
    }

    /**
     * @return array<int, string>
     */
    private function resolveComposerLocalExtensionDirectories(): array
    {
        $projectPath = rtrim((string)Environment::getProjectPath(), '/');
        if ($projectPath === '' || !is_dir($projectPath)) {
            return [];
        }

        $candidates = [];
        $composerJsonPath = $projectPath . '/composer.json';
        if (is_file($composerJsonPath)) {
            $decoded = json_decode((string)file_get_contents($composerJsonPath), true);
            $repositories = is_array($decoded['repositories'] ?? null) ? $decoded['repositories'] : [];
            foreach ($repositories as $repository) {
                if (!is_array($repository) || (string)($repository['type'] ?? '') !== 'path') {
                    continue;
                }

                $url = trim((string)($repository['url'] ?? ''));
                if ($url === '') {
                    continue;
                }

                $normalized = str_replace('\\', '/', $url);
                if (str_starts_with($normalized, './')) {
                    $normalized = substr($normalized, 2);
                }
                $wildcardPosition = strpos($normalized, '*');
                if ($wildcardPosition !== false) {
                    $normalized = substr($normalized, 0, $wildcardPosition);
                }
                $normalized = rtrim($normalized, '/');
                if ($normalized === '') {
                    continue;
                }

                $absolute = $projectPath . '/' . $normalized;
                if (is_dir($absolute)) {
                    $candidates[] = rtrim($absolute, '/');
                }
            }
        }

        $projectPackages = $projectPath . '/packages';
        if (is_dir($projectPackages)) {
            $candidates[] = rtrim($projectPackages, '/');
        }

        return $candidates;
    }

    private function isUsableTargetBaseDirectory(string $directory): bool
    {
        if ($directory === '' || !is_dir($directory) || !is_writable($directory)) {
            return false;
        }

        if (Environment::isComposerMode() && str_contains($directory, '/vendor/')) {
            return false;
        }

        return true;
    }

    private function ensureTargetExtensionSkeleton(string $basePath): void
    {
        $directories = [
            $basePath . '/Configuration/TCA',
            $basePath . '/Configuration/TCA/Elements',
            $basePath . '/Configuration/TCA/Overrides',
            $basePath . '/Configuration/TsConfig/Page',
            $basePath . '/Configuration/TypoScript',
            $basePath . '/Configuration/TypoScript/ContentElements',
            $basePath . '/Resources/Private/Language',
            $basePath . '/Resources/Private/Templates/ContentElements',
            $basePath . '/Resources/Public/Css/ContentElements',
            $basePath . '/Resources/Public/JavaScript/ContentElements',
            $basePath . '/Resources/Public/Icons/ContentElements',
        ];

        foreach ($directories as $directory) {
            $this->ensureDirectory($directory);
        }

        $this->ensureFileExists($basePath . '/ext_emconf.php', $this->getDefaultExtEmconfContent());
        $this->ensureFileExists($basePath . '/ext_tables.php', "<?php\n\ndefined('TYPO3') or die();\n");
        $this->ensureFileExists($basePath . '/composer.json', $this->getDefaultComposerContent());
        $this->ensureFileExists($basePath . '/Configuration/TCA/Overrides/tt_content.php', "<?php\n\ndefined('TYPO3') or die();\n");
        $this->ensureFileExists($basePath . '/Configuration/TsConfig/Page/NewContentElement.tsconfig', '');
        $this->ensureFileExists($basePath . '/Configuration/TypoScript/setup.typoscript', '');
        $this->ensureFileExists($basePath . '/Configuration/Icons.php', "<?php\n\nreturn [];\n");
        $this->ensureFileExists($basePath . '/Resources/Private/Language/locallang_db.xlf', $this->getInitialDbLabels());
        $this->ensureFileExists(
            $basePath . '/ext_localconf.php',
            "<?php\n\n"
            . "defined('TYPO3') or die('Access denied.');\n\n"
            . "\\TYPO3\\CMS\\Core\\Utility\\ExtensionManagementUtility::addTypoScriptSetup(\n"
            . "    \"@import 'EXT:ai_element_sitepackage/Configuration/TypoScript/setup.typoscript'\"\n"
            . ");\n"
            . "\\TYPO3\\CMS\\Core\\Utility\\ExtensionManagementUtility::addPageTSConfig(\n"
            . "    \"@import 'EXT:ai_element_sitepackage/Configuration/TsConfig/Page/NewContentElement.tsconfig'\"\n"
            . ");\n"
        );
    }

    private function ensureAutoloadOverrideFile(string $basePath): void
    {
        $overridePath = $basePath . '/Configuration/TCA/Overrides/tt_content.php';
        $autoload = <<<'PHP'
        <?php

        defined('TYPO3') or die();

        $registeredCtypes = [];

        foreach (glob(__DIR__ . '/../Elements/*.php') ?: [] as $fileName) {
            $configuration = require $fileName;
            if (!is_array($configuration)) {
                continue;
            }

            $registration = null;
            if (isset($configuration['__ai_registration']) && is_array($configuration['__ai_registration'])) {
                $registration = $configuration['__ai_registration'];
                unset($configuration['__ai_registration']);
            } elseif (isset($configuration['columns']['CType']['config']['items'][0]) && is_array($configuration['columns']['CType']['config']['items'][0])) {
                $legacyItem = $configuration['columns']['CType']['config']['items'][0];
                $label = (string)($legacyItem['label'] ?? '');
                $registration = [
                    'label' => $label,
                    'description' => str_starts_with($label, 'LLL:') ? ($label . '.description') : '',
                    'value' => (string)($legacyItem['value'] ?? ''),
                    'icon' => (string)($legacyItem['icon'] ?? ''),
                    'group' => self::CTYPE_GROUP,
                ];
            }

            if (is_array($registration)) {
                $value = trim((string)($registration['value'] ?? ''));
                if ($value !== '' && !isset($registeredCtypes[$value])) {
                    $label = trim((string)($registration['label'] ?? ''));
                    $description = trim((string)($registration['description'] ?? ''));
                    $icon = trim((string)($registration['icon'] ?? ''));
                    $group = trim((string)($registration['group'] ?? ''));
                    \TYPO3\CMS\Core\Utility\ExtensionManagementUtility::addTcaSelectItem(
                        'tt_content',
                        'CType',
                        [
                            'label' => $label,
                            'description' => $description,
                            'value' => $value,
                            'icon' => $icon,
                            'group' => $group !== '' ? $group : self::CTYPE_GROUP,
                        ],
                        'audio',
                        'after'
                    );
                    $registeredCtypes[$value] = true;
                }
            }

            if (isset($configuration['columns']['CType'])) {
                unset($configuration['columns']['CType']);
            }
            if (isset($configuration['columns']) && (!is_array($configuration['columns']) || $configuration['columns'] === [])) {
                unset($configuration['columns']);
            }

            if ($configuration === []) {
                continue;
            }

            \TYPO3\CMS\Core\Utility\ArrayUtility::mergeRecursiveWithOverrule(
                $GLOBALS['TCA']['tt_content'],
                $configuration
            );
        }
        PHP;

        $this->writeFile($overridePath, $autoload);
    }

    /**
     * Move legacy fragment files from Configuration/TCA/*_tt_content.php into Configuration/TCA/Elements/.
     *
     * @param array<int, string> $writtenFiles
     */
    private function migrateLegacyTcaFragments(string $basePath, array &$writtenFiles): void
    {
        $legacyFiles = glob($basePath . '/Configuration/TCA/*_tt_content.php') ?: [];
        if ($legacyFiles === []) {
            return;
        }

        foreach ($legacyFiles as $legacyFile) {
            $legacyFile = (string)$legacyFile;
            if (!is_file($legacyFile)) {
                continue;
            }

            $targetPath = $basePath . '/Configuration/TCA/Elements/' . basename($legacyFile);
            $this->ensureDirectory((string)dirname($targetPath));
            $content = (string)file_get_contents($legacyFile);
            if ($content === '') {
                continue;
            }

            $this->writeFile($targetPath, $content);
            if (!unlink($legacyFile)) {
                throw new \RuntimeException('Unable to remove legacy TCA fragment file: ' . $legacyFile);
            }

            $writtenFiles[] = 'Configuration/TCA/Elements/' . basename($legacyFile);
            $writtenFiles[] = 'Configuration/TCA/' . basename($legacyFile);
        }
    }

    /**
     * @param array<int, string> $writtenFiles
     */
    private function removeLegacyTcaTableFile(string $basePath, string $identifier, array &$writtenFiles): void
    {
        $legacyPath = $basePath . '/Configuration/TCA/' . $identifier . '_tt_content.php';
        if (!is_file($legacyPath)) {
            return;
        }

        if (!unlink($legacyPath)) {
            throw new \RuntimeException('Unable to remove legacy TCA table file: ' . $legacyPath);
        }

        $writtenFiles[] = 'Configuration/TCA/' . $identifier . '_tt_content.php';
    }

    /**
     * @param array<int, array<string, mixed>> $fields
     * @return array<int, array<string, mixed>>
     */
    private function normalizeFieldDefinitions(array $fields): array
    {
        $normalized = [];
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

            $entry = [
                'name' => $name,
                'storage' => $storage,
                'type' => $type,
                'label' => $label,
                'required' => (bool)($field['required'] ?? false),
            ];
            $dbColumn = trim((string)($field['dbColumn'] ?? ''));
            if ($storage === 'custom' && $dbColumn === '') {
                $dbColumn = 'tx_aielement_' . $this->sanitizeIdentifier($name, 40);
            }
            if ($dbColumn !== '') {
                $entry['dbColumn'] = $dbColumn;
            }
            if (isset($field['maxLength'])) {
                $entry['maxLength'] = (int)$field['maxLength'];
            }
            if (isset($field['minItems'])) {
                $entry['minItems'] = max(0, (int)$field['minItems']);
            }
            if (isset($field['maxItems'])) {
                $entry['maxItems'] = max(1, (int)$field['maxItems']);
            }
            $collectionMode = trim((string)($field['collectionMode'] ?? ''));
            if ($collectionMode !== '') {
                $entry['collectionMode'] = $collectionMode;
            }
            if (is_array($field['options'] ?? null)) {
                $entry['options'] = array_values(array_filter(array_map('strval', (array)$field['options'])));
            }
            if ($type === 'inline' && is_array($field['itemFields'] ?? null)) {
                $entry['itemFields'] = $this->normalizeInlineItemFields((array)$field['itemFields']);
            }

            $normalized[] = $entry;
        }

        return $normalized;
    }

    /**
     * @param array<int, array<string, mixed>> $fieldDefinitions
     * @param array<string, mixed> $bindings
     * @return array{fieldDefinitions: array<int, array<string, mixed>>, bindings: array<string, mixed>, templateHtml: string}
     */
    private function resolveCustomFieldColumnCollisions(
        string $basePath,
        string $identifier,
        array $fieldDefinitions,
        array $bindings,
        string $templateHtml
    ): array {
        $existingColumns = $this->collectExistingTtContentCustomColumns($basePath);
        $usedColumns = array_fill_keys($existingColumns, true);
        $columnMap = [];

        foreach ($fieldDefinitions as $index => $field) {
            if (!is_array($field) || (string)($field['storage'] ?? '') !== 'custom') {
                continue;
            }
            $dbColumn = trim((string)($field['dbColumn'] ?? ''));
            if ($dbColumn === '') {
                continue;
            }

            if (!isset($usedColumns[$dbColumn])) {
                $usedColumns[$dbColumn] = true;
                continue;
            }

            $newColumn = $this->buildUniqueCustomColumnName(
                $identifier,
                (string)($field['name'] ?? 'field'),
                $dbColumn,
                $usedColumns
            );
            $fieldDefinitions[$index]['dbColumn'] = $newColumn;
            $usedColumns[$newColumn] = true;
            $columnMap[$dbColumn] = $newColumn;
        }

        if ($columnMap !== []) {
            foreach ($bindings as $key => $value) {
                if (!is_string($value) || !str_starts_with($value, 'field:')) {
                    continue;
                }
                foreach ($columnMap as $oldColumn => $newColumn) {
                    if ($value === 'field:' . $oldColumn) {
                        $value = 'field:' . $newColumn;
                        continue;
                    }
                    if (str_starts_with($value, 'field:' . $oldColumn . '.')) {
                        $value = 'field:' . $newColumn . substr($value, strlen('field:' . $oldColumn));
                    }
                }
                $bindings[$key] = $value;
            }

            foreach ($columnMap as $oldColumn => $newColumn) {
                $templateHtml = str_replace('{{field:' . $oldColumn . '}}', '{{field:' . $newColumn . '}}', $templateHtml);
                $templateHtml = str_replace('{field:' . $oldColumn . '}', '{field:' . $newColumn . '}', $templateHtml);
                $templateHtml = str_replace('{{field:' . $oldColumn . '.0.url}}', '{{field:' . $newColumn . '.0.url}}', $templateHtml);
                $templateHtml = str_replace('{{field:' . $oldColumn . '.0.alternative}}', '{{field:' . $newColumn . '.0.alternative}}', $templateHtml);
                $templateHtml = str_replace('{{field:' . $oldColumn . '.0.title}}', '{{field:' . $newColumn . '.0.title}}', $templateHtml);
                $templateHtml = str_replace('{field:' . $oldColumn . '.0.url}', '{field:' . $newColumn . '.0.url}', $templateHtml);
                $templateHtml = str_replace('{field:' . $oldColumn . '.0.alternative}', '{field:' . $newColumn . '.0.alternative}', $templateHtml);
                $templateHtml = str_replace('{field:' . $oldColumn . '.0.title}', '{field:' . $newColumn . '.0.title}', $templateHtml);
            }

            $templateHtml = $this->rewriteTemplateByColumnMap($templateHtml, $columnMap);
        }

        return [
            'fieldDefinitions' => $fieldDefinitions,
            'bindings' => $bindings,
            'templateHtml' => $templateHtml,
        ];
    }

    /**
     * @param array<string, string> $columnMap
     */
    private function rewriteTemplateByColumnMap(string $templateHtml, array $columnMap): string
    {
        foreach ($columnMap as $oldColumn => $newColumn) {
            $quotedOldColumn = preg_quote($oldColumn, '/');

            // Rewrite hardcoded data.* references if AI emitted direct field paths.
            $templateHtml = preg_replace(
                '/(?<![a-zA-Z0-9_])data\\.' . $quotedOldColumn . '(?![a-zA-Z0-9_])/',
                'data.' . $newColumn,
                $templateHtml
            ) ?: $templateHtml;

            // Rewrite hardcoded FilesProcessor variables to match renamed dbColumn.
            $templateHtml = preg_replace(
                '/(?<![a-zA-Z0-9_])' . $quotedOldColumn . 'Files(?![a-zA-Z0-9_])/',
                $newColumn . 'Files',
                $templateHtml
            ) ?: $templateHtml;
        }

        return $templateHtml;
    }

    /**
     * @return array<int, string>
     */
    private function collectExistingTtContentCustomColumns(string $basePath): array
    {
        $extTablesSqlPath = $basePath . '/ext_tables.sql';
        if (!is_file($extTablesSqlPath)) {
            return [];
        }

        $sql = (string)file_get_contents($extTablesSqlPath);
        if ($sql === '') {
            return [];
        }

        if (preg_match('/CREATE TABLE tt_content\\s*\\((.*?)\\)\\s*;/si', $sql, $matches) !== 1) {
            return [];
        }

        preg_match_all('/\\b(tx_aielement_[a-z0-9_]+)\\b/i', (string)$matches[1], $columnMatches);
        return array_values(array_unique(array_map('strtolower', (array)($columnMatches[1] ?? []))));
    }

    /**
     * @param array<string, bool> $usedColumns
     */
    private function buildUniqueCustomColumnName(
        string $identifier,
        string $fieldName,
        string $existingDbColumn,
        array $usedColumns
    ): string
    {
        $fieldTail = $this->deriveCollisionFieldTail($identifier, $fieldName, $existingDbColumn);
        $base = 'tx_aielement_' . $this->sanitizeIdentifier($identifier . '_' . $fieldTail, 40);
        $candidate = $base;
        $suffix = 1;

        while (isset($usedColumns[$candidate])) {
            $candidate = 'tx_aielement_' . $this->sanitizeIdentifier($identifier . '_' . $fieldTail . '_' . $this->numberToWordSuffix($suffix), 40);
            $suffix++;
        }

        return $candidate;
    }

    private function deriveCollisionFieldTail(string $identifier, string $fieldName, string $existingDbColumn): string
    {
        $identifierSlug = $this->sanitizeIdentifier($identifier, 40);
        $identifierBase = preg_replace('/_(one|two|three|four|five|six|seven|eight|nine|ten|eleven|twelve|thirteen|fourteen|fifteen|sixteen|seventeen|eighteen|nineteen|twenty|[0-9]+)$/', '', $identifierSlug) ?: $identifierSlug;

        $candidates = [];
        $existingColumnSlug = $this->sanitizeIdentifier((string)preg_replace('/^tx_aielement_/i', '', $existingDbColumn), 40);
        if ($existingColumnSlug !== '') {
            $candidates[] = $existingColumnSlug;
        }

        $fieldNameSlug = $this->sanitizeIdentifier((string)preg_replace('/^tx_aielement_/i', '', $fieldName), 40);
        if ($fieldNameSlug !== '') {
            $candidates[] = $fieldNameSlug;
        }

        foreach ($candidates as $candidate) {
            $tail = $this->normalizeCollisionTailCandidate($candidate, $identifierSlug, (string)$identifierBase);
            if ($tail !== '') {
                return $tail;
            }
        }

        return 'field';
    }

    private function normalizeCollisionTailCandidate(string $candidate, string $identifierSlug, string $identifierBase): string
    {
        $tail = trim($candidate, '_');
        if ($tail === '') {
            return '';
        }

        // Some AI specs return nested forms like "<base>_tx_aielement_<base>_items".
        // Strip repeated "tx_aielement_" fragments and collapse back to semantic tail ("items").
        for ($i = 0; $i < 4; $i++) {
            $changed = false;
            if (str_contains($tail, 'tx_aielement_')) {
                $tail = str_replace('tx_aielement_', '', $tail);
                $changed = true;
            }
            foreach ([$identifierSlug, $identifierBase] as $prefix) {
                if ($prefix !== '' && str_starts_with($tail, $prefix . '_')) {
                    $tail = substr($tail, strlen($prefix) + 1);
                    $changed = true;
                }
            }
            $tail = trim($tail, '_');
            if ($tail === '' || !$changed) {
                break;
            }
        }

        return trim($tail, '_');
    }

    /**
     * @param array<int, array<string, mixed>> $fieldDefinitions
     * @return array<int, array<string, mixed>>
     */
    private function syncMissingCoreFieldsWithTemplate(array $fieldDefinitions, string $templateHtml): array
    {
        $coreFieldsUsed = $this->collectCoreFieldsUsedInTemplate($templateHtml);
        if ($coreFieldsUsed === []) {
            return $fieldDefinitions;
        }

        $existingCore = [];
        foreach ($fieldDefinitions as $field) {
            if (!is_array($field) || (string)($field['storage'] ?? '') !== 'core') {
                continue;
            }
            $name = (string)($field['name'] ?? '');
            if ($name !== '') {
                $existingCore[$name] = true;
            }
        }

        foreach ($coreFieldsUsed as $coreField) {
            if (isset($existingCore[$coreField])) {
                continue;
            }
            $fieldDefinitions[] = $this->buildDefaultCoreFieldDefinition($coreField);
            $existingCore[$coreField] = true;
        }

        return $fieldDefinitions;
    }

    /**
     * @return array<int, string>
     */
    private function collectCoreFieldsUsedInTemplate(string $templateHtml): array
    {
        $used = [];
        $coreFields = ['header', 'subheader', 'bodytext', 'header_link'];

        foreach ($coreFields as $coreField) {
            $quoted = preg_quote($coreField, '/');
            $matchesData = preg_match('/(?<![a-zA-Z0-9_])data\\.' . $quoted . '(?![a-zA-Z0-9_])/', $templateHtml) === 1;
            $matchesFieldPlaceholder = preg_match('/\\{\\{field:' . $quoted . '\\}\\}|(?<!\\{)\\{field:' . $quoted . '\\}(?!\\})|(?<![a-zA-Z0-9_{])field:' . $quoted . '(?![a-zA-Z0-9_])/', $templateHtml) === 1;
            if ($matchesData || $matchesFieldPlaceholder) {
                $used[] = $coreField;
            }
        }

        $usesAssetsViaField = preg_match('/\\{\\{field:assets(?:\\.0\\.(?:url|alternative|title))?\\}\\}|(?<!\\{)\\{field:assets(?:\\.0\\.(?:url|alternative|title))?\\}(?!\\})|(?<![a-zA-Z0-9_{])field:assets(?:\\.0\\.(?:url|alternative|title))?(?![a-zA-Z0-9_])/', $templateHtml) === 1;
        $usesAssetsViaTemplateVars = preg_match('/(?<![a-zA-Z0-9_])(?:data\\.assets|images)(?:\\.0(?:\\.(?:publicUrl|url|alternative|title))?)?(?![a-zA-Z0-9_])/', $templateHtml) === 1;
        if ($usesAssetsViaField || $usesAssetsViaTemplateVars) {
            $used[] = 'assets';
        }

        return array_values(array_unique($used));
    }

    /**
     * @return array<string, mixed>
     */
    private function buildDefaultCoreFieldDefinition(string $coreField): array
    {
        return match ($coreField) {
            'header' => [
                'name' => 'header',
                'storage' => 'core',
                'type' => 'input',
                'label' => 'Header',
                'required' => false,
            ],
            'subheader' => [
                'name' => 'subheader',
                'storage' => 'core',
                'type' => 'input',
                'label' => 'Subheader',
                'required' => false,
            ],
            'bodytext' => [
                'name' => 'bodytext',
                'storage' => 'core',
                'type' => 'richtext',
                'label' => 'Body Text',
                'required' => false,
            ],
            'header_link' => [
                'name' => 'header_link',
                'storage' => 'core',
                'type' => 'link',
                'label' => 'Header Link',
                'required' => false,
            ],
            'assets' => [
                'name' => 'assets',
                'storage' => 'core',
                'type' => 'media',
                'label' => 'Images',
                'required' => false,
            ],
            default => [
                'name' => $coreField,
                'storage' => 'core',
                'type' => 'input',
                'label' => ucfirst(str_replace('_', ' ', $coreField)),
                'required' => false,
            ],
        };
    }

    /**
     * @param array<int, array<string, mixed>> $fieldDefinitions
     * @return array<int, string>
     */
    private function extractCoreContentFields(array $fieldDefinitions): array
    {
        $coreFields = [];
        $allowed = ['header', 'subheader', 'bodytext', 'header_link', 'assets'];
        foreach ($fieldDefinitions as $field) {
            if ((string)($field['storage'] ?? '') !== 'core') {
                continue;
            }
            $name = (string)($field['name'] ?? '');
            if (in_array($name, $allowed, true)) {
                $coreFields[] = $name;
            }
        }
        return array_values(array_unique($coreFields));
    }

    /**
     * @param array<string, mixed> $field
     */
    private function buildCustomColumnTcaBlock(array $field): string
    {
        $dbColumn = (string)($field['dbColumn'] ?? '');
        $label = (string)($field['label'] ?? ucfirst((string)($field['name'] ?? 'Field')));
        $type = (string)($field['type'] ?? 'input');
        $required = (bool)($field['required'] ?? false);
        $maxLength = max(10, (int)($field['maxLength'] ?? 255));
        $options = is_array($field['options'] ?? null) ? (array)$field['options'] : [];
        $minItems = max(0, (int)($field['minItems'] ?? 0));
        $maxItems = max(1, (int)($field['maxItems'] ?? 1));

        $config = match ($type) {
            'media' => [
                'type' => 'file',
                'allowed' => 'common-image-types',
                'minitems' => $minItems,
                'maxitems' => $maxItems,
            ],
            'inline' => $this->buildInlineParentFieldConfig($field),
            'link' => [
                'type' => 'input',
                'renderType' => 'inputLink',
                'size' => 50,
                'max' => min($maxLength, 2048),
                'eval' => 'trim',
                'softref' => 'typolink',
            ],
            'text' => [
                'type' => 'text',
                'rows' => 5,
                'eval' => 'trim',
            ],
            'richtext' => [
                'type' => 'text',
                'rows' => 8,
                'enableRichtext' => true,
                'eval' => 'trim',
            ],
            'checkbox' => [
                'type' => 'check',
                'default' => 0,
            ],
            'select' => [
                'type' => 'select',
                'renderType' => 'selectSingle',
                'items' => array_map(static fn(string $option): array => [$option, $option], $options),
            ],
            default => [
                'type' => 'input',
                'size' => 40,
                'max' => min($maxLength, 1024),
                'eval' => 'trim',
            ],
        };
        if ($required && in_array($type, ['input', 'text', 'richtext'], true)) {
            $config['eval'] = trim((string)($config['eval'] ?? '') . ',required', ',');
        }

        $export = var_export($config, true);
        $export = preg_replace('/^/m', '                ', $export) ?: $export;

        return "        '" . $dbColumn . "' => [\n"
            . "            'exclude' => true,\n"
            . "            'label' => '" . addslashes($label) . "',\n"
            . "            'config' => " . trim($export) . ",\n"
            . "        ],";
    }

    /**
     * @param array<string, mixed> $bindings
     * @param array<int, array<string, mixed>> $fieldDefinitions
     */
    private function replaceBindingPlaceholders(string $html, array $bindings, array $fieldDefinitions): string
    {
        $fieldTypeMap = $this->buildFieldTypeMap($fieldDefinitions);
        $inlineTemplateVariableMap = $this->buildInlineTemplateVariableMap($fieldDefinitions);

        foreach ($bindings as $bindKey => $bindValue) {
            if (!is_string($bindKey) || !is_string($bindValue) || !str_starts_with($bindValue, 'field:')) {
                continue;
            }
            $fieldRef = substr($bindValue, 6);
            if ($fieldRef === '') {
                continue;
            }
            $placeholder = '{{' . $bindKey . '}}';
            $fieldPlaceholder = '{{field:' . $fieldRef . '}}';
            $expression = $this->resolveBindingExpression($fieldRef, $fieldTypeMap, $inlineTemplateVariableMap);
            $html = str_replace($placeholder, $expression, $html);
            $html = str_replace($fieldPlaceholder, $expression, $html);
        }

        $html = preg_replace_callback('/\\{\\{field:([^}]+)\\}\\}/', function (array $matches) use ($fieldTypeMap, $inlineTemplateVariableMap): string {
            $fieldRef = trim((string)($matches[1] ?? ''));
            $expression = $this->resolveFieldPlaceholderExpression($fieldRef, $fieldTypeMap, $inlineTemplateVariableMap);
            if ($expression !== null) {
                return $expression;
            }

            $this->logger->warning('Unsupported AI field placeholder removed from generated template HTML.', [
                'placeholder' => $fieldRef,
            ]);

            return '';
        }, $html) ?: $html;

        $html = preg_replace_callback('/(?<!\\{)\\{field:([^}]+)\\}(?!\\})/', function (array $matches) use ($fieldTypeMap, $inlineTemplateVariableMap): string {
            $fieldRef = trim((string)($matches[1] ?? ''));
            $expression = $this->resolveRawFieldExpression($fieldRef, $fieldTypeMap, $inlineTemplateVariableMap);
            if ($expression !== null) {
                return $expression;
            }

            $this->logger->warning('Unsupported AI field placeholder removed from generated template HTML.', [
                'placeholder' => $fieldRef,
            ]);

            return '';
        }, $html) ?: $html;

        return preg_replace_callback('/(?<![\\w{])field:([a-zA-Z0-9_]+(?:\\.0\\.(?:url|alternative|title))?)/', function (array $matches) use ($fieldTypeMap, $inlineTemplateVariableMap): string {
            $fieldRef = trim((string)($matches[1] ?? ''));
            $expression = $this->resolveBareFieldExpression($fieldRef, $fieldTypeMap, $inlineTemplateVariableMap);
            if ($expression !== null) {
                return $expression;
            }

            $this->logger->warning('Unsupported raw field token removed from generated template HTML.', [
                'placeholder' => $fieldRef,
            ]);

            return '';
        }, $html) ?: $html;
    }

    /**
     * @param array<string, string> $fieldTypeMap
     * @param array<string, string> $inlineTemplateVariableMap
     */
    private function resolveFieldPlaceholderExpression(string $fieldRef, array $fieldTypeMap, array $inlineTemplateVariableMap): ?string
    {
        if ($fieldRef === '') {
            return null;
        }

        if (preg_match('/^[a-zA-Z0-9_]+$/', $fieldRef) === 1) {
            return $this->resolveBindingExpression($fieldRef, $fieldTypeMap, $inlineTemplateVariableMap);
        }

        if (preg_match('/^([a-zA-Z0-9_]+)\\.0\\.(url|alternative|title)$/', $fieldRef, $matches) === 1) {
            $baseField = (string)$matches[1];
            $property = (string)$matches[2];
            if ($baseField === 'assets') {
                $base = 'images.0';
                return match ($property) {
                    'url' => '{f:if(condition: images.0, then: images.0.publicUrl)}',
                    'alternative' => '{f:if(condition: images.0, then: images.0.alternative)}',
                    'title' => '{f:if(condition: images.0, then: images.0.title)}',
                    default => null,
                };
            }
            if (($fieldTypeMap[$baseField] ?? '') === 'media') {
                $fileVar = $baseField . 'Files.0';
                return match ($property) {
                    'url' => '{f:if(condition: ' . $fileVar . ', then: ' . $fileVar . '.publicUrl)}',
                    'alternative' => '{f:if(condition: ' . $fileVar . ', then: ' . $fileVar . '.alternative)}',
                    'title' => '{f:if(condition: ' . $fileVar . ', then: ' . $fileVar . '.title)}',
                    default => null,
                };
            }
        }

        return match ($fieldRef) {
            default => null,
        };
    }

    /**
     * @param array<string, string> $fieldTypeMap
     * @param array<string, string> $inlineTemplateVariableMap
     */
    private function resolveBindingExpression(string $fieldRef, array $fieldTypeMap, array $inlineTemplateVariableMap): string
    {
        if (isset($inlineTemplateVariableMap[$fieldRef])) {
            return '{' . $inlineTemplateVariableMap[$fieldRef] . '}';
        }
        if (($fieldTypeMap[$fieldRef] ?? '') === 'media') {
            return '{f:if(condition: ' . $fieldRef . 'Files.0, then: ' . $fieldRef . 'Files.0.publicUrl)}';
        }

        return match ($fieldRef) {
            'bodytext' => '<f:if condition="{data.bodytext}"><f:format.html>{data.bodytext}</f:format.html></f:if>',
            'assets' => '{images}',
            default => '{f:if(condition: data.' . $fieldRef . ', then: data.' . $fieldRef . ')}',
        };
    }

    /**
     * @param array<string, string> $fieldTypeMap
     * @param array<string, string> $inlineTemplateVariableMap
     */
    private function resolveRawFieldExpression(string $fieldRef, array $fieldTypeMap, array $inlineTemplateVariableMap): ?string
    {
        if ($fieldRef === '') {
            return null;
        }

        if (isset($inlineTemplateVariableMap[$fieldRef])) {
            return '{' . $inlineTemplateVariableMap[$fieldRef] . '}';
        }

        if (preg_match('/^[a-zA-Z0-9_]+$/', $fieldRef) === 1) {
            if ($fieldRef === 'assets') {
                return '{images}';
            }
            if (($fieldTypeMap[$fieldRef] ?? '') === 'media') {
                return '{f:if(condition: ' . $fieldRef . 'Files.0, then: ' . $fieldRef . 'Files.0.publicUrl)}';
            }
            return '{data.' . $fieldRef . '}';
        }

        if (preg_match('/^([a-zA-Z0-9_]+)\\.0\\.(url|alternative|title)$/', $fieldRef, $matches) === 1) {
            $baseField = (string)$matches[1];
            $property = (string)$matches[2];
            if ($baseField === 'assets') {
                return match ($property) {
                    'url' => '{f:if(condition: images.0, then: images.0.publicUrl)}',
                    'alternative' => '{f:if(condition: images.0, then: images.0.alternative)}',
                    'title' => '{f:if(condition: images.0, then: images.0.title)}',
                    default => null,
                };
            }
            if (($fieldTypeMap[$baseField] ?? '') === 'media') {
                $fileVar = $baseField . 'Files.0';
                return match ($property) {
                    'url' => '{f:if(condition: ' . $fileVar . ', then: ' . $fileVar . '.publicUrl)}',
                    'alternative' => '{f:if(condition: ' . $fileVar . ', then: ' . $fileVar . '.alternative)}',
                    'title' => '{f:if(condition: ' . $fileVar . ', then: ' . $fileVar . '.title)}',
                    default => null,
                };
            }
        }

        return null;
    }

    /**
     * @param array<string, string> $fieldTypeMap
     * @param array<string, string> $inlineTemplateVariableMap
     */
    private function resolveBareFieldExpression(string $fieldRef, array $fieldTypeMap, array $inlineTemplateVariableMap): ?string
    {
        if ($fieldRef === '') {
            return null;
        }

        if (isset($inlineTemplateVariableMap[$fieldRef])) {
            return $inlineTemplateVariableMap[$fieldRef];
        }

        if (preg_match('/^[a-zA-Z0-9_]+$/', $fieldRef) === 1) {
            if ($fieldRef === 'assets') {
                return 'images';
            }
            if (($fieldTypeMap[$fieldRef] ?? '') === 'media') {
                return $fieldRef . 'Files.0.publicUrl';
            }
            return 'data.' . $fieldRef;
        }

        if (preg_match('/^([a-zA-Z0-9_]+)\\.0\\.(url|alternative|title)$/', $fieldRef, $matches) === 1) {
            $baseField = (string)$matches[1];
            $property = (string)$matches[2];
            if ($baseField === 'assets') {
                return match ($property) {
                    'url' => 'images.0.publicUrl',
                    'alternative' => 'images.0.alternative',
                    'title' => 'images.0.title',
                    default => null,
                };
            }
            if (($fieldTypeMap[$baseField] ?? '') === 'media') {
                $fileVar = $baseField . 'Files.0';
                return match ($property) {
                    'url' => $fileVar . '.publicUrl',
                    'alternative' => $fileVar . '.alternative',
                    'title' => $fileVar . '.title',
                    default => null,
                };
            }
        }

        return null;
    }

    /**
     * @param array<int, array<string, mixed>> $fieldDefinitions
     * @param array<int, string> $writtenFiles
     */
    private function ensureExtTablesSqlFromFields(string $basePath, string $identifier, array $fieldDefinitions, array &$writtenFiles): void
    {
        $columns = [];
        $childTables = [];
        foreach ($fieldDefinitions as $field) {
            if ((string)($field['storage'] ?? '') !== 'custom') {
                continue;
            }
            $dbColumn = (string)($field['dbColumn'] ?? '');
            if ($dbColumn === '') {
                continue;
            }
            $columns[$dbColumn] = $this->mapDbTypeForField((string)($field['type'] ?? 'input'), (int)($field['maxLength'] ?? 255));
            if ((string)($field['type'] ?? '') === 'inline') {
                $childTables[$this->buildInlineChildTableName($identifier, $field)] = (array)($field['itemFields'] ?? []);
            }
        }
        if ($columns === [] && $childTables === []) {
            return;
        }

        $path = $basePath . '/ext_tables.sql';
        $existing = is_file($path) ? (string)file_get_contents($path) : '';
        $updated = $this->ensureCustomColumnsInExtTablesSql($existing, $columns);
        foreach ($childTables as $tableName => $itemFields) {
            $updated = $this->ensureInlineChildTableInExtTablesSql($updated, $tableName, $itemFields);
        }
        if ($updated !== $existing) {
            $this->writeFile($path, $updated);
            $writtenFiles[] = 'ext_tables.sql';
        }
    }

    /**
     * @param array<string, string> $columns
     */
    private function ensureCustomColumnsInExtTablesSql(string $sql, array $columns): string
    {
        if ($columns === []) {
            return $sql;
        }

        if (preg_match('/CREATE TABLE tt_content\\s*\\((.*?)\\)\\s*;/si', $sql, $matches) !== 1) {
            $defs = [];
            foreach ($columns as $column => $definition) {
                $defs[] = '  ' . $column . ' ' . $definition;
            }
            $block = "CREATE TABLE tt_content (\n" . implode(",\n", $defs) . "\n);\n";
            return trim($sql) === '' ? $block : rtrim($sql) . "\n\n" . $block;
        }

        $tableBody = (string)$matches[1];
        $append = [];
        foreach ($columns as $column => $definition) {
            if (!preg_match('/\\b' . preg_quote($column, '/') . '\\b/i', $tableBody)) {
                $append[] = '  ' . $column . ' ' . $definition;
            }
        }
        if ($append === []) {
            return $sql;
        }

        $newBody = rtrim($tableBody);
        if ($newBody !== '' && !str_ends_with(trim($newBody), ',')) {
            $newBody .= ',';
        }
        $newBody .= "\n" . implode(",\n", $append) . "\n";
        return str_replace($tableBody, $newBody, $sql);
    }

    /**
     * @param array<int, array<string, mixed>> $itemFields
     */
    private function ensureInlineChildTableInExtTablesSql(string $sql, string $tableName, array $itemFields): string
    {
        if (preg_match('/CREATE TABLE ' . preg_quote($tableName, '/') . '\\s*\\((.*?)\\)\\s*;/si', $sql) === 1) {
            return $sql;
        }

        $columns = [
            '  uid int(11) NOT NULL auto_increment',
            "  pid int(11) DEFAULT '0' NOT NULL",
            "  tstamp int(11) unsigned DEFAULT '0' NOT NULL",
            "  crdate int(11) unsigned DEFAULT '0' NOT NULL",
            "  cruser_id int(11) unsigned DEFAULT '0' NOT NULL",
            "  deleted smallint(5) unsigned DEFAULT '0' NOT NULL",
            "  hidden smallint(5) unsigned DEFAULT '0' NOT NULL",
            "  sorting int(11) DEFAULT '0' NOT NULL",
            "  tt_content_parent int(11) unsigned DEFAULT '0' NOT NULL",
        ];

        foreach ($itemFields as $itemField) {
            if (!is_array($itemField)) {
                continue;
            }
            $itemDbColumn = (string)($itemField['dbColumn'] ?? '');
            if ($itemDbColumn === '') {
                $itemDbColumn = 'tx_aielement_' . $this->sanitizeIdentifier((string)($itemField['name'] ?? 'item'), 40);
            }
            $columns[] = '  ' . $itemDbColumn . ' ' . $this->mapDbTypeForField((string)($itemField['type'] ?? 'input'), (int)($itemField['maxLength'] ?? 255));
        }
        $columns[] = '  PRIMARY KEY (uid)';

        $block = "CREATE TABLE {$tableName} (\n" . implode(",\n", $columns) . "\n);\n";

        return trim($sql) === '' ? $block : rtrim($sql) . "\n\n" . $block;
    }

    private function mapDbTypeForField(string $type, int $maxLength): string
    {
        return match ($type) {
            'text', 'richtext' => "text DEFAULT '' NOT NULL",
            'checkbox' => "smallint(5) unsigned DEFAULT '0' NOT NULL",
            'media', 'inline' => "int(11) unsigned DEFAULT '0' NOT NULL",
            default => 'varchar(' . min(max($maxLength, 32), 2048) . ") DEFAULT '' NOT NULL",
        };
    }

    /**
     * @param array<int, array<string, mixed>> $fieldDefinitions
     */
    private function buildTcaFileContent(string $identifier, string $ctype, array $fieldDefinitions, string $iconIdentifier): string
    {
        $orderedShowItems = [];
        $hasHeader = false;
        $hasSubheader = false;
        $customColumnsBlocks = [];
        $columnsOverrides = [
            'bodytext' => [
                'config' => [
                    'enableRichtext' => true,
                ],
            ],
        ];

        foreach ($fieldDefinitions as $field) {
            $storage = (string)($field['storage'] ?? '');
            $name = (string)($field['name'] ?? '');
            $dbColumn = (string)($field['dbColumn'] ?? '');
            $type = (string)($field['type'] ?? '');

            if ($storage === 'core') {
                $coreField = $name;
                if (in_array($coreField, ['header', 'subheader', 'bodytext', 'header_link', 'assets'], true)) {
                    if ($coreField === 'header') {
                        $hasHeader = true;
                    } elseif ($coreField === 'subheader') {
                        $hasSubheader = true;
                    } else {
                        $orderedShowItems[] = $coreField;
                        if ($coreField === 'assets' && isset($field['maxItems'])) {
                            $columnsOverrides['assets'] = [
                                'config' => [
                                    'maxitems' => max(1, (int)$field['maxItems']),
                                    'minitems' => max(0, (int)($field['minItems'] ?? 0)),
                                ],
                            ];
                        }
                    }
                }
                continue;
            }

            if ($storage === 'custom' && $dbColumn !== '') {
                $field['parentIdentifier'] = $identifier;
                $orderedShowItems[] = $dbColumn;
                $customColumnsBlocks[] = $this->buildCustomColumnTcaBlock($field);
            }
        }

        $showItems = [];
        if ($hasHeader || $hasSubheader) {
            $showItems[] = '--palette--;;headers';
            $orderedShowItems = array_values(array_filter(
                $orderedShowItems,
                static fn(string $item): bool => $item !== 'header_link'
            ));
        }
        $showItems = array_merge($showItems, $orderedShowItems);
        if ($showItems === []) {
            $showItems[] = 'bodytext';
        }

        $showItems[] = '--div--;LLL:EXT:core/Resources/Private/Language/Form/locallang_tabs.xlf:appearance';
        $showItems[] = '--palette--;;frames';
        $showItems[] = '--div--;LLL:EXT:core/Resources/Private/Language/Form/locallang_tabs.xlf:access';
        $showItems[] = '--palette--;;hidden';
        $showItems[] = '--palette--;;access';

        $customColumns = '';
        if ($customColumnsBlocks !== []) {
            $customColumns = "\n" . implode("\n", $customColumnsBlocks);
        }
        $columnsOverridesExport = preg_replace('/^/m', '                ', var_export($columnsOverrides, true)) ?: '[]';

        $template = $this->readStubFile('TcaElement.php.stub');
        return str_replace(
            ['{{CTYPE}}', '{{SHOWITEM}}', '{{ICON_IDENTIFIER}}', '{{CUSTOM_COLUMNS}}', '{{COLUMNS_OVERRIDES}}', '{{CTYPE_GROUP}}'],
            [$ctype, implode(', ', array_values(array_unique($showItems))), $iconIdentifier, $customColumns, trim($columnsOverridesExport), self::CTYPE_GROUP],
            $template
        ) . "\n";
    }

    /**
     * @param array<int, array<string, mixed>> $fieldDefinitions
     * @param array<int, string> $writtenFiles
     */
    private function writeInlineChildTcaFiles(string $basePath, string $identifier, array $fieldDefinitions, array &$writtenFiles): void
    {
        foreach ($fieldDefinitions as $field) {
            if ((string)($field['storage'] ?? '') !== 'custom' || (string)($field['type'] ?? '') !== 'inline') {
                continue;
            }
            $childTable = $this->buildInlineChildTableName($identifier, $field);
            $relativePath = 'Configuration/TCA/' . $childTable . '.php';
            $this->writeRelativeFile(
                $basePath,
                $relativePath,
                $this->buildInlineChildTcaContent($identifier, $childTable, $field),
                $writtenFiles
            );
        }
    }

    /**
     * @param array<string, mixed> $field
     */
    private function buildInlineChildTcaContent(string $identifier, string $childTable, array $field): string
    {
        $itemFields = is_array($field['itemFields'] ?? null) ? (array)$field['itemFields'] : [];
        $labelField = 'uid';
        $iconFile = $this->buildInlineChildIconReferenceForIdentifier($identifier);
        $showItems = [];
        $columns = [
            "'tt_content_parent' => [\n            'exclude' => true,\n            'config' => [\n                'type' => 'passthrough',\n            ],\n        ]",
        ];

        foreach ($itemFields as $itemField) {
            if (!is_array($itemField)) {
                continue;
            }
            $itemDbColumn = (string)($itemField['dbColumn'] ?? '');
            if ($itemDbColumn === '') {
                $itemDbColumn = 'tx_aielement_' . $this->sanitizeIdentifier((string)($itemField['name'] ?? 'item'), 40);
            }
            if ($labelField === 'uid' && in_array((string)($itemField['type'] ?? ''), ['input', 'text', 'richtext'], true)) {
                $labelField = $itemDbColumn;
            }
            $showItems[] = $itemDbColumn;
            $columns[] = $this->buildChildColumnTcaBlock($itemField, $itemDbColumn);
        }

        if ($showItems === []) {
            $showItems[] = 'uid';
        }

        $columnsBlock = implode(",\n", $columns);
        $showItemString = implode(', ', $showItems);
        $title = addslashes((string)($field['label'] ?? ucfirst((string)($field['name'] ?? 'Item'))));

        return "<?php\n\n"
            . "defined('TYPO3') or die();\n\n"
            . "return [\n"
            . "    'ctrl' => [\n"
            . "        'title' => '{$title} items',\n"
            . "        'label' => '{$labelField}',\n"
            . "        'iconfile' => '{$iconFile}',\n"
            . "        'tstamp' => 'tstamp',\n"
            . "        'crdate' => 'crdate',\n"
            . "        'cruser_id' => 'cruser_id',\n"
            . "        'delete' => 'deleted',\n"
            . "        'sortby' => 'sorting',\n"
            . "        'enablecolumns' => [\n"
            . "            'disabled' => 'hidden',\n"
            . "        ],\n"
            . "        'security' => [\n"
            . "            'ignorePageTypeRestriction' => true,\n"
            . "        ],\n"
            . "    ],\n"
            . "    'types' => [\n"
            . "        '1' => [\n"
            . "            'showitem' => '{$showItemString}',\n"
            . "        ],\n"
            . "    ],\n"
            . "    'columns' => [\n"
            . "        {$columnsBlock}\n"
            . "    ],\n"
            . "];\n";
    }

    private function buildInlineChildIconReferenceForIdentifier(string $identifier): string
    {
        return 'EXT:' . self::TARGET_EXTENSION_KEY . '/Resources/Public/Icons/ContentElements/' . $identifier . '.svg';
    }

    /**
     * @param array<int, string> $writtenFiles
     */
    private function backfillInlineChildTcaIcons(string $basePath, array &$writtenFiles): void
    {
        $inlineTcaFiles = glob($basePath . '/Configuration/TCA/tx_aielement_*_item.php') ?: [];
        foreach ($inlineTcaFiles as $absolutePath) {
            $absolutePath = (string)$absolutePath;
            if (!is_file($absolutePath)) {
                continue;
            }

            $content = (string)file_get_contents($absolutePath);
            if ($content === '' || str_contains($content, "'iconfile' =>")) {
                continue;
            }

            $tableName = basename($absolutePath, '.php');
            $iconFile = $this->resolveInlineChildIconReferenceForTable($basePath, $tableName);
            $updated = preg_replace(
                "/('ctrl'\\s*=>\\s*\\[\\s*\\n)/",
                "$1        'iconfile' => '" . addslashes($iconFile) . "',\n",
                $content,
                1
            );

            if (!is_string($updated) || $updated === $content) {
                continue;
            }

            $this->writeFile($absolutePath, $updated);
            $writtenFiles[] = 'Configuration/TCA/' . basename($absolutePath);
        }
    }

    private function resolveInlineChildIconReferenceForTable(string $basePath, string $tableName): string
    {
        $identifier = $this->deriveIdentifierFromInlineChildTableName($tableName);
        if ($identifier === null) {
            return self::INLINE_CHILD_FALLBACK_ICON;
        }

        $iconAbsolutePath = $basePath . '/Resources/Public/Icons/ContentElements/' . $identifier . '.svg';
        if (!is_file($iconAbsolutePath)) {
            return self::INLINE_CHILD_FALLBACK_ICON;
        }

        return $this->buildInlineChildIconReferenceForIdentifier($identifier);
    }

    private function deriveIdentifierFromInlineChildTableName(string $tableName): ?string
    {
        if (!str_starts_with($tableName, 'tx_aielement_') || !str_ends_with($tableName, '_item')) {
            return null;
        }

        $trimmed = substr($tableName, strlen('tx_aielement_'));
        if (!is_string($trimmed) || $trimmed === '') {
            return null;
        }
        $trimmed = substr($trimmed, 0, -strlen('_item'));
        if (!is_string($trimmed) || $trimmed === '') {
            return null;
        }

        $parts = explode('_tx_aielement_', $trimmed, 2);
        $identifier = trim((string)($parts[0] ?? ''), '_');
        return $identifier !== '' ? $identifier : null;
    }

    /**
     * @param array<string, mixed> $itemField
     */
    private function buildChildColumnTcaBlock(array $itemField, string $dbColumn): string
    {
        $field = $itemField;
        $field['dbColumn'] = $dbColumn;
        // Inline child columns are joined with implode(",\n"), so strip block-level trailing comma.
        return rtrim(ltrim($this->buildCustomColumnTcaBlock($field)), ',');
    }

    /**
     * @param array<string, mixed> $field
     * @return array<string, mixed>
     */
    private function buildInlineParentFieldConfig(array $field): array
    {
        $parentIdentifier = (string)($field['parentIdentifier'] ?? '');
        if ($parentIdentifier === '') {
            $parentIdentifier = (string)($field['dbColumn'] ?? 'inline');
        }
        $childTable = $this->buildInlineChildTableName($parentIdentifier, $field);
        return [
            'type' => 'inline',
            'foreign_table' => $childTable,
            'foreign_field' => 'tt_content_parent',
            'foreign_sortby' => 'sorting',
            'appearance' => [
                'useSortable' => true,
                'collapseAll' => false,
            ],
            'minitems' => max(0, (int)($field['minItems'] ?? 0)),
            'maxitems' => max(1, (int)($field['maxItems'] ?? 20)),
        ];
    }

    /**
     * @param array<string, mixed> $field
     */
    private function buildInlineChildTableName(string $identifier, array $field): string
    {
        $preResolved = trim((string)($field['inlineChildTable'] ?? ''));
        if ($preResolved !== '') {
            return $preResolved;
        }

        $base = $this->sanitizeIdentifier($identifier, 18);
        return 'tx_aielement_' . $base . '_item';
    }

    /**
     * @param array<int, array<string, mixed>> $fieldDefinitions
     * @return array<int, string>
     */
    private function resolveInlineChildTableMap(string $basePath, string $identifier, array $fieldDefinitions): array
    {
        $base = $this->sanitizeIdentifier($identifier, 18);
        $map = [];
        $usedTables = $this->collectExistingInlineChildTables($basePath, $base);

        foreach ($fieldDefinitions as $index => $field) {
            if (!is_array($field) || (string)($field['storage'] ?? '') !== 'custom' || (string)($field['type'] ?? '') !== 'inline') {
                continue;
            }

            $candidate = 'tx_aielement_' . $base . '_item';
            if (isset($usedTables[$candidate])) {
                $suffix = 1;
                do {
                    $candidate = 'tx_aielement_' . $base . '_' . $this->numberToWordSuffix($suffix) . '_item';
                    $suffix++;
                } while (isset($usedTables[$candidate]));
            }

            $map[$index] = $candidate;
            $usedTables[$candidate] = true;
        }

        return $map;
    }

    /**
     * @return array<string, bool>
     */
    private function collectExistingInlineChildTables(string $basePath, string $base): array
    {
        $usedTables = [];
        $pattern = '/^tx_aielement_' . preg_quote($base, '/') . '(?:_[a-z0-9]+)?_item$/';

        $inlineTcaFiles = glob($basePath . '/Configuration/TCA/tx_aielement_*_item.php') ?: [];
        foreach ($inlineTcaFiles as $absolutePath) {
            $tableName = basename((string)$absolutePath, '.php');
            if (preg_match($pattern, $tableName) === 1) {
                $usedTables[$tableName] = true;
            }
        }

        $extTablesSqlPath = $basePath . '/ext_tables.sql';
        if (is_file($extTablesSqlPath)) {
            $sql = (string)file_get_contents($extTablesSqlPath);
            if ($sql !== '') {
                preg_match_all('/CREATE TABLE\\s+(tx_aielement_[a-z0-9_]+_item)\\s*\\(/i', $sql, $matches);
                foreach ((array)($matches[1] ?? []) as $tableName) {
                    $tableName = strtolower((string)$tableName);
                    if (preg_match($pattern, $tableName) === 1) {
                        $usedTables[$tableName] = true;
                    }
                }
            }
        }

        return $usedTables;
    }

    private function numberToWordSuffix(int $number): string
    {
        $map = [
            1 => 'one',
            2 => 'two',
            3 => 'three',
            4 => 'four',
            5 => 'five',
            6 => 'six',
            7 => 'seven',
            8 => 'eight',
            9 => 'nine',
            10 => 'ten',
            11 => 'eleven',
            12 => 'twelve',
            13 => 'thirteen',
            14 => 'fourteen',
            15 => 'fifteen',
            16 => 'sixteen',
            17 => 'seventeen',
            18 => 'eighteen',
            19 => 'nineteen',
            20 => 'twenty',
        ];

        return $map[$number] ?? (string)$number;
    }

    /**
     * @param array<string, mixed> $field
     */
    private function buildInlineTemplateVariable(array $field): string
    {
        $name = $this->sanitizeIdentifier((string)($field['name'] ?? 'items'), 30);
        return $name . 'Items';
    }

    /**
     * @param array<int, array<string, mixed>> $fieldDefinitions
     * @return array<string, string>
     */
    private function buildInlineTemplateVariableMap(array $fieldDefinitions): array
    {
        $map = [];
        foreach ($fieldDefinitions as $field) {
            if (!is_array($field) || (string)($field['type'] ?? '') !== 'inline') {
                continue;
            }
            $inlineVar = $this->buildInlineTemplateVariable($field);
            $name = (string)($field['name'] ?? '');
            $dbColumn = (string)($field['dbColumn'] ?? '');
            if ($name !== '') {
                $map[$name] = $inlineVar;
            }
            if ($dbColumn !== '') {
                $map[$dbColumn] = $inlineVar;
            }
        }
        return $map;
    }

    /**
     * @param array<int, array<string, mixed>> $fieldDefinitions
     * @return array<string, string>
     */
    private function buildFieldTypeMap(array $fieldDefinitions): array
    {
        $map = [
            'header' => 'input',
            'subheader' => 'input',
            'bodytext' => 'richtext',
            'header_link' => 'link',
            'assets' => 'media',
        ];
        foreach ($fieldDefinitions as $field) {
            $name = (string)($field['name'] ?? '');
            $dbColumn = (string)($field['dbColumn'] ?? '');
            $type = (string)($field['type'] ?? '');
            if ($name !== '') {
                $map[$name] = $type;
            }
            if ($dbColumn !== '') {
                $map[$dbColumn] = $type;
            }
        }
        return $map;
    }

    /**
     * @param array<int, array<string, mixed>> $itemFields
     * @return array<int, array<string, mixed>>
     */
    private function normalizeInlineItemFields(array $itemFields): array
    {
        $normalized = [];
        foreach ($itemFields as $itemField) {
            if (!is_array($itemField)) {
                continue;
            }
            $name = trim((string)($itemField['name'] ?? ''));
            $type = trim((string)($itemField['type'] ?? ''));
            $label = trim((string)($itemField['label'] ?? ''));
            if ($name === '' || $type === '' || $label === '') {
                continue;
            }
            $dbColumn = trim((string)($itemField['dbColumn'] ?? ''));
            if ($dbColumn === '') {
                $normalizedName = $this->sanitizeIdentifier($name, 40);
                if (str_starts_with($normalizedName, 'tx_aielement_')) {
                    $dbColumn = $normalizedName;
                } else {
                    $dbColumn = 'tx_aielement_' . $normalizedName;
                }
            }
            $entry = [
                'name' => $name,
                'type' => $type,
                'label' => $label,
                'required' => (bool)($itemField['required'] ?? false),
                'dbColumn' => $dbColumn,
            ];
            if (isset($itemField['maxLength'])) {
                $entry['maxLength'] = (int)$itemField['maxLength'];
            }
            if (is_array($itemField['options'] ?? null)) {
                $entry['options'] = array_values(array_filter(array_map('strval', (array)$itemField['options'])));
            }
            $normalized[] = $entry;
        }
        return $normalized;
    }

    private function sanitizeIdentifier(string $value, int $maxLength = 60): string
    {
        $normalized = strtolower(trim($value));
        $normalized = (string)preg_replace('/[^a-z0-9_]+/', '_', $normalized);
        $normalized = trim($normalized, '_');
        if ($normalized === '') {
            $normalized = 'field';
        }
        return substr($normalized, 0, $maxLength);
    }

    private function buildTsConfigBlock(string $ctype, string $iconIdentifier): string
    {
        return <<<TS
            mod.wizards.newContentElement.wizardItems.aiElements {
            header = AI Elements
            after = common
            elements {
                {$ctype} {
                iconIdentifier = {$iconIdentifier}
                title = LLL:EXT:ai_element_sitepackage/Resources/Private/Language/locallang_db.xlf:tt_content.CType.{$ctype}
                description = LLL:EXT:ai_element_sitepackage/Resources/Private/Language/locallang_db.xlf:tt_content.CType.{$ctype}.description
                tt_content_defValues {
                    CType = {$ctype}
                }
                }
            }
            show := addToList({$ctype})
            }
            TS;
    }

    /**
     * @param array<int, array<string, mixed>> $fieldDefinitions
     */
    private function buildTypoScriptContent(string $identifier, string $ctype, string $templateName, array $fieldDefinitions): string
    {
        $processors = [];
        $processorIndex = 20;
        $requiresImages = false;

        foreach ($fieldDefinitions as $field) {
            $storage = (string)($field['storage'] ?? '');
            $name = (string)($field['name'] ?? '');
            $type = (string)($field['type'] ?? '');
            $dbColumn = (string)($field['dbColumn'] ?? '');
            if ($storage === 'core' && $name === 'assets') {
                $requiresImages = true;
            }
            if ($storage === 'custom' && $type === 'media' && $dbColumn !== '') {
                $processors[] = "  dataProcessing.{$processorIndex} = TYPO3\\CMS\\Frontend\\DataProcessing\\FilesProcessor\n"
                    . "  dataProcessing.{$processorIndex} {\n"
                    . "    references.fieldName = {$dbColumn}\n"
                    . "    as = {$dbColumn}Files\n"
                    . "  }";
                $processorIndex += 10;
            }
            if ($storage === 'custom' && $type === 'inline' && $dbColumn !== '') {
                $childTable = $this->buildInlineChildTableName($identifier, $field);
                $inlineVar = $this->buildInlineTemplateVariable($field);
                $inlineProcessor = "  dataProcessing.{$processorIndex} = TYPO3\\CMS\\Frontend\\DataProcessing\\DatabaseQueryProcessor\n"
                    . "  dataProcessing.{$processorIndex} {\n"
                    . "    table = {$childTable}\n"
                    . "    pidInList.field = pid\n"
                    . "    where.dataWrap = tt_content_parent={field:uid}\n"
                    . "    orderBy = sorting ASC\n"
                    . "    as = {$inlineVar}\n";
                $nestedIndex = 10;
                foreach ((array)($field['itemFields'] ?? []) as $itemField) {
                    if (!is_array($itemField) || (string)($itemField['type'] ?? '') !== 'media') {
                        continue;
                    }
                    $childDbColumn = (string)($itemField['dbColumn'] ?? '');
                    if ($childDbColumn === '') {
                        continue;
                    }
                    $inlineProcessor .= "    dataProcessing.{$nestedIndex} = TYPO3\\CMS\\Frontend\\DataProcessing\\FilesProcessor\n"
                        . "    dataProcessing.{$nestedIndex} {\n"
                        . "      references.table = {$childTable}\n"
                        . "      references.fieldName = {$childDbColumn}\n"
                        . "      as = {$childDbColumn}Files\n"
                        . "    }\n";
                    $nestedIndex += 10;
                }
                $inlineProcessor .= "  }";
                $processors[] = $inlineProcessor;
                $processorIndex += 10;
            }
        }

        if ($requiresImages) {
            array_unshift($processors, <<<TS
                dataProcessing.10 = TYPO3\CMS\Frontend\DataProcessing\FilesProcessor
                dataProcessing.10 {
                    references.fieldName = assets
                    as = images
                }
                TS);
        }

        $dataProcessingBlock = implode("\n", $processors);

        $template = $this->readStubFile('TypoScriptElement.typoscript.stub');
        return str_replace(
            ['{{CTYPE}}', '{{TEMPLATE_NAME}}', '{{DATA_PROCESSING_BLOCK}}'],
            [$ctype, $templateName, $dataProcessingBlock],
            $template
        ) . "\n";
    }

    /**
     * @param array<string, mixed> $bindings
     * @param array<int, array<string, mixed>> $fieldDefinitions
     */
    private function buildTemplateContent(
        string $identifier,
        string $layout,
        bool $jsRequired,
        string $rawHtml,
        array $bindings,
        array $fieldDefinitions
    ): string {
        $layoutClass = $this->toCssClassSuffix($layout, 'custom');
        $html = trim($rawHtml);
        if ($html === '') {
            $html = '<div class="ce-design__empty">Configure this content element in backend to render content.</div>';
        }
        $html = $this->normalizeHandlebarsTemplateSyntax($html);
        $html = $this->normalizeInlineCollectionTemplateUsage($html, $fieldDefinitions);
        $html = $this->normalizeInlineItemTemplateUsage($html, $fieldDefinitions);
        $html = $this->replaceBindingPlaceholders($html, $bindings, $fieldDefinitions);
        $html = $this->normalizeSingleMediaTemplateUsage($html, $fieldDefinitions);
        $this->validateTemplateMediaReferences($html, $fieldDefinitions);
        $html = str_replace('{{identifier}}', $identifier, $html);

        $bodyLines = [];
        $bodyLines[] = '    <f:asset.css identifier="ai-element-' . $identifier . '-css" href="EXT:ai_element_sitepackage/Resources/Public/Css/ContentElements/' . $identifier . '.css" />';
        if ($jsRequired) {
            $bodyLines[] = '    <f:asset.script identifier="ai-element-' . $identifier . '-js" src="EXT:ai_element_sitepackage/Resources/Public/JavaScript/ContentElements/' . $identifier . '.js" />';
        }
        $bodyLines[] = '    <section class="ce-design ce-design--' . $layoutClass . '">';
        $bodyLines[] = '      ' . str_replace("\n", "\n      ", trim($html));
        $bodyLines[] = '    </section>';

        $template = $this->readStubFile('FluidTemplate.html.stub');
        return str_replace(
            ['{{IDENTIFIER}}', '{{BODY}}'],
            [$identifier, implode("\n", $bodyLines)],
            $template
        ) . "\n";
    }

    private function normalizeHandlebarsTemplateSyntax(string $html): string
    {
        // Convert common Mustache/Handlebars block syntax to Fluid so AI drift does not break templates.
        $html = preg_replace('/\{\{#if\s+([^}]+)\}\}/', '<f:if condition="{$1}">', $html) ?: $html;
        $html = str_replace('{{/if}}', '</f:if>', $html);
        $html = preg_replace('/\{\{#each\s+([^}]+)\}\}/', '<f:for each="{$1}" as="item">', $html) ?: $html;
        $html = str_replace('{{/each}}', '</f:for>', $html);

        return preg_replace_callback('/\{\{([^#\/][^}]*)\}\}/', static function (array $matches): string {
            $expression = trim((string)($matches[1] ?? ''));
            if ($expression === '' || $expression === 'identifier') {
                return (string)($matches[0] ?? '');
            }

            return '{' . $expression . '}';
        }, $html) ?: $html;
    }

    /**
     * @param array<int, array<string, mixed>> $fieldDefinitions
     */
    private function normalizeInlineCollectionTemplateUsage(string $html, array $fieldDefinitions): string
    {
        foreach ($this->buildInlineTemplateVariableMap($fieldDefinitions) as $fieldRef => $inlineVar) {
            $quotedFieldRef = preg_quote($fieldRef, '/');
            $html = preg_replace(
                '/(?<![a-zA-Z0-9_.])data\\.' . $quotedFieldRef . '(?![a-zA-Z0-9_])/',
                $inlineVar,
                $html
            ) ?: $html;
        }

        return $html;
    }

    /**
     * @param array<int, array<string, mixed>> $fieldDefinitions
     */
    private function normalizeInlineItemTemplateUsage(string $html, array $fieldDefinitions): string
    {
        $itemAliasToDbColumn = [];
        $mediaAliasToDbColumn = [];
        $mediaDbColumns = [];

        foreach ($fieldDefinitions as $field) {
            if (!is_array($field) || (string)($field['type'] ?? '') !== 'inline') {
                continue;
            }
            foreach ((array)($field['itemFields'] ?? []) as $itemField) {
                if (!is_array($itemField)) {
                    continue;
                }
                $name = (string)($itemField['name'] ?? '');
                $dbColumn = (string)($itemField['dbColumn'] ?? '');
                $type = (string)($itemField['type'] ?? '');
                if ($name === '' || $dbColumn === '') {
                    continue;
                }
                $itemAliasToDbColumn[$name] = $dbColumn;
                $itemAliasToDbColumn[$dbColumn] = $dbColumn;
                if ($type === 'media') {
                    $mediaAliasToDbColumn[$name] = $dbColumn;
                    $mediaAliasToDbColumn[$dbColumn] = $dbColumn;
                    $mediaDbColumns[$dbColumn] = true;
                }
            }
        }

        $loopAliases = ['item'];
        preg_match_all('/<f:for\\s+[^>]*\\bas="([a-zA-Z_][a-zA-Z0-9_]*)"/', $html, $loopAliasMatches);
        foreach ((array)($loopAliasMatches[1] ?? []) as $loopAlias) {
            if (!is_string($loopAlias) || $loopAlias === '') {
                continue;
            }
            $loopAliases[] = $loopAlias;
        }
        $loopAliases = array_values(array_unique($loopAliases));
        $loopAliasPattern = '(?:' . implode('|', array_map(static fn(string $alias): string => preg_quote($alias, '/'), $loopAliases)) . ')';

        // Normalize whitespace-heavy item media placeholders so conversion stays robust
        // even when AI returns tokens like: { item.image_field.0.url }.
        $html = preg_replace_callback('/\\{\\s*(' . $loopAliasPattern . ')(?:\\s*\\.\\s*data)?\\s*\\.\\s*([a-zA-Z0-9_]+)\\s*\\.\\s*0\\s*(?:\\.\\s*(url|alternative|title))?\\s*\\}/', function (array $matches): string {
            $loopAlias = trim((string)($matches[1] ?? ''));
            $alias = trim((string)($matches[2] ?? ''));
            $property = isset($matches[3]) ? trim((string)$matches[3]) : '';
            if ($loopAlias === '') {
                return (string)($matches[0] ?? '');
            }
            if ($alias === '') {
                return (string)($matches[0] ?? '');
            }
            if ($property !== '') {
                return '{' . $loopAlias . '.' . $alias . '.0.' . $property . '}';
            }
            return '{' . $loopAlias . '.' . $alias . '.0}';
        }, $html) ?: $html;

        foreach ($itemAliasToDbColumn as $alias => $dbColumn) {
            foreach ($loopAliases as $loopAlias) {
                $quotedLoopAlias = preg_quote($loopAlias, '/');
                if ($alias !== $dbColumn) {
                    $html = preg_replace('/\\{' . $quotedLoopAlias . '\\.' . preg_quote($alias, '/') . '([.}])/', '{' . $loopAlias . '.' . $dbColumn . '$1', $html) ?: $html;
                    $html = preg_replace('/\\{' . $quotedLoopAlias . '\\.data\\.' . preg_quote($alias, '/') . '([.}])/', '{' . $loopAlias . '.data.' . $dbColumn . '$1', $html) ?: $html;
                }
                if (!isset($mediaDbColumns[$dbColumn])) {
                    $html = preg_replace('/\\{' . $quotedLoopAlias . '\\.' . preg_quote($dbColumn, '/') . '([.}])/', '{' . $loopAlias . '.data.' . $dbColumn . '$1', $html) ?: $html;
                }
                $html = preg_replace('/\\{' . $quotedLoopAlias . '\\.data\\.' . preg_quote($dbColumn, '/') . 'Files([.}])/', '{' . $loopAlias . '.' . $dbColumn . 'Files$1', $html) ?: $html;
            }
        }

        $html = preg_replace_callback('/\\{(' . $loopAliasPattern . ')(?:\\.data)?\\.([a-zA-Z0-9_]+)\\.0\\}/', function (array $matches) use ($mediaAliasToDbColumn): string {
            $loopAlias = (string)($matches[1] ?? '');
            $alias = (string)($matches[2] ?? '');
            $dbColumn = $mediaAliasToDbColumn[$alias] ?? null;
            if ($dbColumn === null) {
                return (string)$matches[0];
            }

            return '{' . $loopAlias . '.' . $dbColumn . 'Files.0}';
        }, $html) ?: $html;

        $html = preg_replace_callback('/\\{(' . $loopAliasPattern . ')(?:\\.data)?\\.([a-zA-Z0-9_]+)\\.0\\.(url|alternative|title)\\}/', function (array $matches) use ($mediaAliasToDbColumn): string {
            $loopAlias = (string)($matches[1] ?? '');
            $alias = (string)($matches[2] ?? '');
            $property = (string)($matches[3] ?? '');
            $dbColumn = $mediaAliasToDbColumn[$alias] ?? null;
            if ($dbColumn === null) {
                return (string)$matches[0];
            }

            $fileRef = $loopAlias . '.' . $dbColumn . 'Files.0';
            return match ($property) {
                'url' => '{f:if(condition: ' . $fileRef . ', then: ' . $fileRef . '.publicUrl)}',
                'alternative' => '{f:if(condition: ' . $fileRef . ', then: ' . $fileRef . '.alternative)}',
                'title' => '{f:if(condition: ' . $fileRef . ', then: ' . $fileRef . '.title)}',
                default => (string)$matches[0],
            };
        }, $html) ?: $html;

        return preg_replace_callback('/\\{(' . $loopAliasPattern . ')(?:\\.data)?\\.([a-zA-Z0-9_]+)\\.0\\.(url|alternative|title)\\}/', function (array $matches) use ($mediaAliasToDbColumn): string {
            $loopAlias = (string)($matches[1] ?? '');
            $alias = (string)($matches[2] ?? '');
            $property = (string)($matches[3] ?? '');
            $dbColumn = $mediaAliasToDbColumn[$alias] ?? null;
            if ($dbColumn === null) {
                $this->logger->warning('Unresolved inline media placeholder kept in generated template HTML.', [
                    'placeholder' => $matches[0] ?? '',
                ]);
                return (string)$matches[0];
            }

            $this->logger->warning('Inline media placeholder normalized during fallback pass.', [
                'placeholder' => $matches[0] ?? '',
            ]);

            $fileRef = $loopAlias . '.' . $dbColumn . 'Files.0';
            return match ($property) {
                'url' => '{f:if(condition: ' . $fileRef . ', then: ' . $fileRef . '.publicUrl)}',
                'alternative' => '{f:if(condition: ' . $fileRef . ', then: ' . $fileRef . '.alternative)}',
                'title' => '{f:if(condition: ' . $fileRef . ', then: ' . $fileRef . '.title)}',
                default => (string)$matches[0],
            };
        }, $html) ?: $html;
    }

    /**
     * @param array<int, array<string, mixed>> $fieldDefinitions
     */
    private function normalizeSingleMediaTemplateUsage(string $html, array $fieldDefinitions): string
    {
        $hasCoreAssets = $this->hasCoreAssetsField($fieldDefinitions);
        if ($hasCoreAssets) {
            $html = preg_replace('/(?<![a-zA-Z0-9_])data\\.assets\\.0\\.(url|alternative|title)(?![a-zA-Z0-9_])/', 'images.0.$1', $html) ?: $html;
            $html = preg_replace('/(?<![a-zA-Z0-9_])data\\.assets\\.0(?![a-zA-Z0-9_])/', 'images.0', $html) ?: $html;
            $html = preg_replace('/(?<![a-zA-Z0-9_])data\\.assets(?![a-zA-Z0-9_])/', 'images', $html) ?: $html;
        }

        foreach ($this->collectCustomMediaDbColumns($fieldDefinitions) as $dbColumn) {
            $quoted = preg_quote($dbColumn, '/');
            $html = preg_replace_callback(
                '/(?<![a-zA-Z0-9_])data\\.' . $quoted . '\\.0\\.(url|alternative|title)(?![a-zA-Z0-9_])/',
                static function (array $matches) use ($dbColumn): string {
                    $property = (string)($matches[1] ?? '');
                    if ($property === 'url') {
                        $property = 'publicUrl';
                    }
                    return $dbColumn . 'Files.0.' . $property;
                },
                $html
            ) ?: $html;
            $html = preg_replace('/(?<![a-zA-Z0-9_])data\\.' . $quoted . '\\.0(?![a-zA-Z0-9_])/', $dbColumn . 'Files.0', $html) ?: $html;
            $html = preg_replace('/(?<![a-zA-Z0-9_])data\\.' . $quoted . '(?![a-zA-Z0-9_])/', $dbColumn . 'Files.0', $html) ?: $html;
        }

        return $html;
    }

    /**
     * @param array<int, array<string, mixed>> $fieldDefinitions
     */
    private function validateTemplateMediaReferences(string $html, array $fieldDefinitions): void
    {
        $errors = [];
        $hasCoreAssets = $this->hasCoreAssetsField($fieldDefinitions);
        $customMediaDbColumns = $this->collectCustomMediaDbColumns($fieldDefinitions);
        $inlineMediaDbColumns = $this->collectInlineMediaDbColumns($fieldDefinitions);
        $inlineTemplateVariableMap = $this->buildInlineTemplateVariableMap($fieldDefinitions);

        if (preg_match('/(?<![a-zA-Z0-9_])data\\.[a-zA-Z0-9_]+Files(?![a-zA-Z0-9_])/', $html) === 1) {
            $errors[] = 'Media FilesProcessor variables must be referenced as top-level vars (for example {tx_aielement_my_imageFiles.0}), not via data.*.';
        }

        if ($hasCoreAssets) {
            if (preg_match('/(?<![a-zA-Z0-9_])data\\.assets(?![a-zA-Z0-9_])/', $html) === 1) {
                $errors[] = 'Core assets must use {images...} variables in templates, not data.assets.';
            }
        } elseif (preg_match('/(?<![a-zA-Z0-9_])(data\\.)?assets(?:\\.0)?(?:\\.(?:url|alternative|title))?(?![a-zA-Z0-9_])/', $html) === 1
            || preg_match('/(?<![a-zA-Z0-9_])images(?:\\.0)?(?:\\.(?:publicUrl|url|alternative|title))?(?![a-zA-Z0-9_])/', $html) === 1) {
            $errors[] = 'Template references assets/images but this element has no core assets field.';
        }

        foreach ($customMediaDbColumns as $dbColumn) {
            $quoted = preg_quote($dbColumn, '/');
            if (preg_match('/(?<![a-zA-Z0-9_])data\\.' . $quoted . '(?![a-zA-Z0-9_])/', $html) === 1
                || preg_match('/(?<![a-zA-Z0-9_])data\\.' . $quoted . '\\.0(?![a-zA-Z0-9_])/', $html) === 1) {
                $errors[] = 'Custom media field "' . $dbColumn . '" must be rendered via "' . $dbColumn . 'Files", not data.' . $dbColumn . '.';
            }
        }

        foreach ($inlineTemplateVariableMap as $fieldRef => $inlineVar) {
            $quotedFieldRef = preg_quote($fieldRef, '/');
            if (preg_match('/(?<![a-zA-Z0-9_.])data\\.' . $quotedFieldRef . '(?![a-zA-Z0-9_])/', $html) === 1) {
                $errors[] = 'Inline parent field "' . $fieldRef . '" must be rendered via TypoScript DatabaseQueryProcessor "as" variable "' . $inlineVar . '", not data.' . $fieldRef . '.';
            }
        }

        $allowedFilesVars = [];
        foreach (array_merge($customMediaDbColumns, $inlineMediaDbColumns) as $dbColumn) {
            $allowedFilesVars[$dbColumn . 'Files'] = true;
        }

        preg_match_all('/(?<![a-zA-Z0-9_.])([a-zA-Z0-9_]+Files)(?![a-zA-Z0-9_])/', $html, $filesVarMatches);
        foreach ((array)($filesVarMatches[1] ?? []) as $filesVar) {
            if (!is_string($filesVar) || $filesVar === '') {
                continue;
            }
            if (!isset($allowedFilesVars[$filesVar])) {
                $errors[] = 'Unknown media files variable "' . $filesVar . '" in template. It must match TypoScript FilesProcessor "as" names.';
            }
        }

        $allowedDataFields = ['uid', 'header', 'subheader', 'bodytext', 'header_link', 'assets'];
        foreach ($fieldDefinitions as $field) {
            if (!is_array($field)) {
                continue;
            }
            $name = (string)($field['name'] ?? '');
            if ($name !== '') {
                $allowedDataFields[] = $name;
            }
            $dbColumn = (string)($field['dbColumn'] ?? '');
            if ($dbColumn !== '') {
                $allowedDataFields[] = $dbColumn;
            }
            foreach ((array)($field['itemFields'] ?? []) as $itemField) {
                if (!is_array($itemField)) {
                    continue;
                }
                $childDbColumn = (string)($itemField['dbColumn'] ?? '');
                if ($childDbColumn !== '') {
                    $allowedDataFields[] = $childDbColumn;
                }
            }
        }
        $allowedDataFields = array_values(array_unique($allowedDataFields));

        preg_match_all('/(?<![a-zA-Z0-9_])data\\.([a-zA-Z0-9_]+)(?![a-zA-Z0-9_])/', $html, $dataFieldMatches);
        foreach ((array)($dataFieldMatches[1] ?? []) as $dataField) {
            if (!is_string($dataField) || $dataField === '') {
                continue;
            }
            if (str_ends_with($dataField, 'Files')) {
                continue;
            }
            if (!in_array($dataField, $allowedDataFields, true)) {
                $errors[] = 'Unknown data field reference "data.' . $dataField . '" in template.';
            }
        }

        if ($errors !== []) {
            $errors = array_values(array_unique($errors));
            throw new \RuntimeException('Template media reference validation failed: ' . implode(' | ', $errors));
        }
    }

    /**
     * @param array<int, array<string, mixed>> $fieldDefinitions
     */
    private function hasCoreAssetsField(array $fieldDefinitions): bool
    {
        foreach ($fieldDefinitions as $field) {
            if (!is_array($field)) {
                continue;
            }
            if ((string)($field['storage'] ?? '') === 'core' && (string)($field['name'] ?? '') === 'assets') {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<int, array<string, mixed>> $fieldDefinitions
     * @return array<int, string>
     */
    private function collectCustomMediaDbColumns(array $fieldDefinitions): array
    {
        $columns = [];
        foreach ($fieldDefinitions as $field) {
            if (!is_array($field)) {
                continue;
            }
            if ((string)($field['storage'] ?? '') !== 'custom' || (string)($field['type'] ?? '') !== 'media') {
                continue;
            }
            $dbColumn = (string)($field['dbColumn'] ?? '');
            if ($dbColumn !== '') {
                $columns[] = $dbColumn;
            }
        }

        return array_values(array_unique($columns));
    }

    /**
     * @param array<int, array<string, mixed>> $fieldDefinitions
     * @return array<int, string>
     */
    private function collectInlineMediaDbColumns(array $fieldDefinitions): array
    {
        $columns = [];
        foreach ($fieldDefinitions as $field) {
            if (!is_array($field) || (string)($field['type'] ?? '') !== 'inline') {
                continue;
            }
            foreach ((array)($field['itemFields'] ?? []) as $itemField) {
                if (!is_array($itemField) || (string)($itemField['type'] ?? '') !== 'media') {
                    continue;
                }
                $dbColumn = (string)($itemField['dbColumn'] ?? '');
                if ($dbColumn !== '') {
                    $columns[] = $dbColumn;
                }
            }
        }

        return array_values(array_unique($columns));
    }

    private function buildCssContent(string $identifier, string $layout, string $rawCss): string
    {
        $layoutClass = $this->toCssClassSuffix($layout, 'custom');
        $css = trim($rawCss);
        if ($css === '') {
            $css = '.ce-' . $identifier . ' .ce-design { padding: 1rem; border: 1px solid #ddd; }';
        }
        $css = str_replace('{{identifier}}', $identifier, $css);

        return ".ce-{$identifier} .ce-design.ce-design--{$layoutClass} {}\n" . $css . "\n";
    }

    private function buildJsContent(string $identifier, string $rawJs): string
    {
        $js = trim($rawJs);
        if ($js === '') {
            return '';
        }
        $js = str_replace('{{identifier}}', $identifier, $js);
        return $js . "\n";
    }

    /**
     * @param array<int, string> $interactions
     */
    private function buildInteractionAttributes(array $interactions): string
    {
        $filtered = array_values(array_filter(array_unique(array_map('strval', $interactions))));
        if ($filtered === []) {
            $filtered = ['none'];
        }

        return ' data-ce-interactions="' . htmlspecialchars(implode(',', $filtered), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '"';
    }

    /**
     * @return array{0:string,1:string,2:string,3:string,4:string}
     */
    private function resolvePalette(string $palette): array
    {
        return match ($palette) {
            'warm' => ['#B45309', '#92400E', '#FFF7ED', '#3F2A18', '#7C5E46'],
            'vibrant' => ['#0E7490', '#155E75', '#ECFEFF', '#0F172A', '#334155'],
            'minimal' => ['#111827', '#374151', '#F8FAFC', '#111827', '#6B7280'],
            default => ['#1D4ED8', '#1E40AF', '#EFF6FF', '#0F172A', '#334155'],
        };
    }

    private function toCssClassSuffix(string $value, string $fallback): string
    {
        $normalized = strtolower(trim($value));
        $normalized = (string)preg_replace('/[^a-z0-9-]+/', '-', $normalized);
        $normalized = trim($normalized, '-');
        return $normalized !== '' ? $normalized : $fallback;
    }

    private function buildIconSvg(string $title): string
    {
        $text = strtoupper(substr(preg_replace('/[^A-Za-z0-9]/', '', $title) ?: 'AI', 0, 2));
        return <<<SVG
        <svg xmlns="http://www.w3.org/2000/svg" width="64" height="64" viewBox="0 0 64 64" fill="none">
        <rect width="64" height="64" rx="12" fill="#1D4ED8"/>
        <path d="M32 14L45 23V41L32 50L19 41V23L32 14Z" fill="#BFDBFE"/>
        <text x="32" y="37" text-anchor="middle" fill="#1E3A8A" font-family="Arial, sans-serif" font-size="12" font-weight="700">{$text}</text>
        </svg>
        SVG;
    }

    /**
     * @param array<int, string> $writtenFiles
     */
    private function writeRelativeFile(
        string $basePath,
        string $relativePath,
        string $content,
        array &$writtenFiles
    ): void {
        $absolutePath = $basePath . '/' . ltrim($relativePath, '/');
        $this->ensureDirectory((string)dirname($absolutePath));
        $this->writeFile($absolutePath, $content);
        $writtenFiles[] = $relativePath;
    }

    /**
     * @param array<int, string> $writtenFiles
     */
    private function appendUniqueLine(string $absolutePath, string $line, array &$writtenFiles, string $relativePath): void
    {
        $this->ensureDirectory((string)dirname($absolutePath));
        $content = is_file($absolutePath) ? (string)file_get_contents($absolutePath) : '';
        if (str_contains($content, $line)) {
            return;
        }

        $separator = $content === '' || str_ends_with($content, "\n") ? '' : "\n";
        $this->writeFile($absolutePath, $content . $separator . $line . "\n");
        $writtenFiles[] = $relativePath;
    }

    /**
     * @param array<int, string> $writtenFiles
     */
    private function upsertBlock(
        string $absolutePath,
        string $blockKey,
        string $blockContent,
        array &$writtenFiles,
        string $relativePath
    ): void {
        $this->ensureDirectory((string)dirname($absolutePath));
        $content = is_file($absolutePath) ? (string)file_get_contents($absolutePath) : '';

        $startMarker = '# ' . $blockKey . ':start';
        $endMarker = '# ' . $blockKey . ':end';
        $newBlock = $startMarker . "\n" . $blockContent . "\n" . $endMarker;

        $pattern = '/' . preg_quote($startMarker, '/') . '.*?' . preg_quote($endMarker, '/') . '\n?/s';
        if (preg_match($pattern, $content) === 1) {
            $updated = (string)preg_replace($pattern, $newBlock . "\n", $content);
        } else {
            $separator = $content === '' || str_ends_with($content, "\n") ? '' : "\n";
            $updated = $content . $separator . $newBlock . "\n";
        }

        if ($updated !== $content) {
            $this->writeFile($absolutePath, $updated);
            $writtenFiles[] = $relativePath;
        }
    }

    /**
     * Move previously generated AI entries from "common" tab to dedicated "aiElements" tab.
     *
     * @param array<int, string> $writtenFiles
     */
    private function migrateLegacyWizardItemBlocks(string $absolutePath, array &$writtenFiles, string $relativePath): void
    {
        if (!is_file($absolutePath)) {
            return;
        }

        $content = (string)file_get_contents($absolutePath);
        if ($content === '' || !str_contains($content, 'mod.wizards.newContentElement.wizardItems.common {')) {
            return;
        }

        $pattern = '/(# ai-element:[^\n]+:start\n)(.*?)(\n# ai-element:[^\n]+:end)/s';
        $updated = (string)preg_replace_callback(
            $pattern,
            static function (array $matches): string {
                $blockBody = str_replace(
                    'mod.wizards.newContentElement.wizardItems.common {',
                    'mod.wizards.newContentElement.wizardItems.aiElements {' . "\n  header = AI Elements\n  after = common",
                    (string)$matches[2]
                );

                return (string)$matches[1] . $blockBody . (string)$matches[3];
            },
            $content
        );

        if ($updated !== $content) {
            $this->writeFile($absolutePath, $updated);
            $writtenFiles[] = $relativePath;
        }
    }

    /**
     * @param array<int, string> $writtenFiles
     */
    private function upsertLabels(
        string $absolutePath,
        string $ctype,
        string $title,
        string $description,
        array &$writtenFiles,
        string $relativePath
    ): void {
        $this->ensureDirectory((string)dirname($absolutePath));
        $content = is_file($absolutePath) ? (string)file_get_contents($absolutePath) : $this->getInitialDbLabels();

        $labelId = 'tt_content.CType.' . $ctype;
        $descriptionId = $labelId . '.description';
        $titleXml = $this->buildTransUnit($labelId, $title);
        $descriptionXml = $this->buildTransUnit($descriptionId, $description);

        $updated = $this->upsertTransUnit($content, $labelId, $titleXml);
        $updated = $this->upsertTransUnit($updated, $descriptionId, $descriptionXml);

        if ($updated !== $content) {
            $this->writeFile($absolutePath, $updated);
            $writtenFiles[] = $relativePath;
        }
    }

    private function buildTransUnit(string $id, string $value): string
    {
        $safeValue = htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        return '    <trans-unit id="' . htmlspecialchars($id, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '">' . "\n"
            . '      <source>' . $safeValue . '</source>' . "\n"
            . '    </trans-unit>';
    }

    private function upsertTransUnit(string $xml, string $id, string $newUnit): string
    {
        $pattern = '/\s*<trans-unit id="' . preg_quote($id, '/') . '">.*?<\/trans-unit>\s*/s';
        if (preg_match($pattern, $xml) === 1) {
            return (string)preg_replace($pattern, "\n" . $newUnit . "\n", $xml);
        }

        if (str_contains($xml, '</body>')) {
            return str_replace('</body>', $newUnit . "\n  </body>", $xml);
        }

        return $xml . "\n" . $newUnit . "\n";
    }

    /**
     * @param array<int, string> $writtenFiles
     */
    private function upsertIconRegistration(
        string $absolutePath,
        string $iconIdentifier,
        string $iconRelativePath,
        array &$writtenFiles,
        string $relativePath
    ): void {
        $content = is_file($absolutePath) ? (string)file_get_contents($absolutePath) : "<?php\n\nreturn [];\n";
        if (!str_contains($content, 'return [')) {
            $content = "<?php\n\nreturn [];\n";
        }

        $entryKey = "'" . $iconIdentifier . "'";
        $entry = "    " . $entryKey . " => [\n"
            . "        'provider' => \\TYPO3\\CMS\\Core\\Imaging\\IconProvider\\SvgIconProvider::class,\n"
            . "        'source' => 'EXT:ai_element_sitepackage/" . $iconRelativePath . "',\n"
            . "    ],";

        if (str_contains($content, $entryKey . ' => [')) {
            $pattern = '/' . preg_quote($entryKey, '/') . '\s*=>\s*\[.*?\],\n/s';
            $updated = (string)preg_replace($pattern, $entry . "\n", $content);
        } else {
            $updated = str_replace("return [", "return [\n" . $entry, $content);
        }

        if ($updated !== $content) {
            $this->writeFile($absolutePath, $updated);
            $writtenFiles[] = $relativePath;
        }
    }

    private function ensureFileExists(string $path, string $defaultContent): void
    {
        if (is_file($path)) {
            return;
        }
        $this->writeFile($path, $defaultContent);
    }

    private function ensureDirectory(string $path): void
    {
        if (!is_dir($path) && !mkdir($path, 0775, true) && !is_dir($path)) {
            throw new \RuntimeException('Unable to create directory: ' . $path);
        }
    }

    private function writeFile(string $path, string $content): void
    {
        if (file_put_contents($path, $content) === false) {
            throw new \RuntimeException('Unable to write file: ' . $path);
        }
    }

    private function readStubFile(string $fileName): string
    {
        $path = GeneralUtility::getFileAbsFileName('EXT:ai_element/Resources/Private/Stubs/Sitepackage/' . $fileName);
        if ($path === '' || !is_file($path)) {
            throw new \RuntimeException('Missing stub file: ' . $fileName);
        }

        $content = (string)file_get_contents($path);
        if ($content === '') {
            throw new \RuntimeException('Stub file is empty: ' . $fileName);
        }

        return $content;
    }

    private function getDefaultExtEmconfContent(): string
    {
        return <<<'PHP'
        <?php

        $EM_CONF[$_EXTKEY] = [
            'title' => 'AI Element Sitepackage',
            'description' => 'Generated sitepackage for AI content elements',
            'category' => 'templates',
            'state' => 'stable',
            'author' => 'Malhar',
            'author_email' => '',
            'version' => '1.0.0',
            'constraints' => [
                'depends' => [
                    'typo3' => '12.4.0-13.9.99',
                ],
                'conflicts' => [],
                'suggests' => [],
            ],
        ];
        PHP;
    }

    private function getDefaultComposerContent(): string
    {
        return <<<'JSON'
        {
        "name": "malhar/ai-element-sitepackage",
        "type": "typo3-cms-extension",
        "description": "Generated sitepackage for AI content elements",
        "license": "GPL-2.0-or-later",
        "require": {
            "typo3/cms-core": "^12.4 || ^13.4"
        },
        "extra": {
            "typo3/cms": {
            "extension-key": "ai_element_sitepackage"
            }
        }
        }
        JSON;
    }

    private function getInitialDbLabels(): string
    {
        return <<<'XML'
        <?xml version="1.0" encoding="UTF-8"?>
        <xliff version="1.0">
        <file source-language="en" datatype="plaintext" original="messages" date="2026-02-12T00:00:00Z" product-name="ai_element_sitepackage">
            <header/>
            <body>
            </body>
        </file>
        </xliff>
        XML;
    }
}
