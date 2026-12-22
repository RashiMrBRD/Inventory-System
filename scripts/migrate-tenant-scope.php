#!/usr/bin/env php
<?php

declare(strict_types=1);

require_once __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/../config/env.php';

use MongoDB\Client;
use MongoDB\BSON\UTCDateTime;

$apply = in_array('--apply', $argv, true);
$databaseName = getenv('MONGODB_DATABASE') ?: 'inventory_system';
$host = getenv('MONGODB_HOST') ?: 'localhost';
$port = (int)(getenv('MONGODB_PORT') ?: 27017);
$username = getenv('MONGODB_USERNAME') ?: '';
$password = getenv('MONGODB_PASSWORD') ?: '';
$useTls = getenv('MONGODB_SSL') === 'true';

$query = [];
if ($username !== '' && $password !== '') {
    $query['authSource'] = $databaseName;
}
if ($useTls) {
    $query['tls'] = 'true';
}
$queryString = $query === [] ? '' : '?' . http_build_query($query);

if ($username !== '' && $password !== '') {
    $uri = sprintf(
        'mongodb://%s:%s@%s:%d/%s%s',
        rawurlencode($username),
        rawurlencode($password),
        $host,
        $port,
        $databaseName,
        $queryString
    );
} else {
    $uri = sprintf('mongodb://%s:%d/%s%s', $host, $port, $databaseName, $queryString);
}

$client = new Client($uri);
$db = $client->selectDatabase($databaseName);
$users = $db->selectCollection('users');

$rootUser = $users->findOne(
    ['access_level' => 'admin'],
    ['sort' => ['created_at' => 1, '_id' => 1]]
) ?: $users->findOne([], ['sort' => ['created_at' => 1, '_id' => 1]]);

if (!$rootUser) {
    fwrite(STDERR, "No users exist yet. Run first-run setup before tenant migration.\n");
    exit(1);
}

$rootTenantId = (string)$rootUser['_id'];
$mode = $apply ? 'APPLY' : 'DRY RUN';
echo "Tenant migration mode: {$mode}\n";
echo "Review tenant for orphaned records: {$rootTenantId} (" . ($rootUser['username'] ?? 'unknown') . ")\n";
echo "Legacy per-user ownership is preserved: each legacy user becomes an isolated tenant unless the user already has an explicit tenant_id. Records with no resolvable owner are assigned to the review tenant and flagged.\n\n";

function normalizeUserReference(mixed $value): ?string
{
    if ($value instanceof MongoDB\BSON\ObjectId) {
        return (string)$value;
    }
    if (is_scalar($value) && trim((string)$value) !== '') {
        return trim((string)$value);
    }
    return null;
}

// Build the user-to-tenant map. Existing explicit tenant membership is preserved;
// legacy users without one become the root of their own tenant, matching the
// confidentiality boundary enforced by the pre-migration user_id model.
$tenantByUserId = [];
$userMongoIds = [];
$usersMissingTenant = 0;
foreach ($users->find([], ['projection' => ['tenant_id' => 1]]) as $user) {
    $userId = (string)$user['_id'];
    $userMongoIds[$userId] = $user['_id'];
    $existingTenant = normalizeUserReference($user['tenant_id'] ?? null);
    $tenantId = $existingTenant ?? $userId;
    $tenantByUserId[$userId] = $tenantId;
    if ($existingTenant === null) {
        $usersMissingTenant++;
    }
}

echo str_pad('users missing tenant_id', 45) . $usersMissingTenant . "\n";
if ($apply && $usersMissingTenant > 0) {
    $modified = 0;
    foreach ($tenantByUserId as $userId => $tenantId) {
        $result = $users->updateOne(
            ['_id' => $userMongoIds[$userId], 'tenant_id' => ['$exists' => false]],
            ['$set' => ['tenant_id' => $tenantId, 'tenant_migrated_at' => new UTCDateTime()]]
        );
        $modified += $result->getModifiedCount();
    }
    echo '  modified: ' . $modified . "\n";
}

// Empty optional email addresses are removed so the partial unique email index
// cannot reject multiple users who did not supply an email address.
$emptyEmailCount = $users->countDocuments(['email' => '']);
echo str_pad('users with empty optional email', 45) . $emptyEmailCount . "\n";
if ($apply && $emptyEmailCount > 0) {
    $result = $users->updateMany(['email' => ''], ['$unset' => ['email' => true]]);
    echo '  modified: ' . $result->getModifiedCount() . "\n";
}

$businessCollections = [
    'inventory',
    'invoices',
    'orders',
    'quotations',
    'shipments',
    'projects',
    'journal_entries',
    'chart_of_accounts',
    'bir_forms',
    'fda_products',
    'payments',
    'conversations',
];

foreach ($businessCollections as $collectionName) {
    $collection = $db->selectCollection($collectionName);
    $missingFilter = ['tenant_id' => ['$exists' => false]];
    $missing = $collection->countDocuments($missingFilter);
    $owned = 0;
    $orphaned = 0;

    $cursor = $collection->find($missingFilter, ['projection' => ['user_id' => 1]]);
    foreach ($cursor as $document) {
        $ownerId = normalizeUserReference($document['user_id'] ?? null);
        if ($ownerId !== null && isset($tenantByUserId[$ownerId])) {
            $owned++;
        } else {
            $orphaned++;
        }
    }

    echo str_pad($collectionName . ' missing tenant_id', 45) . $missing . " (owned: {$owned}, review: {$orphaned})\n";

    if (!$apply || $missing === 0) {
        continue;
    }

    $modified = 0;
    $cursor = $collection->find($missingFilter, ['projection' => ['user_id' => 1]]);
    foreach ($cursor as $document) {
        $ownerId = normalizeUserReference($document['user_id'] ?? null);
        $hasOwner = $ownerId !== null && isset($tenantByUserId[$ownerId]);
        $tenantId = $hasOwner ? $tenantByUserId[$ownerId] : $rootTenantId;

        $set = [
            'tenant_id' => $tenantId,
            'tenant_migrated_at' => new UTCDateTime(),
        ];
        if (!$hasOwner) {
            $set['tenant_migration_review'] = true;
        }

        $result = $collection->updateOne(
            ['_id' => $document['_id'], 'tenant_id' => ['$exists' => false]],
            ['$set' => $set]
        );
        $modified += $result->getModifiedCount();
    }

    echo '  modified: ' . $modified . "\n";
}

