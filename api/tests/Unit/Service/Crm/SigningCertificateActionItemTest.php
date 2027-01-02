<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Unit\Service\Crm;

use MyInvoice\Infrastructure\Config\Config;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Service\Crm\CrmAggregationService;
use MyInvoice\Service\Invoice\OverduePolicy;
use PDO;
use PDOStatement;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Upozornění na konec platnosti podpisového certifikátu v „Akce pro tebe". */
final class SigningCertificateActionItemTest extends TestCase
{
    private const SUPPLIER = 7;
    private const ADMIN = 1;
    private const ACCOUNTANT = 2;

    private \Pdo\Sqlite $sqlite;
    private CrmAggregationService $crm;
    private \DateTimeImmutable $now;
    /** @var list<array<string,mixed>> */
    private array $dismissals = [];

    protected function setUp(): void
    {
        $this->now = new \DateTimeImmutable('2030-06-15 12:00:00');
        $this->sqlite = new \Pdo\Sqlite('sqlite::memory:');
        $this->sqlite->exec('CREATE TABLE signing_profiles (id INTEGER, supplier_id INTEGER, owner_user_id INTEGER, name TEXT,
            is_active INTEGER, deleted_at TEXT)');
        $this->sqlite->exec('CREATE TABLE signing_credentials (profile_id INTEGER, certificate_valid_to TEXT,
            is_active INTEGER, deleted_at TEXT, certificate_fingerprint TEXT)');
        $this->sqlite->exec('CREATE TABLE pdf_signature_output_settings (supplier_id INTEGER, default_profile_id INTEGER,
            enabled INTEGER, `usage` TEXT)');
        $this->sqlite->exec('CREATE TABLE signature_document_overrides (supplier_id INTEGER, admin_profile_id INTEGER)');
        $this->sqlite->exec('CREATE TABLE email_profiles (supplier_id INTEGER, signing_profile_id INTEGER,
            is_active INTEGER, deleted_at TEXT)');

        $pdo = $this->createStub(PDO::class);
        $pdo->method('prepare')->willReturnCallback(function (string $sql) {
            if (str_contains($sql, 'FROM signing_credentials c')) {
                return $this->sqlite->prepare($sql);
            }
            $stmt = $this->createStub(PDOStatement::class);
            $stmt->method('fetchAll')->willReturn(
                str_contains($sql, 'SELECT item_type, mode') ? $this->dismissals : [],
            );
            $stmt->method('fetch')->willReturn(false);
            $stmt->method('fetchColumn')->willReturn(0);
            return $stmt;
        });
        $db = new Connection(new Config([]));
        new \ReflectionProperty(Connection::class, 'pdo')->setValue($db, $pdo);
        $this->crm = new CrmAggregationService($db, new OverduePolicy(new Config([])));
    }

    /** @return array<string, array{string, ?string, ?string, ?string}> */
    public static function boundaries(): array
    {
        return [
            'víc než 30 dní'   => ['2030-07-15 12:00:01', null, null, null],
            'přesně 30 dní'    => ['2030-07-15 12:00:00', 'medium', 'platí do 15. 7. 2030', 'za 30 dní'],
            'těsně nad 7 dní'  => ['2030-06-22 12:00:01', 'medium', 'platí do 22. 6. 2030', 'za 7 dní'],
            'přesně 7 dní'     => ['2030-06-22 12:00:00', 'high', 'platí do 22. 6. 2030', 'za 7 dní'],
            '2 dny'            => ['2030-06-17 13:00:00', 'high', 'platí do 17. 6. 2030', 'za 2 dny'],
            '1 den'            => ['2030-06-16 13:00:00', 'high', 'platí do 16. 6. 2030', 'za 1 den'],
            'poslední hodiny'  => ['2030-06-15 18:00:00', 'high', 'platí do 15. 6. 2030', 'během 24 hodin'],
            'vypršel'          => ['2030-06-04 08:00:00', 'high', 'vypršel 4. 6. 2030', 'už nepodepisují'],
        ];
    }

    #[DataProvider('boundaries')]
    public function testSeverityAndTextFollowRemainingTime(string $validTo, ?string $severity, ?string $title, ?string $hint): void
    {
        $this->supplierProfile(1, $validTo);

        $item = $this->item('admin', self::ADMIN);

        if ($severity === null) {
            self::assertNull($item);
            return;
        }
        self::assertNotNull($item);
        self::assertSame($severity, $item['severity']);
        self::assertStringContainsString((string) $title, $item['title']);
        self::assertStringContainsString((string) $hint, $item['hint']);
        self::assertSame('/admin/electronic-signatures', $item['link']);
    }

    public function testEarliestExpirationWins(): void
    {
        $this->supplierProfile(1, '2030-07-10 12:00:00');
        $this->supplierProfile(2, '2030-06-18 12:00:00');

        self::assertStringContainsString('18. 6. 2030', (string) $this->item('admin', self::ADMIN)['title']);
    }

    public function testUnusedOrInactiveProfilesAreIgnored(): void
    {
        $expired = '2030-06-01 00:00:00';
        $this->profile(1, null, $expired);                       // nepoužitý žádným výstupem
        $this->supplierProfile(2, $expired, outputEnabled: false);
        $this->profile(3, null, $expired, profileActive: 0);
        $this->outputSetting(3);
        $this->profile(4, null, $expired, credentialActive: 0);
        $this->outputSetting(4);
        $this->profile(5, null, $expired, supplierId: 8);        // jiný dodavatel
        $this->outputSetting(5, supplierId: 8);
        $this->profile(6, null, null);                           // platnost není známá
        $this->outputSetting(6);
        $this->profile(7, null, $expired);                       // S/MIME není zapnuté
        $this->sqlite->exec('INSERT INTO email_profiles VALUES (7, 7, 1, NULL)');

        self::assertNull($this->item('admin', self::ADMIN));
    }

