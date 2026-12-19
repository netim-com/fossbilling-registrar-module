<?php

declare(strict_types=1);

use Netim\TldCatalogue;
use Netim\TldPricing;
use Psr\Log\NullLogger;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

require_once dirname(__DIR__, 2) . '/library/Registrar/Adapter/Netim.php';

final class NetimPricingFixture extends TldPricing
{
    public int $lists = 0;
    public array $lookups = [];

    public function __construct(public array $rows, public array $details = [], ?TldCatalogue $catalogue = null)
    {
        $this->termsCatalogue = $catalogue ?? new TldCatalogue(true, new ArrayAdapter(), new MockHttpClient([
            new MockResponse('<tld-list>' . netimXmlEntry('fixture') . '</tld-list>'),
        ]));
    }

    public function __destruct()
    {
    }

    public int $fieldLoads = 0;
    public array $fields = [];

    protected function fieldCatalogue(Psr\Log\LoggerInterface $logger): array
    {
        ++$this->fieldLoads;

        return $this->fields;
    }

    public function domainPriceList(): array
    {
        ++$this->lists;

        return $this->rows;
    }

    public function domainTldInfo(string $tld): stdClass
    {
        $this->lookups[] = $tld;

        return (object) $this->details[$tld];
    }
}

test('Netim advertises pricing and lists valid standard costs without detail requests', function (): void {
    $adapter = new Registrar_Adapter_Netim(['Username' => 'fixture', 'Password' => 'fixture']);
    expect(is_callable([$adapter, 'getTldPricing']))->toBeTrue();
    $api = new NetimPricingFixture([
        (object) ['tld' => 'CO.UK', 'StandardFee4Registration' => 10, 'Fee4Registration' => 4, 'Fee4Renewal' => 12, 'Fee4Transfer' => 0],
        (object) ['tld' => 'рф', 'Fee4Renewal' => INF, 'Fee4Transfer' => -1],
        (object) ['tld' => 'e?'],
    ]);
    $result = $api->quotes([], new NullLogger());
    expect(array_keys($result))->toBe(['.co.uk', '.xn--p1ai'])
        ->and($result['.co.uk'])->toBe([
            'currency' => 'EUR', 'price_years' => 1,
            'prices' => ['price_registration' => 10.0, 'price_renew' => 12.0, 'price_transfer' => 0.0],
        ])
        ->and(array_values($result['.xn--p1ai']['prices']))->toBe([null, null, null])
        ->and($api->lists)->toBe(1)
        ->and($api->lookups)->toBe([]);
});

test('Netim requests details once per selected available suffix', function (): void {
    $api = new NetimPricingFixture([(object) ['tld' => 'com'], (object) ['tld' => 'co.uk', 'Fee4Restore' => 42]], [
        'CO.UK' => [
            'FeeCurrency' => 'eur', 'PeriodCreate' => '2 – 4;3;6', 'HasEppCode' => 0,
            'DelaiRenewAfterExpiration' => 0, 'DelaiRestoreAfterDelete' => 30, 'Fee4Restore' => 99,
        ],
    ]);
    $result = $api->quotes(['.co.uk', 'CO.UK', '.missing'], new NullLogger());
    expect($api->lists)->toBe(1)
        ->and($api->lookups)->toBe(['CO.UK'])
        ->and(array_keys($result))->toBe(['.co.uk'])
        ->and($result['.co.uk']['registration'])->toBe(['years' => [2, 3, 4, 6], 'require_transfer_code' => false])
        ->and($result['.co.uk']['redemption'])->toBe([
            'currency' => 'EUR', 'renewal_grace_days' => 0, 'grace_cost' => null,
            'redemption_days' => 30, 'restore_cost' => 42.0,
        ]);
});

test('Netim requires supported transfer codes even when registration periods are unknown', function (): void {
    $api = new NetimPricingFixture([(object) ['tld' => 'com']], [
        'COM' => ['FeeCurrency' => 'EUR', 'HasEppCode' => 1, 'PeriodCreate' => '1-99999', 'DelaiRestoreAfterDelete' => 0, 'Fee4Restore' => 30],
    ]);
    $result = $api->quotes(['.com'], new NullLogger())['.com'];
    expect($result['registration'])->toBe(['years' => null, 'require_transfer_code' => true])
        ->and($result['redemption']['restore_cost'])->toBeNull();
});

