<?php
/**
 * MongoDB Setup Script (non-destructive)
 *
 * Creates the indexes the application expects and verifies connectivity.
 * Safe to run repeatedly from the CLI or a browser:
 *
 *   php scripts/setup_mongodb.php
 *   http://localhost/inventory/scripts/setup_mongodb
 *
 * This script never drops collections and never creates users. The
 * administrator account is created through the application's first-run
 * registration screen instead. Optional demo inventory rows are inserted
 * only when explicitly requested with --demo (CLI) or ?demo=1 (browser)
 * and only while the inventory collection is still empty.
 */

require_once __DIR__ . '/../vendor/autoload.php';

use App\Service\DatabaseService;

$isCli = PHP_SAPI === 'cli';
$nl = $isCli ? "\n" : "<br>\n";

if (!$isCli) {
    header('Content-Type: text/html; charset=UTF-8');
    echo '<!DOCTYPE html><html><head><meta charset="UTF-8"><title>MongoDB Setup</title></head><body><pre style="font-family:monospace">';
}

$out = static function (string $message) use ($nl): void {
    echo $message . $nl;
};

try {
    $db = DatabaseService::getInstance();
    $databaseName = getenv('MONGODB_DATABASE') ?: 'inventory_system';

    $out('Connected to MongoDB database "' . $databaseName . '".');
    $out('Creating indexes (existing indexes are kept as-is)...');

    /**
     * Index definitions mirrored from container/docker/mongodb/init-mongo.js
     * so manual deployments end up with the same schema shape as Docker.
     */
    $indexPlans = [
        'users' => [
            [['username' => 1], ['unique' => true]],
            [['email' => 1], ['unique' => true, 'partialFilterExpression' => ['email' => ['$type' => 'string']]]],
            [['tenant_id' => 1], []],
        ],
        'inventory' => [
            [['tenant_id' => 1, 'name' => 1], []],
            [['tenant_id' => 1, 'barcode' => 1], []],
            [['tenant_id' => 1, 'date_added' => -1], []],
        ],
        'invoices' => [
            [['tenant_id' => 1, 'invoice_number' => 1], ['unique' => true]],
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
            [['tenant_id' => 1, 'entry_number' => 1], ['unique' => true]],
            [['tenant_id' => 1, 'entry_date' => -1], []],
        ],
        'chart_of_accounts' => [
            [['tenant_id' => 1, 'account_code' => 1], ['unique' => true]],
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
        'notifications' => [
            [['user_id' => 1, 'created_at' => -1], []],
            [['user_id' => 1, 'read' => 1, 'created_at' => -1], []],
        ],
        'user_sessions' => [
            [['session_id' => 1], ['unique' => true]],
            [['user_id' => 1, 'last_activity' => -1], []],
        ],
        'rate_limits' => [
            [['expires_at' => 1], ['expireAfterSeconds' => 0]],
        ],
    ];

    $database = $db->getDatabase();

    $created = 0;
    $failed = 0;
    foreach ($indexPlans as $collectionName => $indexes) {
        $collection = $database->selectCollection($collectionName);
        foreach ($indexes as [$keys, $options]) {
            try {
                $collection->createIndex($keys, $options);
                $created++;
            } catch (Exception $indexError) {
                $failed++;
                $out('  warning: index on ' . $collectionName . ' failed: ' . $indexError->getMessage());
            }
        }
    }

    $out('Index creation complete: ' . $created . ' definitions applied' . ($failed > 0 ? ', ' . $failed . ' failed' : '') . '.');

    // Optional demo data: explicit opt-in only, never overwrite existing rows.
    $demoRequested = $isCli
        ? in_array('--demo', $argv ?? [], true)
        : (isset($_GET['demo']) && $_GET['demo'] === '1');

    if ($demoRequested) {
        $inventory = $database->selectCollection('inventory');
        $existing = $inventory->countDocuments([]);
        if ($existing > 0) {
            $out('Demo data skipped: the inventory collection already contains ' . $existing . ' document(s).');
        } else {
            $inventory->insertMany([
                [
                    'barcode' => '1090912',
                    'name' => 'Milo 300g',
                    'type' => 'Packed Goods',
                    'lifespan' => '2 to 10 years',
                    'quantity' => 20,
                    'date_added' => new MongoDB\BSON\UTCDateTime(strtotime('2025-10-18') * 1000),
                ],
                [
                    'barcode' => '12345678',
                    'name' => 'Alaska 200g',
                    'type' => 'Packed Goods',
                    'lifespan' => '2 to 10 years',
                    'quantity' => 1,
                    'date_added' => new MongoDB\BSON\UTCDateTime(strtotime('2025-10-08') * 1000),
                ],
                [
                    'barcode' => '11223344',
                    'name' => 'Oranges',
                    'type' => 'Fruits',
                    'lifespan' => '1 week',
                    'quantity' => 5,
                    'date_added' => new MongoDB\BSON\UTCDateTime(strtotime('2025-10-02') * 1000),
                ],
            ]);
            $out('Demo inventory rows inserted.');
        }
    }

    $out('');
    $out('Setup finished. No application users were created by this script.');
    $out('Open the application in your browser and complete first-run registration to create the administrator account.');
} catch (Exception $e) {
    http_response_code(500);
    $out('Error setting up MongoDB: ' . $e->getMessage());
    if (!$isCli) {
        echo '</pre></body></html>';
    }
    exit(1);
}

if (!$isCli) {
    echo '</pre></body></html>';
}