    public function testProfileUsedOnlyByDocumentOverrideIsWatched(): void
    {
        $this->profile(1, null, '2030-06-01 00:00:00');
        $this->sqlite->exec('INSERT INTO signature_document_overrides VALUES (7, 1)');

        self::assertNotNull($this->item('admin', self::ADMIN));
    }

    public function testProfileUsedOnlyByEmailProfileIsWatched(): void
    {
        $this->profile(1, null, '2030-06-01 00:00:00');
        $this->sqlite->exec('INSERT INTO email_profiles VALUES (7, 1, 1, NULL)');
        $this->sqlite->exec("INSERT INTO pdf_signature_output_settings VALUES (7, NULL, 1, 'email_smime')");

        self::assertNotNull($this->item('admin', self::ADMIN));
    }

    public function testVisibilityFollowsRoleAndOwnership(): void
    {
        $this->supplierProfile(1, '2030-06-01 00:00:00');
        self::assertNull($this->item('accountant', self::ACCOUNTANT), 'profil dodavatele spravuje admin');
        self::assertNull($this->item('readonly', 3));
        self::assertNull($this->item(null, null));

        $this->profile(2, self::ACCOUNTANT, '2030-06-02 00:00:00');
        self::assertStringContainsString('2. 6. 2030', (string) $this->item('accountant', self::ACCOUNTANT)['title']);
        self::assertStringContainsString('1. 6. 2030', (string) $this->item('admin', self::ADMIN)['title']);
    }

    public function testAdminSeesPersonalProfilesOfOtherUsers(): void
    {
        $this->profile(1, self::ACCOUNTANT, '2030-06-02 00:00:00');

        self::assertStringContainsString('Profil „Profil 1“', (string) $this->item('admin', self::ADMIN)['hint']);
        self::assertNull($this->item('accountant', 99), 'cizí osobní profil');
    }

    public function testHistoricalDismissalHidesOnlyCurrentCertificate(): void
    {
        $this->supplierProfile(1, '2030-06-20 12:00:00');
        $this->dismissals = [[
            'item_type' => 'signing_certificate_expiry',
            'mode' => 'historical',
            'dismissed_until' => null,
            'baseline_ids' => json_encode(['1:' . new \DateTimeImmutable('2030-06-20 12:00:00')->getTimestamp() . ':']),
        ]];
        self::assertNull($this->item('admin', self::ADMIN));

        $this->supplierProfile(2, '2030-06-20 12:00:00');
        self::assertStringContainsString('Profil 2', $this->item('admin', self::ADMIN)['hint']);
        $this->sqlite->exec('DELETE FROM signing_credentials WHERE profile_id = 2');

        // Nový certifikát přepíše tentýž řádek; blížící se konec musí být znovu vidět.
        $this->sqlite->exec("UPDATE signing_credentials SET certificate_valid_to = '2031-06-20 12:00:00'");
        $this->now = new \DateTimeImmutable('2031-06-10 12:00:00');
        self::assertNotNull($this->item('admin', self::ADMIN));
    }

    public function testHistoricalSnapshotContainsExpirationInsteadOfId(): void
    {
        $this->supplierProfile(1, '2020-01-02 03:04:05');

        $ids = new \ReflectionMethod($this->crm, 'snapshotCurrentIds')
            ->invoke($this->crm, self::SUPPLIER, 'signing_certificate_expiry', self::ADMIN, 'admin');

        self::assertSame(['1:' . new \DateTimeImmutable('2020-01-02 03:04:05')->getTimestamp() . ':'], $ids);
        self::assertSame([], new \ReflectionMethod($this->crm, 'snapshotCurrentIds')
            ->invoke($this->crm, self::SUPPLIER, 'signing_certificate_expiry', self::ACCOUNTANT, 'accountant'));
    }

    /** @return array<string,mixed>|null */
    private function item(?string $role, ?int $userId): ?array
    {
        $items = $this->crm->actionItems(self::SUPPLIER, $userId, $this->now, $role)['items'];
        $found = array_values(array_filter($items, static fn (array $i) => $i['type'] === 'signing_certificate_expiry'));
        self::assertLessThanOrEqual(1, count($found));

        return $found[0] ?? null;
    }

    private function supplierProfile(int $id, string $validTo, bool $outputEnabled = true): void
    {
        $this->profile($id, null, $validTo);
        $this->outputSetting($id, enabled: $outputEnabled);
    }

    private function profile(
        int $id,
        ?int $owner,
        ?string $validTo,
        int $profileActive = 1,
        int $credentialActive = 1,
        int $supplierId = self::SUPPLIER,
    ): void {
        $this->sqlite->prepare('INSERT INTO signing_profiles VALUES (?, ?, ?, ?, ?, NULL)')
            ->execute([$id, $supplierId, $owner, 'Profil ' . $id, $profileActive]);
        $this->sqlite->prepare('INSERT INTO signing_credentials VALUES (?, ?, ?, NULL, NULL)')
            ->execute([$id, $validTo, $credentialActive]);
    }

    private function outputSetting(int $profileId, bool $enabled = true, int $supplierId = self::SUPPLIER): void
    {
        $this->sqlite->prepare("INSERT INTO pdf_signature_output_settings VALUES (?, ?, ?, 'pdf')")
            ->execute([$supplierId, $profileId, $enabled ? 1 : 0]);
    }
}
