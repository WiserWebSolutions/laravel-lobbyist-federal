<?php

namespace WiserWebSolutions\Lobbyist\Govinfo\Support;

use Illuminate\Support\LazyCollection;
use RuntimeException;
use WiserWebSolutions\Lobbyist\Contracts\DatasetArchive;
use WiserWebSolutions\Lobbyist\Data\Dataset;
use ZipArchive;

class GovinfoArchive implements DatasetArchive
{
    private string $directory;

    public function __construct(private readonly Dataset $metadata, private readonly GovinfoClient $client)
    {
        $this->directory = sys_get_temp_dir().'/lobbyist-govinfo-'.bin2hex(random_bytes(8));
        if (! mkdir($this->directory, 0700, true) && ! is_dir($this->directory)) {
            throw new RuntimeException('Cannot create federal archive directory.');
        }
    }

    public function dataset(): Dataset
    {
        return $this->metadata;
    }

    public function path(): string
    {
        return $this->directory;
    }

    public function bills(): LazyCollection
    {
        return LazyCollection::make(function (): iterable {
            foreach (GovinfoMapper::TYPES as $type) {
                $zip = $this->open($type);
                try {
                    for ($index = 0; $index < $zip->numFiles; $index++) {
                        if (! str_ends_with(strtolower((string) $zip->getNameIndex($index)), '.xml')) {
                            continue;
                        }
                        $xml = $zip->getFromIndex($index);
                        if ($xml === false) {
                            throw new RuntimeException('Unreadable federal archive record.');
                        }
                        yield GovinfoMapper::billFromXml($xml);
                    }
                } finally {
                    $zip->close();
                }
            }
        });
    }

    /** Full roll calls are fetched separately; bill records retain their vote references. */
    public function votes(): LazyCollection
    {
        return LazyCollection::empty();
    }

    public function people(): LazyCollection
    {
        return LazyCollection::empty();
    }

    /** Counts ZIP directory entries without decoding every bill. */
    public function counts(): array
    {
        $bills = 0;
        foreach (GovinfoMapper::TYPES as $type) {
            $zip = $this->open($type);
            try {
                for ($index = 0; $index < $zip->numFiles; $index++) {
                    if (str_ends_with(strtolower((string) $zip->getNameIndex($index)), '.xml')) {
                        $bills++;
                    }
                }
            } finally {
                $zip->close();
            }
        }

        return ['bills' => $bills, 'votes' => 0, 'people' => 0];
    }

    private function open(string $type): ZipArchive
    {
        $file = $this->directory.'/'.$type.'.zip';
        if (! is_file($file)) {
            $congress = (int) $this->metadata->sessionId;
            try {
                $this->client->download('https://www.govinfo.gov/bulkdata/BILLSTATUS/'.$congress.'/'.$type.'/BILLSTATUS-'.$congress.'-'.$type.'.zip', $file.'.part');
                if (! rename($file.'.part', $file)) {
                    throw new RuntimeException('Cannot finalize the federal archive.');
                }
            } catch (\Throwable $exception) {
                if (is_file($file.'.part')) {
                    unlink($file.'.part');
                }
                throw $exception;
            }
        }
        $zip = new ZipArchive;
        if ($zip->open($file) !== true) {
            throw new RuntimeException('Invalid federal bill archive.');
        }

        return $zip;
    }

    public function delete(): void
    {
        foreach (glob($this->directory.'/*') ?: [] as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }
        if (is_dir($this->directory)) {
            rmdir($this->directory);
        }
    }
}
