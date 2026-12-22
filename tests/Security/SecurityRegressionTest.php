<?php

declare(strict_types=1);

namespace App\Tests\Security;

use PHPUnit\Framework\TestCase;

final class SecurityRegressionTest extends TestCase
{
    public function testCredentialVerificationHasNoPlaintextPasswordFallback(): void
    {
        $source = $this->source('src/Model/User.php');

        self::assertStringContainsString('password_verify', $source);
        self::assertDoesNotMatchRegularExpression(
            '/\$user\[\'password\'\]\s*={2,3}\s*\$password|\$password\s*={2,3}\s*\$user\[\'password\'\]/',
            $source
        );
    }

    public function testUserModelDoesNotInferPasswordHashingFromPasswordLength(): void
    {
        $source = $this->source('src/Model/User.php');

        self::assertStringNotContainsString("strlen(\$userData['password']) < 60", $source);
        self::assertStringContainsString('password_get_info', $source);
    }

    public function testAuthenticationRegeneratesSessionIdentifierAndEnforcesIdleTimeout(): void
    {
        $source = $this->source('src/Controller/AuthController.php');

        self::assertStringContainsString('session_regenerate_id(true)', $source);
        self::assertMatchesRegularExpression('/function\s+isLoggedIn[\s\S]{0,500}checkSessionTimeout\s*\(/', $source);
        self::assertStringContainsString('isSessionActive', $source);
        self::assertStringContainsString("(\$appConfig['session']['lifetime'] ?? 120) * 60", $source);
    }

    public function testLoginEndpointRateLimitsPasswordAttempts(): void
    {
        $source = $this->source('public/core/auth/login.php');

        self::assertStringContainsString("'auth.login'", $source);
    }

    public function testUpdateEndpointsDoNotContainCommittedGitHubTokensOrUnsafeArchiveExtraction(): void
    {
        $checkUpdates = $this->source('public/core/api/check-updates.php');
        $processUpdate = $this->source('public/core/api/process-update.php');

        self::assertStringNotContainsString('github_pat_', $checkUpdates);
        self::assertStringNotContainsString('extractTo(', $processUpdate);
    }

    public function testApiEndpointsDoNotEmitWildcardCors(): void
    {
        $htaccess = $this->source('api/.htaccess');

        self::assertStringNotContainsString('Access-Control-Allow-Origin "*"', $htaccess);
        self::assertStringNotContainsString("Access-Control-Allow-Origin '*'", $htaccess);

        foreach (glob(dirname(__DIR__, 2) . '/public/api/*.php') ?: [] as $file) {
            $source = file_get_contents($file);
            self::assertIsString($source);
            self::assertStringNotContainsString('Access-Control-Allow-Origin: *', $source, basename($file));
        }
    }

    public function testAuthenticationChecksUseControllerTimeoutLogicRatherThanRawSessionPresence(): void
    {
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(dirname(__DIR__, 2) . '/public', \FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            if (!$file instanceof \SplFileInfo || $file->getExtension() !== 'php') {
                continue;
            }
            $source = file_get_contents($file->getPathname());
            self::assertIsString($source);
            self::assertDoesNotMatchRegularExpression(
                '/if\s*\(\s*!isset\(\s*\$_SESSION\[(?:\'|")user_id(?:\'|")\]\s*\)\s*\)/',
                $source,
                $file->getPathname()
            );
        }
    }

    public function testInvoiceApiRequiresAuthentication(): void
    {
        $source = $this->source('public/api/invoices.php');

        self::assertStringContainsString('AuthController', $source);
        self::assertStringContainsString('Unauthorized', $source);
    }

    public function testEveryPublicApiEndpointRequiresAnAuthenticatedSession(): void
    {
        foreach (glob(dirname(__DIR__, 2) . '/public/api/*.php') ?: [] as $path) {
            $source = file_get_contents($path);
            self::assertIsString($source);
            $hasSessionGuard = str_contains($source, '$_SESSION[\'user_id\']') || str_contains($source, '$_SESSION["user_id"]');
            self::assertTrue(
                $hasSessionGuard || str_contains($source, 'AuthController'),
                basename($path) . ' does not contain an authentication guard'
            );
        }
    }

