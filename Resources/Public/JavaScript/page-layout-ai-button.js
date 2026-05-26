import '@typo3/backend/element/icon-element.js';
import '@typo3/backend/element/spinner-element.js';
import Modal from '@typo3/backend/modal.js';
import Notification from '@typo3/backend/notification.js';
import { SeverityEnum } from '@typo3/backend/enum/severity.js';
import AjaxRequest from '@typo3/core/ajax/ajax-request.js';
import { html } from 'lit';

const BUTTON_CLASS = 'ai-element-create-ce-button';
const LABEL_KEY = 'aiElement.createWithAi';
const MISSING_API_KEY_LABEL = 'aiElement.missingApiKey';
const AI_ICON_IDENTIFIER = 'ai-element-icon';
const DESIGN_IMAGE_INPUT_ID = 'ai-element-design-image';
const MAX_IMAGE_SIZE_BYTES = 5 * 1024 * 1024;
const ALLOWED_IMAGE_TYPES = ['image/png', 'image/jpeg', 'image/webp'];

const t = (key, fallback) => window.TYPO3?.lang?.[key] ?? fallback;
const getLabel = () => window.TYPO3?.lang?.[LABEL_KEY] ?? 'Create element with AI';
const getMissingApiMessage = () =>
  window.TYPO3?.lang?.[MISSING_API_KEY_LABEL] ??
  'Please add your API key in Extension Configuration before using AI element generation.';

const appendAiFlag = (url) => {
  try {
    const parsed = new URL(url, window.location.origin);
    parsed.searchParams.set('aiElement', '1');
    return `${parsed.pathname}${parsed.search}${parsed.hash}`;
  } catch {
    return url.includes('?') ? `${url}&aiElement=1` : `${url}?aiElement=1`;
  }
};

const appendAiConfig = (url, formData) => {
  try {
    const parsed = new URL(appendAiFlag(url), window.location.origin);
    parsed.searchParams.set('element_name', formData.elementName);
    parsed.searchParams.set('element_description', formData.elementDescription);
    parsed.searchParams.set('ai_prompt', formData.aiPrompt);
    return `${parsed.pathname}${parsed.search}${parsed.hash}`;
  } catch {
    return appendAiFlag(url);
  }
};

const buildAiModalContent = () => html`
  <style>
    .ai-element-create-modal .modal-content {
        --modal-height: 70vh;
    }
    .ai-element-prompt-wrap {
      border: 1px dashed #4f7fff;
      background: linear-gradient(180deg, #f4f8ff 0%, #ffffff 100%);
      border-radius: 8px;
      padding: 10px;
      box-shadow: 0 0 0 0 rgba(79, 127, 255, 0.35);
      animation: aiElementPromptPulse 2s ease-in-out infinite;
    }
    .ai-element-prompt-help {
      font-size: 12px;
      color: #2a4f9d;
      margin-top: 6px;
    }
    @keyframes aiElementPromptPulse {
      0%, 100% { box-shadow: 0 0 0 0 rgba(79, 127, 255, 0.15); }
      50% { box-shadow: 0 0 0 6px rgba(79, 127, 255, 0.07); }
    }
  </style>
  <div class="mb-3">
    <label class="form-label" for="ai-element-name">${t('aiElement.modal.field.elementName.label', 'Element Name')}</label>
    <input
      id="ai-element-name"
      class="form-control"
      type="text"
      placeholder="${t('aiElement.modal.field.elementName.placeholder', 'e.g. Hero Banner, FAQ Block')}"
      autofocus
    />
  </div>
  <div class="mt-3">
    <label class="form-label" for="ai-element-description">${t('aiElement.modal.field.elementDescription.label', 'Element Description')}</label>
    <textarea
      id="ai-element-description"
      class="form-control"
      rows="3"
      placeholder="${t('aiElement.modal.field.elementDescription.placeholder', 'Short description of what this element should do')}"
    ></textarea>
  </div>
  <div class="mt-3">
    <label class="form-label" for="ai-element-prompt">${t('aiElement.modal.field.aiPrompt.label', 'AI Prompt To create Element')}</label>
    <div class="ai-element-prompt-wrap">
      <textarea
        id="ai-element-prompt"
        class="form-control"
        rows="6"
        placeholder="${t('aiElement.modal.field.aiPrompt.placeholder', 'Describe exactly what AI should generate for this element. Example: Create a responsive hero element with heading, subheading, CTA button, background image support, and accessibility-friendly markup.')}"
      ></textarea>
      <div class="ai-element-prompt-help">
        ${t('aiElement.modal.field.aiPrompt.help', 'This prompt is used by AI to generate your element.')}
      </div>
    </div>
  </div>
  <div class="mt-3">
    <label class="form-label" for="${DESIGN_IMAGE_INPUT_ID}">${t('aiElement.modal.field.designImage.label', 'Design Reference Image (optional)')}</label>
    <input id="${DESIGN_IMAGE_INPUT_ID}" class="form-control" type="file" accept="image/png,image/jpeg,image/webp" />
    <div class="form-text">${t('aiElement.modal.field.designImage.help', 'Upload PNG, JPG, or WEBP. Max size: 5MB.')}</div>
  </div>
`;

