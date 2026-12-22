<?php

namespace App\Service;

use App\Model\BirForm;
use App\Security\TenantScope;
use App\Service\DatabaseService;
use MongoDB\BSON\ObjectId;
use MongoDB\BSON\UTCDateTime;

/**
 * BIR Service
 * Handles Philippine Bureau of Internal Revenue compliance
 * - Form generation (RAMSAY 307, VAT, Withholding, ITR)
 * - eFPS integration
 * - Tax calculations
 */
class BIRService
{
    private const VAT_RATE = 0.12; // 12% VAT
    private const CORPORATE_TAX_RATE = 0.25; // 25% corporate tax under CREATE Law

    private const EWT_RATES = [
        "professional_services" => 0.1,
        "rental" => 0.1,
        "interest" => 0.2,
        "royalties" => 0.2,
        "supplies" => 0.01,
        "contractors" => 0.02,
        "compensation" => 0.05,
    ];

    private const PERCENTAGE_TAX_RATES = [
        "gross_receipts" => 0.03,
        "other_non_vat" => 0.03,
    ];

    /**
     * Generate RAMSAY 307 form (Import Duties)
     * @param array $containerData
     * @return array
     */
    public static function generateRAMSAY307($containerData)
    {
        $containerNumber = trim((string)($containerData["container_number"] ?? ""));
        $arrivalDate = trim((string)($containerData["arrival_date"] ?? ""));
        if ($containerNumber === '' || $containerNumber === 'N/A' || $arrivalDate === '') {
            throw new \InvalidArgumentException('Container number and arrival date are required');
        }

        // Import duty depends on the assessed commodity classification. Require the
        // assessed duty instead of inventing a rate or estimating the value of goods.
        $valueOfGoods = self::extractValueOfGoods($containerData);
        if (!isset($containerData["customs_duty"]) || !is_numeric($containerData["customs_duty"])) {
            throw new \InvalidArgumentException('Assessed customs duty is required');
        }

        $customsDuty = max(0.0, floatval($containerData["customs_duty"]));
        $otherTaxes = max(0.0, floatval($containerData["other_taxes"] ?? 0));
        $importVAT = isset($containerData["import_vat"]) && is_numeric($containerData["import_vat"])
            ? max(0.0, floatval($containerData["import_vat"]))
            : ($valueOfGoods + $customsDuty) * self::VAT_RATE;

        $totalDuties = $customsDuty + $importVAT + $otherTaxes;

        // Calculate due date (15 days from arrival)
        $dueDate = date("Y-m-d", strtotime($arrivalDate . " +15 days"));

        // Prepare form data
        $formData = [
            "form_type" => "RAMSAY 307",
            "container_number" => $containerNumber,
            "arrival_date" => $arrivalDate,
            "due_date" => $dueDate,
            "value_of_goods" => round($valueOfGoods, 2),
            "customs_duty" => round($customsDuty, 2),
            "import_vat" => round($importVAT, 2),
            "other_taxes" => round($otherTaxes, 2),
            "total_duties" => round($totalDuties, 2),
            "shipping_cost" => floatval($containerData["shipping_cost"] ?? 0),
            "insurance_amount" => floatval(
                $containerData["insurance_amount"] ?? 0,
            ),
            "origin_country" => $containerData["origin_country"] ?? "Unknown",
            "commodity_description" =>
                $containerData["commodity_description"] ??
                ($containerData["description"] ?? "General Merchandise"),
            "status" => "draft",
            "created_at" => date("Y-m-d H:i:s"),
            "user_id" => $_SESSION["user_id"] ?? null,
        ];

        // Save to database
        $birForm = new BirForm();
        $formId = $birForm->create($formData);

        return array_merge($formData, ["id" => $formId]);
    }

    /**
     * Extract explicitly supplied value of goods from container data.
     * @param array $containerData
     * @return float
     */
    private static function extractValueOfGoods(array $containerData): float
    {
        foreach (["value_of_goods", "total_cost"] as $field) {
            if (!empty($containerData[$field]) && is_numeric($containerData[$field]) && $containerData[$field] > 0) {
                return floatval($containerData[$field]);
            }
        }

        throw new \InvalidArgumentException('A positive declared value of goods is required');
    }