    public function testStateChangingApiEndpointsRequireCsrfValidation(): void
    {
        foreach ([
            'public/api/bir-forms.php',
            'public/api/delete-attachment.php',
            'public/api/ewallet.php',
            'public/api/inventory_notifications.php',
            'public/api/invites.php',
            'public/api/invoices.php',
            'public/api/notifications.php',
            'public/api/orders.php',
            'public/api/payment_methods.php',
            'public/api/projects.php',
            'public/api/quotations.php',
            'public/api/record_payment.php',
            'public/api/save_invoice.php',
            'public/api/save_quotation.php',
            'public/api/send_invoice_email.php',
            'public/api/shipments.php',
            'public/api/terminate-sessions.php',
            'public/api/upload-attachment.php',
        ] as $file) {
            $source = $this->source($file);
            self::assertStringContainsString('CsrfHelper::validateRequest()', $source, $file);
        }
    }

    public function testMockPaymentIntegrationsAreDisabledUnlessExplicitlyEnabled(): void
    {
        foreach (['public/api/ewallet.php', 'public/api/payment_methods.php'] as $file) {
            $source = $this->source($file);
            self::assertStringContainsString('PAYMENT_SANDBOX_ENABLED', $source, $file);
            self::assertStringContainsString('http_response_code(503)', $source, $file);
        }
    }

    public function testInventoryDeletionRequiresPostAndCsrf(): void
    {
        $source = $this->source('public/fragments/forms/delete_item.php');
        self::assertStringContainsString("\$_SERVER['REQUEST_METHOD'] !== 'POST'", $source);
        self::assertStringContainsString('CsrfHelper::validateRequest()', $source);

        $list = $this->source('public/core/modules/inventory-list.php');
        self::assertStringContainsString("method: 'POST'", $list);
        self::assertStringNotContainsString('window.location.href = `delete_item?id=', $list);
    }

    public function testInventoryAjaxRenderingDoesNotEmbedUnescapedItemDataInHtmlOrHandlers(): void
    {
        $source = $this->source('public/core/modules/inventory-list.php');
        self::assertStringContainsString('function escapeHtml(', $source);
        self::assertStringContainsString('js-delete-item', $source);
        self::assertStringNotContainsString('onclick="deleteItem(\'${item.id}\'', $source);
        self::assertStringNotContainsString('${item.name}</div>', $source);
    }

    public function testBusinessDocumentNumbersUseAtomicTenantScopedSequences(): void
    {
        $service = $this->source('src/Service/DocumentSequenceService.php');
        self::assertStringContainsString('findOneAndUpdate', $service);
        self::assertStringContainsString('TenantScope::currentTenantId()', $service);
        self::assertStringContainsString('scanMaxNumericSuffix', $service);

        foreach ([
            'src/Model/Invoice.php' => 'generateInvoiceNumber',
            'src/Model/Order.php' => 'generateOrderNumber',
            'src/Model/Shipment.php' => 'generateShipmentNumber',
            'src/Model/Quotation.php' => 'generateQuoteNumber',
            'src/Model/Project.php' => 'generateProjectId',
        ] as $file => $method) {
            $source = $this->source($file);
            self::assertStringContainsString($method, $source, $file);
            self::assertStringContainsString('DocumentSequenceService', $source, $file);
        }

        self::assertStringNotContainsString('str_pad(rand(1, 9999)', $this->source('src/Model/Quotation.php'));
        self::assertStringNotContainsString('str_pad(rand(1, 9999)', $this->source('public/api/projects.php'));
    }

    public function testInventoryStockIsDeductedExactlyOnceAndZeroQuantityRecordsAreRetained(): void
    {
        $inventory = $this->source('src/Model/Inventory.php');
        self::assertStringContainsString('decrementQuantityIfAvailable', $inventory);
        self::assertStringContainsString("\$filter['quantity'] = ['\$gte' => \$quantity];", $inventory);
        self::assertStringContainsString('incrementQuantity', $inventory);

        $order = $this->source('src/Model/Order.php');
        self::assertStringContainsString('restoreInventoryFromOrder', $order);
        self::assertStringNotContainsString('$inventoryModel->delete($inventoryId)', $order);
        self::assertStringNotContainsString('Quotation converted to invoice, reducing inventory quantities', $order);

        $shipments = $this->source('public/api/shipments.php');
        self::assertStringNotContainsString('removeInventoryItemsFromOrder', $shipments);
    }