const getModalValues = (modalElement) => ({
  elementName: modalElement.querySelector('#ai-element-name')?.value?.trim() ?? '',
  elementDescription: modalElement.querySelector('#ai-element-description')?.value?.trim() ?? '',
  aiPrompt: modalElement.querySelector('#ai-element-prompt')?.value?.trim() ?? '',
  designImageFile: modalElement.querySelector(`#${DESIGN_IMAGE_INPUT_ID}`)?.files?.[0] ?? null,
});

const validateDesignImage = (imageFile) => {
  if (!imageFile) {
    return null;
  }
  if (!ALLOWED_IMAGE_TYPES.includes(imageFile.type)) {
    return t('aiElement.error.designImage.invalidType', 'Design image must be PNG, JPG, or WEBP.');
  }
  if (imageFile.size > MAX_IMAGE_SIZE_BYTES) {
    return t('aiElement.error.designImage.invalidSize', 'Design image must be 5MB or smaller.');
  }
  return null;
};

const createPayload = (values) => {
  const payload = new FormData();
  payload.append('elementName', values.elementName);
  payload.append('elementDescription', values.elementDescription);
  payload.append('aiPrompt', values.aiPrompt);
  if (values.designImageFile) {
    payload.append('designImage', values.designImageFile, values.designImageFile.name || 'design-image');
  }
  return payload;
};

const resolveBackendErrorResult = async (error) => {
  try {
    if (typeof error?.response?.resolve === 'function') {
      const resolved = await error.response.resolve();
      if (resolved && typeof resolved === 'object') {
        return resolved;
      }
    }
  } catch {
  }

  const xhrPayload = error?.xhr?.responseJSON;
  if (xhrPayload && typeof xhrPayload === 'object') {
    return xhrPayload;
  }

  const xhrText = error?.xhr?.responseText;
  if (typeof xhrText === 'string' && xhrText.trim() !== '') {
    try {
      const parsed = JSON.parse(xhrText);
      if (parsed && typeof parsed === 'object') {
        return parsed;
      }
    } catch {
    }
  }

  const explicitBackendResult = error?.backendResult;
  if (explicitBackendResult && typeof explicitBackendResult === 'object') {
    return explicitBackendResult;
  }

  return null;
};

const isActivationPendingResponse = (result) =>
  Boolean(
    result &&
      result.success === false &&
      result.extensionActivated === false &&
      Array.isArray(result.files) &&
      result.files.length > 0
  );

const isActivationRequiredResult = (result) =>
  Boolean(
    result &&
      result.activationRequired === true &&
      result.extensionActivated === false &&
      Array.isArray(result.files) &&
      result.files.length > 0
  );

