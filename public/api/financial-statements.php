<?php
require_once __DIR__ . '/../../vendor/autoload.php';
/**
 * Financial Statements API
 * Provides financial data for BIR forms and ITR generation
 */

require_once __DIR__ . "/../../vendor/autoload.php";

use App\Helper\CorsHelper;
use App\Helper\SessionHelper;

header("Content-Type: application/json; charset=UTF-8");

$appConfig = require __DIR__ . "/../../config/app.php";
CorsHelper::handleRequest($appConfig['cors'] ?? [], true);

// Prevent any HTML output before JSON
error_reporting(E_ALL);
ini_set("display_errors", 0);

// Custom error handler to prevent HTML output
set_error_handler(function ($severity, $message, $file, $line) {
    throw new ErrorException($message, 0, $severity, $file, $line);
});

// Custom exception handler
set_exception_handler(function ($exception) {
    echo json_encode([
        "success" => false,
        "message" => $exception->getMessage(),
    ]);
    exit();
});

// Start session for user authentication
SessionHelper::start();

// Check if user is authenticated
$apiAuthController = new \App\Controller\AuthController();
if (!$apiAuthController->isLoggedIn()) {
    http_response_code(401);
    echo json_encode(["success" => false, "message" => "Unauthorized access"]);
    exit();
}

use App\Service\DatabaseService;
use App\Controller\AuthController;

// Authenticate
$authController = new AuthController();
if (!$authController->isLoggedIn()) {
    http_response_code(401);
    echo json_encode(["success" => false, "message" => "Unauthorized"]);
    exit();
}

// Get action from request
$action = $_GET["action"] ?? ($_POST["action"] ?? "");

try {
    switch ($action) {
        case "get_annual_data":
            getAnnualFinancialData();
            break;
        case "calculate_tax":
            calculateTaxLiability();
            break;
        case "get_income_statement":
            getIncomeStatement();
            break;
        case "get_balance_sheet":
            getBalanceSheet();
            break;
        case "get_cash_flow":
            getCashFlowStatement();
            break;
        case "get_summary":
            getFinancialSummary();
            break;
        default:
            // Default to annual data if no action specified
            getAnnualFinancialData();
            break;
    }
} catch (Exception $e) {
    http_response_code(500);
    echo json_encode([
        "success" => false,
        "message" => "Internal server error",
        "error" => $e->getMessage(),
    ]);
}

/**
 * Add the authenticated tenant constraint before direct financial aggregation.
 *
 * @param array<int,array<string,mixed>> $pipeline
 * @return array<int,array<string,mixed>>
 */
function tenantScopedFinancialPipeline(array $pipeline): array
{
    array_unshift($pipeline, ['$match' => \App\Security\TenantScope::scopedFilter([])]);
    return $pipeline;
}

/**
 * Get annual financial data for ITR generation
 */
