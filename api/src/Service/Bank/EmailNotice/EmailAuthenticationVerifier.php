<?php

declare(strict_types=1);

namespace MyInvoice\Service\Bank\EmailNotice;

/**
 * Možnost A ověření autenticity e-mailu: NEpřepočítáváme DKIM/SPF sami (to dělá
 * přijímací server při doručení), jen důvěřujeme jeho verdiktu z hlavičky
 * `Authentication-Results` a vyžadujeme `dmarc=pass` nebo `dkim=pass` s doménou
 * zarovnanou na odesílatele.
 *
 * Bezpečnostní pozn.: hlavičku A-R umí kdokoli vložit do těla zprávy. Důvěryhodná
 * je jen ta, kterou přidal náš přijímací server (prepend → index 0). Pokud je
 * nakonfigurován `trustedAuthServId`, hledáme jen řádek s tímto authserv-id;
 * jinak bereme nejvyšší (= poslední hop).
 *
 * Možnost B (authserv-id = `dkim`): hlavičky přijímacího serveru se nepoužijí a DKIM
 * podpis odesílatele se ověří přímo proti veřejnému klíči v DNS. Pro schránky, jejichž
 * server `Authentication-Results` nepřidává.
 */
final class EmailAuthenticationVerifier
{
    /** Hodnota authserv-id, která zapne přímé ověření DKIM podpisu. */
    public const string MODE_DKIM = 'dkim';

    private const int MAX_SIGNATURES = 5;

    /** @var \Closure(string): (list<string>|null) */
    private readonly \Closure $txtResolver;

    /**
     * @param (\Closure(string): (list<string>|null))|null $txtResolver TXT záznamy pro jméno,
     *        `[]` = neexistuje, `null` = dočasná chyba DNS.
     */
    public function __construct(?\Closure $txtResolver = null)
    {
        $this->txtResolver = $txtResolver ?? self::resolveTxt(...);
    }

    /**
     * @param list<string> $authResults
     * @return array{checked:bool, pass:bool, detail:string}
     */
    public function verify(array $authResults, ?string $expectedDomain, ?string $trustedAuthServId = null): array
    {
        if ($authResults === []) {
            return ['checked' => false, 'pass' => false, 'detail' => 'no_authentication_results'];
        }

        $line = null;
        $trustedAuthServId = $trustedAuthServId !== null ? trim($trustedAuthServId) : '';
        if ($trustedAuthServId !== '') {
            foreach ($authResults as $candidate) {
                $servId = trim(explode(';', $candidate, 2)[0]);
                if (stripos($servId, $trustedAuthServId) !== false) {
                    $line = $candidate;
                    break;
                }
            }
            if ($line === null) {
                return ['checked' => true, 'pass' => false, 'detail' => 'authserv_id_mismatch'];
            }
        } else {
            // Bez připnutí důvěřujeme nejvyšší hlavičce (přidal ji přijímací server).
            $line = $authResults[0];
        }

        $lc = strtolower($line);

        // dmarc=pass implikuje zarovnání na From doménu už na přijímacím serveru → silné samo o sobě.
        if (preg_match('/\bdmarc\s*=\s*pass\b/', $lc) === 1) {
            return ['checked' => true, 'pass' => true, 'detail' => 'dmarc_pass'];
        }

        // dkim=pass musí mít doménu (header.d=) zarovnanou na očekávaného odesílatele.
        if (preg_match_all('/\bdkim\s*=\s*pass\b([^;]*)/', $lc, $matches) >= 1) {
            foreach ($matches[1] as $rest) {
                if ($expectedDomain === null || $expectedDomain === '') {
                    return ['checked' => true, 'pass' => true, 'detail' => 'dkim_pass'];
                }
                if (preg_match('/header\.d\s*=\s*([a-z0-9.\-]+)/', $rest, $d) === 1
                    && $this->domainAligns($d[1], $expectedDomain)) {
                    return ['checked' => true, 'pass' => true, 'detail' => 'dkim_pass_aligned'];
                }
            }
            return ['checked' => true, 'pass' => false, 'detail' => 'dkim_domain_mismatch'];
        }

        return ['checked' => true, 'pass' => false, 'detail' => 'auth_failed'];
    }