    /**
     * Generate VAT Return (Form 2550M - Monthly)
     * @param int $month
     * @param int $year
     * @return array
     */
    public static function generateVATMonthly($month, $year)
    {
        $period = $year . "-" . str_pad($month, 2, "0", STR_PAD_LEFT);

        // Get real sales and purchase data from database
        $salesData = self::getSalesData($period);
        $purchaseData = self::getPurchaseData($period);

        // Calculate VAT
        $outputVAT = $salesData["total"] * self::VAT_RATE;
        $inputVAT = $purchaseData["total"] * self::VAT_RATE;
        $vatPayable = max(0, $outputVAT - $inputVAT);

        // Get zero-rated and exempt sales
        $zeroRatedSales = $salesData["zero_rated"] ?? 0;
        $exemptSales = $salesData["exempt"] ?? 0;

        // Calculate due date (20th of following month)
        $dueDate = date(
            "Y-m-d",
            strtotime(
                ($month == 12
                    ? $year + 1 . "-01"
                    : $year . "-" . str_pad($month + 1, 2, "0", STR_PAD_LEFT)) .
                    "-20",
            ),
        );

        $formData = [
            "form_type" => "2550M",
            "period" => $month . "/" . $year,
            "period_month" => $month,
            "period_year" => $year,
            "due_date" => $dueDate,
            "total_sales" => round($salesData["total"], 2),
            "vatable_sales" => round(
                $salesData["vatable"] ?? $salesData["total"],
                2,
            ),
            "zero_rated_sales" => round($zeroRatedSales, 2),
            "exempt_sales" => round($exemptSales, 2),
            "total_purchases" => round($purchaseData["total"], 2),
            "output_vat" => round($outputVAT, 2),
            "input_vat" => round($inputVAT, 2),
            "vat_payable" => round($vatPayable, 2),
            "total_duties" => round($vatPayable, 2),
            "status" => "draft",
            "created_at" => date("Y-m-d H:i:s"),
            "user_id" => $_SESSION["user_id"] ?? null,
        ];

        $birForm = new BirForm();
        $formId = $birForm->create($formData);

        return array_merge($formData, ["id" => $formId]);
    }

    /**
     * Generate VAT Return (Form 2550Q - Quarterly)
     * @param int $quarter
     * @param int $year
     * @return array
     */
    public static function generateVATQuarterly($quarter, $year)
    {
        $months = self::getQuarterMonths($quarter);

        $totalSales = 0;
        $totalPurchases = 0;
        $totalOutputVAT = 0;
        $totalInputVAT = 0;
        $zeroRatedSales = 0;
        $exemptSales = 0;

        foreach ($months as $month) {
            $period = $year . "-" . str_pad($month, 2, "0", STR_PAD_LEFT);
            $salesData = self::getSalesData($period);
            $purchaseData = self::getPurchaseData($period);

            $totalSales += $salesData["total"];
            $totalPurchases += $purchaseData["total"];
            $totalOutputVAT += $salesData["total"] * self::VAT_RATE;
            $totalInputVAT += $purchaseData["total"] * self::VAT_RATE;
            $zeroRatedSales += $salesData["zero_rated"] ?? 0;
            $exemptSales += $salesData["exempt"] ?? 0;
        }

        $vatPayable = max(0, $totalOutputVAT - $totalInputVAT);

        // Calculate due date (25th of month following quarter end)
        $quarterEndMonth = $quarter * 3;
        $dueDateMonth = $quarterEndMonth == 12 ? 1 : $quarterEndMonth + 1;
        $dueDateYear = $quarterEndMonth == 12 ? $year + 1 : $year;
        $dueDate = date(
            "Y-m-d",
            strtotime(
                $dueDateYear .
                    "-" .
                    str_pad($dueDateMonth, 2, "0", STR_PAD_LEFT) .
                    "-25",
            ),
        );

        $formData = [
            "form_type" => "2550Q",
            "period" => "Q" . $quarter . " " . $year,
            "quarter" => $quarter,
            "period_year" => $year,
            "due_date" => $dueDate,
            "total_sales" => round($totalSales, 2),
            "zero_rated_sales" => round($zeroRatedSales, 2),
            "exempt_sales" => round($exemptSales, 2),
            "total_purchases" => round($totalPurchases, 2),
            "output_vat" => round($totalOutputVAT, 2),
            "input_vat" => round($totalInputVAT, 2),
            "vat_payable" => round($vatPayable, 2),
            "total_duties" => round($vatPayable, 2),
            "status" => "draft",
            "created_at" => date("Y-m-d H:i:s"),
            "user_id" => $_SESSION["user_id"] ?? null,
        ];

        $birForm = new BirForm();
        $formId = $birForm->create($formData);

        return array_merge($formData, ["id" => $formId]);
    }