function getAnnualFinancialData()
{
    $userId = $_SESSION["user_id"];
    $taxYear = intval($_GET["year"] ?? date("Y"));

    try {
        $db = DatabaseService::getInstance();

        // Date range for the tax year
        $startDate = new MongoDB\BSON\UTCDateTime(
            strtotime("$taxYear-01-01") * 1000,
        );
        $endDate = new MongoDB\BSON\UTCDateTime(
            strtotime($taxYear + 1 . "-01-01") * 1000,
        );

        // Get total sales/revenue from invoices
        $invoicesCollection = $db->getCollection("invoices");
        $salesPipeline = [
            [
                '$match' => [
                    "created_at" => ['$gte' => $startDate, '$lt' => $endDate],
                ],
            ],
            [
                '$group' => [
                    "_id" => null,
                    "total_revenue" => ['$sum' => '$total_amount'],
                    "vatable_sales" => ['$sum' => '$vatable_sales'],
                    "zero_rated_sales" => ['$sum' => '$zero_rated_sales'],
                    "exempt_sales" => ['$sum' => '$exempt_sales'],
                    "count" => ['$sum' => 1],
                ],
            ],
        ];

        $salesResult = $invoicesCollection
            ->aggregate(tenantScopedFinancialPipeline($salesPipeline))
            ->toArray();
        $totalRevenue = !empty($salesResult)
            ? floatval($salesResult[0]["total_revenue"] ?? 0)
            : 0;
        $vatableSales = !empty($salesResult)
            ? floatval($salesResult[0]["vatable_sales"] ?? $totalRevenue)
            : 0;
        $zeroRatedSales = !empty($salesResult)
            ? floatval($salesResult[0]["zero_rated_sales"] ?? 0)
            : 0;
        $exemptSales = !empty($salesResult)
            ? floatval($salesResult[0]["exempt_sales"] ?? 0)
            : 0;

        // Get cost of goods sold from orders/purchases
        $ordersCollection = $db->getCollection("orders");
        $costPipeline = [
            [
                '$match' => [
                    "created_at" => ['$gte' => $startDate, '$lt' => $endDate],
                ],
            ],
            [
                '$group' => [
                    "_id" => null,
                    "total_cost" => ['$sum' => '$total'],
                    "count" => ['$sum' => 1],
                ],
            ],
        ];

        $costResult = $ordersCollection->aggregate(tenantScopedFinancialPipeline($costPipeline))->toArray();
        $costOfGoodsSold = !empty($costResult)
            ? floatval($costResult[0]["total_cost"] ?? 0)
            : 0;

        // Get business expenses from journal entries (sum of debit amounts in expense accounts)
        $expensesCollection = $db->getCollection("journal_entries");
        $expensePipeline = [
            [
                '$match' => [
                    "created_at" => ['$gte' => $startDate, '$lt' => $endDate],
                ],
            ],
            [
                '$unwind' => '$line_items'
            ],
            [
                '$match' => [
                    'line_items.account_type' => ['$in' => ['Expense', 'Operating Expense', 'Administrative Expense', 'Selling Expense']],
                ],
            ],
            [
                '$group' => [
                    "_id" => null,
                    "total_expenses" => ['$sum' => '$line_items.debit'],
                ],
            ],
        ];

        $expenseResult = $expensesCollection
            ->aggregate(tenantScopedFinancialPipeline($expensePipeline))
            ->toArray();
        $businessExpenses = !empty($expenseResult)
            ? floatval($expenseResult[0]["total_expenses"] ?? 0)
            : 0;

        // Get interest income and dividend income from journal entries
        $interestIncome = 0;
        $dividendIncome = 0;
        
        $incomePipeline = [
            [
                '$match' => [
                    "created_at" => ['$gte' => $startDate, '$lt' => $endDate],
                ],
            ],
            [
                '$unwind' => '$line_items'
            ],
            [
                '$match' => [
                    'line_items.account_type' => ['$in' => ['Interest Income', 'Investment Income', 'Dividend Income', 'Other Income']],
                ],
            ],
            [
                '$group' => [
                    "_id" => '$line_items.account_type',
                    "amount" => ['$sum' => '$line_items.credit'],
                ],
            ],
        ];

        $incomeResult = $expensesCollection->aggregate(tenantScopedFinancialPipeline($incomePipeline))->toArray();

        foreach ($incomeResult as $item) {
            if (isset($item["_id"])) {
                if (in_array($item["_id"], ["Interest Income", "Bank Interest"])) {
                    $interestIncome = floatval($item["amount"] ?? 0);
                } elseif (
                    in_array($item["_id"], ["Dividend Income", "Investment Income"])
                ) {
                    $dividendIncome = floatval($item["amount"] ?? 0);
                }
            }
        }

        // Get tax withheld from BIR forms (1601C)
        $birFormsCollection = $db->getCollection("bir_forms");
        $taxPipeline = [
            [
                '$match' => [
                    "form_type" => "1601C",
                    "period_year" => $taxYear,
                ],
            ],
            [
                '$group' => [
                    "_id" => null,
                    "tax_withheld" => ['$sum' => '$total_withheld'],
                ],
            ],
        ];

        $taxResult = $birFormsCollection->aggregate(tenantScopedFinancialPipeline($taxPipeline))->toArray();
        $taxWithheld = !empty($taxResult)
            ? floatval($taxResult[0]["tax_withheld"] ?? 0)
            : 0;

        // Get tax credits from payments made
        $paymentsCollection = $db->getCollection("payments");
        $taxCreditsPipeline = [
            [
                '$match' => [
                    "payment_date" => ['$gte' => $startDate, '$lt' => $endDate],
                    "payment_type" => "tax_credit",
                ],
            ],
            [
                '$group' => [
                    "_id" => null,
                    "total_credits" => ['$sum' => '$amount'],
                ],
            ],
        ];

        $taxCreditsResult = $paymentsCollection
            ->aggregate(tenantScopedFinancialPipeline($taxCreditsPipeline))
            ->toArray();
        $taxCredits = !empty($taxCreditsResult)
            ? floatval($taxCreditsResult[0]["total_credits"] ?? 0)
            : 0;

        // Get import duties paid
        $dutiesPipeline = [
            [
                '$match' => [
                    "form_type" => "RAMSAY 307",
                    "created_at" => ['$gte' => $startDate, '$lt' => $endDate],
                ],
            ],
            [
                '$group' => [
                    "_id" => null,
                    "total_duties" => ['$sum' => '$total_duties'],
                    "import_vat" => ['$sum' => '$import_vat'],
                ],
            ],
        ];

        $dutiesResult = $birFormsCollection
            ->aggregate(tenantScopedFinancialPipeline($dutiesPipeline))
            ->toArray();
        $importDuties = !empty($dutiesResult)
            ? floatval($dutiesResult[0]["total_duties"] ?? 0)
            : 0;
        $importVAT = !empty($dutiesResult)
            ? floatval($dutiesResult[0]["import_vat"] ?? 0)
            : 0;

        // Calculate derived values
        $grossProfit = max(0, $totalRevenue - $costOfGoodsSold);
        $netOperatingIncome = max(0, $grossProfit - $businessExpenses);

        // Total income
        $grossIncome = $totalRevenue + $interestIncome + $dividendIncome;

        // Allowable deductions
        $allowableDeductions = $costOfGoodsSold + $businessExpenses;

        // Taxable income
        $taxableIncome = max(0, $grossIncome - $allowableDeductions);

        // Calculate tax
        $corporateTaxRate = 0.25; // General domestic corporation rate under RA 11534/CREATE.
        $mcitRate = $taxYear >= 2024 ? 0.02 : 0.01; // 2% for current tax years; pre-July-2023 periods used 1%.
        $regularTax = $taxableIncome * $corporateTaxRate;
        $mcit = $grossIncome * $mcitRate;
        $taxDue = max($regularTax, $mcit);
        $taxPayable = max(0, $taxDue - $taxWithheld - $taxCredits);

        // Get user/company information from settings or users collection
        $usersCollection = $db->getCollection("users");
        $userCompany = $usersCollection->findOne([
            "_id" => new MongoDB\BSON\ObjectId($userId),
        ]);

        $companyInfo = [
            "name" => "",
            "tin" => "",
            "rdo_code" => "",
            "address" => "",
            "zip_code" => "",
            "telephone" => "",
            "email" => "",
        ];

        if ($userCompany && isset($userCompany["company_name"])) {
            $companyInfo["name"] = $userCompany["company_name"] ?? "";
            $companyInfo["tin"] = $userCompany["tin"] ?? "";
            $companyInfo["rdo_code"] = $userCompany["rdo_code"] ?? "";
            $companyInfo["address"] = $userCompany["address"] ?? "";
            $companyInfo["zip_code"] = $userCompany["zip_code"] ?? "";
            $companyInfo["telephone"] = $userCompany["telephone"] ?? "";
            $companyInfo["email"] = $userCompany["email"] ?? "";
        }

        $response = [
            "success" => true,
            "data" => [
                "tax_year" => $taxYear,
                "company_info" => $companyInfo,
                "financial_statements" => [
                    "revenue" => round($totalRevenue, 2),
                    "vatable_sales" => round($vatableSales, 2),
                    "zero_rated_sales" => round($zeroRatedSales, 2),
                    "exempt_sales" => round($exemptSales, 2),
                    "cost_of_goods_sold" => round($costOfGoodsSold, 2),
                    "gross_profit" => round($grossProfit, 2),
                    "operating_expenses" => round($businessExpenses, 2),
                    "net_operating_income" => round($netOperatingIncome, 2),
                    "interest_income" => round($interestIncome, 2),
                    "dividend_income" => round($dividendIncome, 2),
                    "other_income" => 0,
                    "gross_income" => round($grossIncome, 2),
                    "allowable_deductions" => round($allowableDeductions, 2),
                    "taxable_income" => round($taxableIncome, 2),
                    "tax_withheld" => round($taxWithheld, 2),
                    "tax_credits" => round($taxCredits, 2),
                    "import_duties" => round($importDuties, 2),
                    "import_vat" => round($importVAT, 2),
                ],
                "tax_computation" => [
                    "corporate_tax_rate" => $corporateTaxRate,
                    "mcit_rate" => $mcitRate,
                    "regular_tax" => round($regularTax, 2),
                    "mcit" => round($mcit, 2),
                    "tax_due" => round($taxDue, 2),
                    "tax_type_applied" =>
                        $mcit > $regularTax ? "MCIT" : "Regular",
                    "tax_payable" => round($taxPayable, 2),
                ],
                "currency" => "PHP",
            ],
        ];

        echo json_encode($response);
    } catch (Exception $e) {
        error_log("Error getting annual financial data: " . $e->getMessage());

        // Return error response
        $response = [
            "success" => false,
            "message" => "Failed to fetch financial data: " . $e->getMessage(),
        ];

        echo json_encode($response);
    }
}

