<?php

namespace App\Model;

use App\Service\DatabaseService;
use App\Service\DocumentSequenceService;
use App\Security\TenantScope;
use App\Model\Invoice;
use App\Model\Inventory;
use MongoDB\Collection;
use MongoDB\BSON\ObjectId;
use MongoDB\BSON\UTCDateTime;

/**
 * Order Model - Sales and Purchase Orders
 */
class Order
{
    private Collection $collection;

    public function __construct()
    {
        $db = DatabaseService::getInstance();
        $collectionName = $db->getCollectionName('orders');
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
            return $doc;
        } catch (\Exception $e) {
            return null;
        }
    }

    /**
     * Check if an order is 100% complete (fully paid)
     */
    public function isFullyPaid(array $order): bool
    {
        try {
            // For sales orders, check if paid amount equals total
            if (($order['type'] ?? '') === 'Sales' || ($order['type'] ?? '') === 'sales') {
                $total = (float)($order['total'] ?? 0);
                $paid = (float)($order['paid'] ?? 0);
                
                error_log("DEBUG: Checking if order is fully paid - Total: $total, Paid: $paid");
                
                return $paid >= $total && $total > 0;
            }
            
            // For purchase orders, check if fully received/paid
            if (($order['type'] ?? '') === 'Purchase' || ($order['type'] ?? '') === 'purchase') {
                // Purchase orders are considered complete if status is 'received' or 'delivered'
                $status = $order['status'] ?? '';
                return in_array($status, ['received', 'delivered', 'completed']);
            }
            
            return false;
        } catch (\Exception $e) {
            error_log("ERROR: Failed to check if order is fully paid: " . $e->getMessage());
            return false;
        }
    }

    /**
     * Get active orders (excluding 100% completed ones)
     */
    public function getActiveOrders(): array
    {
        try {
            $allOrders = $this->getAll();
            $activeOrders = [];
            
            foreach ($allOrders as $order) {
                if (!$this->isFullyPaid($order)) {
                    $activeOrders[] = $order;
                } else {
                    error_log("DEBUG: Excluding fully paid order from active list: " . (string)$order['_id']);
                }
            }
            
            error_log("DEBUG: Active orders count: " . count($activeOrders) . " (from " . count($allOrders) . " total)");
            
            return $activeOrders;
        } catch (\Exception $e) {
            error_log("ERROR: Failed to get active orders: " . $e->getMessage());
            return [];
        }
    }

    /**
     * Update order payment amount and check if fully paid
     */
    public function updatePayment(string $orderId, float $paymentAmount): bool
    {
        TenantScope::assertCanWrite();

        try {
            $order = $this->findById($orderId);
            if (!$order) {
                error_log("DEBUG: Order not found for payment update: $orderId");
                return false;
            }
            
            $currentPaid = (float)($order['paid'] ?? 0);
            $newPaid = $currentPaid + $paymentAmount;
            $total = (float)($order['total'] ?? 0);
            
            error_log("DEBUG: Updating payment for order $orderId - Current: $currentPaid, Adding: $paymentAmount, New: $newPaid, Total: $total");
            
            // Update the paid amount
            $success = $this->update($orderId, ['paid' => $newPaid]);
            
            if ($success) {
                // Check if order is now fully paid
                if ($newPaid >= $total && $total > 0) {
                    error_log("DEBUG: Order $orderId is now fully paid!");
                    
                    // Update status to completed
                    $this->updateStatus($orderId, 'completed');
                    error_log("DEBUG: Order $orderId status updated to 'completed'");
                }
            }
            
            return $success;
        } catch (\Exception $e) {
            error_log("ERROR: Failed to update payment for order $orderId: " . $e->getMessage());
            return false;
        }
    }

    /**
     * Reduce inventory quantities based on order items.
     *
     * Stock is decremented atomically and records are retained at zero quantity
     * for auditability. If any line cannot be fulfilled, earlier decrements are
     * restored and a RuntimeException prevents the order from being created.
     *
     * @throws \RuntimeException
     */
    public function reduceInventoryFromOrder(array $order): void
    {
        $inventoryModel = new Inventory();

        if (!isset($order['items']) || !is_array($order['items']) || $order['items'] === []) {
            return;
        }

        $adjustments = [];

        try {
            foreach ($order['items'] as $item) {
                if (!is_array($item)) {
                    continue;
                }

                $quantity = (float)($item['quantity'] ?? 0);
                if ($quantity <= 0) {
                    continue;
                }

                $inventoryItem = $this->resolveInventoryItemForOrderLine($inventoryModel, $item);
                if (!$inventoryItem || !isset($inventoryItem['_id'])) {
                    throw new \RuntimeException('Order references an inventory item that does not exist in this tenant');
                }

                $inventoryId = (string)$inventoryItem['_id'];
                if (!$inventoryModel->decrementQuantityIfAvailable($inventoryId, $quantity)) {
                    throw new \RuntimeException('Insufficient inventory stock for an ordered item');
                }

                $adjustments[] = [$inventoryId, $quantity];
            }
        } catch (\Throwable $e) {
            $this->restoreInventoryAdjustments($inventoryModel, $adjustments);
            if ($e instanceof \RuntimeException) {
                throw $e;
            }
            throw new \RuntimeException('Unable to reserve inventory for the order', 0, $e);
        }
    }

    /** Restore stock that was reserved before a failed order insert. */
    public function restoreInventoryFromOrder(array $order): void
    {
        $inventoryModel = new Inventory();
        $adjustments = [];

        foreach (($order['items'] ?? []) as $item) {
            if (!is_array($item)) {
                continue;
            }
            $quantity = (float)($item['quantity'] ?? 0);
            if ($quantity <= 0) {
                continue;
            }
            $inventoryItem = $this->resolveInventoryItemForOrderLine($inventoryModel, $item);
            if ($inventoryItem && isset($inventoryItem['_id'])) {
                $adjustments[] = [(string)$inventoryItem['_id'], $quantity];
            }
        }

        $this->restoreInventoryAdjustments($inventoryModel, $adjustments);
    }

    /** @param array<string,mixed> $item */
    private function resolveInventoryItemForOrderLine(Inventory $inventoryModel, array $item): ?array
    {
        if (!empty($item['product_id']) && is_scalar($item['product_id'])) {
            $inventoryItem = $inventoryModel->findById((string)$item['product_id']);
            if ($inventoryItem) {
                return $inventoryItem;
            }
        }

        if (!empty($item['barcode']) && is_scalar($item['barcode'])) {
            $inventoryItem = $inventoryModel->findByBarcode((string)$item['barcode']);
            if ($inventoryItem) {
                return $inventoryItem;
            }
        }

        if (!empty($item['description']) && is_scalar($item['description'])) {
            $description = (string)$item['description'];
            foreach ($inventoryModel->getAll() as $invItem) {
                if (($invItem['name'] ?? null) === $description || ($invItem['barcode'] ?? null) === $description) {
                    return $invItem;
                }
            }
        }

        return null;
    }

    /** @param list<array{0:string,1:float}> $adjustments */
    private function restoreInventoryAdjustments(Inventory $inventoryModel, array $adjustments): void
    {
        foreach (array_reverse($adjustments) as [$inventoryId, $quantity]) {
            if (!$inventoryModel->incrementQuantity($inventoryId, $quantity)) {
                error_log('Failed to restore reserved inventory quantity for item ' . $inventoryId);
            }
        }
    }

    public function generateOrderNumber(): string
    {
        $prefix = 'ORD-' . date('Ymd') . '-';
        return (new DocumentSequenceService())->nextFormatted($this->collection, 'order_number', $prefix, 4);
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
            if (!isset($data['order_number']) || trim((string)$data['order_number']) === '') {
                $data['order_number'] = $this->generateOrderNumber();
            }
            $data['created_at'] = new UTCDateTime();
            $data['updated_at'] = new UTCDateTime();
            if (!isset($data['date'])) {
                $data['date'] = new UTCDateTime();
            } else if (is_string($data['date'])) {
                $data['date'] = new UTCDateTime(strtotime($data['date']) * 1000);
            }

            $isSalesOrder = in_array(strtolower((string)($data['type'] ?? '')), ['sales'], true);
            if ($isSalesOrder) {
                $this->reduceInventoryFromOrder($data);
            }

            try {
                $result = $this->collection->insertOne($data);
            } catch (\Throwable $insertError) {
                if ($isSalesOrder) {
                    $this->restoreInventoryFromOrder($data);
                }
                throw $insertError;
            }

            return $result->getInsertedId()->__toString();
        } catch (\Exception $e) {
            error_log("Order create error: " . $e->getMessage());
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
            error_log("Order update error: " . $e->getMessage());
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

    public function updateStatus(string $id, string $status): bool
    {
        TenantScope::assertCanWrite();

        return $this->update($id, ['status' => $status]);
    }

    public function getStats(): array
    {
        try {
            $all = $this->getAll();
            $total = count($all);
            $salesOrders = array_filter($all, fn($o) => ($o['type'] ?? '') === 'Sales');
            $purchaseOrders = array_filter($all, fn($o) => ($o['type'] ?? '') === 'Purchase');
            
            return [
                'total' => $total,
                'sales_count' => count($salesOrders),
                'purchase_count' => count($purchaseOrders),
                'sales_value' => array_sum(array_map(fn($o) => (float)($o['total'] ?? 0), $salesOrders)),
                'purchase_value' => array_sum(array_map(fn($o) => (float)($o['total'] ?? 0), $purchaseOrders)),
                'total_value' => array_sum(array_map(fn($o) => (float)($o['total'] ?? 0), $all)),
                'pending' => count(array_filter($all, fn($o) => ($o['status'] ?? '') === 'pending')),
                'processing' => count(array_filter($all, fn($o) => ($o['status'] ?? '') === 'processing')),
                'shipped' => count(array_filter($all, fn($o) => in_array(($o['status'] ?? ''), ['shipped', 'delivered', 'received']))),
                'cancelled' => count(array_filter($all, fn($o) => ($o['status'] ?? '') === 'cancelled'))
            ];
        } catch (\Exception $e) {
            return [
                'total' => 0,
                'sales_count' => 0,
                'purchase_count' => 0,
                'sales_value' => 0,
                'purchase_value' => 0,
                'total_value' => 0,
                'pending' => 0,
                'processing' => 0,
                'shipped' => 0,
                'cancelled' => 0
            ];
        }
    }

    /**
     * Convert an order to an invoice
     * Returns the new invoice ID on success or null on failure
     */
    public function convertToInvoice(string $orderId): ?string
    {
        try {
            error_log("DEBUG: convertToInvoice called with orderId: $orderId");
            
            $order = $this->findById($orderId);
            if (!$order) {
                error_log("DEBUG: Order not found for conversion: $orderId");
                return null;
            }
            
            error_log("DEBUG: Found order: " . json_encode($order));

            // Prepare invoice data from order
            $invoiceModel = new Invoice();
            $invoiceNumber = $invoiceModel->generateInvoiceNumber();
            error_log("DEBUG: Generated invoice number: $invoiceNumber for order: $orderId");
            
            // Check if order is already paid
            $orderTotal = (float)($order['total'] ?? 0);
            $orderPaid = (float)($order['paid'] ?? 0);
            $isOrderPaid = $orderPaid >= $orderTotal && $orderTotal > 0;
            
            error_log("DEBUG: Order payment status - Total: $orderTotal, Paid: $orderPaid, Is Paid: $isOrderPaid");
            
            // Set invoice status based on order payment
            $invoiceStatus = 'draft';
            $invoicePaid = 0;
            $outstanding = $orderTotal;
            $paymentHistory = [];
            
            if ($isOrderPaid) {
                $invoiceStatus = 'paid';
                $invoicePaid = $orderPaid;
                $outstanding = 0;
                error_log("DEBUG: Order is already paid, setting invoice status to 'paid'");
                
                // Add payment history record for the paid amount
                $paymentHistory[] = [
                    'amount' => $orderPaid,
                    'payment_date' => $order['updated_at'] ?? date('Y-m-d H:i:s'),
                    'payment_method' => 'converted_from_order',
                    'reference' => 'Order conversion',
                    'notes' => "Payment transferred from order $orderId",
                    'recorded_by' => 'system',
                    'recorded_at' => date('Y-m-d H:i:s')
                ];
            } elseif ($orderPaid > 0) {
                $invoiceStatus = 'partial';
                $invoicePaid = $orderPaid;
                $outstanding = $orderTotal - $orderPaid;
                error_log("DEBUG: Order has partial payments, setting invoice status to 'partial'");
                
                // Add payment history record for partial payments
                $paymentHistory[] = [
                    'amount' => $orderPaid,
                    'payment_date' => $order['updated_at'] ?? date('Y-m-d H:i:s'),
                    'payment_method' => 'converted_from_order',
                    'reference' => 'Order conversion',
                    'notes' => "Partial payment transferred from order $orderId",
                    'recorded_by' => 'system',
                    'recorded_at' => date('Y-m-d H:i:s')
                ];
            }
            
            $invoiceData = [
                'invoice_number' => $invoiceNumber,
                'order_id' => $orderId,
                'customer' => $order['customer'] ?? '',
                'customer_email' => $order['customer_email'] ?? '',
                'customer_phone' => $order['customer_phone'] ?? '',
                'billing_address' => $order['billing_address'] ?? '',
                'shipping_address' => $order['shipping_address'] ?? '',
                'date' => date('Y-m-d'),
                'due_date' => date('Y-m-d', strtotime('+30 days')),
                'items' => $order['items'] ?? [],
                'subtotal' => $order['subtotal'] ?? 0,
                'tax_rate' => $order['tax_rate'] ?? 0,
                'tax_amount' => $order['tax_amount'] ?? 0,
                'total' => $orderTotal,
                'notes' => $order['notes'] ?? '',
                'status' => $invoiceStatus,
                'paid' => $invoicePaid,
                'outstanding' => $outstanding,
                'payment_history' => $paymentHistory
            ];
            
            error_log("DEBUG: Invoice data being created: " . json_encode($invoiceData));

            // Create invoice using Invoice model
            $invoiceId = $invoiceModel->create($invoiceData);
            error_log("DEBUG: Invoice created with ID: $invoiceId");

            if ($invoiceId) {
                // Inventory is reserved exactly once when the sales order is created.
                // Do not deduct it again during invoice conversion.
                $this->updateStatus($orderId, 'invoiced');
                error_log("DEBUG: Order status updated to 'invoiced'");
            }

            return $invoiceId;
        } catch (\Exception $e) {
            error_log("ERROR: Convert order to invoice exception: " . $e->getMessage());
            error_log("ERROR: Stack trace: " . $e->getTraceAsString());
            return null;
        } catch (\Error $e) {
            error_log("ERROR: Convert order to invoice fatal error: " . $e->getMessage());
            error_log("ERROR: Stack trace: " . $e->getTraceAsString());
            return null;
        }
    }

    /**
     * Get dashboard analytics using aggregation (efficient for large datasets)
     */
    public function getDashboardAnalytics(int $daysBack = 30): array
    {
        $userId = $_SESSION['user_id'] ?? null;
        if (!$userId) {
            return ['total_count' => 0, 'pending_count' => 0, 'by_type' => []];
        }

        $baseFilter = TenantScope::scopedFilter();

        // Single aggregation for order stats
        $pipeline = [];
        $pipeline[] = ['$match' => $baseFilter];
        $pipeline[] = ['$group' => [
            '_id' => null,
            'total_count' => ['$sum' => 1],
            'pending_count' => ['$sum' => ['$cond' => [['$eq' => ['$status', 'pending']], 1, 0]]]
        ]];

        $result = $this->collection->aggregate($pipeline)->toArray();
        $stats = !empty($result) ? (array)$result[0] : [];

        // Orders by type
        $typePipeline = [];
        $typePipeline[] = ['$match' => $baseFilter];
        $typePipeline[] = ['$group' => ['_id' => '$type', 'count' => ['$sum' => 1]]];

        $typeResult = $this->collection->aggregate($typePipeline)->toArray();
        $byType = [];
        foreach ($typeResult as $r) {
            if ($r['_id']) {
                $byType[$r['_id']] = (int)$r['count'];
            }
        }

        return [
            'total_count' => (int)($stats['total_count'] ?? 0),
            'pending_count' => (int)($stats['pending_count'] ?? 0),
            'by_type' => $byType
        ];
    }
}