test('Netim rejects ambiguous prices and invalid selections', function (): void {
    $api = new NetimPricingFixture([(object) ['tld' => 'com'], (object) ['tld' => '.COM']]);
    expect(fn () => $api->quotes(['.bad..value'], new NullLogger()))->toThrow(InvalidArgumentException::class)
        ->and($api->lists)->toBe(0)
        ->and(fn () => $api->quotes([], new NullLogger()))->toThrow(UnexpectedValueException::class);
});

test('Netim maps transfer code support to a boolean', function (array $fields, bool $expected): void {
    $api = new NetimPricingFixture([(object) ['tld' => 'com']], [
        'COM' => $fields + ['FeeCurrency' => 'EUR', 'PeriodCreate' => '1-10'],
    ]);
    $quote = $api->quotes(['.com'], new NullLogger())['.com'];
    expect($quote['registration']['require_transfer_code'])->toBe($expected);
})->with([
    'supported' => [['HasEppCode' => '1'], true],
    'unsupported' => [['HasEppCode' => '0'], false],
    'missing' => [[], false],
    'invalid' => [['HasEppCode' => 2], false],
]);

test('returns fields for discovery and review and blocks unsafe definitions without losing prices', function (): void {
    $api = new NetimPricingFixture([(object) ['tld' => 'aero'], (object) ['tld' => 'tw']], [
        'AERO' => ['FeeCurrency' => 'EUR', 'HasEppCode' => 1],
    ]);
    $fields = [['key' => 'AERO_AUTHID', 'type' => 'text', 'label' => 'ID']];
    $api->fields = ['.aero' => ['fields' => $fields, 'missing' => ['ID']], '.tw' => ['error' => 'ambiguous']];
    $prices = $api->quotes([], new NullLogger());
    $details = $api->quotes(['.aero'], new NullLogger());
    expect($api->fieldLoads)->toBe(0)
        ->and($prices['.tw'])->not->toHaveKey('registration')
        ->and($details['.aero']['registration'])->not->toHaveKey('additional_fields')
        ->and($details['.aero']['registration']['require_transfer_code'])->toBeTrue();

    $list = $api->quotes([], new NullLogger(), true);
    $review = $api->quotes(['.aero'], new NullLogger(), true);
    expect($api->fieldLoads)->toBe(2);
    expect($list['.aero']['registration']['additional_fields'])->toBe($fields)
        ->and($list['.tw']['registration']['additional_fields_blocked'])->toBeTrue()
        ->and($review['.aero']['registration']['additional_fields'])->toBe($fields)
        ->and($review['.aero']['registration']['missing_translations'])->toBe(['ID'])
        ->and($review['.aero']['registration']['require_transfer_code'])->toBeTrue();
    $api->fields = [];
    expect($api->quotes([], new NullLogger(), true)['.aero'])->not->toHaveKey('registration');
});

test('maps Netim dropdown dependencies to domain keys and rejects ambiguous references', function (): void {
    $fields = [
        ['Key' => 'kind', 'Id' => 1, 'Name' => '{{kind}}', 'Type' => 'dropdown',
            'Items' => [['Description' => 'Business', 'Value' => 'ORG', 'Requires' => [2]]]],
        ['Key' => 'ID|DOM', 'Id' => 2, 'Name' => 'Number', 'Type' => 'text', 'Regex' => '^[0-9]{9}$', 'Syntax' => 'Nine digits'],
    ];
    $converted = Netim\Fields::convert($fields, ['kind' => 'Category']);
    expect($converted['fields'][0]['options'][0]['requires'])->toBe(['netim-domain-ID'])
        ->and($converted['fields'][1]['pattern'])->toBe('^[0-9]{9}$');
    $fields[] = array_replace($fields[1], ['Key' => 'other']);
    expect(fn () => Netim\Fields::convert($fields, []))->toThrow(InvalidArgumentException::class);
});

function netimXmlEntry(string $name, string $years = '1:2:5:10'): string
{
    return '<extension name="' . $name . '"><PeriodCreate>' . $years . '</PeriodCreate>'
        . '<HasEppCode>1</HasEppCode><DelaiRenewAfterExpiration>15</DelaiRenewAfterExpiration>'
        . '<DelaiRestoreAfterDelete>30</DelaiRestoreAfterDelete></extension>';
}

