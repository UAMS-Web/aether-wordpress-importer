<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Assets;

use Illuminate\Http\Client\Response;

/**
 * What an asset records about the file it was stored from, so a later run can ask the source
 * server whether that file changed and keep the stored one when it did not (#1271).
 *
 * The identifier is the server's own: its `ETag`, or its `Last-Modified` date when it sends no
 * `ETag`. The stored file is never compared with the source's, because the site may compress a
 * file as it stores it. Its own size is recorded, so a file replaced by hand since then is
 * recognized and downloaded again.
 */
final readonly class StoredSourceFile
{
    /**
     * The asset data key the record is held under. No blueprint defines it.
     */
    public const string KEY = 'wordpress_source_file';

    /**
     * Holds one record.
     *
     * @param  string  $url  The address the file was downloaded from
     * @param  string  $header  The request header that asks about the file: `If-None-Match` or `If-Modified-Since`
     * @param  string  $value  The identifier the server sent with the file
     * @param  array<int|string, mixed>  $details  The details the site's listeners read from the file as it was stored
     * @param  ?int  $size  The stored file's size in bytes, or null before it is stored
     */
    private function __construct(
        public string $url,
        public string $header,
        public string $value,
        public array $details,
        public ?int $size
    ) {}

    /**
     * The record for a file just downloaded.
     *
     * @param  Response  $response  The answer the file came from
     * @param  string  $url  The address asked for
     * @return ?self The record, or null when the server sent nothing that identifies the file
     */
    public static function fromResponse(Response $response, string $url): ?self
    {
        return self::identifiedBy($url, $response->header('ETag'), $response->header('Last-Modified'));
    }

    /**
     * The record an asset holds for an address.
     *
     * @param  array<int|string, mixed>  $data  The asset's data
     * @param  string  $url  The address about to be downloaded
     * @return ?self The record, or null when the asset holds none for this address
     */
    public static function fromAssetData(array $data, string $url): ?self
    {
        $record = $data[self::KEY] ?? null;

        if (! \is_array($record) || ($record['url'] ?? null) !== $url) {
            return null;
        }

        $details = $record['details'] ?? null;
        $size = $record['size'] ?? null;

        // A record without its size or details was not written by this class
        if (! \is_array($details) || ! \is_int($size)) {
            return null;
        }

        return self::identifiedBy($url, $record['etag'] ?? null, $record['last_modified'] ?? null)
            ?->stored($details, $size);
    }

    /**
     * The same record, with what the file became once it was stored.
     *
     * @param  array<int|string, mixed>  $details  The asset's data straight after the file was stored
     * @param  int  $size  The stored file's size in bytes
     */
    public function stored(array $details, int $size): self
    {
        return new self($this->url, $this->header, $this->value, $details, $size);
    }

    /**
     * The request headers that ask the server to send the file only if it changed.
     *
     * @return array<string, string>
     */
    public function conditions(): array
    {
        return [$this->header => $this->value];
    }

    /**
     * The record as asset data, under its key.
     *
     * @return array<string, array<string, mixed>>
     */
    public function record(): array
    {
        return [
            self::KEY => [
                'url' => $this->url,
                $this->header === 'If-None-Match' ? 'etag' : 'last_modified' => $this->value,
                'size' => $this->size,
                'details' => $this->details,
            ],
        ];
    }

    /**
     * Build a record from the first identifier present, the `ETag` before the date.
     *
     * @param  string  $url  The file's address
     * @param  mixed  $etag  The `ETag`, when there is one
     * @param  mixed  $lastModified  The `Last-Modified` date, when there is one
     */
    private static function identifiedBy(string $url, mixed $etag, mixed $lastModified): ?self
    {
        foreach (['If-None-Match' => $etag, 'If-Modified-Since' => $lastModified] as $header => $value) {
            if (\is_string($value) && $value !== '') {
                return new self($url, $header, $value, [], null);
            }
        }

        return null;
    }
}
