<?php

$EM_CONF[$_EXTKEY] = [
    'title' => 'AI Element',
    'description' => '',
    'category' => 'templates',
    'constraints' => [
        'depends' => [
            'typo3' => '13.4.0-13.4.99',
            'fluid_styled_content' => '13.4.0-13.4.99',
            'rte_ckeditor' => '13.4.0-13.4.99',
        ],
        'conflicts' => [
        ],
    ],
    'autoload' => [
        'psr-4' => [
            'Malhar\\AiElement\\' => 'Classes',
        ],
    ],
    'state' => 'stable',
    'uploadfolder' => 0,
    'createDirs' => '',
    'clearCacheOnLoad' => 1,
    'author' => 'Malhar',
    'author_email' => 'rathodm1996@gmail.com',
    'author_company' => 'Malhar',
    'version' => '1.0.0',
];
