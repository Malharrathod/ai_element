<?php

declare(strict_types=1);

namespace Malhar\AiElement\EventListener;

use Malhar\AiElement\Utility\BackendTranslator;
use TYPO3\CMS\Backend\Controller\Event\ModifyPageLayoutContentEvent;
use TYPO3\CMS\Backend\Routing\Exception\RouteNotFoundException;
use TYPO3\CMS\Backend\Routing\UriBuilder;
use TYPO3\CMS\Core\Attribute\AsEventListener;
use TYPO3\CMS\Core\Configuration\ExtensionConfiguration;
use TYPO3\CMS\Core\Page\PageRenderer;

final class AddAiCreateElementButtonListener
{
    public function __construct(
        private readonly UriBuilder $uriBuilder,
        private readonly PageRenderer $pageRenderer,
        private readonly ExtensionConfiguration $extensionConfiguration
    ) {}

    #[AsEventListener('ai-element/add-ai-create-element-button')]
    public function __invoke(ModifyPageLayoutContentEvent $event): void
    {
        $request = $event->getRequest();
        $module = $request->getAttribute('module');

        if ($module === null || !method_exists($module, 'getIdentifier') || $module->getIdentifier() !== 'web_layout') {
            return;
        }

        $pageId = (int)($request->getParsedBody()['id'] ?? $request->getQueryParams()['id'] ?? 0);
        if ($pageId <= 0) {
            return;
        }

        $selectedLanguage = (int)($request->getQueryParams()['language'] ?? $request->getParsedBody()['language'] ?? 0);
        $selectedLanguage = max(0, $selectedLanguage);

        $returnUrl = (string)($request->getAttribute('normalizedParams')?->getRequestUri() ?? '');
        $wizardUrl = (string)$this->uriBuilder->buildUriFromRoute('new_content_element_wizard', [
            'id' => $pageId,
            'sys_language_uid' => $selectedLanguage,
            'colPos' => 0,
            'uid_pid' => $pageId,
            'returnUrl' => $returnUrl,
        ]);

        try {
            $generateUrl = (string)$this->uriBuilder->buildUriFromRoute('ai_element_generate');
        } catch (RouteNotFoundException) {
            return;
        }

        $apiConfigured = $this->isApiConfigured();

        foreach ($this->getInlineLabels() as $inlineKey => $languageKey) {
            $this->pageRenderer->addInlineLanguageLabel(
                $inlineKey,
                BackendTranslator::translate($languageKey)
            );
        }
        $this->pageRenderer->addInlineSetting('AiElement', 'wizardUrl', $wizardUrl);
        $this->pageRenderer->addInlineSetting('AiElement', 'generateUrl', $generateUrl);
        $this->pageRenderer->addInlineSetting('AiElement', 'apiConfigured', $apiConfigured);
        $this->pageRenderer->loadJavaScriptModule('@malhar/ai-element/page-layout-ai-button.js');
    }

    /**
     * @return array<string, string>
     */
    private function getInlineLabels(): array
    {
        return [
            'aiElement.createWithAi' => 'button.createWithAi',
            'aiElement.missingApiKey' => 'message.missingApiKey',
            'aiElement.modal.field.elementName.label' => 'modal.field.elementName.label',
            'aiElement.modal.field.elementName.placeholder' => 'modal.field.elementName.placeholder',
            'aiElement.modal.field.elementDescription.label' => 'modal.field.elementDescription.label',
            'aiElement.modal.field.elementDescription.placeholder' => 'modal.field.elementDescription.placeholder',
            'aiElement.modal.field.aiPrompt.label' => 'modal.field.aiPrompt.label',
            'aiElement.modal.field.aiPrompt.placeholder' => 'modal.field.aiPrompt.placeholder',
            'aiElement.modal.field.aiPrompt.help' => 'modal.field.aiPrompt.help',
            'aiElement.modal.field.designImage.label' => 'modal.field.designImage.label',
            'aiElement.modal.field.designImage.help' => 'modal.field.designImage.help',
            'aiElement.modal.loading.heading' => 'modal.loading.heading',
            'aiElement.modal.loading.description' => 'modal.loading.description',
            'aiElement.notification.aiRequestFailed.title' => 'notification.aiRequestFailed.title',
            'aiElement.notification.aiRequestFailed.message' => 'notification.aiRequestFailed.message',
            'aiElement.notification.requiredFields.title' => 'notification.requiredFields.title',
            'aiElement.notification.invalidDesignImage.title' => 'notification.invalidDesignImage.title',
            'aiElement.notification.elementCreated.title' => 'notification.elementCreated.title',
            'aiElement.notification.elementCreated.message' => 'notification.elementCreated.message',
            'aiElement.notification.manualActivationRequired.title' => 'notification.manualActivationRequired.title',
            'aiElement.notification.apiKeyRequired.title' => 'notification.apiKeyRequired.title',
            'aiElement.validation.requiredFields' => 'validation.requiredFields',
            'aiElement.message.manualActivationRequired' => 'message.manualActivationRequired',
            'aiElement.error.designImage.invalidType' => 'error.designImage.invalidType',
            'aiElement.error.designImage.invalidSize' => 'error.designImage.invalidSize',
            'aiElement.error.generatorRouteMissing' => 'error.generatorRouteMissing',
        ];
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

    private function isApiConfigured(): bool
    {
        $settings = $this->getExtensionSettings();
        $provider = strtolower(trim((string)($settings['provider'] ?? '')));
        if ($provider === '') {
            $provider = strtolower((string)getenv('AI_ELEMENT_PROVIDER'));
        }
        if ($provider === '') {
            $provider = 'openai';
        }

        $openAiKey = trim((string)($settings['openaiApiKey'] ?? ''));
        $geminiKey = trim((string)($settings['geminiApiKey'] ?? ''));
        $openAiEnv = trim((string)getenv('AI_ELEMENT_OPENAI_API_KEY'));
        $geminiEnv = trim((string)getenv('AI_ELEMENT_GEMINI_API_KEY'));

        if ($provider === 'gemini') {
            return $geminiKey !== '' || $geminiEnv !== '';
        }

        return $openAiKey !== '' || $openAiEnv !== '';
    }
}
