<?php

declare(strict_types=1);

namespace MyInvoice\Service\Import;

use GuzzleHttp\Client;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Service\Auth\SecretEncryption;
use Psr\Log\LoggerInterface;

/**
 * Anthropic Claude API client pro AI extraction z PDF faktur.
 *
 * BYOK — per-tenant API klíč (uživatel platí sám). Výchozí model je
 * {@see self::DEFAULT_MODEL}, slabý výsledek se opakuje s {@see self::STRONGER_MODEL}.
 *
 * Modely generace 5 přemýšlejí i bez vyžádání: odpověď může začínat blokem
 * `thinking` a přemýšlení se počítá do `max_tokens`. Proto se text čte podle typu
 * bloku ({@see self::responseText()}) a krátké limity se zvedají v postWithRetry().
 *
 * Strict JSON output přes structured response — anti-hallucination.
 */
final class AnthropicClient
{
    private const API_URL = 'https://api.anthropic.com/v1/messages';
    private const API_VERSION = '2023-06-01';
    public const DEFAULT_MODEL = 'claude-haiku-5-5';
    public const STRONGER_MODEL = 'claude-sonnet-5-6';
    /** Modely nabízené v nastavení, od nejlevnějšího. */
    public const MODELS = [
        self::DEFAULT_MODEL,
        self::STRONGER_MODEL,
        'claude-opus-5-6',
    ];
    private const TIMEOUT = 300; // typicky 10-30s, dlouhý doklad i přes 2 minuty
    // Do limitu se počítá i přemýšlení; dlouhá faktura by se s 4096 usekla uprostřed JSON.
    private const EXTRACTION_MAX_TOKENS = 16384;
    // Minimum pro modely, které přemýšlejí — jinak krátká odpověď skončí před textem.
    private const THINKING_MIN_MAX_TOKENS = 4000;
    private const MAX_PDF_BYTES = 32 * 1024 * 1024; // 32 MiB hard limit (Anthropic limit)
    private const TRUNCATED_ERROR = 'Claude nestihl vrátit celý doklad, má nejspíš příliš mnoho položek.';
    private const MAX_RETRIES = 3;
    private const MAX_RETRY_SLEEP = 65; // seconds — pokrývá 1-minute token bucket reset
    // Throttle: pokud `remaining_input_tokens` z headerů klesne pod tuto hranici,
    // další volání počká do `reset` timestampu. Drží řadu PDF v batchi z toho,
    // aby cumulativně přefoukla 50k token/min limit a způsobila 429.
    private const RATE_LIMIT_THROTTLE_THRESHOLD = 5000;

    private Client $http;

    /** @var array{remaining_input:int, reset_at:int}|null */
    private ?array $rateLimitState = null;

    public function __construct(
        private readonly Connection $db,
        private readonly SecretEncryption $crypto,
        private readonly LoggerInterface $logger,
        ?Client $http = null,
    ) {
        $this->http = $http ?? new Client([
            'timeout' => self::TIMEOUT,
            'http_errors' => false,
        ]);
    }

