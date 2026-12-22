<?php

namespace App\Model;

use App\Service\DatabaseService;
use App\Service\DocumentSequenceService;
use App\Security\TenantScope;
use MongoDB\Collection;

class Shipment
{
    private Collection $collection;

    public function __construct()
    {
        $db = DatabaseService::getInstance();
        $collectionName = $db->getCollectionName('shipments');
        $this->collection = $db->getCollection($collectionName);
    }

    public function getAll(array $filter = [], array $options = []): array
    {
        // Get current user ID from session
        $userId = $_SESSION['user_id'] ?? null;
        if (!$userId) {
            return [];
        }

        // Check if user is admin
        $user = (new User())->findById($userId);
        $isAdmin = ($user['access_level'] ?? 'user') === 'admin';


        $options = array_merge([
            'sort' => ['createdAt' => -1],
            'limit' => 500
        ], $options);
        $cursor = $this->collection->find(TenantScope::scopedFilter($filter), $options);
        $out = [];
        foreach ($cursor as $doc) { $out[] = (array)$doc; }
        return $out;
    }

    /**
     * Search shipments by tracking number, customer, or status
     * This method searches shipments by tracking number, customer name, or status
     * 
     * @param string $query
     * @return array
     */
    public function search(string $query): array
    {
        $regex = new \MongoDB\BSON\Regex($query, 'i');
        
        $items = $this->collection->find(TenantScope::scopedFilter([
            '$or' => [
                ['shipment_number' => $regex],
                ['tracking_number' => $regex],
                ['customer_name' => $regex],
                ['destination_address' => $regex],
                ['status' => $regex]
            ]
        ]))->toArray();
        
        return array_map(function($item) {
            return (array)$item;
        }, $items);
    }

    public function create(array $data): array
    {
        // Get current user ID from session
        $userId = $_SESSION['user_id'] ?? null;
        if (!$userId) {
            throw new \Exception("User not authenticated");
        }

        $data = TenantScope::stampDocument($data);
        $data['createdAt'] = new \MongoDB\BSON\UTCDateTime();
        $data['updatedAt'] = new \MongoDB\BSON\UTCDateTime();

        $result = $this->collection->insertOne($data);

        if ($result->getInsertedCount() > 0) {
            $data['_id'] = $result->getInsertedId();
            return $data;
        }

        throw new \Exception('Failed to create shipment');
    }

    public function findById(string $id): ?array
    {
        try {
            $doc = $this->collection->findOne(TenantScope::scopedIdFilter($id));
            return $doc ? (array)$doc : null;
        } catch (\Exception $e) {
            return null;
        }
    }

    public function generateShipmentNumber(): string
    {
        $prefix = 'SHP-' . date('Y') . '-';
        return (new DocumentSequenceService())->nextFormatted($this->collection, 'shipment_number', $prefix, 5);
    }

    public function updateStatus(string $id, string $status, string $note = '', string $user = 'system'): bool
    {
        TenantScope::assertCanWrite();

        try {
            $statusEntry = [
                'status' => $status,
                'timestamp' => date('Y-m-d H:i:s'),
                'note' => $note,
                'user' => $user
            ];
            
            $result = $this->collection->updateOne(
                TenantScope::scopedIdFilter($id),
                [
                    '$set' => [
                        'status' => $status,
                        'updatedAt' => new \MongoDB\BSON\UTCDateTime()
                    ],
                    '$push' => ['status_history' => $statusEntry]
                ]
            );
            
            return $result->getModifiedCount() > 0;
        } catch (\Exception $e) {
            return false;
        }
    }

    public function update(string $id, array $data): bool
    {
        TenantScope::assertCanWrite();

        try {
            unset($data['_id'], $data['user_id'], $data['tenant_id']);
            $data['updatedAt'] = new \MongoDB\BSON\UTCDateTime();
            
            $result = $this->collection->updateOne(
                TenantScope::scopedIdFilter($id),
                ['$set' => $data]
            );
            
            return $result->getModifiedCount() > 0;
        } catch (\Exception $e) {
            return false;
        }
    }

    public function delete(string $id): bool
    {
        TenantScope::assertCanWrite();

        try {
            $result = $this->collection->deleteOne(TenantScope::scopedIdFilter($id));
            
            return $result->getDeletedCount() > 0;
        } catch (\Exception $e) {
            error_log("Delete shipment error: " . $e->getMessage());
            return false;
        }
    }

    /**
     * Get dashboard analytics using aggregation (efficient for large datasets)
     */
    public function getDashboardAnalytics(int $daysBack = 30): array
    {
        $userId = $_SESSION['user_id'] ?? null;
        if (!$userId) {
            return ['total_count' => 0, 'in_transit_count' => 0, 'by_status' => []];
        }

        $baseFilter = TenantScope::scopedFilter();

        // Single aggregation for shipment stats
        $pipeline = [];
        $pipeline[] = ['$match' => $baseFilter];
        $pipeline[] = ['$group' => [
            '_id' => null,
            'total_count' => ['$sum' => 1],
            'in_transit_count' => ['$sum' => ['$cond' => [['$eq' => ['$status', 'in_transit']], 1, 0]]]
        ]];

        $result = $this->collection->aggregate($pipeline)->toArray();
        $stats = !empty($result) ? (array)$result[0] : [];

        // Shipments by status
        $statusPipeline = [];
        $statusPipeline[] = ['$match' => $baseFilter];
        $statusPipeline[] = ['$group' => ['_id' => '$status', 'count' => ['$sum' => 1]]];

        $statusResult = $this->collection->aggregate($statusPipeline)->toArray();
        $byStatus = [];
        foreach ($statusResult as $r) {
            if ($r['_id']) {
                $byStatus[$r['_id']] = (int)$r['count'];
            }
        }

        return [
            'total_count' => (int)($stats['total_count'] ?? 0),
            'in_transit_count' => (int)($stats['in_transit_count'] ?? 0),
            'by_status' => $byStatus
        ];
    }
}