    public function testBirServiceDoesNotFabricateFinancialOrPayeeData(): void
    {
        $source = $this->source('src/Service/BIRService.php');
        foreach (['Sample Vendor Corporation', 'Return sample data', '5000000', '3000000', '80000', '$grossIncome * 0.15', 'generateContainerNumber', 'Form successfully submitted to eFPS', 'mt_rand'] as $fabrication) {
            self::assertStringNotContainsString($fabrication, $source);
        }
    }

    public function testDirectFinancialAggregationsAreTenantScoped(): void
    {
        foreach (['src/Service/BIRService.php', 'public/api/financial-statements.php'] as $file) {
            $source = $this->source($file);
            self::assertStringContainsString('TenantScope::scopedFilter', $source, $file);
        }
    }

    public function testAdministrativeAuthorizationIsReadFromCurrentUserRecord(): void
    {
        $tenantScope = $this->source('src/Security/TenantScope.php');
        self::assertStringNotContainsString("SESSION['access_level']", $tenantScope);

        foreach (['public/core/api/check-updates.php', 'public/core/api/download-update.php', 'public/core/api/update-progress.php'] as $file) {
            $source = $this->source($file);
            self::assertStringContainsString('TenantScope::isAdmin()', $source, $file);
        }
    }

    public function testUserOwnedModelsScopeDirectObjectAccessAndMutationQueries(): void
    {
        foreach (['Inventory', 'Invoice', 'Order', 'Quotation', 'Project', 'Shipment', 'ChartOfAccounts', 'JournalEntry'] as $model) {
            $source = $this->source('src/Model/' . $model . '.php');
            self::assertStringContainsString('use App\\Security\\TenantScope;', $source, $model);
            self::assertStringContainsString('TenantScope::scopedIdFilter', $source, $model);
        }
    }

    public function testConversationsAreTenantScoped(): void
    {
        $source = $this->source('src/Service/ConversationService.php');
        self::assertStringContainsString('TenantScope::currentTenantId()', $source);
        self::assertStringContainsString('TenantScope::scopedFilter($query)', $source);
        self::assertStringContainsString("'tenant_id' => \$tenantId", $source);
    }

    public function testNotificationsRemainPersonalAndDoNotHaveAdministratorBypass(): void
    {
        $source = $this->source('src/Database/NotificationRepository.php');
        self::assertStringNotContainsString('isAdmin', $source);
        self::assertStringNotContainsString('$query = [];', $source);
        self::assertStringContainsString("$" . "query = ['user_id' => \$this->userId];", $source);
    }

    public function testTenantBoundaryIsExplicitAndAdministratorsCannotCrossIt(): void
    {
        $scope = $this->source('src/Security/TenantScope.php');
        self::assertStringContainsString("return ['tenant_id' => \$tenantId];", $scope);
        self::assertStringContainsString('TenantScope::stampDocument', $this->source('src/Model/Inventory.php'));
        self::assertStringContainsString('TenantScope::stampDocument', $this->source('src/Model/Invoice.php'));
        self::assertStringNotContainsString('return $isAdmin ? []', $scope);

        $init = $this->source('container/docker/mongodb/init-mongo.js');
        self::assertStringContainsString("{ tenant_id: 1, invoice_number: 1 }", $init);
        self::assertStringNotContainsString("{ user_id: 1, invoice_number: 1 }", $init);

        $migration = $this->source('scripts/migrate-tenant-scope.php');
        self::assertStringContainsString('--apply', $migration);
        self::assertStringContainsString('tenant_migrated_at', $migration);
    }

    public function testSpreadsheetExportRequiresCsrfAndDoesNotBindClientFormulas(): void
    {
        $endpoint = $this->source('public/api/export-quotations.php');
        self::assertStringContainsString('CsrfHelper::validateRequest()', $endpoint);
        self::assertStringContainsString('StringValueBinder', $endpoint);
        self::assertStringContainsString('setCellValueExplicit', $endpoint);
        self::assertStringContainsString('DataType::TYPE_FORMULA', $endpoint);

        $module = $this->source('public/core/modules/quotations.php');
        self::assertStringContainsString("csrfInput.name = 'csrf_token'", $module);
    }