    /**
     * Generate Withholding Tax (Form 1601C)
     * @param int $month
     * @param int $year
     * @return array
     */
    public static function generateWithholdingTax($month, $year)
    {
        $period = $year . "-" . str_pad($month, 2, "0", STR_PAD_LEFT);

        // Get withholding data from database
        $withholdingData = self::getWithholdingData($period);

        $totalWithheld = array_sum($withholdingData);

        // Calculate due date (10th of following month)
        $dueDate = date(
            "Y-m-d",
            strtotime(
                ($month == 12
                    ? $year + 1 . "-01"
                    : $year . "-" . str_pad($month + 1, 2, "0", STR_PAD_LEFT)) .
                    "-10",
            ),
        );

        $formData = [
            "form_type" => "1601C",
            "period" => $month . "/" . $year,
            "period_month" => $month,
            "period_year" => $year,
            "due_date" => $dueDate,
            "compensation_withheld" => round(
                $withholdingData["compensation"] ?? 0,
                2,
            ),
            "professional_withheld" => round(
                $withholdingData["professional"] ?? 0,
                2,
            ),
            "rental_withheld" => round($withholdingData["rental"] ?? 0, 2),
            "interest_withheld" => round($withholdingData["interest"] ?? 0, 2),
            "contractors_withheld" => round(
                $withholdingData["contractors"] ?? 0,
                2,
            ),
            "total_withheld" => round($totalWithheld, 2),
            "total_duties" => round($totalWithheld, 2),
            "status" => "draft",
            "created_at" => date("Y-m-d H:i:s"),
            "user_id" => $_SESSION["user_id"] ?? null,
        ];

        $birForm = new BirForm();
        $formId = $birForm->create($formData);

        return array_merge($formData, ["id" => $formId]);
    }

    /**
     * Generate Certificate of Creditable Tax (Form 2307)
     * @param string $paymentId
     * @return array
     */
    public static function generate2307($paymentId)
    {
        // Get payment details from database
        $payment = self::getPaymentById($paymentId);

        if (!$payment) {
            throw new \RuntimeException('Payment not found');
        }

        $withholdingType =
            $payment["withholding_type"] ?? "professional_services";
        $rate = self::EWT_RATES[$withholdingType] ?? 0.1;
        $grossAmount = floatval($payment["amount"] ?? 0);
        $amountWithheld = $grossAmount * $rate;

        $formData = [
            "form_type" => "2307",
            "payment_id" => $paymentId,
            "payee_name" => $payment["payee_name"] ?? "Unknown Payee",
            "payee_tin" => $payment["payee_tin"] ?? "",
            "payee_address" => $payment["payee_address"] ?? "",
            "payment_date" => $payment["payment_date"] ?? date("Y-m-d"),
            "description" => $payment["description"] ?? "Payment",
            "gross_amount" => round($grossAmount, 2),
            "withholding_type" => $withholdingType,
            "withholding_rate" => $rate,
            "amount_withheld" => round($amountWithheld, 2),
            "net_amount" => round($grossAmount - $amountWithheld, 2),
            "total_duties" => round($amountWithheld, 2),
            "status" => "draft",
            "created_at" => date("Y-m-d H:i:s"),
            "user_id" => $_SESSION["user_id"] ?? null,
        ];

        $birForm = new BirForm();
        $formId = $birForm->create($formData);

        return array_merge($formData, ["id" => $formId]);
    }

