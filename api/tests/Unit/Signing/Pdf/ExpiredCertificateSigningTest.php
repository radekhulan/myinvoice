<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Unit\Signing\Pdf;

use MyInvoice\Infrastructure\Config\Config;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Repository\SigningProfileRepository;
use MyInvoice\Service\ActivityLogger;
use MyInvoice\Service\Auth\SecretEncryption;
use MyInvoice\Service\Pdf\PdfSigner;
use MyInvoice\Service\Signing\Pdf\NativePdfSignatureBackend;
use MyInvoice\Service\Signing\Pdf\PdfSigningService;
use MyInvoice\Tests\Support\OpensslConfigTrait;
use PHPUnit\Framework\TestCase;

/** Prošlým certifikátem se PDF nepodepíše; o výsledku rozhoduje failure policy. */
final class ExpiredCertificateSigningTest extends TestCase
{
    use OpensslConfigTrait;

    private const PASS = 'testpass';

    private \Pdo\Sqlite $sqlite;
    private PdfSigningService $service;
    /** @var list<string> */
    private array $files = [];

    protected function setUp(): void
    {
        $this->sqlite = new \Pdo\Sqlite('sqlite::memory:');
        $this->sqlite->exec('CREATE TABLE signing_profiles (id INTEGER, supplier_id INTEGER, owner_user_id INTEGER, name TEXT,
            code TEXT, allowed_usages_json TEXT, default_backend TEXT, pdf_tsa_url TEXT, pdf_tsa_username TEXT,
            pdf_tsa_password_enc TEXT, pdf_reason TEXT, is_active INTEGER, created_by INTEGER, created_at TEXT,
            updated_at TEXT, deleted_at TEXT)');
        $this->sqlite->exec('CREATE TABLE signing_credentials (id INTEGER, profile_id INTEGER, certificate_path TEXT,
            certificate_fingerprint TEXT, certificate_subject TEXT, certificate_email TEXT, certificate_valid_from TEXT,
            certificate_valid_to TEXT, certificate_usage_json TEXT, passphrase_policy TEXT, passphrase_profile_id TEXT,
            encrypted_passphrase TEXT, is_active INTEGER, created_by INTEGER, created_at TEXT, updated_at TEXT, deleted_at TEXT)');
        $this->sqlite->exec('CREATE TABLE pdf_signature_output_settings (supplier_id INTEGER, `usage` TEXT, output_type TEXT,
            enabled INTEGER, backend TEXT, selection_source TEXT, user_profile_fallback TEXT, default_profile_id INTEGER,
            failure_policy TEXT, signature_config_json TEXT)');
        $this->sqlite->exec('CREATE TABLE signature_document_overrides (supplier_id INTEGER, `usage` TEXT, entity_type TEXT,
            entity_id INTEGER)');
        $this->sqlite->exec('CREATE TABLE signature_user_profiles (supplier_id INTEGER, `usage` TEXT,
            output_type TEXT, user_id INTEGER, profile_id INTEGER)');
        $this->sqlite->exec('CREATE TABLE activity_log (supplier_id INTEGER, user_id INTEGER, action TEXT, entity_type TEXT,
            entity_id INTEGER, payload TEXT, ip BLOB, user_agent TEXT)');
        $this->sqlite->exec("INSERT INTO signing_profiles VALUES (1, 7, NULL, 'Test', 'test', '[\"pdf\"]', 'native', NULL, NULL,
            NULL, NULL, 1, NULL, '', '', NULL)");

        $cfg = new Config(['app' => ['pepper' => 'unit-test-pepper']]);
        $db = new Connection($cfg);
        new \ReflectionProperty(Connection::class, 'pdo')->setValue($db, $this->sqlite);
        $this->service = new PdfSigningService(
            $cfg,
            new ActivityLogger($db),
            new NativePdfSignatureBackend(new PdfSigner(new SecretEncryption($cfg))),
            new SigningProfileRepository($db),
        );
    }

    protected function tearDown(): void
    {
        foreach ($this->files as $file) {
            @unlink($file);
            @unlink($file . '.signed');
        }
    }

    public function testValidCertificateSigns(): void
    {
        $this->configure(days: 10, policy: 'fallback_unsigned');
        $pdf = $this->pdf();

        self::assertTrue($this->service->willSignDocument(['id' => 7], 'invoice', 5));
        self::assertSame($pdf . '.signed', $this->service->signSupplierPdfIfEnabled($pdf, ['id' => 7], 'invoice', 5));
        self::assertSame('signing.pdf_signed', $this->lastLog()['action']);
    }

    public function testExpiredCertificateFallsBackToUnsignedPdf(): void
    {
        $this->configure(days: 0, policy: 'fallback_unsigned');
        $pdf = $this->pdf();
        $original = file_get_contents($pdf);

        self::assertFalse($this->service->willSignDocument(['id' => 7], 'invoice', 5));
        self::assertSame($pdf, $this->service->signSupplierPdfIfEnabled($pdf, ['id' => 7], 'invoice', 5));
        self::assertSame($original, file_get_contents($pdf));
        self::assertFileDoesNotExist($pdf . '.signed');

        $log = $this->lastLog();
        self::assertSame('signing.failed', $log['action']);
        self::assertSame('fallback_unsigned', $log['payload']['status']);
        self::assertStringContainsString('Podpisový certifikát vypršel', $log['payload']['error']);
    }