    public function testViewerRoleCannotMutateTenantBusinessRecords(): void
    {
        $scope = $this->source('src/Security/TenantScope.php');
        self::assertStringContainsString('function canWrite()', $scope);
        self::assertStringContainsString("'viewer', 'guest'", $scope);
        self::assertStringContainsString('self::assertCanWrite();', $scope);

        foreach (['Inventory', 'Invoice', 'Order', 'Quotation', 'Project', 'Shipment', 'ChartOfAccounts', 'JournalEntry', 'BirForm'] as $model) {
            self::assertStringContainsString('TenantScope::assertCanWrite();', $this->source('src/Model/' . $model . '.php'), $model);
        }
    }

    public function testInviteUseIsAtomicAndTenantMembershipIsAdministratorManaged(): void
    {
        $invite = $this->source('src/Model/Invite.php');
        self::assertStringContainsString("'uses' => ['\$lt' => \$maxUses]", $invite);
        self::assertStringContainsString("'expires_at' => ['\$gt' => new UTCDateTime()]", $invite);

        $controller = $this->source('src/Controller/InviteController.php');
        self::assertStringContainsString('Only tenant administrators can create invite links', $controller);
        self::assertStringContainsString("'admin', 'manager', 'user', 'viewer'", $controller);
        self::assertStringNotContainsString('Only Admin and User roles can create invite links', $controller);
    }

    public function testSelfServiceProfileUpdatesCannotAlterAuthorizationOrTenantFields(): void
    {
        $controller = $this->source('src/Controller/AuthController.php');
        self::assertStringNotContainsString("$" . "updateData['role']", $controller);
        self::assertStringNotContainsString("$" . "updateData['access_level']", $controller);
        self::assertStringNotContainsString("$" . "updateData['tenant_id']", $controller);

        $profile = $this->source('public/core/pages/profile.php');
        self::assertStringNotContainsString("'role' => $" . "_POST['role']", $profile);
    }

    public function testSessionTrackingDoesNotLeakIpAddressesToThirdPartyServicesByDefault(): void
    {
        foreach (['src/Service/SessionService.php', 'src/Service/CurrencyService.php', 'src/Service/TimezoneDetectionService.php'] as $file) {
            $source = $this->source($file);

            foreach (['api.ipify.org', 'icanhazip.com', 'ipinfo.io', 'ifconfig.me', 'ip-api.com'] as $service) {
                self::assertStringNotContainsString($service, $source, $file);
            }
        }
    }

    public function testCurrencyAndTimezoneDetectionUseTrustedProxyAwareClientIpResolution(): void
    {
        foreach (['src/Service/CurrencyService.php', 'src/Service/TimezoneDetectionService.php'] as $file) {
            $source = $this->source($file);
            self::assertStringContainsString('ClientIpHelper::resolve', $source, $file);
            self::assertStringNotContainsString('HTTP_CLIENT_IP', $source, $file);
        }
    }

    public function testInvoiceEmailUsesCentralMailConfigAndDoesNotExposeTransportErrors(): void
    {
        foreach (['public/api/send_invoice_email.php', 'public/api/check_smtp_config.php'] as $file) {
            $source = $this->source($file);
            self::assertStringNotContainsString('SMTP_HOST', $source, $file);
            self::assertStringNotContainsString('config/email.php', $source, $file);
        }

        $source = $this->source('public/api/send_invoice_email.php');
        self::assertStringContainsString("$" . "appConfig['mail']", $source);
        self::assertStringNotContainsString('Failed to send email: \' . $e->getMessage()', $source);
        self::assertStringNotContainsString('mail($recipientEmail', $source);
    }

    public function testAttachmentDownloadUsesDetectedMimeAndSafeContentDisposition(): void
    {
        $source = $this->source('public/api/download-attachment.php');

        self::assertStringNotContainsString("['type']", $source);
        self::assertStringContainsString("['mime_type']", $source);
        self::assertStringContainsString('X-Content-Type-Options: nosniff', $source);
        self::assertStringContainsString('filename*=', $source);
    }

    public function testStatefulPagesValidateCsrfForAllPostRequests(): void
    {
        foreach ([
            'public/core/pages/settings.php',
            'public/core/pages/profile.php',
            'public/core/pages/conversations.php',
            'public/core/pages/system-alerts.php',
            'public/core/modules/chart-of-accounts.php',
            'public/core/modules/journal-entries.php',
            'public/fragments/forms/account-form.php',
            'public/fragments/forms/journal-entry-form.php',
            'public/fragments/forms/add_item.php',
            'public/fragments/forms/edit_item.php',
        ] as $file) {
            $source = $this->source($file);
            self::assertStringContainsString('CsrfHelper::validateRequest()', $source, $file);
        }
    }