$indexes = [
    'users' => [
        [['tenant_id' => 1], []],
        [['email' => 1], ['unique' => true, 'partialFilterExpression' => ['email' => ['$type' => 'string']]], 'email'],
    ],
    'inventory' => [
        [['tenant_id' => 1, 'name' => 1], []],
        [['tenant_id' => 1, 'barcode' => 1], []],
        [['tenant_id' => 1, 'date_added' => -1], []],
    ],
    'invoices' => [
        [['tenant_id' => 1, 'invoice_number' => 1], ['unique' => true], 'invoice_number'],
        [['tenant_id' => 1, 'date' => -1], []],
    ],
    'orders' => [
        [['tenant_id' => 1, 'order_number' => 1], []],
        [['tenant_id' => 1, 'date' => -1], []],
    ],
    'quotations' => [
        [['tenant_id' => 1, 'quote_number' => 1], []],
        [['tenant_id' => 1, 'date' => -1], []],
    ],
    'shipments' => [
        [['tenant_id' => 1, 'shipment_number' => 1], []],
    ],
    'projects' => [
        [['tenant_id' => 1, 'created_at' => -1], []],
    ],
    'journal_entries' => [
        [['tenant_id' => 1, 'entry_number' => 1], ['unique' => true], 'entry_number'],
        [['tenant_id' => 1, 'entry_date' => -1], []],
    ],
    'chart_of_accounts' => [
        [['tenant_id' => 1, 'account_code' => 1], ['unique' => true], 'account_code'],
    ],
    'bir_forms' => [
        [['tenant_id' => 1, 'created_at' => -1], []],
    ],
    'fda_products' => [
        [['tenant_id' => 1, 'expiry' => 1], []],
    ],
    'payments' => [
        [['tenant_id' => 1, 'payment_date' => -1], []],
    ],
    'invites' => [
        [['token' => 1], ['unique' => true]],
        [['tenant_id' => 1, 'inviter_id' => 1, 'created_at' => -1], []],
    ],
    'document_counters' => [
        [['tenant_id' => 1, 'sequence_key' => 1], []],
    ],
    'conversations' => [
        [['tenant_id' => 1, 'team_id' => 1, 'channel' => 1, 'created_at' => -1], []],
    ],
];

function duplicateTenantValues($collection, string $field): int
{
    $pipeline = [
        ['$match' => [
            'tenant_id' => ['$exists' => true],
            $field => ['$exists' => true, '$type' => 'string', '$ne' => ''],
        ]],
        ['$group' => [
            '_id' => ['tenant_id' => '$tenant_id', 'value' => '$' . $field],
            'count' => ['$sum' => 1],
        ]],
        ['$match' => ['count' => ['$gt' => 1]]],
        ['$count' => 'duplicates'],
    ];

    $result = $collection->aggregate($pipeline)->toArray();
    return isset($result[0]['duplicates']) ? (int)$result[0]['duplicates'] : 0;
}

$duplicateReport = [];
foreach ($indexes as $collectionName => $definitions) {
    foreach ($definitions as $definition) {
        $keys = $definition[0];
        $options = $definition[1];
        $uniqueField = $definition[2] ?? null;
        if (($options['unique'] ?? false) !== true || $uniqueField === null || !array_key_exists($uniqueField, $keys)) {
            continue;
        }
        $duplicates = duplicateTenantValues($db->selectCollection($collectionName), $uniqueField);
        if ($duplicates > 0) {
            $duplicateReport[$collectionName . '.' . $uniqueField] = $duplicates;
        }
    }
}

if ($duplicateReport !== []) {
    echo "\nDuplicate tenant-scoped values requiring manual review:\n";
    foreach ($duplicateReport as $field => $count) {
        echo "  {$field}: {$count} duplicate key groups\n";
    }
}

$exitCode = $duplicateReport === [] ? 0 : 2;
if ($apply) {
    echo "\nCreating tenant indexes...\n";
    foreach ($indexes as $collectionName => $definitions) {
        foreach ($definitions as $definition) {
            [$keys, $options] = $definition;
            $uniqueField = $definition[2] ?? null;
            $duplicateKey = $uniqueField !== null ? $collectionName . '.' . $uniqueField : null;
            if ($duplicateKey !== null && isset($duplicateReport[$duplicateKey])) {
                fwrite(STDERR, "  SKIPPED {$collectionName}: resolve duplicate {$uniqueField} values before creating the unique index\n");
                continue;
            }

            try {
                $name = $db->selectCollection($collectionName)->createIndex($keys, $options);
                echo "  {$collectionName}: {$name}\n";
            } catch (Throwable $e) {
                $exitCode = 2;
                fwrite(STDERR, "  WARNING {$collectionName}: {$e->getMessage()}\n");
            }
        }
    }
    echo "\nMigration applied. Review any records marked tenant_migration_review and resolve reported duplicates before release.\n";
} else {
    echo "\nDry run only. Take a database backup, then run: php scripts/migrate-tenant-scope.php --apply\n";
}

exit($exitCode);
