<?php

namespace App\Model;

use App\Service\DatabaseService;
use App\Service\DocumentSequenceService;
use App\Security\TenantScope;
use MongoDB\Collection;
use MongoDB\BSON\ObjectId;
use MongoDB\BSON\UTCDateTime;

/**
 * Quotation Model - Enterprise Features
 * Xero + QuickBooks + LedgerSMB parity
 */
class Quotation
{
    private Collection $collection;

    public function __construct()
    {
        $db = DatabaseService::getInstance();
        $collectionName = $db->getCollectionName('quotations');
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
            'sort' => ['date' => -1],
            'limit' => 500
        ], $options);
        $cursor = $this->collection->find(TenantScope::scopedFilter($filter), $options);
        $out = [];
        foreach ($cursor as $doc) {
            $doc = (array)$doc;
            // Convert MongoDB UTCDateTime objects to ISO string format
            if (isset($doc['date']) && $doc['date'] instanceof UTCDateTime) {
                $doc['date'] = $doc['date']->toDateTime()->format('Y-m-d');
            }
            if (isset($doc['created_at']) && $doc['created_at'] instanceof UTCDateTime) {
                $doc['created_at'] = $doc['created_at']->toDateTime()->format('Y-m-d H:i:s');
            }
            if (isset($doc['updated_at']) && $doc['updated_at'] instanceof UTCDateTime) {
                $doc['updated_at'] = $doc['updated_at']->toDateTime()->format('Y-m-d H:i:s');
            }
            if (isset($doc['valid_until']) && $doc['valid_until'] instanceof UTCDateTime) {
                $doc['valid_until'] = $doc['valid_until']->toDateTime()->format('Y-m-d');
            }
            $out[] = $doc;
        }
        return $out;
    }

    /**
     * Search quotations by quote number, customer, or status
     * This method searches quotations by quote number, customer name, or status
     * 
     * @param string $query
     * @return array
     */
    public function search(string $query): array
    {
        $regex = new \MongoDB\BSON\Regex($query, 'i');
        
        $items = $this->collection->find(TenantScope::scopedFilter([
            '$or' => [
                ['quote_number' => $regex],
                ['customer_name' => $regex],
                ['customer_email' => $regex],
                ['status' => $regex]
            ]
        ]))->toArray();
        
        $out = [];
        foreach ($items as $doc) {
            $doc = (array)$doc;
            // Convert MongoDB UTCDateTime objects to ISO string format
            if (isset($doc['date']) && $doc['date'] instanceof UTCDateTime) {
                $doc['date'] = $doc['date']->toDateTime()->format('Y-m-d');
            }
            if (isset($doc['created_at']) && $doc['created_at'] instanceof UTCDateTime) {
                $doc['created_at'] = $doc['created_at']->toDateTime()->format('Y-m-d H:i:s');
            }
            if (isset($doc['updated_at']) && $doc['updated_at'] instanceof UTCDateTime) {
                $doc['updated_at'] = $doc['updated_at']->toDateTime()->format('Y-m-d H:i:s');
            }
            if (isset($doc['valid_until']) && $doc['valid_until'] instanceof UTCDateTime) {
                $doc['valid_until'] = $doc['valid_until']->toDateTime()->format('Y-m-d');
            }
            $out[] = $doc;
        }
        
        return $out;
    }

    public function findById(string $id): ?array
    {
        try {
            $doc = $this->collection->findOne(TenantScope::scopedIdFilter($id));
            if (!$doc) return null;
            
            $doc = (array)$doc;
            // Convert MongoDB UTCDateTime objects to ISO string format
            if (isset($doc['date']) && $doc['date'] instanceof UTCDateTime) {
                $doc['date'] = $doc['date']->toDateTime()->format('Y-m-d');
            }
            if (isset($doc['created_at']) && $doc['created_at'] instanceof UTCDateTime) {
                $doc['created_at'] = $doc['created_at']->toDateTime()->format('Y-m-d H:i:s');
            }
            if (isset($doc['updated_at']) && $doc['updated_at'] instanceof UTCDateTime) {
                $doc['updated_at'] = $doc['updated_at']->toDateTime()->format('Y-m-d H:i:s');
            }
            if (isset($doc['valid_until']) && $doc['valid_until'] instanceof UTCDateTime) {
                $doc['valid_until'] = $doc['valid_until']->toDateTime()->format('Y-m-d');
            }
            return $doc;
        } catch (\Exception $e) {
            return null;
        }
    }

    public function create(array $data): ?string
    {
        try {
            // Get current user ID from session
            $userId = $_SESSION['user_id'] ?? null;
            if (!$userId) {
                throw new \Exception("User not authenticated");
            }

            $data = TenantScope::stampDocument($data);
            if (!isset($data['quote_number']) || trim((string)$data['quote_number']) === '') {
                $data['quote_number'] = $this->generateQuoteNumber();
            }
            $data['created_at'] = new UTCDateTime();
            $data['updated_at'] = new UTCDateTime();
            if (!isset($data['date'])) {
                $data['date'] = new UTCDateTime();
            } else if (is_string($data['date'])) {
                $data['date'] = new UTCDateTime(strtotime($data['date']) * 1000);
            }
            if (!isset($data['valid_until']) && isset($data['validity_days'])) {
                $validityDays = (int)$data['validity_days'];
                $data['valid_until'] = new UTCDateTime((time() + $validityDays * 86400) * 1000);
            }
            $result = $this->collection->insertOne($data);
            return $result->getInsertedId()->__toString();
        } catch (\Exception $e) {
            error_log("Quotation create error: " . $e->getMessage());
            return null;
        }
    }

    public function update(string $id, array $data): bool
    {
        TenantScope::assertCanWrite();

        try {
            unset($data['_id'], $data['user_id'], $data['tenant_id']);
            $data['updated_at'] = new UTCDateTime();
            $result = $this->collection->updateOne(
                TenantScope::scopedIdFilter($id),
                ['$set' => $data]
            );
            return $result->getModifiedCount() > 0 || $result->getMatchedCount() > 0;
        } catch (\Exception $e) {
            error_log("Quotation update error: " . $e->getMessage());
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
            return false;
        }
    }

    public function getStats(): array
    {
        try {
            $all = $this->getAll();
            $total = count($all);
            $totalValue = array_sum(array_column($all, 'total'));
            $pending = count(array_filter($all, fn($q) => ($q['status'] ?? '') === 'pending'));
            $approved = count(array_filter($all, fn($q) => ($q['status'] ?? '') === 'approved'));
            $rejected = count(array_filter($all, fn($q) => ($q['status'] ?? '') === 'rejected'));
            $converted = count(array_filter($all, fn($q) => ($q['status'] ?? '') === 'converted'));
            $expired = count(array_filter($all, function($q) {
                if (!isset($q['valid_until'])) return false;
                $validUntil = is_object($q['valid_until']) ? $q['valid_until']->toDateTime()->getTimestamp() : strtotime($q['valid_until']);
                return $validUntil < time();
            }));

            return [
                'total' => $total,
                'total_value' => $totalValue,
                'pending' => $pending,
                'approved' => $approved,
                'rejected' => $rejected,
                'converted' => $converted,
                'expired' => $expired
            ];
        } catch (\Exception $e) {
            return [
                'total' => 0,
                'total_value' => 0,
                'pending' => 0,
                'approved' => 0,
                'rejected' => 0,
                'converted' => 0,
                'expired' => 0
            ];
        }
    }

    public function generateQuoteNumber(): string
    {
        $prefix = 'QT-' . date('Ymd') . '-';
        return (new DocumentSequenceService())->nextFormatted($this->collection, 'quote_number', $prefix, 4);
    }

    public function updateStatus(string $id, string $status): bool
    {
        TenantScope::assertCanWrite();

        return $this->update($id, ['status' => $status]);
    }

    public function convertToOrder(string $id): ?array
    {
        try {
            $quote = $this->findById($id);
            if (!$quote) return null;

            // Create a Sales order based on the quotation so it appears in orders.php
            $orderModel = new Order();

            $orderNumber = $orderModel->generateOrderNumber();
            $items = $quote['items'] ?? [];

            // Use quotation financials when available
            $subtotal = isset($quote['subtotal']) ? (float)$quote['subtotal'] : 0;
            $tax = isset($quote['tax']) ? (float)$quote['tax'] : 0;
            $total = isset($quote['total']) ? (float)$quote['total'] : ($subtotal + $tax);

            $discountPercent = isset($quote['discount_percent']) ? (float)$quote['discount_percent'] : 0;
            $discountAmount = isset($quote['discount_amount']) ? (float)$quote['discount_amount'] : 0;
            $taxRate = isset($quote['tax_rate']) ? (float)$quote['tax_rate'] : 0;

            $orderData = [
                'order_number' => $orderNumber,
                'type' => 'Sales',
                'customer' => $quote['customer'] ?? '',
                'date' => $quote['date'] ?? date('Y-m-d'),
                'status' => 'pending',
                'items' => $items,
                'subtotal' => $subtotal,
                'tax_rate' => $taxRate,
                'tax' => $tax,
                'discount_percent' => $discountPercent,
                'discount_amount' => $discountAmount,
                'total' => $total,
                'payment_terms' => $quote['payment_terms'] ?? 'Net 30',
                'reference' => $quote['quote_number'] ?? '',
                'notes' => $quote['notes'] ?? '',
                'email' => $quote['customer_email'] ?? '',
                'phone' => $quote['customer_phone'] ?? '',
                'company' => $quote['customer_company'] ?? '',
                'currency' => $quote['currency'] ?? null,
                'quote_id' => $id,
            ];

            $orderId = $orderModel->create($orderData);
            if (!$orderId) {
                return null;
            }

            // Best-effort: mark quotation as converted after order is created
            $this->updateStatus($id, 'converted');

            return [
                'order_id' => $orderId,
                'order_number' => $orderNumber,
                'type' => 'Sales',
                'customer' => $orderData['customer'],
                'total' => $total,
            ];
        } catch (\Exception $e) {
            return null;
        }
    }

    /**
     * Get dashboard analytics using aggregation (efficient for large datasets)
     * @param int $daysBack Number of days for trend calculation
     * @return array
     */
    public function getDashboardAnalytics(int $daysBack = 30): array
    {
        $userId = $_SESSION['user_id'] ?? null;
        if (!$userId) {
            return $this->emptyDashboardResult();
        }

        $baseFilter = TenantScope::scopedFilter();

        // Single aggregation for all quotation stats
        $pipeline = [];
        $pipeline[] = ['$match' => $baseFilter];
        $pipeline[] = ['$group' => [
            '_id' => null,
            'total_count' => ['$sum' => 1],
            'approved_count' => ['$sum' => ['$cond' => [['$eq' => ['$status', 'approved']], 1, 0]]],
            'pending_count' => ['$sum' => ['$cond' => [['$eq' => ['$status', 'pending']], 1, 0]]],
            'converted_count' => ['$sum' => ['$cond' => [['$eq' => ['$status', 'converted']], 1, 0]]],
            'total_value' => ['$sum' => ['$toDouble' => '$total']]
        ]];

        $result = $this->collection->aggregate($pipeline)->toArray();
        $stats = !empty($result) ? (array)$result[0] : [];

        $totalCount = (int)($stats['total_count'] ?? 0);
        $approvedCount = (int)($stats['approved_count'] ?? 0);
        $pendingCount = (int)($stats['pending_count'] ?? 0);
        $convertedCount = (int)($stats['converted_count'] ?? 0);

        // Current period counts
        $startTs = strtotime('-' . max(1, $daysBack - 1) . ' days 00:00:00');
        $start = new UTCDateTime($startTs * 1000);

        $periodFilter = $baseFilter;
        $periodFilter['created_at'] = ['$gte' => $start];

        $periodPipeline = [];
        $periodPipeline[] = ['$match' => $periodFilter];
        $periodPipeline[] = ['$group' => [
            '_id' => null,
            'count' => ['$sum' => 1],
            'approved' => ['$sum' => ['$cond' => [['$eq' => ['$status', 'approved']], 1, 0]]]
        ]];

        $periodResult = $this->collection->aggregate($periodPipeline)->toArray();
        $quotationsInPeriod = !empty($periodResult) ? (int)$periodResult[0]->count : 0;
        $approvedInPeriod = !empty($periodResult) ? (int)$periodResult[0]->approved : 0;

        // Previous period
        $prevStartTs = strtotime('-' . ($daysBack * 2) . ' days 00:00:00');
        $prevStart = new UTCDateTime($prevStartTs * 1000);
        $prevEnd = $start;

        $prevFilter = $baseFilter;
        $prevFilter['created_at'] = ['$gte' => $prevStart, '$lt' => $prevEnd];

        $prevPipeline = [];
        $prevPipeline[] = ['$match' => $prevFilter];
        $prevPipeline[] = ['$group' => [
            '_id' => null,
            'count' => ['$sum' => 1],
            'approved' => ['$sum' => ['$cond' => [['$eq' => ['$status', 'approved']], 1, 0]]]
        ]];

        $prevResult = $this->collection->aggregate($prevPipeline)->toArray();
        $prevQuotationCount = !empty($prevResult) ? (int)$prevResult[0]->count : 0;
        $prevApprovedCount = !empty($prevResult) ? (int)$prevResult[0]->approved : 0;

        // Calculate conversion rate and trend
        $conversionRate = $totalCount > 0 ? round(($approvedCount / $totalCount) * 100, 1) : 0;
        $prevConversionRate = $prevQuotationCount > 0 ? round(($prevApprovedCount / $prevQuotationCount) * 100, 1) : 0;
        $conversionTrend = $prevConversionRate > 0 
            ? round((($conversionRate - $prevConversionRate) / $prevConversionRate) * 100, 1)
            : 0;

        return [
            'total_count' => $totalCount,
            'approved_count' => $approvedCount,
            'pending_count' => $pendingCount,
            'converted_count' => $convertedCount,
            'total_value' => (float)($stats['total_value'] ?? 0),
            'quotations_in_period' => $quotationsInPeriod,
            'approved_in_period' => $approvedInPeriod,
            'conversion_rate' => $conversionRate,
            'conversion_trend' => $conversionTrend
        ];
    }

    private function emptyDashboardResult(): array
    {
        return [
            'total_count' => 0,
            'approved_count' => 0,
            'pending_count' => 0,
            'converted_count' => 0,
            'total_value' => 0,
            'quotations_in_period' => 0,
            'approved_in_period' => 0,
            'conversion_rate' => 0,
            'conversion_trend' => 0
        ];
    }
}