    public function testBrandingAndProfileImageUploadsUseCentralRasterValidation(): void
    {
        foreach (['public/core/pages/financial-reports.php', 'src/Controller/AuthController.php'] as $file) {
            $source = $this->source($file);
            self::assertStringContainsString('UploadSecurity::validateImageUpload', $source, $file);
        }

        $financialReports = $this->source('public/core/pages/financial-reports.php');
        self::assertStringNotContainsString('.svg', $financialReports);
        self::assertStringContainsString('CsrfHelper::validateRequest()', $financialReports);
    }

    public function testLayoutLoadsSameOriginCsrfFetchProtection(): void
    {
        $layout = $this->source('public/components/layout.php');

        self::assertStringContainsString('assets/js/csrf-fetch.js', $layout);
        $csrfScript = $this->source('public/assets/js/csrf-fetch.js');
        self::assertStringContainsString("input.name = 'csrf_token'", $csrfScript);
        self::assertStringContainsString('MutationObserver', $csrfScript);
    }

    public function testLoadersDoNotUseXorObfuscationOrEval(): void
    {
        foreach (['public/core/loaders/page-loader.php', 'public/core/loaders/body-loader.php'] as $file) {
            $source = $this->source($file);
            self::assertStringNotContainsString('eval(', $source, $file);
            self::assertStringNotContainsString('InventoryManagement2025Secure', $source, $file);
            self::assertStringNotContainsString('xorEncrypt', $source, $file);
        }
    }

    public function testSettingsDoesNotReauthenticateWithDefaultDemoCredentials(): void
    {
        $source = $this->source('public/core/pages/settings.php');

        self::assertStringNotContainsString("$" . "authController->login('admin', 'admin123')", $source);
    }

    public function testSettingsDoesNotExposeInertMassDeletionControl(): void
    {
        $source = $this->source('public/core/pages/settings.php');

        self::assertStringNotContainsString('data-action="clear-all-data"', $source);
    }

    public function testSettingsDoesNotWriteMailCredentialsIntoApplicationSource(): void
    {
        $source = $this->source('public/core/pages/settings.php');
        self::assertStringNotContainsString('file_put_contents($configPath, $configContent)', $source);
        self::assertStringNotContainsString('file_put_contents($configFile, $configContent)', $source);
        self::assertStringNotContainsString("getenv('MAIL_PASSWORD') ?: '", $source);
        self::assertStringContainsString('AppSettingsService', $source);
        self::assertStringContainsString('MAIL_HOST, MAIL_PORT, MAIL_USERNAME, MAIL_PASSWORD', $source);
    }

    public function testHighRiskClientRenderedDataIsEscapedBeforeInnerHtmlInsertion(): void
    {
        $layout = $this->source('public/components/layout.php');
        self::assertStringContainsString('assets/js/html-escape.js', $layout);

        foreach ([
            'public/core/modules/orders.php',
            'public/core/modules/quotations.php',
            'public/core/modules/shipping.php',
            'public/core/modules/journal-entries.php',
            'public/core/pages/notifications.php',
            'public/assets/js/navbar-interactions.js',
            'public/assets/js/search-fix.js',
        ] as $file) {
            $source = $this->source($file);
            self::assertStringContainsString('escapeHtml', $source, $file);
        }

        foreach (['public/core/modules/orders.php', 'public/core/modules/shipping.php'] as $file) {
            self::assertStringContainsString('escapeInlineJsArgument', $this->source($file), $file);
        }
    }

    public function testSecurityHeadersIncludeContentSecurityPolicyAndClickjackingProtection(): void
    {
        foreach (['container/docker/apache/000-default.conf', 'public/.htaccess'] as $file) {
            $source = $this->source($file);
            self::assertStringContainsString('Content-Security-Policy', $source, $file);
            self::assertStringContainsString("object-src 'none'", $source, $file);
            self::assertStringContainsString("frame-ancestors 'self'", $source, $file);
            self::assertStringContainsString("connect-src 'self'", $source, $file);
            self::assertStringContainsString('X-Frame-Options', $source, $file);
            self::assertStringContainsString('X-Content-Type-Options', $source, $file);
        }
    }

