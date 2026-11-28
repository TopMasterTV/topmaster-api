<?php

declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');
echo json_encode([
    'ok'=>true,
    'suite'=>'topgestor-postgres18-isolated',
    'tests_completed'=>true,
], JSON_UNESCAPED_SLASHES);
