..  include:: /Includes.rst.txt

..  _extension-ai-element:

==========
AI Element
==========

:Extension key:
   ai_element

:Package name:
   malhar/ai-element

:Version:
   1.0.0

:Language:
   en

:Author:
   Malhar

:Email:
   rathodm1996@gmail.com

:Website:
   https://malhardev.in

Introduction
============

EXT:ai_element
------------------

``ai_element`` is a TYPO3 backend extension that helps integrators and editors create
new TYPO3 content elements with AI assistance. The extension adds a dedicated
**Create element with AI** button in the Page module and generates the required files for a
new custom element inside a dedicated sitepackage extension named
``ai_element_sitepackage``.

What does it do?
----------------

The extension supports the following workflow:

- Adds a **Create element with AI** button next to the regular **Create new content** action in the TYPO3 Page module.
- Opens a modal where you can enter an element name, a short description, and a detailed prompt.
- Accepts an optional design reference image in PNG, JPG, or WEBP format up to 5 MB.
- Sends the request to the configured AI provider and validates the returned element specification.
- Generates the TYPO3 files for the new content element inside ``ai_element_sitepackage``.
- Makes the generated element available in the **AI Element** tab of the content element wizard after activation and database analysis.

Helpful Links
-------------

- Website: https://malhardev.in
- Support: rathodm1996@gmail.com
- Extension key: ``ai_element``
- Generated sitepackage extension: ``ai_element_sitepackage``


Installation
============

How to Install TYPO3 Extension ai_element
---------------------------------------------

The extension requires TYPO3 v13.4 and the following TYPO3 system extensions:

- ``fluid_styled_content``
- ``rte_ckeditor``

Composer-based installation
---------------------------

If your TYPO3 project uses Composer, install the extension with:

..  code-block:: bash

    composer require malhar/ai-element

After installation:

1. Clear all TYPO3 caches.
2. Make sure the extension is active in the TYPO3 installation.
3. Continue with extension configuration before trying to generate any element.

Non-Composer installation
-------------------------

If your TYPO3 project does not use Composer:

1. Copy the extension into your TYPO3 extension directory.
2. Open TYPO3 Backend.
3. Go to :guilabel:`Admin Tools > Extensions`.
4. Activate :guilabel:`AI Element`.
5. Clear caches.


Configuration
=============

Before creating elements, configure the AI provider in TYPO3:

1. Open :guilabel:`Admin Tools > Settings > Extension Configuration`.
2. Select :guilabel:`ai_element`.
3. Save the required provider and API credentials.

Available configuration fields
------------------------------

The extension provides these settings:

- ``provider``: Select ``openai`` or ``gemini``.
- ``openaiApiKey``: OpenAI API key.
- ``openaiModel``: Optional OpenAI model name.
- ``geminiApiKey``: Gemini API key.
- ``geminiModel``: Optional Gemini model name.

Important
---------

- You must add the AI model provider and API key before generating any element.
- If the provider is not configured correctly, the AI generation request will fail.
- The backend button is visible after the extension is enabled, but successful generation requires valid API credentials.

Environment variable fallback
-----------------------------

If required, the extension can also read provider settings from environment variables:

- ``AI_ELEMENT_PROVIDER``
- ``AI_ELEMENT_OPENAI_API_KEY``
- ``AI_ELEMENT_OPENAI_MODEL``
- ``AI_ELEMENT_GEMINI_API_KEY``
- ``AI_ELEMENT_GEMINI_MODEL``


User Manual
===========

Create a new AI element
-----------------------

After installing and configuring the extension:

1. Open the TYPO3 backend Page module.
2. Open the page where you want to create a new custom element.
3. Click the new :guilabel:`Create element with AI` button shown near the regular content creation action.
4. In the modal, fill in:

   - **Element Name**
   - **Element Description**
   - **AI Prompt To create Element**

5. Describe the structure, content fields, and visual appearance you want.
6. If you already have a design, upload a reference image instead of writing a long visual prompt.
7. Click :guilabel:`Continue`.

Prompting recommendations
-------------------------

For best results, describe:

- The purpose of the content element
- The required fields, such as headline, text, button, image, FAQ items, cards, or icons
- The desired visual style, spacing, layout, and responsive behavior
- Any interaction or UI expectations

You can also combine prompt and image input:

- Upload an existing design image
- Add a prompt explaining what should stay the same
- Describe what should be changed, improved, removed, or added

Generation notes
----------------

- AI generation starts after you click :guilabel:`Continue`.
- If the API response fails and TYPO3 asks you to try again, start the generation again.
- Some AI responses may need a second attempt because the provider returns an incomplete or unusable result.

After the element is generated
------------------------------

When generation succeeds, the extension writes the new element into
``ai_element_sitepackage``.

After that, complete these TYPO3 steps:

1. Activate the generated ``ai_element_sitepackage`` extension manually.
2. Run :guilabel:`Admin Tools > Maintenance > Analyze Database Structure` and apply the required database changes.
3. If you generate another element later, run database analysis again.

Using the generated element
---------------------------

Once the generated sitepackage is active and database changes are applied:

1. Open :guilabel:`Create new content`.
2. Look for the :guilabel:`AI Element` tab.
3. Select your generated element.
4. Fill in the content fields.
5. Save and verify that the element works correctly on the frontend.

Working with generated files
----------------------------

The generated files belong to ``ai_element_sitepackage`` and can be adjusted manually.

Typical follow-up work includes:

- Updating Fluid templates
- Refining CSS styles
- Adjusting TypoScript or field handling
- Fixing variable bindings if an AI-generated Fluid template uses an incorrect value

Important development note
--------------------------

``ai_element_sitepackage`` is generated by ``ai_element``, so it is expected that you
modify the generated sitepackage directly when needed. This is the correct place for manual
design, template, or frontend adjustments.


Help & Support
==============

If you need help with the extension:

- Check that the extension is enabled correctly.
- Verify that the selected AI provider and API key are saved in Extension Configuration.
- Retry generation if the provider response fails on the first attempt.
- Run database analysis after each newly generated element.
- Review generated files in ``ai_element_sitepackage`` if a frontend template needs manual adjustment.

Contact
-------

- Company: Malhar
- Website: https://malhardev.in
- Email: rathodm1996@gmail.com