    /**
     * Ověří DKIM podpis (RFC 6376, rsa-sha256) zarovnaný na odesílatele.
     *
     * @return array{checked:bool, pass:bool, detail:string, temporary?:bool}
     */
    public function verifyDkim(string $rawHeader, string $rawBody, string $sender): array
    {
        $fail = static fn (string $detail): array => ['checked' => true, 'pass' => false, 'detail' => $detail];

        $headers = $this->splitHeaders($rawHeader);
        $named = static fn (string $name): array => array_values(array_filter(
            $headers,
            static fn (array $h): bool => $h[0] === $name,
        ));
        if (count($named('from')) !== 1) {
            return $fail('dkim_from_header_count');
        }
        // Každá adresa v odesílateli musí patřit podepsané doméně.
        if (preg_match_all('/@([a-z0-9.\-]+)/i', $sender, $m) < 1) {
            return $fail('dkim_no_sender_domain');
        }
        $senderDomains = $m[1];

        $signatures = $named('dkim-signature');
        if ($signatures === []) {
            return $fail('dkim_missing');
        }

        $detail = 'dkim_domain_mismatch';
        $temporary = false;
        foreach (array_slice($signatures, 0, self::MAX_SIGNATURES) as $signature) {
            $tags = $this->dkimTags($signature[1]);
            $domain = strtolower($tags['d'] ?? '');
            foreach ($senderDomains as $senderDomain) {
                if (!$this->domainAligns($domain, rtrim($senderDomain, '.'))) {
                    continue 2;
                }
            }
            $result = $this->checkSignature($headers, $signature, $tags, $domain, $rawBody);
            if ($result === 'dkim_verified') {
                return ['checked' => true, 'pass' => true, 'detail' => $result];
            }
            $temporary = $temporary || $result === 'dkim_dns_error';
            $detail = $result;
        }
        return $temporary
            ? ['checked' => false, 'pass' => false, 'detail' => 'dkim_dns_error', 'temporary' => true]
            : $fail($detail);
    }

    /**
     * @param list<array{0:string, 1:string}> $headers
     * @param array{0:string, 1:string} $signature
     * @param array<string,string> $tags
     */
    private function checkSignature(array $headers, array $signature, array $tags, string $domain, string $rawBody): string
    {
        $selector = $tags['s'] ?? '';
        $signed = explode(':', strtolower($tags['h'] ?? ''));
        // `l=` podepisuje jen začátek těla, zbytek by šel doplnit.
        if (($tags['v'] ?? '') !== '1' || strtolower($tags['a'] ?? '') !== 'rsa-sha256' || isset($tags['l'])
            || !in_array('from', $signed, true) || preg_match('/^[a-z0-9._\-]+$/i', $selector) !== 1) {
            return 'dkim_unsupported_signature';
        }
        if (isset($tags['x']) && (int) $tags['x'] < time()) {
            return 'dkim_expired';
        }
        [$headerMode, $bodyMode] = array_pad(explode('/', strtolower($tags['c'] ?? 'simple/simple'), 2), 2, 'simple');
        if (!in_array($headerMode, ['simple', 'relaxed'], true) || !in_array($bodyMode, ['simple', 'relaxed'], true)) {
            return 'dkim_unsupported_signature';
        }

        $bodyHash = base64_encode(hash('sha256', $this->canonicalBody($rawBody, $bodyMode === 'relaxed'), true));
        if (!hash_equals($bodyHash, $tags['bh'] ?? '')) {
            return 'dkim_body_hash_mismatch';
        }

        // Opakovaná jména v `h=` berou hlavičky odspodu, chybějící se přeskočí.
        $pool = [];
        foreach ($headers as $header) {
            $pool[$header[0]][] = $header;
        }
        $data = '';
        foreach ($signed as $name) {
            $header = isset($pool[$name]) ? array_pop($pool[$name]) : null;
            if ($header !== null) {
                $data .= $this->canonicalHeader($header, $headerMode === 'relaxed') . "\r\n";
            }
        }
        $unsigned = [$signature[0], (string) preg_replace('/([:;]\s*b\s*=)[^;]*/i', '$1', $signature[1], 1)];
        $data .= $this->canonicalHeader($unsigned, $headerMode === 'relaxed');

        $records = ($this->txtResolver)($selector . '._domainkey.' . $domain);
        if ($records === null) {
            return 'dkim_dns_error';
        }
        $bytes = base64_decode($tags['b'] ?? '', true);
        foreach ($records as $record) {
            $key = $this->dkimTags($record);
            if (($key['p'] ?? '') === '' || strtolower($key['k'] ?? 'rsa') !== 'rsa' || $bytes === false) {
                continue;
            }
            $public = openssl_pkey_get_public(
                "-----BEGIN PUBLIC KEY-----\n" . chunk_split($key['p'], 64, "\n") . '-----END PUBLIC KEY-----'
            );
            if ($public === false || (openssl_pkey_get_details($public)['bits'] ?? 0) < 1024) {
                continue;
            }
            if (openssl_verify($data, $bytes, $public, OPENSSL_ALGO_SHA256) === 1) {
                return 'dkim_verified';
            }
        }
        return 'dkim_signature_invalid';
    }