    /**
     * Generate Annual Income Tax Return (Form 1702)
     * @param int $year
     * @return array
     */
    public static function generateITR($year)
    {
        // Get annual financial data from database
        $financialData = self::getAnnualFinancialData($year);

        $grossIncome = floatval($financialData["gross_income"] ?? 0);
        $allowableDeductions = floatval(
            $financialData["allowable_deductions"] ?? 0,
        );
        $taxableIncome = max(0, $grossIncome - $allowableDeductions);

        // Calculate regular tax (25% under CREATE Law)
        $regularTax = $taxableIncome * self::CORPORATE_TAX_RATE;

        // MCIT returned to 2% after the temporary CREATE reduction ended on 2023-06-30.
        // Applicability still depends on the corporation's first years of operation and is not inferred here.
        $mcitRate = $year >= 2024 ? 0.02 : 0.01;
        $mcit = $grossIncome * $mcitRate;

        // Apply higher of regular tax or MCIT
        $taxDue = max($regularTax, $mcit);

        // Get tax credits/withholdings
        $taxWithheld = floatval($financialData["tax_withheld"] ?? 0);
        $taxCredits = floatval($financialData["tax_credits"] ?? 0);
        $totalCredits = $taxWithheld + $taxCredits;

        $taxPayable = max(0, $taxDue - $totalCredits);
        $taxOverpayment = max(0, $totalCredits - $taxDue);

        // Due date is April 15 of following year
        $dueDate = $year + 1 . "-04-15";

        $formData = [
            "form_type" => "1702",
            "year" => $year,
            "period" => "Annual " . $year,
            "due_date" => $dueDate,
            "gross_income" => round($grossIncome, 2),
            "cost_of_sales" => round($financialData["cost_of_sales"] ?? 0, 2),
            "gross_profit" => round(
                $financialData["gross_profit"] ?? $grossIncome,
                2,
            ),
            "operating_expenses" => round(
                $financialData["operating_expenses"] ?? 0,
                2,
            ),
            "allowable_deductions" => round($allowableDeductions, 2),
            "taxable_income" => round($taxableIncome, 2),
            "regular_tax" => round($regularTax, 2),
            "mcit" => round($mcit, 2),
            "mcit_rate" => $mcitRate,
            "calculation_notice" => "Draft calculation uses the general 25% corporate rate and does not determine small-corporation or MCIT applicability; review against current BIR rules before filing.",
            "tax_type_applied" => $mcit > $regularTax ? "MCIT" : "Regular",
            "tax_due" => round($taxDue, 2),
            "tax_withheld" => round($taxWithheld, 2),
            "tax_credits" => round($taxCredits, 2),
            "total_credits" => round($totalCredits, 2),
            "tax_payable" => round($taxPayable, 2),
            "tax_overpayment" => round($taxOverpayment, 2),
            "total_duties" => round($taxPayable, 2),
            "status" => "draft",
            "created_at" => date("Y-m-d H:i:s"),
            "user_id" => $_SESSION["user_id"] ?? null,
        ];

        $birForm = new BirForm();
        $formId = $birForm->create($formData);

        return array_merge($formData, ["id" => $formId]);
    }

    /**
     * Generate Percentage Tax Return (Form 2551Q)
     * @param int $quarter
     * @param int $year
     * @return array
     */
    public static function generatePercentageTax($quarter, $year)
    {
        $months = self::getQuarterMonths($quarter);
        $totalGrossReceipts = 0;

        foreach ($months as $month) {
            $period = $year . "-" . str_pad($month, 2, "0", STR_PAD_LEFT);
            $totalGrossReceipts += self::getGrossReceipts($period);
        }

        $percentageTaxRate = self::PERCENTAGE_TAX_RATES["gross_receipts"];
        $percentageTax = $totalGrossReceipts * $percentageTaxRate;

        // Calculate due date (25th of month following quarter end)
        $quarterEndMonth = $quarter * 3;
        $dueDateMonth = $quarterEndMonth == 12 ? 1 : $quarterEndMonth + 1;
        $dueDateYear = $quarterEndMonth == 12 ? $year + 1 : $year;
        $dueDate = date(
            "Y-m-d",
            strtotime(
                $dueDateYear .
                    "-" .
                    str_pad($dueDateMonth, 2, "0", STR_PAD_LEFT) .
                    "-25",
            ),
        );

        $formData = [
            "form_type" => "2551Q",
            "period" => "Q" . $quarter . " " . $year,
            "quarter" => $quarter,
            "period_year" => $year,
            "due_date" => $dueDate,
            "gross_receipts" => round($totalGrossReceipts, 2),
            "percentage_tax_rate" => $percentageTaxRate,
            "percentage_tax_due" => round($percentageTax, 2),
            "total_duties" => round($percentageTax, 2),
            "status" => "draft",
            "created_at" => date("Y-m-d H:i:s"),
            "user_id" => $_SESSION["user_id"] ?? null,
        ];

        $birForm = new BirForm();
        $formId = $birForm->create($formData);

        return array_merge($formData, ["id" => $formId]);
    }

