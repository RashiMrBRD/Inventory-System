<?php

declare(strict_types=1);

require_once __DIR__ . '/../src/Support/EnvLoader.php';

\App\Support\EnvLoader::loadFile(dirname(__DIR__) . '/.env');
