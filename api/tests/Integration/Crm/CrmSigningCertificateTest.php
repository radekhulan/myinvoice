<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Crm;

use MyInvoice\Bootstrap;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Repository\SigningProfileRepository;
use MyInvoice\Service\Crm\CrmAggregationService;
use PDO;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Upozornění na konec podpisového certifikátu nad skutečným schématem. Data vznikají
 * v transakci, která se vždy vrátí; čas je posunutý do minulosti, takže se neplete
 * s certifikáty, které v DB už jsou.
 */
#[Group('integration')]
final class CrmSigningCertificateTest extends TestCase
{
    private const VALID_TO = '2001-06-20 12:00:00';

    private PDO $pdo;
    private CrmAggregationService $crm;
    private SigningProfileRepository $profiles;
    private int $supplierId = 0;
    private int $userId = 0;
    private int $profileId = 0;

    protected function setUp(): void
    {
        if (!is_file(dirname(__DIR__, 4) . '/cfg.php')) {
            $this->markTestSkipped('cfg.php neexistuje — test vyžaduje DB.');
        }
        try {
            $c = Bootstrap::buildApp()->getContainer();
            $this->pdo = $c->get(Connection::class)->pdo();
            $this->crm = $c->get(CrmAggregationService::class);
            $this->profiles = $c->get(SigningProfileRepository::class);
        } catch (\Throwable $e) {
            $this->markTestSkipped('DI/DB nedostupné: ' . $e->getMessage());
        }
        $this->supplierId = (int) $this->pdo->query('SELECT MIN(id) FROM supplier')->fetchColumn();
        $this->userId = (int) $this->pdo->query('SELECT MIN(id) FROM users')->fetchColumn();
        if ($this->supplierId === 0 || $this->userId === 0) {
            $this->markTestSkipped('Chybí supplier/user.');
        }

        $this->pdo->beginTransaction();
        $this->pdo->prepare('DELETE FROM crm_action_item_dismissals WHERE supplier_id = ? AND item_type = ?')
            ->execute([$this->supplierId, 'signing_certificate_expiry']);
        $this->pdo->prepare("INSERT INTO signing_profiles (supplier_id, name, code, allowed_usages_json) VALUES (?, 'Test konce', 'test_expiry', '[\"pdf\"]')")
            ->execute([$this->supplierId]);
        $this->profileId = (int) $this->pdo->lastInsertId();
        $this->pdo->prepare("INSERT INTO signing_credentials (profile_id, certificate_path) VALUES (?, 'neexistuje.p12')")
            ->execute([$this->profileId]);
        $this->pdo->prepare("INSERT INTO signature_document_overrides (supplier_id, `usage`, entity_type, entity_id, selection_source, admin_profile_id)
            VALUES (?, 'pdf', 'invoice', 4000000000, 'admin_profile_settings', ?)")
            ->execute([$this->supplierId, $this->profileId]);
    }

    protected function tearDown(): void
    {
        if (isset($this->pdo) && $this->pdo->inTransaction()) {
            $this->pdo->rollBack();
        }
    }

    public function testCardFollowsStoredExpirationRoleAndSupplier(): void
    {
        self::assertNull($this->item('admin'), 'bez známé platnosti není co hlásit');

        $this->profiles->fillMissingCertificateValidTo($this->supplierId, $this->profileId, new \DateTimeImmutable(self::VALID_TO));
        $this->profiles->fillMissingCertificateValidTo($this->supplierId, $this->profileId, new \DateTimeImmutable('2040-01-01'));

        $item = $this->item('admin');
        self::assertSame('Podpisový certifikát platí do 20. 6. 2001', $item['title'] ?? null, 'známá platnost se nepřepisuje');
        self::assertSame('high', $item['severity']);
        self::assertStringContainsString('Test konce', $item['hint']);
        self::assertNull($this->item('accountant'));
        self::assertNull($this->item('admin', $this->supplierId + 100), 'jiný dodavatel');
    }

    public function testExpirationIsNotFilledForForeignSupplier(): void
    {
        $this->profiles->fillMissingCertificateValidTo($this->supplierId + 100, $this->profileId, new \DateTimeImmutable(self::VALID_TO));

        self::assertNull($this->item('admin'));
    }

    public function testHistoricalDismissalHidesCurrentCertificate(): void
    {
        $this->profiles->fillMissingCertificateValidTo($this->supplierId, $this->profileId, new \DateTimeImmutable(self::VALID_TO));
        $this->crm->dismissActionItem($this->supplierId, $this->userId, 'signing_certificate_expiry', 'historical', 'admin');

        self::assertNull($this->item('admin'));
    }

    /** @return array<string,mixed>|null */
    private function item(string $role, ?int $supplierId = null): ?array
    {
        $now = new \DateTimeImmutable('2001-06-15 12:00:00');
        foreach ($this->crm->actionItems($supplierId ?? $this->supplierId, $this->userId, $now, $role)['items'] as $item) {
            if ($item['type'] === 'signing_certificate_expiry') {
                return $item;
            }
        }

        return null;
    }
}