    /**
     * Submit to eFPS (Electronic Filing and Payment System)
     * @param array $formData
     * @return array
     */
    public static function submitToEFPS($formData)
    {
        // There is no verified eFPS transport integration in this codebase. Never
        // fabricate a reference number or mark a tax form as submitted without one.
        return [
            "success" => false,
            "message" => "eFPS submission is unavailable because no verified eFPS integration is configured",
        ];
    }

    /**
     * Get all BIR forms for a period
     * @param string $startDate
     * @param string $endDate
     * @return array
     */
    public static function getFormsByPeriod($startDate, $endDate)
    {
        $birForm = new BirForm();
        return $birForm->getByDateRange($startDate, $endDate);
    }

    /**
     * Calculate VAT from transactions
     * @param array $transactions
     * @return array
     */
    public static function calculateVAT($transactions)
    {
        $outputVAT = 0;
        $inputVAT = 0;

        foreach ($transactions as $transaction) {
            if ($transaction["type"] === "sales") {
                $outputVAT += floatval($transaction["amount"]) * self::VAT_RATE;
            } elseif ($transaction["type"] === "purchase") {
                $inputVAT += floatval($transaction["amount"]) * self::VAT_RATE;
            }
        }

        return [
            "output_vat" => round($outputVAT, 2),
            "input_vat" => round($inputVAT, 2),
            "vat_payable" => round($outputVAT - $inputVAT, 2),
        ];
    }

    /**
     * Update form status
     * @param string $formId
     * @param string $newStatus
     * @return array
     */
    public static function updateFormStatus($formId, $newStatus)
    {
        try {
            $birForm = new BirForm();
            $success = $birForm->updateStatus($formId, $newStatus);

            if ($success) {
                return [
                    "success" => true,
                    "message" => "Status updated successfully",
                ];
            } else {
                return [
                    "success" => false,
                    "message" => "Form not found or no changes made",
                ];
            }
        } catch (\Exception $e) {
            error_log("Error updating form status: " . $e->getMessage());
            return ["success" => false, "message" => "Failed to update status"];
        }
    }

    /**
     * Delete a form
     * @param string $formId
     * @return array
     */
    public static function deleteForm($formId)
    {
        try {
            $birForm = new BirForm();
            $success = $birForm->delete($formId);

            if ($success) {
                return [
                    "success" => true,
                    "message" => "Form deleted successfully",
                ];
            } else {
                return ["success" => false, "message" => "Form not found"];
            }
        } catch (\Exception $e) {
            error_log("Error deleting form: " . $e->getMessage());
            return ["success" => false, "message" => "Failed to delete form"];
        }
    }

    /**
     * Get a single form by ID
     * @param string $formId
     * @return array
     */
    public static function getForm($formId)
    {
        try {
            $birForm = new BirForm();
            $form = $birForm->findById($formId);

            if ($form) {
                return ["success" => true, "data" => $form];
            } else {
                return ["success" => false, "message" => "Form not found"];
            }
        } catch (\Exception $e) {
            error_log("Error getting form: " . $e->getMessage());
            return ["success" => false, "message" => "Failed to retrieve form"];
        }
    }

    /**
     * Validate BIR form data
     * @param string $formType
     * @param array $formData
     * @return array
     */
    public static function validateForm($formType, $formData)
    {
        $errors = [];

        switch ($formType) {
            case "RAMSAY 307":
                if (
                    empty($formData["value_of_goods"]) ||
                    $formData["value_of_goods"] <= 0
                ) {
                    $errors[] =
                        "Value of goods is required and must be positive";
                }
                if (
                    $formData["customs_duty"] < 0 ||
                    $formData["import_vat"] < 0
                ) {
                    $errors[] = "Tax amounts cannot be negative";
                }
                break;

            case "2550M":
            case "2550Q":
                if (empty($formData["period"])) {
                    $errors[] = "Period is required";
                }
                if (
                    ($formData["output_vat"] ?? 0) < 0 ||
                    ($formData["input_vat"] ?? 0) < 0
                ) {
                    $errors[] = "VAT amounts cannot be negative";
                }
                break;

            case "1601C":
                if (empty($formData["period"])) {
                    $errors[] = "Period is required";
                }
                if (($formData["total_withheld"] ?? 0) < 0) {
                    $errors[] = "Total withheld cannot be negative";
                }
                break;

            case "2307":
                if (empty($formData["payee_name"])) {
                    $errors[] = "Payee name is required";
                }
                if (($formData["gross_amount"] ?? 0) <= 0) {
                    $errors[] = "Gross amount must be positive";
                }
                break;

            case "1702":
                if (empty($formData["year"])) {
                    $errors[] = "Year is required";
                }
                if (($formData["gross_income"] ?? 0) < 0) {
                    $errors[] = "Gross income cannot be negative";
                }
                break;

            case "2551Q":
                if (empty($formData["period"])) {
                    $errors[] = "Period is required";
                }
                if (($formData["gross_receipts"] ?? 0) < 0) {
                    $errors[] = "Gross receipts cannot be negative";
                }
                break;
        }

        return [
            "valid" => empty($errors),
            "errors" => $errors,
        ];
    }

