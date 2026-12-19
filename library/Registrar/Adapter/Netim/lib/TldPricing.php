<?php

declare(strict_types=1);

namespace Netim;

use Psr\Log\LoggerInterface;

require_once __DIR__ . '/FieldCatalogue.php';
require_once __DIR__ . '/TldCatalogue.php';

class TldPricing extends APISoap
{
    public const OTE_URL = 'https://oteapi.netim.com/2.0/api-secured.wsdl';
    public const PROD_URL = 'https://api.netim.com/2.0/api-secured.wsdl';

    protected ?TldCatalogue $termsCatalogue = null;

    public function __construct(string $userID, string $password, private readonly bool $sandbox = false)
    {
        parent::__construct($userID, $password, $sandbox);
    }

    protected function fieldCatalogue(LoggerInterface $logger): array
    {
        return (new FieldCatalogue(PATH_DATA . '/registrar/netim'))->load($logger);
    }

    public function quotes(array $tlds, LoggerInterface $logger, bool $includeFields = false): array
    {
        $requested = [];
        foreach ($tlds as $tld) {
            $key = TldCatalogue::suffix($tld);
            if ($key === null) {
                throw new \InvalidArgumentException('Invalid requested TLD.');
            }
            $requested[$key] = true;
        }

        $catalogue = [];
        $restore = [];
        $invalid = 0;
        /** @var object $row */
        foreach ($this->domainPriceList() as $row) {
            $key = TldCatalogue::suffix($row->tld ?? null);
            if ($key === null) {
                ++$invalid;

                continue;
            }
            if ($requested && !isset($requested[$key])) {
                continue;
            }
            if (isset($catalogue[$key])) {
                throw new \UnexpectedValueException('Duplicate Netim TLD.');
            }
            $restore[$key] = $row->Fee4Restore ?? null;
            // Netim bills reseller price list entries in EUR. Only transfer can be free.
            $catalogue[$key] = [
                'currency' => 'EUR',
                'price_years' => 1,
                'prices' => [
                    'price_registration' => self::price($row, 'Registration'),
                    'price_renew' => self::price($row, 'Renewal'),
                    'price_transfer' => self::price($row, 'Transfer'),
                ],
            ];
        }
        if ($invalid > 0) {
            $logger->warning('Netim omitted {count} invalid pricing suffixes.', ['count' => $invalid]);
        }
        if (!$requested && !$catalogue) {
            throw new \UnexpectedValueException('Empty Netim price list.');
        }

        if ($requested && $catalogue) {
            $this->termsCatalogue ??= TldCatalogue::create($this->sandbox);
            $details = $this->termsCatalogue->resolve(array_keys($catalogue), $this->domainTldInfo(...), $logger);
            foreach ($details as $key => $settings) {
                $catalogue[$key] += self::terms((object) $settings, $restore[$key]);
            }
        }

        if (!$includeFields) {
            return $catalogue;
        }

        $fields = $this->fieldCatalogue($logger);
        foreach ($catalogue as $key => &$quote) {
            $definition = $fields[$key] ?? [];
            if (isset($definition['error'])) {
                $quote['registration']['additional_fields_blocked'] = true;
            } elseif (isset($definition['fields'])) {
                $quote['registration']['additional_fields'] = $definition['fields'];
                if (!empty($definition['missing'])) {
                    $quote['registration']['missing_translations'] = $definition['missing'];
                }
            }
        }
        unset($quote);

        return $catalogue;
    }

    private static function cost(mixed $value, bool $allowZero = false): ?float
    {
        if (!is_numeric($value) || !is_finite((float) $value)) {
            return null;
        }
        $amount = (float) $value;

        return $amount > 0 || ($allowZero && $amount === 0.0) ? $amount : null;
    }

    private static function price(object $row, string $operation): ?float
    {
        return self::cost($row->{'StandardFee4' . $operation} ?? null)
            ?? self::cost($row->{'Fee4' . $operation} ?? null, $operation === 'Transfer');
    }

    private static function days(mixed $value): ?int
    {
        if (!is_int($value) && !is_string($value)) {
            return null;
        }
        $days = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);

        return $days === false ? null : $days;
    }

    private static function terms(object $details, mixed $restore): array
    {
        $days = self::days($details->DelaiRestoreAfterDelete ?? null);

        return [
            'registration' => [
                'years' => self::years($details->PeriodCreate ?? null),
                'require_transfer_code' => in_array($details->HasEppCode ?? null, [1, '1', true], true),
            ],
            'redemption' => [
                'currency' => 'EUR',
                'renewal_grace_days' => self::days($details->DelaiRenewAfterExpiration ?? null),
                'grace_cost' => null,
                'redemption_days' => $days,
                'restore_cost' => $days === 0 ? null : self::cost($restore, $days !== null),
            ],
        ];
    }

    private static function years(mixed $period): ?array
    {
        if (!is_string($period) || strlen($period) > 255) {
            return null;
        }
        $years = [];
        foreach (explode(';', str_replace(':', ';', $period)) as $part) {
            if (!preg_match('/^\s*([1-9][0-9]{0,4})(?:\s*[-–]\s*([1-9][0-9]{0,4}))?\s*$/uD', $part, $match)) {
                return null;
            }
            $first = (int) $match[1];
            $last = (int) ($match[2] ?? $first);
            if ($last < $first || $last > 32767 || $last - $first >= 128) {
                return null;
            }
            for ($year = $first; $year <= $last; ++$year) {
                $years[$year] = $year;
            }
        }
        sort($years, SORT_NUMERIC);

        return strlen(implode(',', $years)) <= 255 ? $years : null;
    }
}
