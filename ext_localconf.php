<?php

defined('TYPO3') or die('Access denied.');

\TYPO3\CMS\Core\Utility\ExtensionManagementUtility::addTypoScriptSetup(
    "@import 'EXT:ai_element/Configuration/TypoScript/setup.typoscript'"
);
\TYPO3\CMS\Core\Utility\ExtensionManagementUtility::addPageTSConfig(
    "@import 'EXT:ai_element/Configuration/TsConfig/Page/NewContentElement.tsconfig'"
);