    /**
     * Get summary of BIR forms
     * @return array
     */
    public static function getSummary()
    {
        $birForm = new BirForm();
        return $birForm->getSummary();
    }

    // ========== Helper Methods ==========

    /**
     * Add the authenticated tenant constraint before any direct financial aggregation.
     *
     * @param array<int,array<string,mixed>> $pipeline
     * @return array<int,array<string,mixed>>
     */
    private static function tenantScopedPipeline(array $pipeline): array
    {
        array_unshift($pipeline, ['$match' => TenantScope::scopedFilter([])]);
        return $pipeline;
    }

    /**
     * Get sales data for a period
     * @param string $period Format: YYYY-MM
     * @return array
     */
    private static function getSalesData($period)
    {
        try {
            $db = DatabaseService::getInstance();
            $collection = $db->getCollection("invoices");

            // Parse period
            [$year, $month] = explode("-", $period);
            $startDate = new UTCDateTime(strtotime("$year-$month-01") * 1000);
            $endDate = new UTCDateTime(
                strtotime("$year-$month-01 +1 month") * 1000,
            );

            // Aggregate sales data
            $pipeline = [
                [
                    '$match' => [
                        "created_at" => [
                            '$gte' => $startDate,
                            '$lt' => $endDate,
                        ],
                    ],
                ],
                [
                    '$group' => [
                        "_id" => null,
                        "total" => ['$sum' => '$total_amount'],
                        "vatable" => ['$sum' => '$vatable_sales'],
                        "zero_rated" => ['$sum' => '$zero_rated_sales'],
                        "exempt" => ['$sum' => '$exempt_sales'],
                    ],
                ],
            ];

            $result = $collection->aggregate(self::tenantScopedPipeline($pipeline))->toArray();

            if (!empty($result)) {
                return [
                    "total" => floatval($result[0]["total"] ?? 0),
                    "vatable" => floatval(
                        $result[0]["vatable"] ?? ($result[0]["total"] ?? 0),
                    ),
                    "zero_rated" => floatval($result[0]["zero_rated"] ?? 0),
                    "exempt" => floatval($result[0]["exempt"] ?? 0),
                ];
            }

            return [
                "total" => 0,
                "vatable" => 0,
                "zero_rated" => 0,
                "exempt" => 0,
            ];
        } catch (\Exception $e) {
            error_log("Error getting sales data: " . $e->getMessage());
            return [
                "total" => 0,
                "vatable" => 0,
                "zero_rated" => 0,
                "exempt" => 0,
            ];
        }
    }

    /**
     * Get purchase data for a period
     * @param string $period Format: YYYY-MM
     * @return array
     */
    private static function getPurchaseData($period)
    {
        try {
            $db = DatabaseService::getInstance();
            $collection = $db->getCollection("orders");

            // Parse period
            [$year, $month] = explode("-", $period);
            $startDate = new UTCDateTime(strtotime("$year-$month-01") * 1000);
            $endDate = new UTCDateTime(
                strtotime("$year-$month-01 +1 month") * 1000,
            );

            // Aggregate purchase data
            $pipeline = [
                [
                    '$match' => [
                        "created_at" => [
                            '$gte' => $startDate,
                            '$lt' => $endDate,
                        ],
                    ],
                ],
                [
                    '$group' => [
                        "_id" => null,
                        "total" => ['$sum' => '$total_amount'],
                    ],
                ],
            ];

            $result = $collection->aggregate(self::tenantScopedPipeline($pipeline))->toArray();

            if (!empty($result)) {
                return [
                    "total" => floatval($result[0]["total"] ?? 0),
                ];
            }

            return ["total" => 0];
        } catch (\Exception $e) {
            error_log("Error getting purchase data: " . $e->getMessage());
            return ["total" => 0];
        }
    }