    public function testExpiredCertificateStopsOutputWhenFailClosed(): void
    {
        $this->configure(days: 0, policy: 'fail_closed');
        $pdf = $this->pdf();

        try {
            $this->service->signSupplierPdfIfEnabled($pdf, ['id' => 7], 'invoice', 5);
            self::fail('Očekávána výjimka.');
        } catch (\RuntimeException $e) {
            self::assertSame('PDF podpis selhal.', $e->getMessage());
        }
        self::assertSame('failed', $this->lastLog()['payload']['status']);
    }

    /** Certifikát převzatý migrací nemá platnost v DB; doplní se při prvním podpisu. */
    public function testMissingExpirationIsFilledOnSigning(): void
    {
        $this->configure(days: 10, policy: 'fallback_unsigned', storeValidTo: false);
        $this->service->signSupplierPdfIfEnabled($this->pdf(), ['id' => 7], 'invoice', 5);

        $stored = (string) $this->sqlite->query('SELECT certificate_valid_to FROM signing_credentials')->fetchColumn();
        self::assertEqualsWithDelta(time() + 10 * 86400, strtotime($stored), 60);
    }

    public function testMissingExpirationIsFilledWhenCertificateAlreadyExpired(): void
    {
        $this->configure(days: 0, policy: 'fallback_unsigned', storeValidTo: false);
        $pdf = $this->pdf();
        self::assertTrue($this->service->willSignDocument(['id' => 7], 'invoice', 5), 'platnost zatím není známá');

        self::assertSame($pdf, $this->service->signSupplierPdfIfEnabled($pdf, ['id' => 7], 'invoice', 5));
        self::assertFalse($this->service->willSignDocument(['id' => 7], 'invoice', 5));
    }

    public function testExpiredUserProfileDoesNotHideValidOne(): void
    {
        $this->configure(days: 10, policy: 'fallback_unsigned');
        $this->sqlite->exec("UPDATE pdf_signature_output_settings SET selection_source = 'logged_in_user'");
        $this->sqlite->exec('UPDATE signing_profiles SET owner_user_id = 3');
        $this->sqlite->exec("INSERT INTO signing_profiles SELECT 2, supplier_id, 3, 'A prošlý', 'old', allowed_usages_json,
            default_backend, NULL, NULL, NULL, NULL, 1, NULL, '', '', NULL FROM signing_profiles");
        $this->sqlite->exec("INSERT INTO signing_credentials SELECT 2, 2, 'chybi.p12', NULL, NULL, NULL, NULL,
            '2020-01-01 00:00:00', NULL, passphrase_policy, NULL, encrypted_passphrase, 1, NULL, '', '', NULL FROM signing_credentials");

        $this->service->signSupplierPdfIfEnabled($this->pdf(), ['id' => 7], 'invoice', 5, 3);

        $log = $this->lastLog();
        self::assertSame('signing.pdf_signed', $log['action']);
        self::assertSame('test', $log['payload']['profile_code']);
    }

    private function configure(int $days, string $policy, bool $storeValidTo = true): void
    {
        $ssl = self::opensslConfigArgs();
        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA] + $ssl);
        $csr = $key ? openssl_csr_new(['commonName' => 'Test Signer', 'countryName' => 'CZ'], $key, $ssl ?: null) : false;
        $x509 = $csr ? openssl_csr_sign($csr, null, $key, $days, $ssl ?: null) : false;
        if ($x509 === false) {
            self::markTestSkipped('openssl ext neumí vygenerovat test cert (chybí openssl.cnf).');
        }
        $validTo = (int) openssl_x509_parse($x509)['validTo_time_t'];
        if ($days === 0) {
            // openssl_csr_sign() neumí zápornou platnost; certifikát na 0 dní vyprší hned.
            self::assertLessThanOrEqual(time(), $validTo);
            while (time() <= $validTo) {
                usleep(100_000);
            }
        }
        openssl_pkcs12_export($x509, $p12, $key, self::PASS);
        $path = $this->tempFile('p12-');
        file_put_contents($path, $p12);

        $this->sqlite->prepare("INSERT INTO signing_credentials VALUES (1, 1, ?, NULL, NULL, NULL, NULL, ?, NULL,
            'encrypted_store', NULL, ?, 1, NULL, '', '', NULL)")
            ->execute([$path, $storeValidTo ? date('Y-m-d H:i:s', $validTo) : null, self::PASS]);
        $this->sqlite->prepare("INSERT INTO pdf_signature_output_settings VALUES (7, 'pdf', 'invoice', 1, 'native',
            'admin_profile_settings', 'fallback_unsigned', 1, ?, NULL)")->execute([$policy]);
    }

    private function pdf(): string
    {
        $mpdf = new \Mpdf\Mpdf([
            'mode' => 'utf-8', 'format' => 'A4', 'tempDir' => sys_get_temp_dir(), 'default_font' => 'dejavusans',
        ]);
        $mpdf->WriteHTML('<p>Test</p>');
        $path = $this->tempFile('pdf-');
        file_put_contents($path, $mpdf->Output('', \Mpdf\Output\Destination::STRING_RETURN));

        return $path;
    }

    private function tempFile(string $prefix): string
    {
        return $this->files[] = (string) tempnam(sys_get_temp_dir(), $prefix);
    }

    /** @return array{action:string,payload:array<string,mixed>} */
    private function lastLog(): array
    {
        $row = $this->sqlite->query('SELECT action, payload FROM activity_log ORDER BY rowid DESC LIMIT 1')
            ->fetch(\PDO::FETCH_ASSOC);

        return ['action' => (string) $row['action'], 'payload' => json_decode((string) $row['payload'], true)];
    }
}
