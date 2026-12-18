<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Assets;

use Illuminate\Contracts\Filesystem\Filesystem;
use RuntimeException;
use Statamic\Assets\ReplacementFile;

/**
 * A downloaded file handed to `Asset::reupload()`, so an existing asset takes the new
 * file in place and keeps its ID and path (#820).
 *
 * Statamic's own replacement file reads from the uploads disk and takes its extension
 * from that path. A download sits in the system temporary directory under a name with
 * no extension of its own, so this reads it by absolute path and answers with the
 * extension of the asset it replaces.
 */
class DownloadedReplacementFile extends ReplacementFile
{
    /**
     * Start a replacement file.
     *
     * @param  string  $sourcePath  The absolute path of the downloaded file
     * @param  string  $targetPath  The path of the asset it replaces, which gives its name and extension
     */
    public function __construct(
        private readonly string $sourcePath,
        private readonly string $targetPath
    ) {
        // The parent keeps the path only for the methods this class overrides
        // @pest-mutate-ignore: RemoveMethodCall
        parent::__construct($sourcePath);
    }

    /**
     * The absolute path of the downloaded file.
     */
    public function path(): string
    {
        return $this->sourcePath;
    }

    /**
     * The extension of the asset it replaces.
     */
    public function extension(): string
    {
        return \pathinfo($this->targetPath, PATHINFO_EXTENSION);
    }

    /**
     * The file name of the asset it replaces.
     */
    public function basename(): string
    {
        return \pathinfo($this->targetPath, PATHINFO_BASENAME);
    }

    /**
     * Write the downloaded file to the asset's path on its disk.
     *
     * @param  Filesystem  $disk  The asset container's disk
     * @param  mixed  $path  The asset's path
     *
     * @throws RuntimeException When the download cannot be opened or written
     */
    public function writeTo(Filesystem $disk, $path): void
    {
        if (! \is_string($path)) {
            throw new RuntimeException('The asset path to write the downloaded file to is not a string.');
        }

        // Stream the file so a large one is not read into memory; a file that cannot be
        // opened is reported below, by name, rather than as fopen()'s warning
        $stream = @\fopen($this->sourcePath, 'rb');

        if ($stream === false) {
            throw new RuntimeException("The downloaded file '{$this->sourcePath}' could not be opened.");
        }

        // Write it over the asset's file, closing the stream however the write ends
        try {
            $written = $disk->put($path, $stream);
        } finally {
            \fclose($stream);
        }

        if ($written === false) {
            throw new RuntimeException("The downloaded file could not be written to the asset's path.");
        }
    }
}