    /**
     * Get quarter months
     * @param int $quarter
     * @return array
     */
    private static function getQuarterMonths($quarter)
    {
        $quarters = [
            1 => [1, 2, 3],
            2 => [4, 5, 6],
            3 => [7, 8, 9],
            4 => [10, 11, 12],
        ];
        return $quarters[$quarter] ?? [1, 2, 3];
    }

    /**
     * Get withholding data for a period
     * @param string $period Format: YYYY-MM
     * @return array
     */
    private static function getWithholdingData($period)
    {
        try {
            $db = DatabaseService::getInstance();
            $collection = $db->getCollection("payments");

            // Parse period
            [$year, $month] = explode("-", $period);
            $startDate = new UTCDateTime(strtotime("$year-$month-01") * 1000);
            $endDate = new UTCDateTime(
                strtotime("$year-$month-01 +1 month") * 1000,
            );

            // Aggregate withholding data by type
            $pipeline = [
                [
                    '$match' => [
                        "payment_date" => [
                            '$gte' => $startDate,
                            '$lt' => $endDate,
                        ],
                        "withholding_amount" => ['$gt' => 0],
                    ],
                ],
                [
                    '$group' => [
                        "_id" => '$withholding_type',
                        "total" => ['$sum' => '$withholding_amount'],
                    ],
                ],
            ];

            $result = $collection->aggregate(self::tenantScopedPipeline($pipeline))->toArray();

            $withholdingData = [
                "compensation" => 0,
                "professional" => 0,
                "rental" => 0,
                "interest" => 0,
                "contractors" => 0,
            ];

            foreach ($result as $item) {
                $type = $item["_id"] ?? "other";
                $withholdingData[$type] = floatval($item["total"] ?? 0);
            }

            return $withholdingData;
        } catch (\Exception $e) {
            error_log("Error getting withholding data: " . $e->getMessage());
            return [
                "compensation" => 0,
                "professional" => 0,
                "rental" => 0,
                "interest" => 0,
                "contractors" => 0,
            ];
        }
    }

    /**
     * Get payment by ID
     * @param string $paymentId
     * @return array|null
     */
    private static function getPaymentById($paymentId)
    {
        try {
            $db = DatabaseService::getInstance();
            $collection = $db->getCollection("payments");

            $payment = $collection->findOne(TenantScope::scopedIdFilter((string)$paymentId));

            if ($payment) {
                return (array) $payment;
            }

            return null;
        } catch (\Exception $e) {
            error_log("Error getting payment: " . $e->getMessage());
            return null;
        }
    }

