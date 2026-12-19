<?php

declare(strict_types=1);

namespace Netim;

use Box\Mod\Servicedomain\TldFieldDefinitions;
use Psr\Log\LoggerInterface;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpClient\HttpClient;
use Symfony\Contracts\HttpClient\HttpClientInterface;

require_once __DIR__ . '/Fields.php';

final class FieldCatalogue
{
    private const HOST = 'https://support.netim.com';
    private const PAGE = '/en/docs/resellers/modules/domain-additional-fields';
    private const RELEASE = '/download/additional_fields/additional_fields-';
    private const REFRESH = 7 * 86400;
    private const RETRY = 3600;
    private const SHA214 = '6f75e1d151e04d566ef75a2feb713fa615ef6e8be69c06e668ab5a95490e6a4b';

    public function __construct(
        private readonly string $directory,
        private ?HttpClientInterface $client = null,
    ) {
    }

    public function load(LoggerInterface $logger): array
    {
        $file = $this->directory . '/netim-fields.json';
        $cached = [];
        $lock = null;

        try {
            $fs = new Filesystem();
            $fs->mkdir($this->directory, 0o700);
            $cached = $this->read($file);
            if ($cached && time() - filemtime($file) < self::REFRESH) {
                return $cached['rows'];
            }

            // Other requests continue with their existing data during a download.
            $lock = fopen($file . '.lock', 'c+');
            if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) {
                return $cached['rows'] ?? [];
            }
            clearstatcache(true, $file);
            $cached = $this->read($file);
            if (($cached && time() - filemtime($file) < self::REFRESH) || (int) stream_get_contents($lock) > time()) {
                return $cached['rows'] ?? [];
            }
            ftruncate($lock, 0);
            rewind($lock);
            fwrite($lock, (string) (time() + self::RETRY));
            fflush($lock);

            $page = $this->fetch(self::PAGE);
            if (!preg_match('~href="(?:https://support\.netim\.com)?/download/additional_fields/additional_fields-([0-9]{1,4}\.[0-9]{1,4}(?:\.[0-9]{1,4})?)\.zip"~', $page, $match)) {
                throw new \RuntimeException('Unrecognised Netim release page.');
            }
            $version = $match[1];
            if (version_compare($version, $cached['version'] ?? '2.14', '<')) {
                throw new \RuntimeException('Unexpected older release.');
            }
            if ($version === ($cached['version'] ?? null)) {
                $fs->touch($file);
            } else {
                $bytes = $this->fetch(self::RELEASE . $version . '.zip');
                $rows = $this->convert($bytes, $version, $fs);
                $fs->dumpFile($file, json_encode([
                    'version' => $version,
                    'rows' => $rows,
                    'checksum' => self::checksum($version, $rows),
                ], JSON_THROW_ON_ERROR));
                $cached = ['rows' => $rows];
            }
            ftruncate($lock, 0);
        } catch (\Throwable) {
            $logger->warning($cached
                ? 'Netim field refresh failed. Using cached definitions.'
                : 'Netim field catalogue unavailable. Continuing without registrant definitions.');
        } finally {
            if (is_resource($lock)) {
                fclose($lock);
            }
        }

        return $cached['rows'] ?? [];
    }

    private function read(string $file): array
    {
        if (!is_readable($file)) {
            return [];
        }
        $data = json_decode((string) file_get_contents($file), true, 64);

        if (!is_string($data['version'] ?? null) || !is_array($data['rows'] ?? null) || !$data['rows']
            || ($data['checksum'] ?? null) !== self::checksum($data['version'], $data['rows'])) {
            return [];
        }

        return $data;
    }

    private static function checksum(string $version, array $rows): string
    {
        return hash('sha256', $version . ':' . json_encode($rows, JSON_THROW_ON_ERROR));
    }

    private function fetch(string $path): string
    {
        $this->client ??= HttpClient::create();
        $response = $this->client->request('GET', self::HOST . $path, [
            'max_redirects' => 0, 'max_duration' => 8, 'buffer' => false,
        ]);
        if ($response->getStatusCode() !== 200) {
            throw new \RuntimeException('Netim download failed.');
        }
        $body = '';
        foreach ($this->client->stream($response) as $chunk) {
            $body .= $chunk->getContent();
            if (strlen($body) > 2097152) {
                $response->cancel();

                throw new \RuntimeException('Netim download too large.');
            }
        }

        return $body;
    }

    private function convert(string $bytes, string $version, Filesystem $fs): array
    {
        if ($version === '2.14' && hash('sha256', $bytes) !== self::SHA214) {
            throw new \RuntimeException('Unexpected Netim 2.14 archive.');
        }
        $zip = new \ZipArchive();
        $path = $fs->tempnam($this->directory, 'fields-');

        try {
            $fs->dumpFile($path, $bytes);
            if ($zip->open($path, \ZipArchive::RDONLY) !== true) {
                throw new \RuntimeException('Invalid Netim archive.');
            }

            try {
                $info = $this->entry($zip, 'VERSION.txt');
                if (trim(explode("\n", $info, 2)[0]) !== 'Version: ' . $version) {
                    throw new \RuntimeException('Mismatched Netim release.');
                }
                $definitions = json_decode($this->entry($zip, 'additional_fields.json'), true, 32, JSON_THROW_ON_ERROR);
                $translations = Fields::translations($this->entry($zip, 'en.inc.php'));
            } finally {
                $zip->close();
            }
        } finally {
            $fs->remove($path);
        }
        if (!is_array($definitions) || !$definitions || !$translations) {
            throw new \RuntimeException('Missing Netim definitions.');
        }
        $rows = [];
        foreach ($definitions as $suffix => $fields) {
            $ascii = idn_to_ascii(ltrim($suffix, '.'), IDNA_USE_STD3_RULES | IDNA_NONTRANSITIONAL_TO_ASCII);
            if (!$ascii || isset($rows['.' . $ascii]) || !$fields || !is_array($fields) || !array_is_list($fields)) {
                throw new \RuntimeException('Invalid Netim definitions.');
            }

            try {
                $row = Fields::convert($fields, $translations);
            } catch (\InvalidArgumentException $e) {
                $rows['.' . $ascii] = ['error' => $e->getMessage()];

                continue;
            }
            if (class_exists(TldFieldDefinitions::class)) {
                TldFieldDefinitions::normalize($row['fields']);
            }
            $rows['.' . $ascii] = $row;
        }

        if (count(array_column($rows, 'error')) === count($rows)) {
            throw new \RuntimeException('No usable Netim definitions.');
        }

        return $rows;
    }

    private function entry(\ZipArchive $zip, string $name): string
    {
        $path = 'additional_fields/' . $name;
        $size = $zip->statName($path)['size'] ?? 0;
        if ($size < 1 || $size > 2097152 || strlen($data = (string) $zip->getFromName($path, $size)) !== $size) {
            throw new \RuntimeException('Invalid Netim archive entry.');
        }

        return $data;
    }
}
