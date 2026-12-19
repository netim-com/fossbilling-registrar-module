<?php

declare(strict_types=1);

namespace Netim;

use Psr\Log\LoggerInterface;
use Symfony\Component\Cache\Adapter\FilesystemAdapter;
use Symfony\Component\HttpClient\HttpClient;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

final class TldCatalogue
{
    private const LIFETIME = 7 * 86400;
    // A missing or incomplete XML feed must never trigger a full catalogue of SOAP calls.
    private const MAX_LOOKUPS = 32;

    public function __construct(
        private readonly bool $sandbox,
        private readonly CacheInterface $cache,
        private readonly HttpClientInterface $http,
    ) {
    }

    public static function create(bool $sandbox): self
    {
        return new self(
            $sandbox,
            new FilesystemAdapter('terms', 0, PATH_DATA . '/registrar/netim'),
            HttpClient::create()
        );
    }

    public static function url(bool $sandbox): string
    {
        return $sandbox ? 'https://oteweb.netim.com/tld-list.xml' : 'https://www.netim.com/tld-list.xml';
    }

    public function resolve(array $suffixes, callable $lookup, LoggerInterface $logger): array
    {
        $prefix = $this->sandbox ? 'ote.' : 'live.';

        try {
            $index = $this->cache->get($prefix . 'xml', function (ItemInterface $item): array {
                $item->expiresAfter(self::LIFETIME);

                return $this->download();
            }, 0.0);
        } catch (\Throwable) {
            $logger->warning('Netim TLD list unavailable. Using cached details and limited SOAP lookups.');
            $index = [];
        }

        $result = [];
        $calls = 0;
        foreach ($suffixes as $key) {
            if (isset($index[$key])) {
                $result[$key] = $index[$key];

                continue;
            }

            $result[$key] = $this->cache->get($prefix . 'detail' . $key, static function (ItemInterface $item) use ($key, $lookup, &$calls, $logger): array {
                if (++$calls > self::MAX_LOOKUPS) {
                    $logger->warning('Too many missing Netim TLD details. Check the XML catalogue before retrying.');

                    throw new \RuntimeException('Netim TLD lookup safety limit reached.');
                }
                $details = $lookup(strtoupper(substr($key, 1)));
                if (isset($details->Tld) && self::suffix($details->Tld) !== $key) {
                    throw new \UnexpectedValueException('Unexpected Netim TLD details.');
                }
                $settings = self::settings($details);
                if (!array_filter($settings, static fn ($value) => $value !== null && $value !== '')) {
                    throw new \UnexpectedValueException('Empty Netim TLD details.');
                }
                $item->expiresAfter(self::LIFETIME);

                return $settings;
            }, 0.0);
        }

        return $result;
    }

    // Only registry settings are shared. Account prices always come from domainPriceList().
    private static function settings(object $entry): array
    {
        return [
            'PeriodCreate' => $entry->PeriodCreate ?? null,
            'HasEppCode' => $entry->HasEppCode ?? null,
            'DelaiRenewAfterExpiration' => $entry->DelaiRenewAfterExpiration ?? null,
            'DelaiRestoreAfterDelete' => $entry->DelaiRestoreAfterDelete ?? null,
        ];
    }

    private function download(): array
    {
        $response = $this->http->request('GET', self::url($this->sandbox), [
            'max_redirects' => 0, 'max_duration' => 10, 'buffer' => false,
        ]);
        if ($response->getStatusCode() !== 200) {
            throw new \RuntimeException('Netim XML request failed.');
        }
        $body = '';
        foreach ($this->http->stream($response) as $chunk) {
            $body .= $chunk->getContent();
            if (strlen($body) > 8388608) {
                $response->cancel();

                throw new \UnexpectedValueException('Oversized Netim XML.');
            }
        }
        if (stripos($body, '<!DOCTYPE') !== false) {
            throw new \UnexpectedValueException('Unexpected Netim XML doctype.');
        }
        $xml = simplexml_load_string($body, \SimpleXMLElement::class, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
        if ($xml === false || $xml->getName() !== 'tld-list') {
            throw new \UnexpectedValueException('Invalid Netim XML.');
        }
        $index = [];
        foreach ($xml->extension as $entry) {
            $key = self::suffix((string) $entry['name']);
            if ($key === null) {
                continue;
            }
            if (isset($index[$key])) {
                throw new \UnexpectedValueException('Duplicate Netim XML entry.');
            }
            $settings = array_map(static fn ($value) => trim((string) $value), self::settings($entry));
            if (!in_array('', $settings, true)) {
                $index[$key] = $settings;
            }
        }
        if (!$index) {
            throw new \UnexpectedValueException('Empty Netim XML.');
        }

        return $index;
    }

    public static function suffix(mixed $value): ?string
    {
        if (!is_string($value)) {
            return null;
        }
        $value = trim($value);
        if (str_starts_with($value, '.')) {
            $value = substr($value, 1);
        }
        if ($value === '' || strlen($value) > 1024) {
            return null;
        }
        $ascii = idn_to_ascii($value, IDNA_USE_STD3_RULES | IDNA_NONTRANSITIONAL_TO_ASCII, INTL_IDNA_VARIANT_UTS46);
        if (!$ascii || strlen($ascii) > 253 || str_ends_with($ascii, '.')) {
            return null;
        }

        return '.' . strtolower($ascii);
    }
}
