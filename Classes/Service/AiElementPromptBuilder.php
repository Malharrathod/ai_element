<?php

declare(strict_types=1);

namespace Malhar\AiElement\Service;

final class AiElementPromptBuilder
{
    public function build(
        string $elementName,
        string $elementDescription,
        string $aiPrompt,
        string $ctype,
        bool $hasDesignImage
    ): string {
        $designReferenceHint = $hasDesignImage
            ? 'An uploaded design reference image is available. Align structure, spacing, hierarchy, and visual style with that image.'
            : 'No design image uploaded. Infer design from prompt. If prompt lacks design details, choose a strong default layout.';

                    return <<<PROMPT
            You are a TYPO3 content element planner + frontend builder.
            Return ONLY one valid JSON object. No markdown, no explanations.

            Target TYPO3 extension:
            - ai_element_sitepackage

            Requested element:
            - Name: {$elementName}
            - Description: {$elementDescription}
            - CType: {$ctype}
            - User prompt: {$aiPrompt}
            - Design reference guidance: {$designReferenceHint}

            JSON output shape (STRICT):
            {
            "version": "2.1",
            "element": {
                "title": "string",
                "description": "string"
            },
            "design": {
                "mode": "image_reference|prompt_reference|auto_default",
                "layout": "hero|cards|faq|cta|feature-list|form|timeline|gallery|pricing|custom",
                "jsRequired": false
            },
            "fields": [
                {
                "name": "headline",
                "storage": "core|custom",
                "dbColumn": "tx_aielement_headline",
                "label": "Headline",
                "type": "input|link|text|richtext|media|checkbox|select",
                "required": true,
                "collectionMode": "single|gallery",
                "minItems": 0,
                "maxItems": 1,
                "maxLength": 120,
                "options": ["optional select option"],
                "itemFields": [
                    {
                    "name": "item_title",
                    "type": "input|link|text|richtext|media|checkbox|select",
                    "label": "Item Title",
                    "required": true
                    }
                ]
                }
            ],
            "bindings": {
                "title": "field:header",
                "description": "field:bodytext",
                "primaryButtonLabel": "field:tx_aielement_cta_primary_label",
                "primaryButtonLink": "field:tx_aielement_cta_primary_link"
            },
            "template": {
                "html": "HTML string with placeholders like {{field:header}} or {{field:tx_aielement_cta_primary_label}}",
                "css": "Scoped CSS string. Must target .ce-{$ctype} or nested selectors.",
                "js": "Optional JS string for interactions. Empty string allowed."
            }
            }

            Rules:
            1) JSON only. No additional top-level keys.
            2) Prefer version "2.1" (2.0 is backward compatible).
            3) fields must include only needed fields; keep form clean/minimal.
            4) For storage="custom", dbColumn is required and must start with "tx_aielement_".
            5) For storage="core", use TYPO3 core fields like: header, subheader, bodytext, header_link, assets.
            6) If design has separate image slots, create separate media fields with collectionMode="single", maxItems=1 for each slot.
            7) Use core assets with collectionMode="gallery" only when prompt/design clearly indicates gallery/slider/multi-image collection.
            8) If design has repeated blocks (cards/features/timeline rows), use type="inline" with itemFields for repeatable child records.
            9) bindings values must use "field:<db_or_core_field_name>" format.
            10) template.html must avoid script tags and inline event handlers.
            11) template.css must not include @import. Prefer local/static-safe CSS values; if remote image URLs are used in CSS `url(...)`, keep them to image assets only.
            12) template.js must avoid eval/new Function/document.write.
            13) For core assets placeholders, use only: {{field:assets.0.url}}, {{field:assets.0.alternative}}, {{field:assets.0.title}}. In final HTML, use the exact FilesProcessor `as` variable name (core assets => `images`), for example `{images.0}` / `{images.0.publicUrl}`; never use `data.assets` or `data.assets.0`.
            14) For inline fields, loops and parent condition checks must use field placeholders for the inline parent field (for example {{field:tx_aielement_faq_items}}). In final HTML, the inline collection must resolve to the exact TypoScript DatabaseQueryProcessor `as` variable, never `data.<inlineDbColumn>` or `data.<inlineFieldName>`. Scalar item values must be accessed as item.data.<dbColumn>.
            15) For custom single media fields, use placeholders like {{field:<mediaDbColumn>.0.url}} / {{field:<mediaDbColumn>.0.alternative}} / {{field:<mediaDbColumn>.0.title}}. In final HTML, use the exact FilesProcessor `as` variable (`<mediaDbColumn>Files`), for example `{tx_aielement_site_hero_banner_avatarFiles.0}`; never use `data.<mediaDbColumn>` or `data.<mediaDbColumn>.0`.
            16) For inline media item fields, use placeholders like {item.<dbColumn>.0.url} (whitespace variants like { item.<dbColumn>.0.url } are also accepted). In final HTML inside loop, use the exact nested FilesProcessor `as` variable (`<loopAlias>.<dbColumn>Files`), for example `{item.tx_aielement_item_imageFiles.0}`; never use `item.data.<dbColumn>` for media fields.
            17) Use TYPO3 Fluid syntax only; do not use Handlebars/Mustache block syntax like {{#if}} or {{#each}}.
            18) Interactive templates such as accordions/tabs/sliders may use `data.uid` to build unique HTML IDs and aria/data-target attributes.
            19) Add condition guards in template so empty fields do not render broken markup.
            20) Do not propose changing TYPO3 core/vendor/third-party extensions.
            21) If collectionMode="single", maxItems must be exactly 1 and minItems must be 0 or 1.
            22) For duplicate/similar elements, avoid reusing the same custom dbColumn names across elements; prefer element-specific dbColumn prefixes.
            23) For duplicate/similar elements, keep custom dbColumn tails concise and semantic (for example `..._items`, `..._title`) and avoid nested prefixes like `..._tx_aielement_...`.
            24) Never emit raw tokens like `field:tx_aielement_*` directly inside Fluid expressions; use `{{field:...}}` placeholders or explicit Fluid paths such as `data.<dbColumn>`.
            PROMPT;
    }
}
