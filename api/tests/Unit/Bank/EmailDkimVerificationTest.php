<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Unit\Bank;

use MyInvoice\Service\Bank\EmailNotice\EmailAuthenticationVerifier;
use PHPUnit\Framework\TestCase;

final class EmailDkimVerificationTest extends TestCase
{
    private const string SENDER = 'Banka <info@banka.example>';
    private const string BODY = "Castka:  100,00 CZK \r\nVS: 123\r\n\r\n";

    private static \OpenSSLAsymmetricKey $key;
    private static string $record;

    public static function setUpBeforeClass(): void
    {
        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        self::assertNotFalse($key);
        self::$key = $key;
        $pem = (string) (openssl_pkey_get_details($key)['key'] ?? '');
        self::$record = 'v=DKIM1; k=rsa; p=' . preg_replace('/-----[^-]+-----|\s/', '', $pem);
    }

    public function testValidSignaturePasses(): void
    {
        self::assertSame('dkim_verified', $this->check(self::sign())['detail']);
        self::assertTrue($this->check(self::sign())['pass']);
    }

    public function testChangedBodyFails(): void
    {
        $r = $this->check(self::sign(), str_replace('100,00', '900,00', self::BODY));
        self::assertFalse($r['pass']);
        self::assertSame('dkim_body_hash_mismatch', $r['detail']);
    }

    public function testChangedSignedHeaderFails(): void
    {
        $r = $this->check(str_replace('Subject: Pohyb', 'Subject: Jiny', self::sign()));
        self::assertSame('dkim_signature_invalid', $r['detail']);
    }

    public function testForeignSignatureFails(): void
    {
        $r = $this->check(self::sign(domain: 'evil.example'));
        self::assertFalse($r['pass']);
        self::assertSame('dkim_domain_mismatch', $r['detail']);
    }

    public function testAllSenderAddressesMustAlign(): void
    {
        $sender = '"x@evil.example" <info@banka.example>';
        $r = $this->check(self::sign(domain: 'evil.example', from: $sender), sender: $sender);
        self::assertFalse($r['pass']);
    }

    public function testForgedAuthenticationHeadersAreIgnored(): void
    {
        $forged = "ARC-Authentication-Results: i=1; mx.prijemce.example; dkim=pass header.d=banka.example; dmarc=pass\r\n"
            . "Authentication-Results: mx.prijemce.example; dmarc=pass\r\nFrom: " . self::SENDER . "\r\n";
        self::assertSame('dkim_missing', $this->check($forged)['detail']);
    }

    public function testSecondFromHeaderFails(): void
    {
        $r = $this->check('From: ' . self::SENDER . "\r\n" . self::sign());
        self::assertSame('dkim_from_header_count', $r['detail']);
    }

    public function testBodyLengthTagAndUnsignedFromAreRejected(): void
    {
        self::assertSame('dkim_unsupported_signature', $this->check(self::sign(extra: ' l=10;'))['detail']);
        self::assertSame('dkim_unsupported_signature', $this->check(self::sign(signed: 'subject'))['detail']);
    }

    public function testExpiredSignatureFails(): void
    {
        self::assertSame('dkim_expired', $this->check(self::sign(extra: ' x=1000;'))['detail']);
    }

    public function testMissingKeyFailsButDnsOutageIsTemporary(): void
    {
        $missing = $this->check(self::sign(), resolver: static fn (): array => []);
        self::assertFalse($missing['pass']);
        self::assertArrayNotHasKey('temporary', $missing);

        $outage = $this->check(self::sign(), resolver: static fn (): ?array => null);
        self::assertFalse($outage['pass']);
        self::assertTrue($outage['temporary'] ?? false);
    }

    /**
     * @return array{checked:bool, pass:bool, detail:string, temporary?:bool}
     */
    private function check(
        string $header,
        string $body = self::BODY,
        string $sender = self::SENDER,
        ?\Closure $resolver = null,
    ): array {
        $record = self::$record;
        return (new EmailAuthenticationVerifier($resolver ?? static fn (string $name): array => [$record]))
            ->verifyDkim($header, $body, $sender);
    }

    private static function sign(
        string $domain = 'banka.example',
        string $from = self::SENDER,
        string $signed = 'from:subject',
        string $extra = '',
    ): string {
        // Očekávané kanonické tvary jsou vypsané ručně, nezávisle na testovaném kódu.
        $bodyHash = base64_encode(hash('sha256', "Castka: 100,00 CZK\r\nVS: 123\r\n", true));
        $tags = "v=1; a=rsa-sha256; c=relaxed/relaxed; d={$domain}; s=sel;{$extra} h={$signed}; bh={$bodyHash}; b=";
        $data = ($signed === 'subject' ? '' : "from:{$from}\r\n") . "subject:Pohyb na uctu\r\ndkim-signature:{$tags}";
        openssl_sign($data, $signature, self::$key, OPENSSL_ALGO_SHA256);

        return 'DKIM-Signature: ' . str_replace('; d=', ";\r\n\td=", $tags)
            . implode("\r\n\t", str_split(base64_encode($signature), 60)) . "\r\n"
            . "From:  {$from}\r\nSubject: Pohyb\r\n  na uctu\r\n";
    }
}