test('846 selected TLDs use one XML download and only 26 SOAP detail calls across reviews', function (): void {
    $rows = $details = $selection = [];
    $xml = '<tld-list>';
    for ($i = 1; $i <= 846; ++$i) {
        $name = 'test' . $i;
        $rows[] = (object) ['tld' => $name, 'Fee4Restore' => 50];
        $selection[] = '.' . $name;
        if ($i <= 820) {
            $xml .= netimXmlEntry($name);
        } else {
            $details[strtoupper($name)] = ['Tld' => $name, 'PeriodCreate' => '2-4', 'HasEppCode' => 0, 'DelaiRestoreAfterDelete' => 30];
        }
    }
    $client = new MockHttpClient([new MockResponse($xml . '</tld-list>')]);
    $cache = new ArrayAdapter();
    $api = new NetimPricingFixture($rows, $details, new TldCatalogue(true, $cache, $client));
    $api->quotes([], new NullLogger(), true);
    expect($client->getRequestsCount())->toBe(0);
    $result = $api->quotes($selection, new NullLogger(), true);
    expect($api->lists)->toBe(2)
        ->and($api->lookups)->toBe(array_keys($details))
        ->and($result['.test1']['registration']['years'])->toBe([1, 2, 5, 10])
        ->and($result['.test1']['redemption']['renewal_grace_days'])->toBe(15)
        ->and($result['.test846']['registration']['years'])->toBe([2, 3, 4]);

    $rows[845]->Fee4Restore = 71;
    $next = new NetimPricingFixture($rows, [], new TldCatalogue(true, $cache, $client));
    $again = $next->quotes($selection, new NullLogger());
    expect($client->getRequestsCount())->toBe(1)
        ->and($next->lookups)->toBe([])
        ->and($again['.test846']['redemption']['restore_cost'])->toBe(71.0);
});

test('OTE and live keep separate XML and SOAP settings for the same suffixes', function (): void {
    $cache = new ArrayAdapter();
    $client = new MockHttpClient([
        new MockResponse('<tld-list>' . netimXmlEntry('UK', '1') . '</tld-list>'),
        new MockResponse('<tld-list>' . netimXmlEntry('uk', '2') . '</tld-list>'),
    ]);
    foreach ([true, false] as $sandbox) {
        $years = $sandbox ? 1 : 2;
        $api = new NetimPricingFixture([(object) ['tld' => 'uk'], (object) ['tld' => 'ar.com']], [
            'AR.COM' => ['PeriodCreate' => (string) $years],
        ], new TldCatalogue($sandbox, $cache, $client));
        $result = $api->quotes(['.uk', '.ar.com'], new NullLogger());
        expect($client->getRequestsCount())->toBe($years)
            ->and($api->lookups)->toBe(['AR.COM'])
            ->and($result['.uk']['registration']['years'])->toBe([$years])
            ->and($result['.ar.com']['registration']['years'])->toBe([$years]);
    }
});

test('a failed SOAP lookup cannot poison the cache', function (): void {
    $api = new NetimPricingFixture([(object) ['tld' => 'ar.com']], ['AR.COM' => ['Tld' => 'wrong']]);
    expect(fn () => $api->quotes(['.ar.com'], new NullLogger()))->toThrow(UnexpectedValueException::class);
    $api->details['AR.COM'] = ['Tld' => 'ar.com', 'PeriodCreate' => '2'];
    expect($api->quotes(['.ar.com'], new NullLogger())['.ar.com']['registration']['years'])->toBe([2])
        ->and($api->lookups)->toBe(['AR.COM', 'AR.COM']);
});

test('an unavailable XML feed cannot cause an unbounded SOAP loop', function (): void {
    $client = new MockHttpClient([new MockResponse('', ['http_code' => 503])]);
    $catalogue = new TldCatalogue(true, new ArrayAdapter(), $client);
    $keys = array_map(static fn (int $i): string => '.test' . $i, range(1, 846));
    $requests = [];
    $lookup = static function (string $name) use (&$requests): object {
        $requests[] = $name;

        return (object) ['Tld' => $name, 'PeriodCreate' => '1-10'];
    };
    expect(fn () => $catalogue->resolve($keys, $lookup, new NullLogger()))
        ->toThrow(RuntimeException::class, 'lookup safety limit')
        ->and($requests)->toHaveCount(32);
});