/**
 * Calculate tax liability based on provided data
 */
function calculateTaxLiability()
{
    $grossSales = floatval($_POST["gross_sales"] ?? 0);
    $costOfGoods = floatval($_POST["cost_of_goods"] ?? 0);
    $businessExpenses = floatval($_POST["business_expenses"] ?? 0);
    $interestIncome = floatval($_POST["interest_income"] ?? 0);
    $dividendIncome = floatval($_POST["dividend_income"] ?? 0);
    $taxCredits = floatval($_POST["tax_credits"] ?? 0);

    // Calculate gross income
    $grossIncome = $grossSales + $interestIncome + $dividendIncome;

    // Calculate deductions
    $totalDeductions = $costOfGoods + $businessExpenses;

    // Calculate taxable income
    $taxableIncome = max(0, $grossIncome - $totalDeductions);

    // Tax rates under CREATE Law
    $corporateTaxRate = 0.25; // General domestic corporation rate under RA 11534/CREATE.
    $mcitRate = 0.02; // Current MCIT rate following the temporary 1% CREATE period.

    // Calculate taxes
    $regularTax = $taxableIncome * $corporateTaxRate;
    $mcit = $grossSales * $mcitRate; // MCIT based on gross income

    // Apply higher of regular tax or MCIT
    $taxDue = max($regularTax, $mcit);
    $taxTypeApplied = $mcit > $regularTax ? "MCIT" : "Regular";

    // Calculate net tax payable
    $netTaxPayable = max(0, $taxDue - $taxCredits);
    $overpayment = max(0, $taxCredits - $taxDue);

    $response = [
        "success" => true,
        "data" => [
            "inputs" => [
                "gross_sales" => $grossSales,
                "cost_of_goods" => $costOfGoods,
                "business_expenses" => $businessExpenses,
                "interest_income" => $interestIncome,
                "dividend_income" => $dividendIncome,
                "tax_credits" => $taxCredits,
            ],
            "calculations" => [
                "gross_income" => round($grossIncome, 2),
                "total_deductions" => round($totalDeductions, 2),
                "taxable_income" => round($taxableIncome, 2),
                "regular_tax" => round($regularTax, 2),
                "mcit" => round($mcit, 2),
                "tax_due" => round($taxDue, 2),
                "tax_type_applied" => $taxTypeApplied,
                "net_tax_payable" => round($netTaxPayable, 2),
                "overpayment" => round($overpayment, 2),
            ],
            "rates" => [
                "corporate_tax_rate" => $corporateTaxRate,
                "mcit_rate" => $mcitRate,
            ],
        ],
    ];

    echo json_encode($response);
}

/**
 * Get income statement data
 */
function getIncomeStatement()
{
    http_response_code(501);
    echo json_encode([
        "success" => false,
        "message" => "This report is not available because the previous implementation returned fabricated figures. Use the ledger-backed financial reports instead.",
    ]);
}

/**
 * Get balance sheet data
 */
function getBalanceSheet()
{
    http_response_code(501);
    echo json_encode([
        "success" => false,
        "message" => "This report is not available because the previous implementation returned fabricated figures. Use the ledger-backed financial reports instead.",
    ]);
}

/**
 * Get cash flow statement
 */
function getCashFlowStatement()
{
    http_response_code(501);
    echo json_encode([
        "success" => false,
        "message" => "This report is not available because the previous implementation returned fabricated figures. Use the ledger-backed financial reports instead.",
    ]);
}

/**
 * Get financial summary
 */
function getFinancialSummary()
{
    http_response_code(501);
    echo json_encode([
        "success" => false,
        "message" => "This report is not available because the previous implementation returned fabricated figures. Use the ledger-backed financial reports instead.",
    ]);
}
