<?php

declare(strict_types=1);

namespace Malhar\AiElement\Service;

use Malhar\AiElement\Utility\BackendTranslator;
use Psr\Log\LoggerInterface;
use TYPO3\CMS\Core\Core\Environment;
use TYPO3\CMS\Core\Package\Package;
use TYPO3\CMS\Core\Package\PackageManager;

final class SitepackageExtensionActivator
{
    public function __construct(
        private readonly PackageManager $packageManager,
        private readonly LoggerInterface $logger
    ) {}

    /**
     * @return array{active:bool,message:string}
     */
    public function ensureActive(string $extensionKey, string $absoluteExtensionPath): array
    {
        try {
            if ($this->packageManager->isPackageActive($extensionKey)) {
                return [
                    'active' => true,
                    'message' => BackendTranslator::translate('message.extensionAlreadyActive'),
                ];
            }

            if (!$this->packageManager->isPackageAvailable($extensionKey)) {
                $this->registerPackageByMode($extensionKey, $absoluteExtensionPath);
            }

            if (!$this->packageManager->isPackageAvailable($extensionKey)) {
                return [
                    'active' => false,
                    'message' => $this->buildModeSpecificFailureMessage($extensionKey),
                ];
            }

            $this->packageManager->activatePackage($extensionKey);

            return [
                'active' => $this->packageManager->isPackageActive($extensionKey),
                'message' => BackendTranslator::translate('message.extensionActivatedSuccess'),
            ];
        } catch (\Throwable $exception) {
            $this->logger->error('Failed to activate generated sitepackage extension.', [
                'extensionKey' => $extensionKey,
                'path' => $absoluteExtensionPath,
                'composerMode' => Environment::isComposerMode(),
                'exception' => $exception,
            ]);

            return [
                'active' => false,
                'message' => $this->buildModeSpecificFailureMessage($extensionKey, $exception->getMessage()),
            ];
        }
    }

    private function registerPackageByMode(string $extensionKey, string $absoluteExtensionPath): void
    {
        $normalizedPath = rtrim($absoluteExtensionPath, '/') . '/';
        if (!is_dir($normalizedPath)) {
            return;
        }

        if (!Environment::isComposerMode()) {
            $this->packageManager->scanAvailablePackages();
            if ($this->packageManager->isPackageAvailable($extensionKey)) {
                return;
            }
        }

        $package = new Package($this->packageManager, $extensionKey, $normalizedPath);
        $this->packageManager->registerPackage($package);
    }

    private function buildModeSpecificFailureMessage(string $extensionKey, string $technicalReason = ''): string
    {
        $technicalReason = trim($technicalReason);
        $technicalSuffix = $technicalReason !== ''
            ? BackendTranslator::translate('message.technicalReason', ['reason' => $technicalReason])
            : '';

        if (Environment::isComposerMode()) {
            return BackendTranslator::translate('message.extensionActivationComposer', [
                'extensionKey' => $extensionKey,
                'technicalReason' => $technicalSuffix,
            ]);
        }

        return BackendTranslator::translate('message.extensionActivationManual', [
            'extensionKey' => $extensionKey,
            'technicalReason' => $technicalSuffix,
        ]);
    }
}
