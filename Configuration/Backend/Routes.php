<?php

declare(strict_types=1);

use Malhar\AiElement\Controller\AiElementGeneratorController;

return [
    'ai_element_generate' => [
        'path' => '/ai-element/generate',
        'methods' => ['POST'],
        'target' => AiElementGeneratorController::class . '::generateAction',
    ],
];