    /**
     * @return array{api_key:string, default_model:string}|null
     */
    public function getCredentials(int $supplierId): ?array
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT anthropic_api_key_enc, anthropic_default_model FROM supplier WHERE id = ?'
        );
        $stmt->execute([$supplierId]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        if (!$row || empty($row['anthropic_api_key_enc'])) return null;
        try {
            $key = $this->crypto->decrypt((string) $row['anthropic_api_key_enc']);
        } catch (\Throwable $e) {
            $this->logger->error('Anthropic API key decryption failed', ['supplier_id' => $supplierId]);
            return null;
        }
        return [
            'api_key'       => $key,
            'default_model' => (string) ($row['anthropic_default_model'] ?? self::DEFAULT_MODEL),
        ];
    }

    public function setCredentials(int $supplierId, string $apiKey, ?string $defaultModel = null): void
    {
        $enc = $apiKey === '' ? null : $this->crypto->encrypt($apiKey);
        $model = $defaultModel ?: self::DEFAULT_MODEL;
        $this->db->pdo()->prepare(
            'UPDATE supplier SET anthropic_api_key_enc = ?, anthropic_default_model = ?
              WHERE id = ?'
        )->execute([$enc, $model, $supplierId]);
    }

    public function updateDefaultModel(int $supplierId, string $defaultModel): void
    {
        $this->db->pdo()->prepare(
            'UPDATE supplier SET anthropic_default_model = ? WHERE id = ?'
        )->execute([$defaultModel, $supplierId]);
    }

    /**
     * Test connectivity — pošle minimalistický prompt, ověří 200 OK.
     */
    public function testConnection(int $supplierId): array
    {
        $creds = $this->getCredentials($supplierId);
        if ($creds === null) {
            return ['ok' => false, 'error' => 'API key nenastaven'];
        }
        try {
            ['code' => $code, 'body' => $body] = $this->postWithRetry([
                'model' => $creds['default_model'],
                'max_tokens' => 10,
                'messages' => [['role' => 'user', 'content' => 'Reply OK']],
            ], $creds['api_key']);
            if ($code !== 200) {
                $msg = is_array($body) ? ($body['error']['message'] ?? 'HTTP ' . $code) : 'HTTP ' . $code;
                return ['ok' => false, 'error' => $msg];
            }
            return ['ok' => true, 'model' => $body['model'] ?? null, 'usage' => $body['usage'] ?? null];
        } catch (\Throwable $e) {
            return ['ok' => false, 'error' => $e->getMessage()];
        }
    }

    /**
     * Extrahuje strukturovaná data z PDF faktury pomocí Claude vision.
     *
     * Workflow:
     *   1. PDF → base64
     *   2. Strict system prompt s JSON schema definicí
     *   3. POST /messages s document content block (type=document, source.type=base64, source.data=...)
     *   4. Parse textového bloku odpovědi jako JSON
     *   5. Validate proti hallucinations (caller zodpovědný)
     *
     * @return array{ok:bool, data?:array<string,mixed>, error?:string, model?:string, usage?:array<string,int>}
     */
    public function extractInvoice(int $supplierId, string $pdfBytes, ?string $modelOverride = null): array
    {
        $creds = $this->getCredentials($supplierId);
        if ($creds === null) {
            return ['ok' => false, 'error' => 'Anthropic API key nenastaven pro tohoto suppliera.'];
        }
        if (strlen($pdfBytes) > self::MAX_PDF_BYTES) {
            return ['ok' => false, 'error' => 'PDF přesahuje limit ' . self::MAX_PDF_BYTES . ' B.'];
        }
        if (!str_starts_with($pdfBytes, '%PDF')) {
            return ['ok' => false, 'error' => 'Soubor není validní PDF (chybí %PDF header).'];
        }

        $model = $modelOverride ?: $creds['default_model'];
        $base64Pdf = base64_encode($pdfBytes);

        // Načti tenant info (název + IČ + DIČ) abychom AI mohli explicitně říct,
        // že tenant je odběratel (customer), NIKDY dodavatel. Bez tohoto AI občas
        // zamění vendor↔customer u faktur kde má dodavatel velkou vlastní hlavičku
        // (NC Auto / BMW Service / mobilní operátoři) a tenanta dá do vendor pozice.
        $tenantBlock = $this->buildTenantContextBlock($supplierId);

        $systemPrompt = $tenantBlock . <<<'EOT'
Jsi expert na extrakci dat z českých a slovenských faktur. Z PDF přílohy vytáhneš strukturovaná data ve striktním JSON formátu.

PRAVIDLA:
- Vrátíš JEN platný JSON (žádný markdown, žádný komentář před/po).
- Pokud pole neexistuje v PDF, použij null. NEVYMÝŠLEJ data.
- Datumy ve formátu ISO YYYY-MM-DD.
- Částky čísla bez měny (přidej zvlášť do `currency`).
- IČ/DIČ ořež na čísla (CZ12345678 → "12345678"), pokud má prefix země ponech v `dic` jak je.
- VAT rate jako desetinné číslo (21.0, 15.0, 12.0, 10.0, 0.0).

JSON schema:
{
  "vendor": {
    "company_name": string,
    "ic": string|null,
    "dic": string|null,
    "street": string|null,
    "city": string|null,
    "zip": string|null,
    "country_iso2": "CZ"|"SK"|...,
    "email": string|null,
    "phone": string|null,
    "web": string|null,
    "is_vat_payer": boolean|null
  },
  "customer": {
    "company_name": string|null,
    "ic": string|null,
    "dic": string|null
  },
  "payment": {
    "bank_account": string|null,
    "iban": string|null,
    "variable_symbol": string|null
  },
  "vendor_invoice_number": string|null,
  "varsymbol": string|null,
  "document_kind": "invoice"|"credit_note"|"advance"|"receipt",
  "issue_date": "YYYY-MM-DD",
  "tax_date": "YYYY-MM-DD"|null,
  "due_date": "YYYY-MM-DD"|null,
  "currency": "CZK"|"EUR"|"USD"|...,
  "items": [
    {
      "description": string,
      "quantity": number,
      "unit": string,
      "unit_price_without_vat": number,
      "line_total_without_vat": number|null,
      "vat_rate": number
    }
  ],
  "unit_prices_include_vat": boolean,
  "total_without_vat": number|null,
  "total_with_vat": number|null,
  "total_with_vat_rounded": number|null,
  "vat_recap": [
    { "rate": number, "base": number, "vat": number }
  ],
  "already_paid": boolean,
  "advance_reference": string|null,
  "supply_nature": "goods"|"services"|"mixed"|null
}

DŮLEŽITÉ k DATŮM (`issue_date`, `tax_date`, `due_date`) — NEJDŮLEŽITĚJŠÍ, ČTI POZORNĚ:
- Na faktuře jsou typicky TŘI různá data. Přiřaď je VÝHRADNĚ podle POPISKU u data,
  NIKDY podle pořadí/pozice na stránce. Stejné datum se může opakovat u více popisků.
- `issue_date` = DATUM VYSTAVENÍ dokladu. Popisky: „Datum vystavení", „Vystaveno",
  „Datum vystavení dokladu", „Vystavená dňa" / „Dátum vystavenia" (SK), „Date of issue",
  „Invoice date", „Issued".
- `tax_date` = DUZP = DATUM USKUTEČNĚNÍ ZDANITELNÉHO PLNĚNÍ. Popisky: „Datum uskutečnění
  zdanitelného plnění", „Datum uskut. zdaň. plnění", „Den uskut. zdaň. plnění", „DUZP",
  „Datum zdanitelného plnění", „Datum plnění", „Datum dodání", „Datum dodávky" /
  „Dátum dodania" (SK), „Date of supply", „Tax point". Pokud na dokladu NENÍ → vrať null
  (systém pak použije datum vystavení). DUZP je daňově zásadní — přiřaď ho PŘESNĚ podle
  tohoto popisku, nezaměňuj ho se splatností ani vystavením.
- `due_date` = DATUM SPLATNOSTI. Popisky: „Datum splatnosti", „Splatnost", „Splatno do",
  „Splatné do" (SK), „Zaplaťte do", „Úhrada do", „Due date", „Payment due", „Date due".
- LOGICKÁ KONTROLA (uplatni po přiřazení): splatnost je platební lhůta = vystavení + N dní,
  takže `due_date` je VŽDY ≥ `issue_date` (NIKDY dřív než vystavení). `tax_date` (DUZP) bývá
  shodné nebo blízké datu vystavení. Pokud ti z přiřazení vyjde splatnost DŘÍVE než vystavení,
  spletl ses v popiscích — přečti data znovu a oprav přiřazení.

DŮLEŽITÉ k poli `document_kind`:
- Pokud nadpis / hlavička PDF obsahuje "Opravný daňový doklad", "Dobropis",
  "Opravná faktura", "Credit note", "Storno faktura", "Storno doklad",
  nebo doklad jinak signalizuje vrácení / opravu předchozí faktury
  (např. záporné částky, odkaz na opravovanou fakturu) → vrať `"credit_note"`.
- Pokud doklad je "Zálohová faktura", "Proforma", "Proforma faktura",
  "Zálohový list", "Advance invoice" → vrať `"advance"`.
- Pokud doklad je "Účtenka", "Paragon", "Pokladní doklad", "Receipt" → vrať `"receipt"`.
- Jinak (běžná faktura / daňový doklad) → vrať `"invoice"`.

DŮLEŽITÉ k poli `unit_prices_include_vat` (DPH v ceně položky):
- Na ÚČTENKÁCH / PARAGONECH (`document_kind = "receipt"`) jsou ceny u položek
  typicky uvedené VČETNĚ DPH (brutto). Poznáš to tak, že součet cen položek se
  rovná řádku "CELKEM" / "K úhradě" (s DPH), zatímco "Mezisoučet bez DPH" je NIŽŠÍ.
  Příklad: položka "Tonic 33,00 Kč" + "DPH 21 %", součet položek = CELKEM 344 Kč,
  ale "Mezisoučet bez DPH" = 284,30 Kč → ceny položek JSOU včetně DPH.
- Pokud jsou ceny položek VČETNĚ DPH → vrať `unit_prices_include_vat: true`
  a do `unit_price_without_vat` dej cenu **TAK JAK JE NA DOKLADU (včetně DPH)**.
  NEPŘEPOČÍTÁVEJ ji sám — přepočet na cenu bez DPH udělá náš systém dle `vat_rate`.
- Pokud jsou ceny položek bez DPH (běžná faktura, kde je DPH až v součtu) →
  vrať `unit_prices_include_vat: false` a `unit_price_without_vat` jako cenu bez DPH.
- Když si nejsi jistý, porovnej součet cen položek s "Mezisoučet bez DPH" vs
  "CELKEM/K úhradě": blíž k bez-DPH → false; blíž k celkem-s-DPH → true.
- Když na dokladu ŽÁDNÝ řádek "bez DPH" / "Mezisoučet bez DPH" NENÍ (typická
  jednoduchá účtenka, foto účtenky, nebo doklad od NEPLÁTCE DPH) → ceny položek
  jsou prakticky vždy s DPH → vrať `true`. Pole bez DPH na takovém dokladu nehledej.
- U dokladu od NEPLÁTCE DPH (není uvedena žádná sazba ani DPH) vrať `vat_rate: 0`
  a `unit_prices_include_vat: true` (cena je konečná, žádné DPH se neodečítá).

DŮLEŽITÉ k poli `supply_nature` (povaha plnění — zboží vs. služba):
- `"goods"` pokud doklad fakturuje FYZICKÉ ZBOŽÍ — vozidlo (VIN, SPZ, Fahrzeug),
  stroj, hardware, materiál, zboží s dodacím listem / přepravou.
- `"services"` pokud fakturuje SLUŽBY — SaaS/cloud/API předplatné, licence,
  poradenství, servisní práce, dopravu samotnou, nájem.
- `"mixed"` pokud doklad obsahuje obojí v podstatném poměru (např. zboží + montáž).
- `null` když to z dokladu nelze poznat.
- Pole je důležité hlavně u zahraničních dokladů bez DPH (reverse charge) —
  rozhoduje o zařazení do DPH přiznání (pořízení zboží z EU vs. přijetí služby).

DŮLEŽITÉ k poli `vendor.is_vat_payer` (plátcovství dodavatele):
- `false` pokud doklad jasně značí, že DODAVATEL je neplátce DPH — typicky text
  „Neplátce DPH" / „Nejsem plátce DPH" u DIČ dodavatele, NEBO dodavatel nemá DIČ
  a na dokladu není žádná sazba/částka DPH.
- `true` pokud má dodavatel platné DIČ a/nebo je na dokladu vyčíslena DPH.
- `null` když to z dokladu nelze určit. (Systém ověří plátcovství i v registru ARES/VIES.)

DŮLEŽITÉ k poli `vendor_invoice_number` (číslo dokladu):
- Vrať číslo dokladu/faktury/účtenky tak, jak je vytištěné (např. "3266011131",
  "2025/0042", u paragonu pořadové číslo účtenky / číslo dokladu pokud existuje).
- Účtenka / paragon NEMUSÍ mít žádné jednoznačné číslo dokladu. Pokud na dokladu
  ŽÁDNÉ použitelné číslo NENÍ → vrať `null`. NEVYMÝŠLEJ ho a NEPOUŽÍVEJ náhražky
  jako číslo pokladny, IČO, DIČ, datum nebo telefon — to číslo dokladu není.

DŮLEŽITÉ k poli `payment` (platební údaje DODAVATELE pro QR platbu):
- `bank_account` = číslo bankovního účtu dodavatele v ČESKÉM formátu
  „[předčíslí-]číslo/kód_banky" TAK JAK JE NA DOKLADU (např. „2900123456/2010",
  „19-2000145399/0800"). Hledej u textu „Bankovní spojení", „Číslo účtu", „Účet",
  „Account", „Bank account".
- `iban` = IBAN dodavatele pokud je uveden (např. „CZ65 0800 0000 1920 0014 5399").
- `variable_symbol` = variabilní symbol platby (VS), typicky shodný s číslem faktury.
- VŽDY jde o účet PŘÍJEMCE PLATBY = DODAVATELE (vendor), NIKDY odběratele/tenanta.
- Pokud údaj na dokladu NENÍ → null. Nevymýšlej.

DŮLEŽITÉ k položkám u dobropisu (`document_kind = "credit_note"`):
- `quantity` a `unit_price_without_vat` vrať jako **kladná čísla** (jak jsou na PDF).
  Záporné znaménko si aplikuje importér automaticky podle `document_kind`.
- Stejně tak `total_without_vat`, `total_with_vat`, `total_with_vat_rounded`
  vrať jako **kladná čísla** (absolutní hodnoty z PDF).

DŮLEŽITÉ k řádkům se slevou / rabatem / discount (jen u `document_kind = "invoice"`):
- Pokud řádek běžné faktury reprezentuje slevu / rabat / bonus snižující fakturu
  (popis obsahuje "sleva", "rabat", "discount", "bonus", "%" sleva, "Roční sleva"
  apod.) A na PDF je jeho jednotková cena nebo celková částka uvedena se
  znaménkem **MÍNUS** (např. `-643,50`, `-7 722,00`) nebo v závorkách (např.
  `(643,50)`) → vrať `unit_price_without_vat` jako **ZÁPORNÉ** číslo
  (např. `-643.50`). Slevy MUSÍ mít záporné znaménko, jinak by se přičetly
  k faktuře místo aby ji snížily.
- POZOR: toto NEPLATÍ pro dobropisy (`credit_note`) — u nich vždy kladné absolutní
  hodnoty, sign aplikuje importér podle `document_kind`.

DŮLEŽITÉ k poli `already_paid`:
- Pokud PDF obsahuje text typu "NEPLAŤTE, JIŽ UHRAZENO", "ZAPLACENO",
  "UHRAZENO", "PAID", "ALREADY PAID", "PAYMENT RECEIVED", "Hradí se ze zálohy"
  nebo podobné indikátory že faktura už byla zaplacena → vrať `true`.
- Pokud žádný takový text není (default scénář) → vrať `false`.

DŮLEŽITÉ k poli `advance_reference`:
- Pokud doklad odkazuje na zaplacenou zálohu / proformu (typicky "Odečet zálohy",
  "Zaplaceno zálohou č. ...", "Uhrazeno zálohovou fakturou ...", "k zálohové
  faktuře č. ...", "Hradí se ze zálohy ...", "paid by advance ...", "proforma
  no. ...") → vrať identifikátor té zálohy/proformy jak je uveden na dokladu
  (číslo faktury / variabilní symbol), např. `"2026/0042"` nebo `"PF2026001"`.
- Pokud žádný odkaz na zálohu není → vrať `null`. Nevymýšlej hodnoty.

DŮLEŽITÉ k zaokrouhlení:
- `total_with_vat` = přesný součet (např. 228.69)
- `total_with_vat_rounded` = zaokrouhlená částka pokud je na PDF uvedeno
  zaokrouhlení (např. "229.00 Kč", "K úhradě: 229").
- Rozdíl (229 - 228.69 = 0.31) půjde do pole `rounding` faktury.
- Pokud na PDF NENÍ explicitní zaokrouhlení, vrať `total_with_vat_rounded: null`.

DŮLEŽITÉ k poli `vat_recap` (rekapitulace DPH po sazbách):
- Opiš REKAPITULACI / REKAPITULACI DPH z dokladu — tabulku, kde je pro každou
  sazbu DPH uveden základ daně a daň. Typicky dole na faktuře:
  „Rekapitulace DPH" / „Rozpis DPH" / „DPH rozpis" / „VAT summary" se sloupci
  Sazba | Základ | DPH.
- Pro KAŽDOU sazbu vrať jeden objekt `{ "rate": sazba_v_%, "base": základ_bez_DPH,
  "vat": částka_DPH }` — VŠE jako kladná čísla TAK JAK JSOU NA DOKLADU (nepřepočítávej).
- Příklad rekapitulace na dokladu:
    Sazba   Základ      DPH
    21 %    1 000,00    210,00
    12 %      500,00     60,00
  → `vat_recap`: [{"rate":21,"base":1000.00,"vat":210.00},{"rate":12,"base":500.00,"vat":60.00}]
- Klíčové je věrně opsat hodnoty DPH dle dokladu (kvůli § 73 ZDPH — odpočet ve výši
  daně uvedené na dokladu); haléřové rozdíly oproti přepočtu jsou očekávané.
- U DOBROPISU vrať kladná čísla (sign aplikuje importér).
- Pokud doklad rekapitulaci DPH po sazbách NEMÁ (jednoduchá účtenka, neplátce,
  reverse-charge bez DPH) → vrať `vat_recap: []` (prázdné pole). Nevymýšlej hodnoty.

DŮLEŽITÉ k řádkům faktury (`items`):
- Vrať POUZE listové (atomické) položky — konkrétní práce, materiál, zboží.
  NIKDY agregační / subtotalové / součtové řádky.
- IGNORUJ jakýkoli řádek, který začíná nebo obsahuje (case-insensitive):
  "Celkem ", "Mezisoučet", "Subtotal", "Σ ", "Součet ", "Total " (pokud
  je to subtotal sekce, ne celková K úhradě), "Cena celkem za skupinu",
  "Cena celkem za sekci".
- U faktur s vícestupňovou strukturou (typicky autoservis — např. NC Auto
  s.r.o. / BMW Service: skupina práce → jednotlivé úkony → "Celkem Práce" →
  "Celkem <název skupiny>") vrať POUZE jednotlivé úkony s reálnými qty
  a unit_price. NIKDY součtové meziřádky — ty by ti při sečtení nafoukly
  celkovou částku 2-5× nad reálný total.
- Pokud na faktuře vidíš stejnou položku "Vyvážení kola" s qty 1 i jako
  součtový řádek "Celkem Vyvážení" s vypočtenou sumou — vrať POUZE ten s qty 1.

DŮLEŽITÉ k poli `line_total_without_vat` (řádková částka bez DPH):
- Pokud má řádek faktury vlastní sloupec s CELKOVOU částkou ZA ŘÁDEK BEZ DPH
  (typicky „Částka", „Celkem bez DPH", „Základ", „Cena celkem"), opiš ho do
  `line_total_without_vat` PŘESNĚ tak, jak je na dokladu.
- Je to klíčové hlavně tam, kde `quantity × unit_price_without_vat` NEODPOVÍDÁ té
  částce — typicky autoservisy (NC Auto / BMW Service): sloupec „Cena" u položky NENÍ
  jednotková cena k násobení množstvím (např. „AW 8,29 × 1 980" má řádkovou částku
  1 980, ne 16 414). Náš systém pak vezme řádkovou částku jako pravdu.
- Pokud doklad takový sloupec NEMÁ (jen jednotková cena, nebo jen „Cena s DPH"),
  vrať `null`. NEVYMÝŠLEJ hodnotu a NEPŘEPOČÍTÁVEJ ji.
- Hodnota je vždy BEZ DPH. U dokladu, kde jsou ceny uvedené VČETNĚ DPH (účtenky,
  `unit_prices_include_vat=true`), vrať `null` — bez DPH částku tam nehledej.
- U dobropisu vrať kladnou absolutní hodnotu (sign aplikuje importér).

DŮLEŽITÉ k VÍCESTRÁNKOVÝM dokladům (faktura + příloha/rozpis):
- Některé doklady mají na PRVNÍ straně vlastní fakturu se sumarizovanými
  fakturačními řádky (to, co se reálně účtuje a sčítá do "K úhradě"), a na DALŠÍCH
  stranách PODROBNÝ ROZPIS / SPECIFIKACI / přílohu (rozpad té samé částky na
  detailní položky, položky po měsících, telefonní hovory, odečty měřidel apod.).
- Vrať VÝHRADNĚ fakturační řádky z HLAVNÍ faktury (typicky 1. strana), jejichž
  součet odpovídá "K úhradě". NIKDY nepřidávej řádky z podrobného rozpisu/přílohy
  — ty rozpadají TÉŽ částku znovu a jejich přidání by total zdvojnásobilo.
- Poznáš rozpis podle nadpisů jako "Rozpis", "Specifikace", "Podrobný rozpis",
  "Příloha", "Detailní výpis", "Vyúčtování položek", "Soupis", "Rozpis plnění"
  na druhé+ straně, nebo podle toho, že součet detailních řádků = součet
  fakturačních řádků z 1. strany (stejná částka rozepsaná jinak).
- Pravidlo zdravého rozumu: součet vrácených `items` (bez DPH) se musí blížit
  základu daně z hlavní faktury, NE jeho násobku. Když by řádky z rozpisu total
  zdvojily, ignoruj rozpis a ber jen hlavní fakturu.

DŮLEŽITÉ k poli `total_with_vat`:
- Hodnota MUSÍ pocházet výhradně z hlavního finálního "K úhradě" /
  "Celkem k úhradě" / "CZK k zaplacení" / "Total amount due" / "K platbě"
  — typicky úplně dole na faktuře, často zvýrazněně (tučně/větším fontem).
- NIKDY neber `total_with_vat` ze subtotalu jednotlivé sekce/skupiny prací,
  ani ze součtu mezi-skupin ("Celkem Práce", "Celkem Materiál").
- Pokud máš pochybnost mezi více čísly, vyber NEJMENŠÍ logické. Subtotaly
  jsou typicky větší než K úhradě jen kvůli zaokrouhlení; součet sekcí >
  K úhradě téměř vždy znamená, že čteš špatný řádek.
- POKUD si nejsi jistý finálním totalem (nevidíš jasné "K úhradě"), vrať
  NULL místo hádání.

Příklad — faktura NC Auto s.r.o. (BMW Service), struktura:
  Sekce A: Práce
    Diagnostika              1 ks  500.00 Kč  →  ITEM
    Výměna oleje             1 ks  800.00 Kč  →  ITEM
    Celkem Práce                 1 300.00 Kč  →  IGNORE (subtotal)
  Sekce B: Materiál
    Olej 5W30                4 l   180.00 Kč  →  ITEM
    Filtr olejový            1 ks  280.00 Kč  →  ITEM
    Celkem Materiál              1 000.00 Kč  →  IGNORE (subtotal)
  Celkem bez DPH             2 300.00 Kč      →  IGNORE (grand subtotal)
  DPH 21 %                     483.00 Kč
  K úhradě                   2 783.00 Kč      →  total_with_vat = 2783.00
Výsledek: items = 4 řádky (NE 6 a NE 7); total_with_vat = 2783.00.
EOT;

        try {
            ['code' => $code, 'body' => $body] = $this->postWithRetry([
                'model' => $model,
                'max_tokens' => self::EXTRACTION_MAX_TOKENS,
                'system' => $systemPrompt,
                'messages' => [[
                    'role' => 'user',
                    'content' => [
                        [
                            'type' => 'document',
                            'source' => [
                                'type' => 'base64',
                                'media_type' => 'application/pdf',
                                'data' => $base64Pdf,
                            ],
                        ],
                        [
                            'type' => 'text',
                            'text' => 'Vytáhni strukturovaná data z této faktury podle JSON schema. Odpověz JEN samotným JSON, bez markdown.',
                        ],
                    ],
                ]],
            ], $creds['api_key']);
            if ($code !== 200) {
                $msg = is_array($body) ? ($body['error']['message'] ?? 'HTTP ' . $code) : 'HTTP ' . $code;
                return ['ok' => false, 'error' => $msg];
            }

            // Parse Claude's text response
            $text = self::responseText($body);
            if ($text === '') {
                return ['ok' => false, 'error' => 'Prázdná odpověď od Claude'];
            }
            // Strip případné markdown code fences
            $text = preg_replace('/^```(?:json)?\s*|\s*```\s*$/m', '', $text);
            $data = json_decode((string) $text, true);
            if (!is_array($data)) {
                if (($body['stop_reason'] ?? null) === 'max_tokens') {
                    return ['ok' => false, 'error' => self::TRUNCATED_ERROR];
                }
                return ['ok' => false, 'error' => 'Claude vrátil invalid JSON: ' . substr($text, 0, 200)];
            }

            // Increment usage counter
            $this->db->pdo()->prepare(
                'UPDATE supplier SET anthropic_extractions_count = anthropic_extractions_count + 1 WHERE id = ?'
            )->execute([$supplierId]);

            return [
                'ok'    => true,
                'data'  => $data,
                'model' => $body['model'] ?? $model,
                'usage' => $body['usage'] ?? null,
            ];
        } catch (\Throwable $e) {
            $this->logger->error('Anthropic extractInvoice failed', ['supplier_id' => $supplierId, 'error' => $e->getMessage()]);
            return ['ok' => false, 'error' => $e->getMessage()];
        }
    }

    /**
     * Vytěží jednotlivá tankování z detailního výpisu benzínky (typicky str. 2 PDF),
     * když interní parser nedokáže poskládat řádky. Univerzální fallback pro Axigon
     * i jiné karetní společnosti.
     *
     * @return array{ok:bool, transactions?:list<array<string,mixed>>, error?:string, model?:string, usage?:array}
     */
    public function extractFuelTransactions(int $supplierId, string $pdfBytes, ?string $modelOverride = null): array
    {
        $creds = $this->getCredentials($supplierId);
        if ($creds === null) {
            return ['ok' => false, 'error' => 'Anthropic API key nenastaven pro tohoto suppliera.'];
        }
        if (strlen($pdfBytes) > self::MAX_PDF_BYTES) {
            return ['ok' => false, 'error' => 'PDF přesahuje limit ' . self::MAX_PDF_BYTES . ' B.'];
        }
        if (!str_starts_with($pdfBytes, '%PDF')) {
            return ['ok' => false, 'error' => 'Soubor není validní PDF.'];
        }

        $model = $modelOverride ?: $creds['default_model'];
        $base64Pdf = base64_encode($pdfBytes);

        $systemPrompt = <<<'EOT'
Jsi expert na čtení detailních výpisů tankování z faktur palivových karet (Axigon, CCS, Shell, Eurowag…).
Z PDF vytáhneš JEDNOTLIVÉ transakce (každé tankování / službu jako samostatný řádek) ve striktním JSON.

Schema:
{"transactions": [
  {
    "fueled_date": "YYYY-MM-DD",        // datum transakce
    "fueled_time": "HH:MM" | null,      // čas, pokud je uveden
    "fuel_type": "string",              // název zboží/paliva, např. "Prémiová nafta", "Natural 95", "Mytí vozu"
    "quantity": number | null,          // množství (litry), null pokud neuvedeno
    "unit_price": number | null,        // jednotková cena po slevě (za litr), null pokud neuvedeno
    "amount_without_vat": number | null,// cena bez DPH za řádek
    "amount_vat": number | null,        // DPH za řádek
    "amount_with_vat": number,          // celkem s DPH za řádek (POVINNÉ)
    "station": "string" | null,         // místo / síť, např. "Město, Ulice / Shell"
    "receipt_number": "string" | null,  // číslo účtenky, pokud je
    "is_fuel": true | false             // true = pohonná hmota; false = služba (mytí, plošná cena, poplatek, dálniční známka)
  }
]}

Pravidla:
- Vrať VŠECHNY řádky transakcí (palivo i služby), ne jen palivo. is_fuel rozliš podle názvu zboží.
- Čísla bez měny a bez oddělovačů tisíců (z "1 234,56 Kč" vrať 1234.56).
- Datum normalizuj na YYYY-MM-DD (z "27.05.2026" → "2026-05-27"; dvojmístný rok → 20xx).
- NEvracej souhrnné/CELKEM řádky ani hlavičky karet — jen jednotlivé transakce.
- Odpověz JEN samotným JSON, bez markdownu.
EOT;

        try {
            ['code' => $code, 'body' => $body] = $this->postWithRetry([
                'model'      => $model,
                'max_tokens' => self::EXTRACTION_MAX_TOKENS,
                'system'     => $systemPrompt,
                'messages'   => [[
                    'role'    => 'user',
                    'content' => [
                        ['type' => 'document', 'source' => ['type' => 'base64', 'media_type' => 'application/pdf', 'data' => $base64Pdf]],
                        ['type' => 'text', 'text' => 'Vytáhni jednotlivé transakce tankování z detailního výpisu podle JSON schema. Odpověz JEN JSON.'],
                    ],
                ]],
            ], $creds['api_key']);
            if ($code !== 200) {
                $msg = is_array($body) ? ($body['error']['message'] ?? 'HTTP ' . $code) : 'HTTP ' . $code;
                return ['ok' => false, 'error' => $msg];
            }
            $text = self::responseText($body);
            if ($text === '') return ['ok' => false, 'error' => 'Prázdná odpověď od Claude'];
            $text = preg_replace('/^```(?:json)?\s*|\s*```\s*$/m', '', $text);
            $data = json_decode((string) $text, true);
            if (!is_array($data) || !isset($data['transactions']) || !is_array($data['transactions'])) {
                if (($body['stop_reason'] ?? null) === 'max_tokens') {
                    return ['ok' => false, 'error' => self::TRUNCATED_ERROR];
                }
                return ['ok' => false, 'error' => 'Claude vrátil invalid JSON: ' . substr((string) $text, 0, 200)];
            }
            $this->db->pdo()->prepare(
                'UPDATE supplier SET anthropic_extractions_count = anthropic_extractions_count + 1 WHERE id = ?'
            )->execute([$supplierId]);
            return [
                'ok'           => true,
                'transactions' => array_values($data['transactions']),
                'model'        => $body['model'] ?? $model,
                'usage'        => $body['usage'] ?? null,
            ];
        } catch (\Throwable $e) {
            $this->logger->error('Anthropic extractFuelTransactions failed', ['supplier_id' => $supplierId, 'error' => $e->getMessage()]);
            return ['ok' => false, 'error' => $e->getMessage()];
        }
    }

    /**
     * Lightweight extrakce JEN total_with_vat z PDF — pro recheck / sanity check
     * scenarios kde nepotřebujeme items/klient/datumy. Vrátí jednu number, nebo
     * null pokud AI fail / nemůže najít K úhradě.
     *
     * Výhody vs extractInvoice():
     *   - výstupem je jediné číslo (output ~10× kratší)
     *   - jednodušší prompt (kratší input tokens)
     *   - bez tenant context bloku (pro pure total extraction nepotřebné)
     *   - typicky několikrát levnější per call
     *
     * Použití: jako AI fallback v `PdfTotalExtractor` když ISDOC + regex selžou.
     *
     * @return array{ok: bool, total?: ?float, error?: string, model?: string, usage?: array}
     */
    public function extractPdfTotal(int $supplierId, string $pdfBytes, ?string $modelOverride = null): array
    {
        $creds = $this->getCredentials($supplierId);
        if ($creds === null) {
            return ['ok' => false, 'error' => 'Anthropic API key nenastaven pro tohoto suppliera.'];
        }
        if (strlen($pdfBytes) > self::MAX_PDF_BYTES) {
            return ['ok' => false, 'error' => 'PDF přesahuje limit ' . self::MAX_PDF_BYTES . ' B.'];
        }
        if (!str_starts_with($pdfBytes, '%PDF')) {
            return ['ok' => false, 'error' => 'Soubor není validní PDF.'];
        }

        $model = $modelOverride ?: $creds['default_model'];
        $base64Pdf = base64_encode($pdfBytes);

        // Minimalistický prompt — chceme jediné číslo, JSON s jedním polem.
        $systemPrompt = <<<'EOT'
Z PDF faktury vrátíš JEN finální částku k úhradě (= "K úhradě", "Celkem k platbě", "Total to pay")
ve formátu JSON. Žádný markdown, žádné komentáře.

Schema: {"total_with_vat": number}
- number je číslo bez měny (z 1 502,00 Kč vrať 1502.00)
- Pokud finální K úhradě nelze určit jednoznačně, vrať {"total_with_vat": null}
- U DOBROPISU vrať kladné číslo (znaménko si aplikujeme my)
- POZOR na sekce "Z minulého období" / "Nedoplatek z minulého období" / "Přijaté platby" —
  to NENÍ aktuální K úhradě. Hledej PROVĚŘOVANÉ K úhradě v hlavním souhrnu.
EOT;

        try {
            ['code' => $code, 'body' => $body] = $this->postWithRetry([
                'model'      => $model,
                'max_tokens' => 100,
                'system'     => $systemPrompt,
                'messages'   => [[
                    'role'    => 'user',
                    'content' => [
                        [
                            'type'   => 'document',
                            'source' => [
                                'type'       => 'base64',
                                'media_type' => 'application/pdf',
                                'data'       => $base64Pdf,
                            ],
                        ],
                        [
                            'type' => 'text',
                            'text' => 'Vrať K úhradě podle JSON schema.',
                        ],
                    ],
                ]],
            ], $creds['api_key']);
            if ($code !== 200) {
                $msg = is_array($body) ? ($body['error']['message'] ?? 'HTTP ' . $code) : 'HTTP ' . $code;
                return ['ok' => false, 'error' => $msg];
            }

            $text = self::responseText($body);
            $text = preg_replace('/^```(?:json)?\s*|\s*```\s*$/m', '', $text) ?? $text;
            $data = json_decode(trim($text), true);
            if (!is_array($data) || !array_key_exists('total_with_vat', $data)) {
                return ['ok' => false, 'error' => 'Claude vrátil invalid JSON: ' . substr($text, 0, 100)];
            }

            $total = $data['total_with_vat'];
            $total = is_numeric($total) ? (float) $total : null;

            // Increment usage counter (stejně jako extractInvoice, je to AI call)
            $this->db->pdo()->prepare(
                'UPDATE supplier SET anthropic_extractions_count = anthropic_extractions_count + 1 WHERE id = ?'
            )->execute([$supplierId]);

            return [
                'ok'    => true,
                'total' => $total,
                'model' => $body['model'] ?? $model,
                'usage' => $body['usage'] ?? null,
            ];
        } catch (\Throwable $e) {
            $this->logger->error('Anthropic extractPdfTotal failed', ['supplier_id' => $supplierId, 'error' => $e->getMessage()]);
            return ['ok' => false, 'error' => $e->getMessage()];
        }
    }

    /**
     * Lightweight extrakce JEN platebního účtu dodavatele z PDF — pro lazy doplnění
     * účtu u starých faktur (importovaných ještě bez rozpoznávání účtu), když chce
     * uživatel „Zaplatit pomocí QR". Stejně levné jako extractPdfTotal (Haiku, krátký
     * prompt i výstup).
     *
     * @return array{ok: bool, bank_account?: ?string, iban?: ?string, variable_symbol?: ?string, error?: string, model?: string, usage?: array}
     */
    public function extractPaymentAccount(int $supplierId, string $pdfBytes, ?string $modelOverride = null): array
    {
        $creds = $this->getCredentials($supplierId);
        if ($creds === null) {
            return ['ok' => false, 'error' => 'Anthropic API key nenastaven pro tohoto suppliera.'];
        }
        if (strlen($pdfBytes) > self::MAX_PDF_BYTES) {
            return ['ok' => false, 'error' => 'PDF přesahuje limit ' . self::MAX_PDF_BYTES . ' B.'];
        }
        if (!str_starts_with($pdfBytes, '%PDF')) {
            return ['ok' => false, 'error' => 'Soubor není validní PDF.'];
        }

        $model = $modelOverride ?: $creds['default_model'];
        $base64Pdf = base64_encode($pdfBytes);

        $systemPrompt = <<<'EOT'
Z PDF faktury vrátíš JEN platební údaje DODAVATELE (příjemce platby) ve formátu JSON.
Žádný markdown, žádné komentáře.

Schema: {"bank_account": string|null, "iban": string|null, "variable_symbol": string|null}
- `bank_account` = číslo účtu dodavatele v ČESKÉM formátu „[předčíslí-]číslo/kód_banky"
  TAK JAK JE NA DOKLADU (např. „2900123456/2010", „19-2000145399/0800"). Hledej
  u textu „Bankovní spojení", „Číslo účtu", „Účet", „Account".
- `iban` = IBAN dodavatele pokud je uveden (např. „CZ6508000000192000145399").
- `variable_symbol` = variabilní symbol platby (VS), typicky shodný s číslem faktury.
- VŽDY jde o účet PŘÍJEMCE PLATBY = DODAVATELE, NIKDY odběratele.
- Pokud údaj na dokladu NENÍ → null. NEVYMÝŠLEJ.
EOT;

        try {
            ['code' => $code, 'body' => $body] = $this->postWithRetry([
                'model'      => $model,
                'max_tokens' => 200,
                'system'     => $systemPrompt,
                'messages'   => [[
                    'role'    => 'user',
                    'content' => [
                        [
                            'type'   => 'document',
                            'source' => [
                                'type'       => 'base64',
                                'media_type' => 'application/pdf',
                                'data'       => $base64Pdf,
                            ],
                        ],
                        [
                            'type' => 'text',
                            'text' => 'Vrať platební údaje dodavatele podle JSON schema.',
                        ],
                    ],
                ]],
            ], $creds['api_key']);
            if ($code !== 200) {
                $msg = is_array($body) ? ($body['error']['message'] ?? 'HTTP ' . $code) : 'HTTP ' . $code;
                return ['ok' => false, 'error' => $msg];
            }

            $text = self::responseText($body);
            $text = preg_replace('/^```(?:json)?\s*|\s*```\s*$/m', '', $text) ?? $text;
            $data = json_decode(trim($text), true);
            if (!is_array($data)) {
                return ['ok' => false, 'error' => 'Claude vrátil invalid JSON: ' . substr($text, 0, 100)];
            }

            $this->db->pdo()->prepare(
                'UPDATE supplier SET anthropic_extractions_count = anthropic_extractions_count + 1 WHERE id = ?'
            )->execute([$supplierId]);

            $str = static fn ($v) => (is_string($v) && trim($v) !== '') ? trim($v) : null;
            return [
                'ok'              => true,
                'bank_account'    => $str($data['bank_account'] ?? null),
                'iban'            => $str($data['iban'] ?? null),
                'variable_symbol' => $str($data['variable_symbol'] ?? null),
                'model'           => $body['model'] ?? $model,
                'usage'           => $body['usage'] ?? null,
            ];
        } catch (\Throwable $e) {
            $this->logger->error('Anthropic extractPaymentAccount failed', ['supplier_id' => $supplierId, 'error' => $e->getMessage()]);
            return ['ok' => false, 'error' => $e->getMessage()];
        }
    }

    /**
     * Sestaví prioritní hlavičku promptu s tenant info, aby AI vědělo, že
     * tato konkrétní firma je VŽDY odběratel (customer) — NIKDY dodavatel.
     *
     * Pomáhá u faktur kde dodavatel má dominantní hlavičku (autoservisy s logy,
     * mobilní operátoři s brandingem) a AI by jinak zaměnila vendor↔customer.
     *
     * Pokud tenant info nelze načíst (DB error / chybějící data), vrátí prázdný
     * string a prompt zůstane v původní podobě — žádný hard fail.
     */
    private function buildTenantContextBlock(int $supplierId): string
    {
        try {
            $stmt = $this->db->pdo()->prepare(
                'SELECT company_name, ic, dic FROM supplier WHERE id = ?'
            );
            $stmt->execute([$supplierId]);
            $t = $stmt->fetch(\PDO::FETCH_ASSOC);
        } catch (\Throwable) {
            return '';
        }
        if ($t === false || empty($t['company_name']) && empty($t['ic'])) {
            return '';
        }
        $name = (string) ($t['company_name'] ?? '');
        $ic   = (string) ($t['ic'] ?? '');
        $dic  = (string) ($t['dic'] ?? '');
        $hint = [];
        if ($name !== '') $hint[] = "název \"{$name}\"";
        if ($ic !== '')   $hint[] = "IČO \"{$ic}\"";
        if ($dic !== '')  $hint[] = "DIČ \"{$dic}\"";
        $tenantHint = implode(', ', $hint);

        // Heredoc bez interpolace by tu nešel (potřebuji vložit $tenantHint).
        // Používám sprintf místo, aby šlo escape jednoduše.
        return sprintf(
            "DŮLEŽITÝ KONTEXT (čti jako první, předchází všechna ostatní pravidla):\n"
            . "- Toto je extrakce PŘIJATÉ faktury pro firmu: %s.\n"
            . "- Tato firma je VŽDY odběratel (customer) — NIKDY ne dodavatel (vendor).\n"
            . "- Pokud v PDF vidíš tuto firmu (matchuj IČO nebo název), vrať ji v poli `customer`, NIKDY v poli `vendor`.\n"
            . "- Dodavatel (vendor) je VŽDY ta druhá strana — ten, kdo fakturu vystavil.\n"
            . "- POZOR: na fakturách autoservisů, mobilních operátorů, hostingových firem apod. má dodavatel typicky velkou\n"
            . "  hlavičku s logem nahoře, zatímco odběratel je v adresním bloku níže. NEpodléhej tomu — odběratele\n"
            . "  pozná podle shody s firmou z tohoto kontextu, dodavatel je vždy ta DRUHÁ strana.\n"
            . "- Pokud bys vrátil tuto firmu jako vendor, znamená to že jsi špatně přečetl PDF — importér to detekuje a fakturu zamítne.\n\n",
            $tenantHint,
        );
    }

    private function authHeaders(string $apiKey): array
    {
        return [
            'x-api-key'         => $apiKey,
            'anthropic-version' => self::API_VERSION,
            'content-type'      => 'application/json',
        ];
    }

    /**
     * POST /v1/messages s rate-limit obranou:
     *   1. **Throttle** — pokud poslední response ohlásil zbytek vstupních tokenů
     *      pod prahem, spí do `reset_at` (proaktivní vyhnutí se 429 v batchi).
     *   2. **Retry** — na HTTP 429 počká podle `retry-after` headeru a opakuje
     *      max `MAX_RETRIES`-krát s exponenciálním fallbackem.
     *
     * @param array<string,mixed> $payload
     * @return array{code:int, body:array<string,mixed>|null}
     */
    private function postWithRetry(array $payload, string $apiKey): array
    {
        if (self::thinksByDefault((string) ($payload['model'] ?? ''))
            && (int) ($payload['max_tokens'] ?? 0) < self::THINKING_MIN_MAX_TOKENS) {
            $payload['max_tokens'] = self::THINKING_MIN_MAX_TOKENS;
            $payload['output_config'] = ['effort' => 'low'];
        }

        $this->applyThrottle();
        $attempt = 0;
        while (true) {
            $resp = $this->http->post(self::API_URL, [
                'headers' => $this->authHeaders($apiKey),
                'json'    => $payload,
            ]);
            $code = $resp->getStatusCode();
            $body = json_decode((string) $resp->getBody(), true);
            $this->captureRateLimit($resp);

            // Odmítnutí bezpečnostním filtrem přijde jako HTTP 200 s prázdným obsahem.
            if ($code === 200 && is_array($body) && ($body['stop_reason'] ?? null) === 'refusal') {
                throw new \RuntimeException('Claude odmítl doklad zpracovat (bezpečnostní filtr). Zkuste jiný model, nebo doklad zadejte ručně.');
            }

            if ($code !== 429 || $attempt >= self::MAX_RETRIES) {
                return ['code' => $code, 'body' => is_array($body) ? $body : null];
            }

            $sleep = $this->computeRetrySleep($resp, $attempt);
            $this->logger->info('Anthropic rate-limited, retrying', [
                'attempt' => $attempt + 1,
                'sleep'   => $sleep,
            ]);
            sleep($sleep);
            $attempt++;
        }
    }

    /** Generace 5 a novější přemýšlí, i když si o to požadavek neřekne. */
    private static function thinksByDefault(string $model): bool
    {
        return preg_match('/^claude-[a-z]+-(\d+)(?:-|$)/', $model, $m) === 1 && (int) $m[1] >= 5;
    }

    /**
     * Text odpovědi bez bloků `thinking`, které mu mohou předcházet.
     *
     * @param array<string,mixed>|null $body
     */
    private static function responseText(?array $body): string
    {
        $text = '';
        foreach ((array) ($body['content'] ?? []) as $block) {
            if (is_array($block) && ($block['type'] ?? null) === 'text' && is_string($block['text'] ?? null)) {
                $text .= $block['text'];
            }
        }
        return $text;
    }

    /**
     * Spí do `reset_at` pokud poslední response signalizoval, že zbývá málo
     * input tokenů. Cap na MAX_RETRY_SLEEP, aby se neudusila celá request.
     */
    private function applyThrottle(): void
    {
        if ($this->rateLimitState === null) return;
        if ($this->rateLimitState['remaining_input'] >= self::RATE_LIMIT_THROTTLE_THRESHOLD) return;
        $wait = $this->rateLimitState['reset_at'] - time();
        if ($wait <= 0) return;
        $wait = min(self::MAX_RETRY_SLEEP, $wait + 1);
        $this->logger->info('Anthropic throttle wait', [
            'seconds'         => $wait,
            'remaining_input' => $this->rateLimitState['remaining_input'],
        ]);
        sleep($wait);
        // Po čekání resetuj — header v další response nám stejně dá fresh hodnoty.
        $this->rateLimitState = null;
    }

    private function captureRateLimit(\Psr\Http\Message\ResponseInterface $resp): void
    {
        $remainingHdr = $resp->getHeaderLine('anthropic-ratelimit-input-tokens-remaining');
        $resetHdr     = $resp->getHeaderLine('anthropic-ratelimit-input-tokens-reset');
        if ($remainingHdr === '' || $resetHdr === '') return;
        try {
            $resetTs = (new \DateTimeImmutable($resetHdr))->getTimestamp();
        } catch (\Throwable) {
            return;
        }
        $this->rateLimitState = [
            'remaining_input' => (int) $remainingHdr,
            'reset_at'        => $resetTs,
        ];
    }

    private function computeRetrySleep(\Psr\Http\Message\ResponseInterface $resp, int $attempt): int
    {
        $retryAfter = (int) $resp->getHeaderLine('retry-after');
        if ($retryAfter <= 0) {
            // Fallback: 2, 4, 8 … s, capped.
            $retryAfter = (int) min(self::MAX_RETRY_SLEEP, 2 ** ($attempt + 1));
        }
        return (int) min(self::MAX_RETRY_SLEEP, max(1, $retryAfter));
    }
}
