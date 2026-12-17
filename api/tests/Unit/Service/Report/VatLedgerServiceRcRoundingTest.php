<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Unit\Service\Report;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Repository\TaxConstantsRepository;
use MyInvoice\Service\Report\KontrolniHlaseniBuilder;
use MyInvoice\Service\Report\VatClassificationMapper;
use MyInvoice\Service\Report\VatLedgerService;
use PDO;
use PHPUnit\Framework\TestCase;

/**
 * RC samovyměření z cizoměnového dokladu s více položkami: daň se počítá z CELKOVÉHO
 * základu dokladu (§ 37 písm. a) ZDPH, § 146 odst. 3 DŘ — zákaz postupného
 * zaokrouhlování), ne jako součet daní zaokrouhlených po položkách.
 *
 * Reálný případ: pořízení zboží z DE, 50,00 + 1,70 + 15,00 EUR, kurz 24,385.
 *   po položkách: 1 219,25 + 41,45 + 365,78 = 1 626,48 Kč; daň 256,04 + 8,70 + 76,81 = 341,55 Kč
 *   za doklad:    66,70 × 24,385 = 1 626,48 Kč;            daň 1 626,48 × 21 % = 341,56 Kč
 */
final class VatLedgerServiceRcRoundingTest extends TestCase
{
    private PDO $pdo;
    private VatLedgerService $ledger;
    private KontrolniHlaseniBuilder $kh;
    private VatClassificationMapper $mapper;

    protected function setUp(): void
    {
        $this->pdo = new PDO('sqlite::memory:');
        $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        $this->createSchema();
        $this->seed();

        $config = $this->createStub(\MyInvoice\Infrastructure\Config\Config::class);
        $conn = new Connection($config);
        (new \ReflectionClass($conn))->getProperty('pdo')->setValue($conn, $this->pdo);

        $taxConstants = new TaxConstantsRepository($conn);
        $this->ledger = new VatLedgerService($conn, $taxConstants);
        $this->kh = new KontrolniHlaseniBuilder($conn, $this->ledger, $taxConstants);
        $this->mapper = new VatClassificationMapper($conn, $this->ledger);
    }

    public function testMultiItemEurAcquisitionTaxIsComputedFromDocumentBase(): void
    {
        $this->insertRcPurchase(30, '2026-11-18', 24.385, [50.00, 1.70, 15.00]);

        $rows = $this->purchaseRows('2026-11-01', '2026-11-30');
        $this->assertCount(3, $rows, 'řádky ledgeru zůstávají po položkách');
        $this->assertEqualsWithDelta(1626.48, array_sum(array_column($rows, 'base_czk')), 0.001);
        $this->assertEqualsWithDelta(341.56, array_sum(array_column($rows, 'vat_czk')), 0.001, '1 626,48 × 21 %, ne 341,55 po položkách');
        $this->assertEqualsWithDelta(341.56, array_sum(array_column($rows, 'deduction_vat_czk')), 0.001, 'zrcadlový odpočet ř. 43');

        $xml = new \SimpleXMLElement($this->kh->build(1, 2026, 11, 'monthly')['xml']);
        $a2 = $xml->xpath('//VetaA2');
        $this->assertCount(1, $a2);
        $this->assertSame('1626.48', (string) $a2[0]['zakl_dane1']);
        $this->assertSame('341.56', (string) $a2[0]['dan1']);
    }

    public function testBaseIsAlsoReconciledToDocumentTotal(): void
    {
        // 3 × 0,15 EUR × 24,385: po položkách 3 × 3,66 = 10,98 Kč, za doklad 0,45 × 24,385 = 10,97 Kč.
        $this->insertRcPurchase(31, '2026-11-20', 24.385, [0.15, 0.15, 0.15]);

        $rows = $this->purchaseRows('2026-11-01', '2026-11-30');
        $this->assertEqualsWithDelta(10.97, array_sum(array_column($rows, 'base_czk')), 0.001);
        $this->assertEqualsWithDelta(2.30, array_sum(array_column($rows, 'vat_czk')), 0.001, '10,97 × 21 % = 2,3037');
    }

    public function testRoundingLeavesZeroValueAssetLineEmpty(): void
    {
        $this->insertRcPurchase(32, '2026-11-21', 24.385, [0.15, 0.15, 0.15, 0.0]);
        $this->pdo->exec('UPDATE purchase_invoice_items SET is_fixed_asset = 1 WHERE id = 3203');

        $rows = $this->purchaseRows('2026-11-01', '2026-11-30');
        foreach (['base_czk', 'vat_czk', 'deduction_base_czk', 'deduction_vat_czk'] as $field) {
            $this->assertSame(0.0, $rows[3][$field]);
        }
        $this->assertEqualsWithDelta(10.97, array_sum(array_column($rows, 'base_czk')), 0.001);
        $this->assertEqualsWithDelta(2.30, array_sum(array_column($rows, 'vat_czk')), 0.001);
    }