    public function testProductionSessionCookiesAreSecureHttponlyAndSameSite(): void
    {
        $helper = $this->source('src/Helper/SessionHelper.php');
        self::assertStringContainsString("'cookie_secure'", $helper);
        self::assertStringContainsString("'httponly' => true", $helper);
        self::assertStringContainsString("'samesite' => 'Lax'", $helper);
        self::assertStringContainsString('session.use_strict_mode', $helper);

        $phpIni = $this->source('container/docker/php/php.ini');
        self::assertStringContainsString('session.cookie_secure = 1', $phpIni);
    }

    public function testDeploymentConfigurationDoesNotHardcodeProductionDomainsBroadProxyRangesOrDemoCredentials(): void
    {
        foreach (['config/app.php', 'container/Dockerfile', '.env.sample', 'container/.env.example'] as $file) {
            $source = $this->source($file);
            self::assertStringNotContainsString('demo.rashlink.eu.org', $source, $file);
            self::assertStringNotContainsString('live.rashlink.eu.org', $source, $file);
            self::assertStringNotContainsString('192.168.123.0/24', $source, $file);
            self::assertStringNotContainsString('192.168.100.0/24', $source, $file);
        }

        self::assertStringNotContainsString('admin123', $this->source('public/core/loaders/body-loader.php'));
        self::assertStringContainsString("'demo_mode'", $this->source('config/app.php'));
        self::assertStringContainsString("$" . "csvEnv('CORS_ALLOWED_ORIGINS')", $this->source('config/app.php'));
    }

    public function testGlobalSettingsMutationsAreRestrictedToAdministrators(): void
    {
        $source = $this->source('public/core/pages/settings.php');

        self::assertStringContainsString('$adminOnlyActions', $source);
        foreach (['upload_font', 'delete_font', 'update_smtp', 'test_smtp', 'update_security'] as $action) {
            self::assertMatchesRegularExpression('/\$adminOnlyActions\s*=\s*\[[\s\S]{0,300}\'' . preg_quote($action, '/') . '\'[\s\S]{0,300}\]/', $source);
        }
        self::assertMatchesRegularExpression('/in_array\(\$action,\s*\$adminOnlyActions,\s*true\)\s*&&\s*!\$isAdmin/', $source);
    }

    public function testCustomFontServiceValidatesMetadataAndMagicBytes(): void
    {
        $source = $this->source('src/Service/FontService.php');

        self::assertStringContainsString('FontSecurity::validateMetadata', $source);
        self::assertStringContainsString('FontSecurity::validateFontFileContents', $source);
        self::assertStringContainsString('str_starts_with($realPath, $uploadRoot . DIRECTORY_SEPARATOR)', $source);
    }