const buildLoadingContent = (progress) => html`
  <div class="text-center py-3">
    <typo3-backend-spinner size="large"></typo3-backend-spinner>
    <div class="mt-3 fw-bold">${t('aiElement.modal.loading.heading', 'Generating AI element...')}</div>
    <div class="text-muted small mb-3">${t('aiElement.modal.loading.description', 'Please wait while we prepare your element setup.')}</div>
    <div class="progress" style="height: 10px;">
      <div
        class="progress-bar progress-bar-striped progress-bar-animated"
        role="progressbar"
        style="width: ${progress}%;"
        aria-valuenow="${progress}"
        aria-valuemin="0"
        aria-valuemax="100"
      ></div>
    </div>
    <div class="small mt-2">${progress}%</div>
  </div>
`;

const createElementFiles = async (payload) => {
  const generateUrl = window.TYPO3?.settings?.AiElement?.generateUrl ?? '';
  if (!generateUrl) {
    throw new Error(t('aiElement.error.generatorRouteMissing', 'Generator route URL is missing.'));
  }

  let response;
  let result;
  try {
    response = await new AjaxRequest(generateUrl).post(payload);
    result = await response.resolve();
  } catch (error) {
    const backendResult = await resolveBackendErrorResult(error);
    if (isActivationPendingResponse(backendResult)) {
      return {
        ...backendResult,
        partialSuccess: true,
      };
    }

    try {
      if (typeof error?.response?.resolve === 'function') {
        const resolved = await error.response.resolve();
        if (isActivationPendingResponse(resolved)) {
          return {
            ...resolved,
            partialSuccess: true,
          };
        }
      }
    } catch {
    }

    const enrichedError = new Error(
      t('aiElement.notification.aiRequestFailed.message', 'We couldn’t get a response from the AI API. Please try creating the element again.')
    );
    enrichedError.backendResult = backendResult;
    throw enrichedError;
  }

  if (!result?.success) {
    if (isActivationPendingResponse(result)) {
      return {
        ...result,
        partialSuccess: true,
      };
    }
    throw new Error(
      t('aiElement.notification.aiRequestFailed.message', 'We couldn’t get a response from the AI API. Please try creating the element again.')
    );
  }
  return result;
};

const showLoadingAndThen = (label, operationPromiseFactory, onComplete) => {
  const loadingModal = Modal.advanced({
    title: label,
    content: buildLoadingContent(5),
    severity: SeverityEnum.notice,
    size: Modal.sizes.small,
    hideCloseButton: true,
    staticBackdrop: true,
    buttons: [],
  });

  let progress = 5;
  let done = false;
  const interval = window.setInterval(() => {
    progress = done ? Math.min(progress + 20, 100) : Math.min(progress + 7, 90);
    loadingModal.setContent(buildLoadingContent(progress));

    if (progress >= 100) {
          window.clearInterval(interval);
          window.setTimeout(() => {
            loadingModal.hideModal();
            const raw = loadingModal.dataset.result || '{}';
            let resolvedResult = {};
            try {
              resolvedResult = JSON.parse(raw);
            } catch {
            }
            onComplete(resolvedResult);
          }, 200);
        }
      }, 180);

  operationPromiseFactory()
    .then((result) => {
      done = true;
      loadingModal.dataset.result = JSON.stringify(result);
    })
    .catch(async (error) => {
      const backendResult = await resolveBackendErrorResult(error);
      if (isActivationPendingResponse(backendResult)) {
        done = true;
        loadingModal.dataset.result = JSON.stringify({
          ...backendResult,
          partialSuccess: true,
        });
        return;
      }

      window.clearInterval(interval);
      loadingModal.hideModal();
      Notification.error(
        t('aiElement.notification.aiRequestFailed.title', 'AI request failed'),
        t('aiElement.notification.aiRequestFailed.message', 'We couldn’t get a response from the AI API. Please try creating the element again.')
      );
    });
};