    /**
     * Get annual financial data
     * @param int $year
     * @return array
     */
    private static function getAnnualFinancialData($year)
    {
        try {
            $db = DatabaseService::getInstance();

            // Get invoices (sales/income)
            $invoicesCollection = $db->getCollection("invoices");
            $startDate = new UTCDateTime(strtotime("$year-01-01") * 1000);
            $endDate = new UTCDateTime(strtotime($year + 1 . "-01-01") * 1000);

            $salesPipeline = [
                [
                    '$match' => [
                        "created_at" => [
                            '$gte' => $startDate,
                            '$lt' => $endDate,
                        ],
                    ],
                ],
                [
                    '$group' => [
                        "_id" => null,
                        "gross_income" => ['$sum' => '$total_amount'],
                    ],
                ],
            ];

            $salesResult = $invoicesCollection
                ->aggregate(self::tenantScopedPipeline($salesPipeline))
                ->toArray();
            $grossIncome = !empty($salesResult)
                ? floatval($salesResult[0]["gross_income"] ?? 0)
                : 0;

            // Get orders/purchases (cost of sales)
            $ordersCollection = $db->getCollection("orders");
            $costPipeline = [
                [
                    '$match' => [
                        "created_at" => [
                            '$gte' => $startDate,
                            '$lt' => $endDate,
                        ],
                    ],
                ],
                [
                    '$group' => [
                        "_id" => null,
                        "cost_of_sales" => ['$sum' => '$total_amount'],
                    ],
                ],
            ];

            $costResult = $ordersCollection
                ->aggregate(self::tenantScopedPipeline($costPipeline))
                ->toArray();
            $costOfSales = !empty($costResult)
                ? floatval($costResult[0]["cost_of_sales"] ?? 0)
                : 0;

            // Get tax withheld from BIR forms
            $birFormsCollection = $db->getCollection("bir_forms");
            $taxPipeline = [
                [
                    '$match' => [
                        "form_type" => "1601C",
                        "period_year" => $year,
                    ],
                ],
                [
                    '$group' => [
                        "_id" => null,
                        "tax_withheld" => ['$sum' => '$total_withheld'],
                    ],
                ],
            ];

            $taxResult = $birFormsCollection
                ->aggregate(self::tenantScopedPipeline($taxPipeline))
                ->toArray();
            $taxWithheld = !empty($taxResult)
                ? floatval($taxResult[0]["tax_withheld"] ?? 0)
                : 0;

            // Get recorded business expenses from journal entries. Do not estimate expenses.
            $expensesCollection = $db->getCollection("journal_entries");
            $expensePipeline = [
                [
                    '$match' => [
                        "created_at" => [
                            '$gte' => $startDate,
                            '$lt' => $endDate,
                        ],
                    ],
                ],
                ['$unwind' => '$line_items'],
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
                ->aggregate(self::tenantScopedPipeline($expensePipeline))
                ->toArray();
            $operatingExpenses = !empty($expenseResult)
                ? floatval($expenseResult[0]["total_expenses"] ?? 0)
                : 0;

            // Calculate values only from recorded data.
            $grossProfit = max(0, $grossIncome - $costOfSales);
            $allowableDeductions = $costOfSales + $operatingExpenses;

            return [
                "gross_income" => $grossIncome,
                "cost_of_sales" => $costOfSales,
                "gross_profit" => $grossProfit,
                "operating_expenses" => $operatingExpenses,
                "allowable_deductions" => $allowableDeductions,
                "tax_withheld" => $taxWithheld,
                "tax_credits" => 0,
            ];
        } catch (\Exception $e) {
            error_log(
                "Error getting annual financial data: " . $e->getMessage(),
            );
            return [
                "gross_income" => 0,
                "cost_of_sales" => 0,
                "gross_profit" => 0,
                "operating_expenses" => 0,
                "allowable_deductions" => 0,
                "tax_withheld" => 0,
                "tax_credits" => 0,
            ];
        }
    }

    /**
     * Get gross receipts for a period
     * @param string $period Format: YYYY-MM
     * @return float
     */
    private static function getGrossReceipts($period)
    {
        try {
            $db = DatabaseService::getInstance();
            $collection = $db->getCollection("invoices");

            // Parse period
            [$year, $month] = explode("-", $period);
            $startDate = new UTCDateTime(strtotime("$year-$month-01") * 1000);
            $endDate = new UTCDateTime(
                strtotime("$year-$month-01 +1 month") * 1000,
            );

            $pipeline = [
                [
                    '$match' => [
                        "created_at" => [
                            '$gte' => $startDate,
                            '$lt' => $endDate,
                        ],
                        "payment_status" => "paid",
                    ],
                ],
                [
                    '$group' => [
                        "_id" => null,
                        "total" => ['$sum' => '$total_amount'],
                    ],
                ],
            ];

            $result = $collection->aggregate(self::tenantScopedPipeline($pipeline))->toArray();

            if (!empty($result)) {
                return floatval($result[0]["total"] ?? 0);
            }

            return 0.0;
        } catch (\Exception $e) {
            error_log("Error getting gross receipts: " . $e->getMessage());
            return 0.0;
        }
    }

    /**
     * Get upcoming filing deadlines
     * @param int $daysAhead
     * @return array
     */
    public static function getUpcomingDeadlines($daysAhead = 30)
    {
        $birForm = new BirForm();
        return $birForm->getUpcomingDueDates($daysAhead);
    }

    /**
     * Search BIR forms
     * @param string $keyword
     * @param int $limit
     * @return array
     */
    public static function searchForms($keyword, $limit = 50)
    {
        $birForm = new BirForm();
        return $birForm->search($keyword, $limit);
    }

    /**
     * Get forms by type
     * @param string $formType
     * @param int $limit
     * @return array
     */
    public static function getFormsByType($formType, $limit = 50)
    {
        $birForm = new BirForm();
        return $birForm->getByType($formType, $limit);
    }

    /**
     * Get total duties for a period
     * @param string $formType
     * @param string $startDate
     * @param string $endDate
     * @return float
     */
    public static function getTotalDuties(
        $formType = "",
        $startDate = "",
        $endDate = "",
    ) {
        $birForm = new BirForm();
        return $birForm->getTotalDuties($formType, $startDate, $endDate);
    }
}
