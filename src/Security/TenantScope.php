<?php

declare(strict_types=1);

namespace App\Security;

use App\Model\User;
use Closure;
use InvalidArgumentException;
use MongoDB\BSON\ObjectId;
use RuntimeException;

/**
 * Central tenant-boundary query helpers for business collections.
 *
 * tenant_id identifies the organization/workspace that owns a record. user_id
 * remains attribution for the account that created or acted on that record.
 * Administrative status must never remove the tenant boundary.
 */
final class TenantScope
{
    private const NO_AUTHENTICATED_TENANT = '00000000-0000-4000-8000-000000000000';

    private static ?Closure $userResolverForTests = null;

    /** @var array<string,array<string,mixed>|null> */
    private static array $currentUsers = [];

    /**
     * Test seam used to avoid a database dependency in unit tests.
     *
     * @internal Not for application use; production resolution always reads the user record.
     */
    public static function setUserResolverForTests(?Closure $resolver): void
    {
        self::$userResolverForTests = $resolver;
        self::$currentUsers = [];
    }

    /** @return array<string,mixed> */
    public static function constraintFor(?string $tenantId): array
    {
        if ($tenantId === null || trim($tenantId) === '') {
            return ['tenant_id' => self::NO_AUTHENTICATED_TENANT];
        }

        return ['tenant_id' => $tenantId];
    }

    /** @return array<string,mixed> */
    public static function scopedFilter(array $filter = []): array
    {
        // Tenant ownership is authoritative and must never be supplied by a caller.
        // user_id remains creator attribution and may be used in explicit internal filters.
        unset($filter['tenant_id']);

        $constraint = self::constraintFor(self::currentTenantId());
        if ($filter === []) {
            return $constraint;
        }

        // $and avoids overwriting caller-controlled operators such as $or.
        return ['$and' => [$filter, $constraint]];
    }

    /** @return array<string,mixed> */
    public static function scopedIdFilter(string $id): array
    {
        if (preg_match('/^[a-f0-9]{24}$/i', $id) !== 1) {
            throw new InvalidArgumentException('Invalid document identifier');
        }

        return ['$and' => [
            ['_id' => new ObjectId($id)],
            self::constraintFor(self::currentTenantId()),
        ]];
    }

    /**
     * Add tenant ownership and creator attribution to a new business document.
     *
     * @param array<string,mixed> $document
     * @return array<string,mixed>
     */
    public static function stampDocument(array $document): array
    {
        self::assertCanWrite();

        $tenantId = self::currentTenantId();
        $userId = self::currentUserId();
        if ($tenantId === null || $userId === null) {
            throw new RuntimeException('User not authenticated');
        }

        $document['tenant_id'] = $tenantId;
        $document['user_id'] = $userId;
        return $document;
    }

    public static function canWrite(): bool
    {
        $user = self::currentUserRecord();
        if ($user === null) {
            return false;
        }

        if (($user['access_level'] ?? 'user') === 'admin' || ($user['role'] ?? 'user') === 'admin') {
            return true;
        }

        return !in_array((string)($user['role'] ?? 'user'), ['viewer', 'guest'], true);
    }

    public static function assertCanWrite(): void
    {
        if (!self::canWrite()) {
            throw new RuntimeException('The current role is read-only');
        }
    }

    /** @param array<string,mixed> $document */
    public static function userCanAccessDocument(array $document, ?string $tenantId): bool
    {
        if ($tenantId === null || trim($tenantId) === '') {
            return false;
        }

        return isset($document['tenant_id'])
            && is_scalar($document['tenant_id'])
            && hash_equals((string)$document['tenant_id'], $tenantId);
    }

    public static function currentUserId(): ?string
    {
        $userId = $_SESSION['user_id'] ?? null;
        return is_scalar($userId) && (string)$userId !== '' ? (string)$userId : null;
    }

    public static function currentTenantId(): ?string
    {
        $user = self::currentUserRecord();
        if ($user === null) {
            return null;
        }

        $tenantId = $user['tenant_id'] ?? null;
        if (is_scalar($tenantId) && (string)$tenantId !== '') {
            return (string)$tenantId;
        }

        // Legacy first-user records predate tenant_id. Their own id is the root tenant id.
        $userId = isset($user['_id']) ? (string)$user['_id'] : self::currentUserId();
        return $userId !== null && $userId !== '' ? $userId : null;
    }

    public static function isAdmin(): bool
    {
        $user = self::currentUserRecord();
        return $user !== null && (
            ($user['access_level'] ?? 'user') === 'admin'
            || ($user['role'] ?? 'user') === 'admin'
        );
    }

    /** @return array<string,mixed>|null */
    private static function currentUserRecord(): ?array
    {
        $userId = self::currentUserId();
        if ($userId === null) {
            return null;
        }

        if (self::$userResolverForTests !== null) {
            $resolved = (self::$userResolverForTests)($userId);
            return is_array($resolved) ? $resolved : null;
        }

        if (array_key_exists($userId, self::$currentUsers)) {
            return self::$currentUsers[$userId];
        }

        try {
            $found = (new User())->findById($userId);
            self::$currentUsers[$userId] = is_array($found) ? $found : null;
        } catch (\Throwable) {
            self::$currentUsers[$userId] = null;
        }

        return self::$currentUsers[$userId];
    }
}