    public function testLiteralDirRelativePhpIncludesResolveToExistingFiles(): void
    {
        $root = dirname(__DIR__, 2);
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root . '/public', \FilesystemIterator::SKIP_DOTS));
        $missing = [];

        foreach ($iterator as $file) {
            if (!$file instanceof \SplFileInfo || $file->getExtension() !== 'php') {
                continue;
            }

            $source = file_get_contents($file->getPathname());
            self::assertIsString($source);
            preg_match_all("/(?:require|include)(?:_once)?\\s*\\(?\\s*__DIR__\\s*\\.\\s*'([^']+)'/", $source, $matches);

            foreach ($matches[1] as $suffix) {
                $candidate = $file->getPath() . '/' . $suffix;
                $resolved = [];
                foreach (explode('/', str_replace('\\', '/', $candidate)) as $part) {
                    if ($part === '' || $part === '.') {
                        continue;
                    }
                    if ($part === '..') {
                        array_pop($resolved);
                        continue;
                    }
                    $resolved[] = $part;
                }
                $path = '/' . implode('/', $resolved);
                if (!file_exists($path)) {
                    $missing[] = $file->getPathname() . ' -> ' . $suffix;
                }
            }
        }

        self::assertSame([], $missing);
    }

    public function testDatabaseConnectionFailureDoesNotRenderRawExceptionDetails(): void
    {
        $source = $this->source('src/Service/DatabaseService.php');
        self::assertStringNotContainsString('$e->getMessage(),', $source);

        $template = $this->source('src/Service/ErrorTemplate.php');
        self::assertStringContainsString('$errorBody = htmlspecialchars(', $template);
        self::assertStringContainsString('$dbLabel = htmlspecialchars(', $template);
    }

    public function testDockerProductionImageHasNamedStageAndNoHardcodedDeploymentDomainOrProxyRanges(): void
    {
        $dockerfile = $this->source('container/Dockerfile');
        self::assertStringContainsString('AS production', $dockerfile);
        self::assertStringNotContainsString('demo.rashlink.eu.org', $dockerfile);
        self::assertStringNotContainsString('192.168.123.0/24', $dockerfile);
        self::assertStringNotContainsString('192.168.100.0/24', $dockerfile);

        $entrypoint = $this->source('container/docker/scripts/docker-entrypoint.sh');
        self::assertStringContainsString('TRUSTED_PROXIES', $entrypoint);
        self::assertStringContainsString('APP_DOMAIN', $entrypoint);
    }

    public function testMongoInitializationDoesNotCreateDefaultCredentialsOrWeakPasswordFallbacks(): void
    {
        $source = $this->source('container/docker/mongodb/init-mongo.js');
        self::assertStringNotContainsString('admin123', $source);
        self::assertStringNotContainsString('inventory_password', $source);
        self::assertStringContainsString("throw new Error('MONGODB_USERNAME and MONGODB_PASSWORD are required')", $source);
    }

    public function testAssetSigningDoesNotContainPredictableDevelopmentFallback(): void
    {
        foreach (['public/core/utils/asset.php', 'public/features/experimental-warning/experimental-warning.php', 'public/components/layout.php', 'config/app.php'] as $file) {
            self::assertStringNotContainsString('change-me-dev-key', $this->source($file), $file);
        }
    }


    public function testMongoSetupScriptIsNonDestructiveAndSeedsNoCredentials(): void
    {
        $source = $this->source('scripts/setup_mongodb.php');

        self::assertStringNotContainsString('dropCollection(', $source);
        self::assertStringNotContainsString('admin123', $source);
        self::assertStringNotContainsString('adminpassword', $source);
        self::assertStringNotContainsString('inventory_password', $source);
        self::assertStringNotContainsString('usersCollection->insertOne', $source);
        self::assertStringNotContainsString("MONGODB_ROOT_USERNAME", $source);
        self::assertStringNotContainsString("MONGODB_ROOT_PASSWORD", $source);
    }

    public function testRootHtaccessBlocksSensitiveDirectoriesWithoutHardcodedDeploymentPrefix(): void
    {
        $source = $this->source('.htaccess');

        self::assertStringNotContainsString('inventory_demo', $source);
        self::assertMatchesRegularExpression('/RewriteRule\s+\^\(.*scripts.*\)/', $source);
        self::assertStringContainsString('[F,L]', $source);
    }

    public function testRootHtaccessRoutesApiAndPublicPrefixIndependent(): void
    {
        $source = $this->source('.htaccess');

        // REQUEST_URI contains the deployment prefix (e.g. /inventory/), so
        // conditions anchored on ^/api/ or ^/public/ can never match in
        // subdirectory deployments and the API gets rewritten into public/.
        self::assertDoesNotMatchRegularExpression('/RewriteCond\s+%\{REQUEST_URI\}\s+!\^\/api\//', $source);
        self::assertDoesNotMatchRegularExpression('/RewriteCond\s+%\{REQUEST_URI\}\s+!\^\/public\//', $source);
        // The pass-through must be pattern-based, which is relative to the
        // .htaccess directory and therefore prefix-independent.
        self::assertMatchesRegularExpression('/RewriteRule\s+\^\(public\|api\)\(\/\|\$\)\s+-\s+\[L\]/', $source);
        // The favicon rule must not gate on the absolute REQUEST_URI either.
        self::assertDoesNotMatchRegularExpression('/RewriteCond\s+%\{REQUEST_URI\}\s+\^\\\\\/favicon/', $source);
    }

    public function testApiDocumentationDoesNotNormalizeKnownDefaultCredentials(): void
    {
        $source = $this->source('api/v1/index.php');

        self::assertStringNotContainsString('admin123', $source);
    }


    public function testLegacyLoginPageDoesNotDisplayDefaultCredentials(): void
    {
        $source = $this->source('legacy/login.php');

        self::assertStringNotContainsString('admin123', $source);
        self::assertStringNotContainsString('Demo Credentials', $source);
    }

    private function source(string $relativePath): string
    {
        $path = dirname(__DIR__, 2) . '/' . $relativePath;
        self::assertFileExists($path);
        $contents = file_get_contents($path);
        self::assertIsString($contents);
        return $contents;
    }
}
