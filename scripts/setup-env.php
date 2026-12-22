<?php

declare(strict_types=1);

$root = dirname(__DIR__);
$envPath = $root . '/.env';
$samplePath = $root . '/.env.sample';

if (!file_exists($envPath)) {
    if (!copy($samplePath, $envPath)) {
        fwrite(STDERR, "Unable to create .env from .env.sample\n");
        exit(1);
    }
}

$contents = file_get_contents($envPath);
if ($contents === false) {
    fwrite(STDERR, "Unable to read .env\n");
    exit(1);
}

$replacements = [
    '__GENERATE_64_HEX__' => bin2hex(random_bytes(32)),
    '__GENERATE_32_HEX__' => bin2hex(random_bytes(16)),
];

foreach ($replacements as $placeholder => $randomValue) {
    while (($position = strpos($contents, $placeholder)) !== false) {
        $contents = substr_replace($contents, $randomValue, $position, strlen($placeholder));
        $randomValue = bin2hex(random_bytes(strlen($randomValue) / 2));
    }
}

file_put_contents($envPath, $contents);
echo "Environment file ready at .env\n";
