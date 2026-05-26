<?php

declare(strict_types=1);

namespace Malhar\AiElement\Controller;

use Malhar\AiElement\Service\AiElementSpecClient;
use Malhar\AiElement\Service\AiElementSpecValidator;
use Malhar\AiElement\Service\SitepackageExtensionActivator;
use Malhar\AiElement\Service\SitepackageElementGenerator;
use Malhar\AiElement\Utility\BackendTranslator;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\UploadedFileInterface;
use Psr\Log\LoggerInterface;
use TYPO3\CMS\Backend\Attribute\AsController;
use TYPO3\CMS\Core\Http\JsonResponse;
use TYPO3\CMS\Core\Package\PackageManager;
use TYPO3\CMS\Core\Utility\ExtensionManagementUtility;
use TYPO3\CMS\Core\Utility\GeneralUtility;

#[AsController]
final class AiElementGeneratorController
{
    private const MAX_DESIGN_IMAGE_BYTES = 5 * 1024 * 1024;
    private const ALLOWED_DESIGN_IMAGE_TYPES = ['image/png', 'image/jpeg', 'image/webp'];

    public function __construct(
        private readonly AiElementSpecClient $aiElementSpecClient,
        private readonly AiElementSpecValidator $aiElementSpecValidator,
        private readonly SitepackageElementGenerator $sitepackageElementGenerator,
        private readonly SitepackageExtensionActivator $sitepackageExtensionActivator,
        private readonly PackageManager $packageManager,
        private readonly LoggerInterface $logger
    ) {}

