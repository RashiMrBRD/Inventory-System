<?php

declare(strict_types=1);

namespace App\Service;

use App\Security\TenantScope;
use MongoDB\Collection;
use MongoDB\Operation\FindOneAndUpdate;
use RuntimeException;
use Throwable;

/**
 * Atomic tenant-scoped sequences for user-visible business document numbers.
 */
final class DocumentSequenceService
{
    private Collection $counters;

    public function __construct()
    {
        $db = DatabaseService::getInstance();
        $this->counters = $db->getCollection('document_counters');
    }

    /**
     * Return the next formatted number for a tenant-scoped collection field.
     *
     * Existing rows are scanned only while initializing the atomic counter. This
     * preserves continuity for migrated deployments without relying on a racy
     * count-then-insert sequence for normal operation.
     */
    public function nextFormatted(Collection $collection, string $field, string $prefix, int $padLength): string
    {
        if ($padLength < 1 || $padLength > 12) {
            throw new RuntimeException('Invalid sequence padding');
        }

        $tenantId = TenantScope::currentTenantId();
        if ($tenantId === null || $tenantId === '') {
            throw new RuntimeException('User not authenticated');
        }

        $sequenceKey = $field . '|' . $prefix;
        $sequence = $this->next($collection, $field, $prefix, $tenantId, $sequenceKey);

        return $prefix . str_pad((string)$sequence, $padLength, '0', STR_PAD_LEFT);
    }

    private function next(Collection $collection, string $field, string $prefix, string $tenantId, string $sequenceKey): int
    {
        $counterId = hash('sha256', $tenantId . '|' . $sequenceKey);
        $maxExisting = $this->scanMaxNumericSuffix($collection, $field, $prefix);
        $initial = $maxExisting + 1;

        try {
            $this->counters->insertOne([
                '_id' => $counterId,
                'tenant_id' => $tenantId,
                'sequence_key' => $sequenceKey,
                'sequence' => $initial,
                'created_at' => new \MongoDB\BSON\UTCDateTime(),
                'updated_at' => new \MongoDB\BSON\UTCDateTime(),
            ]);

            return $initial;
        } catch (Throwable $e) {
            if (!$this->isDuplicateKey($e)) {
                throw $e;
            }
        }

        $counter = $this->counters->findOneAndUpdate(
            ['_id' => $counterId, 'tenant_id' => $tenantId],
            [
                '$inc' => ['sequence' => 1],
                '$set' => ['updated_at' => new \MongoDB\BSON\UTCDateTime()],
            ],
            [
                'upsert' => false,
                'returnDocument' => FindOneAndUpdate::RETURN_TYPE_AFTER,
                'typeMap' => ['root' => 'array', 'document' => 'array'],
            ]
        );

        if (!is_array($counter) || !isset($counter['sequence'])) {
            throw new RuntimeException('Unable to allocate document sequence');
        }

        return (int)$counter['sequence'];
    }

    private function scanMaxNumericSuffix(Collection $collection, string $field, string $prefix): int
    {
        $regex = new \MongoDB\BSON\Regex('^' . preg_quote($prefix, '/'));
        $rows = $collection->find(
            TenantScope::scopedFilter([$field => $regex]),
            ['projection' => [$field => 1], 'limit' => 10000]
        );

        $max = 0;
        foreach ($rows as $row) {
            $value = is_array($row) ? ($row[$field] ?? '') : '';
            if (is_scalar($value) && preg_match('/(\d+)$/', (string)$value, $matches) === 1) {
                $max = max($max, (int)$matches[1]);
            }
        }

        return $max;
    }

    private function isDuplicateKey(Throwable $e): bool
    {
        return $e->getCode() === 11000 || str_contains(strtolower($e->getMessage()), 'duplicate key');
    }
}
