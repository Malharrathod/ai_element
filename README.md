# AI Element

TYPO3 Extension Documentation

**Malhar**

AI-assisted TYPO3 content element generation and sitepackage scaffolding.

## Contents

- [Introduction](#introduction)
- [Installation](#installation)
- [Configuration](#configuration)
- [User Manual](#user-manual)
- [Help & Support](#help--support)

## Introduction

### EXT:ai_element

`ai_element` is a TYPO3 backend extension that helps integrators and editors create new TYPO3 content elements with AI assistance. The extension adds a dedicated **Create element with AI** button in the Page module and generates the required files for a new custom element inside a dedicated sitepackage extension named `ai_element_sitepackage`.

### What does it do?

- Adds a **Create element with AI** button next to the regular **Create new content** action in the TYPO3 Page module.
- Opens a modal where you can enter an element name, a short description, and a detailed prompt.
- Accepts an optional design reference image in PNG, JPG, or WEBP format up to 5 MB.
- Sends the request to the configured AI provider and validates the returned element specification.
- Generates TYPO3 files for the new content element inside `ai_element_sitepackage`.
- Makes the generated element available in the **AI Element** tab of the content element wizard after activation and database analysis.

### Helpful Links

- Website: [https://malhardev.in](https://malhardev.in)
- Support: [rathodm1996@gmail.com](mailto:rathodm1996@gmail.com)
- Extension key: `ai_element`
- Generated sitepackage extension: `ai_element_sitepackage`

## Installation

### How to Install TYPO3 Extension ai_element

The extension requires TYPO3 v13.4 and the following TYPO3 system extensions:

- `fluid_styled_content`
- `rte_ckeditor`

### Composer-based installation

Run this command:

```bash
composer require malhar/ai-element
```

1. Clear TYPO3 caches.
2. Make sure the extension is active in the TYPO3 installation.
3. Continue with extension configuration before generating any element.

### Non-Composer installation

1. Copy the extension into your TYPO3 extension directory.
2. Open TYPO3 Backend.
3. Go to `Admin Tools > Extensions`.
4. Activate `AI Element`.
5. Clear caches.

## Configuration

Before creating elements, open `Admin Tools > Settings > Extension Configuration`, select `ai_element`, and save the required provider and API credentials.

### Available configuration fields

- `provider`: Select `openai` or `gemini`.
- `openaiApiKey`: OpenAI API key.
- `openaiModel`: Optional OpenAI model name.
- `geminiApiKey`: Gemini API key.
- `geminiModel`: Optional Gemini model name.

### Important

- You must add the AI model provider and API key before generating any element.
- If the provider is not configured correctly, the AI generation request will fail.
- The backend button is visible after the extension is enabled, but successful generation requires valid API credentials.

### Environment variable fallback

- `AI_ELEMENT_PROVIDER`
- `AI_ELEMENT_OPENAI_API_KEY`
- `AI_ELEMENT_OPENAI_MODEL`
- `AI_ELEMENT_GEMINI_API_KEY`
- `AI_ELEMENT_GEMINI_MODEL`

## User Manual

### Create a new AI element

1. Open the TYPO3 backend Page module.
2. Open the page where you want to create a new custom element.
3. Click the **Create element with AI** button shown near the regular content creation action.
4. In the modal, fill in `Element Name`, `Element Description`, and `AI Prompt To create Element`.
5. Describe the structure, content fields, and visual appearance you want.
6. If you already have a design, upload a reference image instead of writing a long visual prompt.
7. Click **Continue**.

### Prompting recommendations

- Describe the purpose of the content element.
- Describe the required fields such as headline, text, button, image, FAQ items, cards, or icons.
- Describe the desired visual style, spacing, layout, responsive behavior, and interaction requirements.
- You can combine prompt and image input to describe what should stay, change, improve, or be removed.

### Generation notes

- AI generation starts after you click **Continue**.
- If the API response fails and TYPO3 asks you to try again, start the generation again.
- Some AI responses may need a second attempt because the provider returns an incomplete or unusable result.

### After the element is generated

1. Activate the generated `ai_element_sitepackage` extension manually.
2. Run `Admin Tools > Maintenance > Analyze Database Structure` and apply the required database changes.
3. If you generate another element later, run database analysis again.

### Using the generated element

1. Open **Create new content**.
2. Look for the **AI Element** tab.
3. Select your generated element.
4. Fill in the content fields.
5. Save and verify that the element works correctly on the frontend.

### Working with generated files

- The generated files belong to `ai_element_sitepackage` and can be adjusted manually.
- Typical follow-up work includes updating Fluid templates, refining CSS styles, adjusting TypoScript or field handling, and fixing variable bindings if an AI-generated Fluid template uses an incorrect value.

### Important development note

`ai_element_sitepackage` is generated by `ai_element`, so it is expected that you modify the generated sitepackage directly when needed. This is the correct place for manual design, template, or frontend adjustments.

## Help & Support

- Check that the extension is enabled correctly.
- Verify that the selected AI provider and API key are saved in Extension Configuration.
- Retry generation if the provider response fails on the first attempt.
- Run database analysis after each newly generated element.
- Review generated files in `ai_element_sitepackage` if a frontend template needs manual adjustment.

### Contact

- Company: Malhar
- Website: [https://malhardev.in](https://malhardev.in)
- Email: [rathodm1996@gmail.com](mailto:rathodm1996@gmail.com)