    public function generateAction(ServerRequestInterface $request): ResponseInterface
    {
        $payload = (array)($request->getParsedBody() ?? []);
        $elementName = trim((string)($payload['elementName'] ?? ''));
        $elementDescription = trim((string)($payload['elementDescription'] ?? ''));
        $aiPrompt = trim((string)($payload['aiPrompt'] ?? ''));
        try {
            $designImageInput = $this->extractDesignImageInput($request);
        } catch (\RuntimeException $exception) {
            return new JsonResponse([
                'success' => false,
                'message' => $exception->getMessage(),
            ], 400);
        }

        if ($elementName === '' || $aiPrompt === '') {
            return new JsonResponse([
                'success' => false,
                'message' => BackendTranslator::translate('validation.requiredFields'),
            ], 400);
        }

        $identifier = $this->normalizeToIdentifier($elementName);
        if ($identifier === '') {
            return new JsonResponse([
                'success' => false,
                'message' => BackendTranslator::translate('message.elementNameInvalid'),
            ], 400);
        }
        $requestedIdentifier = $identifier;
        $identifier = $this->resolveUniqueIdentifier($requestedIdentifier);

        $ctype = 'aielements_' . $identifier;
        $templateName = $this->toStudlyCase($identifier);

        try {
            $spec = $this->aiElementSpecClient->generateSpec(
                $elementName,
                $elementDescription,
                $aiPrompt,
                $ctype,
                $designImageInput
            );
        } catch (\Throwable $exception) {
            $this->logger->error('AI specification request failed.', [
                'exception' => $exception,
                'elementName' => $elementName,
            ]);

            return new JsonResponse([
                'success' => false,
                'message' => $exception->getMessage(),
            ], 500);
        }

        try {
            $validationErrors = $this->aiElementSpecValidator->validate($spec, $designImageInput !== null);
        } catch (\Throwable $exception) {
            $this->logger->error('AI specification validation setup failed.', [
                'exception' => $exception,
            ]);

            return new JsonResponse([
                'success' => false,
                'message' => BackendTranslator::translate('message.validationUnavailable'),
            ], 500);
        }

        if ($validationErrors !== []) {
            $this->logger->warning('AI specification rejected by schema validation.', [
                'errors' => $validationErrors,
                'spec' => $spec,
            ]);

            return new JsonResponse([
                'success' => false,
                'message' => BackendTranslator::translate('message.invalidJsonSpecification', [
                    'details' => implode(' ', $validationErrors),
                ]),
            ], 422);
        }

        try {
            $generationResult = $this->sitepackageElementGenerator->generate(
                $spec,
                $elementName,
                $elementDescription,
                $identifier,
                $ctype,
                $templateName
            );
        } catch (\Throwable $exception) {
            $this->logger->error('Sitepackage generation failed.', [
                'exception' => $exception,
                'ctype' => $ctype,
            ]);

            return new JsonResponse([
                'success' => false,
                'message' => $exception->getMessage(),
            ], 500);
        }

        $writtenFiles = $generationResult['files'] ?? [];
        $targetExtensionPath = (string)($generationResult['targetExtensionPath'] ?? '');
        if (!is_array($writtenFiles) || $writtenFiles === []) {
            return new JsonResponse([
                'success' => false,
                'message' => BackendTranslator::translate('message.noFilesGenerated'),
            ], 500);
        }

        // Temporary: auto-activation flow intentionally disabled.
        // $activation = $this->sitepackageExtensionActivator->ensureActive(
        //     SitepackageElementGenerator::TARGET_EXTENSION_KEY,
        //     $targetExtensionPath
        // );
        // if (($activation['active'] ?? false) !== true) {
        //     return new JsonResponse([
        //         'success' => false,
        //         'message' => (string)($activation['message'] ?? 'Generated extension could not be activated.'),
        //         'ctype' => $ctype,
        //         'templateName' => $templateName,
        //         'files' => $writtenFiles,
        //         'targetExtensionPath' => $targetExtensionPath,
        //     ]);
        // }

        if (!$this->isGeneratedSitepackageActive()) {
            return new JsonResponse([
                'success' => true,
                'message' => BackendTranslator::translate('message.elementCreatedActivationRequired'),
                'identifier' => $identifier,
                'requestedElementName' => $elementName,
                'ctype' => $ctype,
                'templateName' => $templateName,
                'files' => $writtenFiles,
                'targetExtensionPath' => $targetExtensionPath,
                'extensionActivated' => false,
                'activationRequired' => true,
                'designMode' => (string)($spec['design']['mode'] ?? 'auto_default'),
                'generatedFieldCount' => count((array)($spec['fields'] ?? [])),
                'assetsGenerated' => [
                    'css' => true,
                    'js' => ((bool)($spec['design']['jsRequired'] ?? false)),
                ],
            ]);
        }

        return new JsonResponse([
            'success' => true,
            'message' => BackendTranslator::translate('message.elementGeneratedSuccess'),
            'identifier' => $identifier,
            'requestedElementName' => $elementName,
            'ctype' => $ctype,
            'templateName' => $templateName,
            'files' => $writtenFiles,
            'targetExtensionPath' => $targetExtensionPath,
            'extensionActivated' => false,
            'activationRequired' => false,
            'designMode' => (string)($spec['design']['mode'] ?? 'auto_default'),
            'generatedFieldCount' => count((array)($spec['fields'] ?? [])),
            'assetsGenerated' => [
                'css' => true,
                'js' => ((bool)($spec['design']['jsRequired'] ?? false)),
            ],
        ]);
    }

    /**
     * @return array{mimeType:string,dataBase64:string}|null
     */
    private function extractDesignImageInput(ServerRequestInterface $request): ?array
    {
        $uploadedFiles = $request->getUploadedFiles();
        $uploaded = $uploadedFiles['designImage'] ?? null;
        if (!$uploaded instanceof UploadedFileInterface || $uploaded->getError() === UPLOAD_ERR_NO_FILE) {
            return null;
        }
        if ($uploaded->getError() !== UPLOAD_ERR_OK) {
            throw new \RuntimeException(BackendTranslator::translate('error.designImage.uploadFailed'));
        }

        $mimeType = strtolower(trim((string)$uploaded->getClientMediaType()));
        if (!in_array($mimeType, self::ALLOWED_DESIGN_IMAGE_TYPES, true)) {
            throw new \RuntimeException(BackendTranslator::translate('error.designImage.invalidType'));
        }

        $size = (int)$uploaded->getSize();
        if ($size <= 0 || $size > self::MAX_DESIGN_IMAGE_BYTES) {
            throw new \RuntimeException(BackendTranslator::translate('error.designImage.invalidSize'));
        }

        $stream = $uploaded->getStream();
        if ($stream->isSeekable()) {
            $stream->rewind();
        }
        $contents = (string)$stream->getContents();
        if ($contents === '') {
            throw new \RuntimeException(BackendTranslator::translate('error.designImage.empty'));
        }

        return [
            'mimeType' => $mimeType,
            'dataBase64' => base64_encode($contents),
        ];
    }