    /**
     * @return list<array{0:string, 1:string}> [jméno malými písmeny, celá hlavička včetně zalomení]
     */
    private function splitHeaders(string $raw): array
    {
        $raw = (string) preg_replace('/\r\n|\r|\n/', "\r\n", $raw);
        $out = [];
        foreach (preg_split('/\r\n(?![ \t])/', $raw) ?: [] as $line) {
            $colon = strpos($line, ':');
            if ($colon !== false && $colon > 0) {
                $out[] = [strtolower(rtrim(substr($line, 0, $colon))), $line];
            }
        }
        return $out;
    }

    /**
     * @return array<string,string>
     */
    private function dkimTags(string $value): array
    {
        $value = (string) preg_replace('/^DKIM-Signature\s*:/i', '', $value);
        $tags = [];
        foreach (explode(';', (string) preg_replace('/\s+/', '', $value)) as $tag) {
            $pair = explode('=', $tag, 2);
            if (count($pair) === 2 && !isset($tags[$pair[0]])) {
                $tags[$pair[0]] = $pair[1];
            }
        }
        return $tags;
    }

    /**
     * @param array{0:string, 1:string} $header
     */
    private function canonicalHeader(array $header, bool $relaxed): string
    {
        if (!$relaxed) {
            return $header[1];
        }
        $value = str_replace("\r\n", '', substr($header[1], (int) strpos($header[1], ':') + 1));
        return $header[0] . ':' . trim((string) preg_replace('/[ \t]+/', ' ', $value), " \t");
    }

    private function canonicalBody(string $body, bool $relaxed): string
    {
        $body = (string) preg_replace('/\r\n|\r|\n/', "\r\n", $body);
        if ($relaxed) {
            $body = (string) preg_replace(['/[ \t]+/', '/ (?=\r\n|$)/D'], [' ', ''], $body);
        }
        $body = (string) preg_replace('/(?:\r\n)+$/D', '', $body);
        return $body === '' && $relaxed ? '' : $body . "\r\n";
    }

    /**
     * @return list<string>|null
     */
    private static function resolveTxt(string $name): ?array
    {
        $records = @dns_get_record($name, DNS_TXT);
        if ($records === false) {
            return null;
        }
        $out = [];
        foreach ($records as $record) {
            if (($record['type'] ?? '') === 'TXT') {
                $out[] = (string) ($record['txt'] ?? '');
            }
        }
        return $out;
    }

    /**
     * Vytáhne doménu z From adresy ("Jméno <info@rb.cz>" i "info@rb.cz").
     */
    public function domainFromSender(string $sender): ?string
    {
        if (preg_match('/[<\s]?([^<>@\s]+)@([a-z0-9.\-]+)/i', $sender, $m) === 1) {
            return strtolower($m[2]);
        }
        return null;
    }

    private function domainAligns(string $domain, string $expected): bool
    {
        $domain = strtolower(ltrim($domain, '.'));
        $expected = strtolower(ltrim($expected, '.'));
        if ($domain === '' || $expected === '') {
            return false;
        }
        // Relaxed alignment: shoda nebo subdoména kteréhokoli směru (rb.cz ~ mail.rb.cz).
        return $domain === $expected
            || str_ends_with($domain, '.' . $expected)
            || str_ends_with($expected, '.' . $domain);
    }
}