    public function testNegativeCorrectionWithProportionalDeductionIsReportedInTaxDatePeriod(): void
    {
        $this->insertRcPurchase(33, '2026-11-24', 24.385, [-50.00, -1.70, -15.00, 0.0]);
        $this->pdo->exec("UPDATE purchase_invoices SET document_kind = 'credit_note', issue_date = '2026-12-01',
            vat_deduction = 'proportional', vat_deduction_percent = 49.25 WHERE id = 33");

        $lines = $this->mapper->aggregateForDphPriznani(1, 2026, 11);
        $this->assertEqualsWithDelta(-1626.48, $lines[3]['base'], 0.001);
        $this->assertEqualsWithDelta(-341.56, $lines[3]['vat'], 0.001);
        $this->assertEqualsWithDelta(-813.24, $lines[43]['base'], 0.001);
        $this->assertEqualsWithDelta(-170.78, $lines[43]['vat'], 0.001);
        $this->assertSame([], $this->mapper->aggregateForDphPriznani(1, 2026, 12));
    }

    public function testMixedRatesAndNoDeductionKeepSeparateOutputLines(): void
    {
        $this->insertRcPurchase(34, '2026-11-25', 24.385, [0.15, 0.15, 0.15, 0.15]);
        $this->pdo->exec('UPDATE purchase_invoice_items SET vat_rate_snapshot = 12 WHERE id >= 3402');
        $this->pdo->exec("UPDATE purchase_invoices SET vat_deduction = 'none' WHERE id = 34");

        $lines = $this->mapper->aggregateForDphPriznani(1, 2026, 11);
        $this->assertEqualsWithDelta(7.32, $lines[3]['base'], 0.001);
        $this->assertEqualsWithDelta(1.54, $lines[3]['vat'], 0.001);
        $this->assertEqualsWithDelta(7.32, $lines[4]['base'], 0.001);
        $this->assertEqualsWithDelta(0.88, $lines[4]['vat'], 0.001);
        $this->assertArrayNotHasKey(43, $lines);
        $this->assertArrayNotHasKey(44, $lines);
    }

    public function testSingleItemIsUnchanged(): void
    {
        $this->insertRcPurchase(32, '2026-11-21', 24.385, [66.70]);
        $rows = $this->purchaseRows('2026-11-01', '2026-11-30');
        $this->assertCount(1, $rows);
        $this->assertEqualsWithDelta(1626.48, $rows[0]['base_czk'], 0.001);
        $this->assertEqualsWithDelta(341.56, $rows[0]['vat_czk'], 0.001);
    }

    // ───── helpers ───────────────────────────────────────────────────────────

    /** @return list<array<string,mixed>> jen purchase řádky ledgeru */
    private function purchaseRows(string $start, string $end): array
    {
        return array_values(array_filter(
            $this->ledger->rows(1, $start, $end),
            static fn (array $r) => $r['source'] === 'purchase',
        ));
    }

    /** @param list<float> $itemsEur základy položek v EUR (dodavatel fakturuje bez DPH) */
    private function insertRcPurchase(int $id, string $date, float $rate, array $itemsEur): void
    {
        $this->pdo->prepare("INSERT INTO purchase_invoices (id, supplier_id, vendor_id, varsymbol, vendor_invoice_number, document_kind, issue_date, tax_date, currency_id, exchange_rate, reverse_charge, status, vat_classification_code, total_with_vat)
            VALUES (?, 1, 202, ?, ?, 'invoice', ?, ?, 2, ?, 1, 'received', '23', ?)")
            ->execute([$id, 'PF' . $id, 'VD' . $id, $date, $date, $rate, array_sum($itemsEur)]);
        foreach ($itemsEur as $n => $base) {
            $this->pdo->prepare("INSERT INTO purchase_invoice_items (id, purchase_invoice_id, vat_rate_snapshot, description, total_without_vat, total_vat, vat_classification_code)
                VALUES (?, ?, 21.0, 'zboží', ?, 0, NULL)")
                ->execute([$id * 100 + $n, $id, $base]);
        }
    }

    private function createSchema(): void
    {
        $this->pdo->exec("CREATE TABLE currencies (id INTEGER PRIMARY KEY, code TEXT NOT NULL)");
        $this->pdo->exec("INSERT INTO currencies (id, code) VALUES (1, 'CZK'), (2, 'EUR')");
        $this->pdo->exec("CREATE TABLE countries (id INTEGER PRIMARY KEY, iso2 TEXT NOT NULL, is_eu INTEGER NOT NULL DEFAULT 0)");
        $this->pdo->exec("INSERT INTO countries (id, iso2, is_eu) VALUES (1,'CZ',1), (4,'DE',1), (9,'US',0)");
        $this->pdo->exec("CREATE TABLE tax_constants (year INTEGER PRIMARY KEY, data TEXT NOT NULL)");
        // Plné sloupce pro KontrolniHlaseniBuilder::loadSupplier (VetaP).
        $this->pdo->exec("CREATE TABLE supplier (
            id INTEGER PRIMARY KEY, company_name TEXT NOT NULL DEFAULT '', street TEXT NULL,
            city TEXT NULL, zip TEXT NULL, country_id INTEGER NULL, ic TEXT NULL, dic TEXT NULL,
            is_vat_payer INTEGER NOT NULL DEFAULT 1, is_identified INTEGER NOT NULL DEFAULT 0,
            taxpayer_type TEXT NULL, vat_period TEXT NULL, financial_office_code TEXT NULL,
            workplace_code TEXT NULL, data_box_id TEXT NULL, email TEXT NULL, phone TEXT NULL,
            cz_nace_code TEXT NULL, street_number_pop TEXT NULL, street_number_orient TEXT NULL,
            opr_jmeno TEXT NULL, opr_prijmeni TEXT NULL, opr_postaveni TEXT NULL,
            sest_jmeno TEXT NULL, sest_prijmeni TEXT NULL, sest_telefon TEXT NULL,
            sest_email TEXT NULL, sest_funkce TEXT NULL
        )");
        $this->pdo->exec("INSERT INTO supplier (id, company_name, country_id, ic, dic, is_vat_payer, taxpayer_type, financial_office_code)
            VALUES (1,'Test s.r.o.',1,'12345678','CZ12345678',1,'po','451')");
        $this->pdo->exec("CREATE TABLE clients (
            id INTEGER PRIMARY KEY, company_name TEXT NOT NULL DEFAULT '', dic TEXT NULL, country_id INTEGER NULL
        )");
        $this->pdo->exec("INSERT INTO clients (id, company_name, dic, country_id) VALUES
            (200,'Odběratel CZ','CZ22222220',1), (201,'Dodavatel CZ','CZ33333330',1), (202,'Lieferant GmbH','DE123456789',4)");
        $this->pdo->exec("CREATE TABLE vat_classifications (
            id INTEGER PRIMARY KEY AUTOINCREMENT, supplier_id INTEGER NULL, code TEXT NOT NULL, label TEXT NOT NULL,
            direction TEXT NOT NULL, dphdp3_line TEXT NULL, dphdp3_line_secondary TEXT NULL, kh_section TEXT NULL,
            vat_rate REAL NULL, is_reverse_charge INTEGER NOT NULL DEFAULT 0, kod_pred_pl TEXT NULL,
            kh_regime_code TEXT NULL, kh_bad_debt TEXT NULL, display_order INTEGER NOT NULL DEFAULT 0,
            archived INTEGER NOT NULL DEFAULT 0
        )");
        $this->pdo->exec("CREATE TABLE purchase_invoices (
            id INTEGER PRIMARY KEY, supplier_id INTEGER NOT NULL, vendor_id INTEGER NOT NULL, varsymbol TEXT NULL,
            vendor_invoice_number TEXT NULL, document_kind TEXT NULL, issue_date TEXT NOT NULL, tax_date TEXT NULL,
            currency_id INTEGER NOT NULL, exchange_rate REAL NULL, reverse_charge INTEGER NOT NULL DEFAULT 0,
            status TEXT NOT NULL DEFAULT 'received', vat_classification_code TEXT NULL,
            vat_deduction TEXT NOT NULL DEFAULT 'full', vat_deduction_percent REAL NOT NULL DEFAULT 100,
            is_fixed_asset INTEGER NOT NULL DEFAULT 0, total_with_vat REAL NOT NULL DEFAULT 0
        )");
        $this->pdo->exec("CREATE TABLE purchase_invoice_items (
            id INTEGER PRIMARY KEY, purchase_invoice_id INTEGER NOT NULL, vat_rate_snapshot REAL NOT NULL,
            description TEXT NULL, total_without_vat REAL NOT NULL, total_vat REAL NOT NULL,
            vat_classification_code TEXT NULL, is_fixed_asset INTEGER NOT NULL DEFAULT 0
        )");
        $this->pdo->exec("CREATE TABLE invoices (
            id INTEGER PRIMARY KEY, supplier_id INTEGER NOT NULL, client_id INTEGER NULL, varsymbol TEXT NULL,
            issue_date TEXT NOT NULL, tax_date TEXT NULL, currency_id INTEGER NOT NULL, exchange_rate REAL NULL,
            reverse_charge INTEGER NOT NULL DEFAULT 0, status TEXT NOT NULL DEFAULT 'issued',
            invoice_type TEXT NOT NULL DEFAULT 'invoice', vat_classification_code TEXT NULL, total_with_vat REAL NOT NULL DEFAULT 0
        )");
        $this->pdo->exec("CREATE TABLE invoice_items (
            id INTEGER PRIMARY KEY, invoice_id INTEGER NOT NULL, vat_rate_snapshot REAL NOT NULL,
            description TEXT NULL, total_without_vat REAL NOT NULL, total_vat REAL NOT NULL,
            vat_classification_code TEXT NULL, oss_applicable INTEGER NOT NULL DEFAULT 0
        )");
    }

    private function seed(): void
    {
        $this->pdo->prepare("INSERT INTO vat_classifications
            (supplier_id, code, label, direction, dphdp3_line, dphdp3_line_secondary, kh_section, vat_rate, is_reverse_charge, display_order, archived)
            VALUES (NULL, '23', 'Pořízení zboží z JČS 21 %', 'purchase', '3', '43', 'A.2', 21.0, 1, 0, 0)")
            ->execute();
    }
}