    private function isGeneratedSitepackageActive(): bool
    {
        $extensionKey = SitepackageElementGenerator::TARGET_EXTENSION_KEY;
        return $this->packageManager->isPackageActive($extensionKey) || ExtensionManagementUtility::isLoaded($extensionKey);
    }

    private function normalizeToIdentifier(string $input): string
    {
        $normalized = strtolower($input);
        $normalized = (string)preg_replace('/[^a-z0-9]+/i', '_', $normalized);
        return trim($normalized, '_');
    }

    private function toStudlyCase(string $identifier): string
    {
        $parts = array_filter(explode('_', $identifier));
        $parts = array_map(static fn(string $part): string => ucfirst($part), $parts);
        return implode('', $parts);
    }

    private function resolveUniqueIdentifier(string $baseIdentifier): string
    {
        $targetExtensionPath = $this->resolveTargetExtensionPath();
        if ($targetExtensionPath === '' || !is_dir($targetExtensionPath)) {
            return $baseIdentifier;
        }

        $counter = 0;
        do {
            $candidate = $counter === 0 ? $baseIdentifier : $baseIdentifier . '_' . $this->numberToWordSuffix($counter);
            if (!$this->identifierExists($targetExtensionPath, $candidate)) {
                return $candidate;
            }
            $counter++;
        } while ($counter < 1000);

        throw new \RuntimeException(BackendTranslator::translate('error.identifierNotUnique'));
    }

    private function resolveTargetExtensionPath(): string
    {
        try {
            $path = rtrim((string)ExtensionManagementUtility::extPath(SitepackageElementGenerator::TARGET_EXTENSION_KEY), '/');
            if ($path !== '' && is_dir($path)) {
                return $path;
            }
        } catch (\Throwable) {
        }

        $resolvedPath = rtrim((string)GeneralUtility::getFileAbsFileName('EXT:' . SitepackageElementGenerator::TARGET_EXTENSION_KEY . '/'), '/');
        if ($resolvedPath !== '' && is_dir($resolvedPath)) {
            return $resolvedPath;
        }

        try {
            $sourceExtensionPath = rtrim((string)ExtensionManagementUtility::extPath('ai_element'), '/');
            if ($sourceExtensionPath !== '' && is_dir($sourceExtensionPath)) {
                return rtrim((string)dirname($sourceExtensionPath), '/') . '/' . SitepackageElementGenerator::TARGET_EXTENSION_KEY;
            }
        } catch (\Throwable) {
        }

        return '';
    }

    private function identifierExists(string $targetExtensionPath, string $identifier): bool
    {
        $templateName = $this->toStudlyCase($identifier);
        $candidatePaths = [
            $targetExtensionPath . '/Configuration/TCA/Elements/' . $identifier . '.php',
            $targetExtensionPath . '/Configuration/TypoScript/ContentElements/' . $identifier . '.typoscript',
            $targetExtensionPath . '/Resources/Public/Css/ContentElements/' . $identifier . '.css',
            $targetExtensionPath . '/Resources/Public/JavaScript/ContentElements/' . $identifier . '.js',
            $targetExtensionPath . '/Resources/Private/Templates/ContentElements/' . $templateName . '.html',
            $targetExtensionPath . '/Resources/Public/Icons/ContentElements/' . $identifier . '.svg',
        ];

        foreach ($candidatePaths as $path) {
            if (is_file($path)) {
                return true;
            }
        }

        $ctype = 'aielements_' . $identifier;
        $tsConfigPath = $targetExtensionPath . '/Configuration/TsConfig/Page/NewContentElement.tsconfig';
        if (is_file($tsConfigPath) && str_contains((string)file_get_contents($tsConfigPath), $ctype)) {
            return true;
        }

        return false;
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
}