const openAiModal = (wizardUrl, label) => {
  const aiModal = Modal.advanced({
    title: label,
    content: buildAiModalContent(),
    severity: SeverityEnum.notice,
    size: Modal.sizes.medium,
    buttons: [
      {
        text: window.TYPO3?.lang?.['button.cancel'] ?? 'Cancel',
        btnClass: 'btn-default',
        name: 'cancel',
        trigger: (_event, currentModal) => currentModal.hideModal(),
      },
      {
        text: window.TYPO3?.lang?.['button.ok'] ?? 'Continue',
        active: true,
        btnClass: 'btn-primary',
        name: 'continue',
        trigger: (_event, currentModal) => {
          const values = getModalValues(currentModal);
          if (!values.elementName || !values.aiPrompt) {
            Notification.warning(
              t('aiElement.notification.requiredFields.title', 'Missing required fields'),
              t('aiElement.validation.requiredFields', 'Element Name and AI Prompt To create Element are required.')
            );
            return;
          }

          const finalWizardUrl = appendAiConfig(wizardUrl, values);
          currentModal.hideModal();

          const imageValidationError = validateDesignImage(values.designImageFile);
          if (imageValidationError) {
            Notification.warning(
              t('aiElement.notification.invalidDesignImage.title', 'Invalid design image'),
              imageValidationError
            );
            return;
          }

          showLoadingAndThen(
            label,
            () => createElementFiles(createPayload(values)),
            (result) => {
              if (result?.partialSuccess || isActivationRequiredResult(result)) {
                Notification.success(
                  t('aiElement.notification.elementCreated.title', 'AI element created'),
                  t('aiElement.notification.elementCreated.message', 'Element files were created successfully.')
                );
                Notification.warning(
                  t('aiElement.notification.manualActivationRequired.title', 'Manual activation required'),
                  result?.message ||
                    t(
                      'aiElement.message.manualActivationRequired',
                      'Please activate the ai_element_sitepackage extension manually. The new element will appear in the AI Elements tab after activation.'
                    )
                );
              }

              Modal.advanced({
                title: label,
                content: finalWizardUrl,
                type: Modal.types.ajax,
                severity: SeverityEnum.notice,
                size: Modal.sizes.large,
              });
            }
          );
        },
      },
    ],
  });
  aiModal.classList.add('ai-element-create-modal');
};

const createAiButton = (url, label) => {
  const button = document.createElement('button');
  button.type = 'button';
  button.className = `btn btn-default btn-sm ${BUTTON_CLASS}`;
  button.setAttribute('title', label);

  const icon = document.createElement('typo3-backend-icon');
  icon.setAttribute('identifier', AI_ICON_IDENTIFIER);
  icon.setAttribute('size', 'small');
  button.append(icon, ` ${label}`);
  button.addEventListener('click', () => {
    const apiConfigured = window.TYPO3?.settings?.AiElement?.apiConfigured;
    if (apiConfigured === false) {
      Notification.warning(
        t('aiElement.notification.apiKeyRequired.title', 'API key required'),
        getMissingApiMessage()
      );
      return;
    }
    openAiModal(url, label);
  });

  return button;
};

const injectAiButton = () => {
  const defaultWizardUrl = window.TYPO3?.settings?.AiElement?.wizardUrl ?? '';
  const label = getLabel();

  document.querySelectorAll('.t3js-page-new-ce').forEach((container) => {
    if (container.querySelector(`.${BUTTON_CLASS}`)) {
      return;
    }

    const sourceButton = container.querySelector('typo3-backend-new-content-element-wizard-button');
    const wizardUrl = sourceButton?.getAttribute('url') || defaultWizardUrl;
    if (!wizardUrl) {
      return;
    }

    container.appendChild(createAiButton(wizardUrl, label));
  });
};

if (document.readyState === 'loading') {
  document.addEventListener('DOMContentLoaded', injectAiButton, { once: true });
} else {
  injectAiButton();
}
