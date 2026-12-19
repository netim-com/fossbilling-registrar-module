<?php

declare(strict_types=1);

use Netim\FieldCatalogue;
use Psr\Log\NullLogger;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

require_once dirname(__DIR__, 2) . '/library/Registrar/Adapter/Netim/lib/FieldCatalogue.php';

function netimReleasePage(string $version): MockResponse
{
    return new MockResponse('<a href="/download/additional_fields/additional_fields-' . $version . '.zip">Download</a>');
}

function netimArchive(string $version): MockResponse
{
    $path = (new Filesystem())->tempnam(sys_get_temp_dir(), 'netim-');

    try {
        $zip = new ZipArchive();
        $zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        $zip->addFromString('additional_fields/VERSION.txt', 'Version: ' . $version);
        $zip->addFromString('additional_fields/en.inc.php', '<?php $label="Registry ID";');
        $zip->addFromString('additional_fields/additional_fields.json', json_encode([
            '.example' => [['Key' => 'ID', 'Id' => 1, 'Name' => '{{label}}', 'Type' => 'text']],
        ], JSON_THROW_ON_ERROR));
        $zip->close();

        return new MockResponse(file_get_contents($path));
    } finally {
        (new Filesystem())->remove($path);
    }
}

beforeEach(function (): void {
    $this->directory = sys_get_temp_dir() . '/netim-' . bin2hex(random_bytes(10));
    $this->file = $this->directory . '/netim-fields.json';
    $this->logger = new NullLogger();
});

afterEach(function (): void {
    (new Filesystem())->remove($this->directory);
});

test('downloads once, checks weekly and replaces only with a valid newer archive', function (): void {
    $client = new MockHttpClient([
        netimReleasePage('2.15'), netimArchive('2.15'),
        netimReleasePage('2.15'),
        netimReleasePage('2.16'), netimArchive('2.16'),
        netimReleasePage('2.17'), new MockResponse('invalid zip'),
    ]);
    $catalogue = new FieldCatalogue($this->directory, $client);
    $initial = $catalogue->load($this->logger);
    expect($initial['.example']['fields'][0]['label'])->toBe('Registry ID')
        ->and($catalogue->load($this->logger))->toBe($initial)
        ->and($client->getRequestsCount())->toBe(2);
    foreach ([3, 5, 7] as $count) {
        touch($this->file, time() - 8 * 86400);
        expect($catalogue->load($this->logger))->toBe($initial)
            ->and($client->getRequestsCount())->toBe($count);
    }
    expect($catalogue->load($this->logger))->toBe($initial)
        ->and($client->getRequestsCount())->toBe(7)
        ->and(json_decode(file_get_contents($this->file), true)['version'])->toBe('2.16');
});

test('an unavailable catalogue does not prevent pricing or trigger repeated downloads', function (): void {
    $client = new MockHttpClient([new MockResponse('', ['http_code' => 503])]);
    $catalogue = new FieldCatalogue($this->directory, $client);
    expect($catalogue->load($this->logger))->toBe([])
        ->and($catalogue->load($this->logger))->toBe([])
        ->and($client->getRequestsCount())->toBe(1);
});

test('rebuilds a corrupted cache immediately even within the refresh interval', function (): void {
    $client = new MockHttpClient([
        netimReleasePage('2.15'), netimArchive('2.15'),
        netimReleasePage('2.15'), netimArchive('2.15'),
    ]);
    $catalogue = new FieldCatalogue($this->directory, $client);
    $initial = $catalogue->load($this->logger);
    file_put_contents($this->file, str_replace('Registry ID', 'Broken ID', file_get_contents($this->file)));
    expect($catalogue->load($this->logger))->toBe($initial)
        ->and($client->getRequestsCount())->toBe(4);
});
