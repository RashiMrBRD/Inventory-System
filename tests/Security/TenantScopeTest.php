<?php

declare(strict_types=1);

namespace App\Tests\Security;

use App\Security\TenantScope;
use PHPUnit\Framework\TestCase;

final class TenantScopeTest extends TestCase
{
    protected function tearDown(): void
    {
        TenantScope::setUserResolverForTests(null);
        unset($_SESSION['user_id'], $_SESSION['access_level']);
    }

    public function testConstraintRestrictsToExplicitTenant(): void
    {
        self::assertSame(['tenant_id' => 'tenant-1'], TenantScope::constraintFor('tenant-1'));
    }

    public function testUnauthenticatedConstraintMatchesNoApplicationTenant(): void
    {
        $constraint = TenantScope::constraintFor(null);
        self::assertArrayHasKey('tenant_id', $constraint);
        self::assertNotSame('tenant-1', $constraint['tenant_id']);
    }

    public function testScopedFilterCannotBeOverriddenByCallerSuppliedTenantId(): void
    {
        $this->authenticateFixtureUser();

        $filter = TenantScope::scopedFilter(['tenant_id' => 'attacker', 'status' => 'active']);

        self::assertArrayHasKey('$and', $filter);
        self::assertSame(['status' => 'active'], $filter['$and'][0]);
        self::assertSame(['tenant_id' => 'tenant-1'], $filter['$and'][1]);
    }

    public function testDocumentAccessRequiresMatchingTenantWithoutAdminBypass(): void
    {
        $document = ['tenant_id' => 'tenant-1'];
        self::assertTrue(TenantScope::userCanAccessDocument($document, 'tenant-1'));
        self::assertFalse(TenantScope::userCanAccessDocument($document, 'tenant-2'));
    }

    public function testScopedIdFilterRejectsMalformedObjectIds(): void
    {
        $this->authenticateFixtureUser();

        $this->expectException(\InvalidArgumentException::class);
        TenantScope::scopedIdFilter('not-an-object-id');
    }

    public function testStampDocumentAddsAuthoritativeTenantAndCreatorAttribution(): void
    {
        $this->authenticateFixtureUser();

        $document = TenantScope::stampDocument([
            'tenant_id' => 'attacker',
            'user_id' => 'attacker',
            'name' => 'Example',
        ]);

        self::assertSame('tenant-1', $document['tenant_id']);
        self::assertSame('507f1f77bcf86cd799439011', $document['user_id']);
        self::assertSame('Example', $document['name']);
    }

    public function testViewerCannotWriteTenantBusinessDocuments(): void
    {
        $this->authenticateFixtureUser(['role' => 'viewer']);

        $this->expectException(\RuntimeException::class);
        TenantScope::stampDocument(['name' => 'Denied']);
    }

    public function testAdministrativeStatusComesFromResolvedUserRecord(): void
    {
        $this->authenticateFixtureUser(['access_level' => 'admin']);
        self::assertTrue(TenantScope::isAdmin());

        TenantScope::setUserResolverForTests(null);
        $this->authenticateFixtureUser(['access_level' => 'user']);
        self::assertFalse(TenantScope::isAdmin());
    }

    /** @param array<string,mixed> $overrides */
    private function authenticateFixtureUser(array $overrides = []): void
    {
        $_SESSION['user_id'] = '507f1f77bcf86cd799439011';

        $user = array_replace([
            '_id' => '507f1f77bcf86cd799439011',
            'tenant_id' => 'tenant-1',
            'access_level' => 'user',
            'role' => 'user',
        ], $overrides);

        TenantScope::setUserResolverForTests(static function (string $userId) use ($user): ?array {
            return $userId === '507f1f77bcf86cd799439011' ? $user : null;
        });
    }
}
