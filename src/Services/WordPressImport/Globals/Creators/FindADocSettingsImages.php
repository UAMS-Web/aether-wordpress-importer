<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Globals\Creators;

use Illuminate\Support\Facades\Log;
use Symfony\Component\Console\Output\OutputInterface;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Assets\AssetImporter;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Assets\SameSitePolicy;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\MigrationApi\ApiAttachmentElements;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\MigrationApi\Client as MigrationApiClient;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\MigrationApi\MigrationApiException;

/**
 * Imports the images the Find-a-Doc settings pages name (#692).
 *
 * Each image field on those pages stores a WordPress attachment id. The run's attachments are
 * read only for what its content items reference, before the settings step runs, so an image
 * used only on a settings page is never among them. This reads each one from the migration
 * API by its id and imports it through the same {@see AssetImporter} path the content import
 * uses, so its file, metadata and duplicate handling are the content import's own.
 */
final class FindADocSettingsImages
{
    /**
     * The asset container the settings image fields store into.
     */
    public const string CONTAINER = 'images';

    /**
     * Create the importer.
     *
     * @param  MigrationApiClient  $client  The client the attachment is read through
     * @param  int|null  $apiSite  The network site id, or null for the API's default site
     * @param  AssetImporter  $assets  The run's asset importer
     * @param  string  $site  The Statamic site handle the run imports
     * @param  OutputInterface  $output  Console output for the asset importer's messages
     * @param  ApiAttachmentElements  $elements  Renders an attachment record as a WXR item
     */
    public function __construct(
        private readonly MigrationApiClient $client,
        private readonly ?int $apiSite,
        private readonly AssetImporter $assets,
        private readonly string $site,
        private readonly OutputInterface $output,
        private readonly ApiAttachmentElements $elements = new ApiAttachmentElements
    ) {}

    /**
     * Import one attachment, and give the path its asset field stores.
     *
     * A read that fails is logged and answers null, as an attachment the site does not serve
     * does, so the caller reports the one field and goes on to the next.
     *
     * @param  string  $attachmentId  The WordPress attachment id
     * @return string|null The asset path, or null when the image could not be imported
     */
    public function import(
        string $attachmentId
    ): ?string {
        try {
            $records = $this->client->paginate('posts/attachment', $this->apiSite, ['include' => [$attachmentId]]);
        } catch (MigrationApiException $migrationApiException) {
            Log::warning('FindADocSettingsImages::import could not read the attachment', [
                'site' => $this->site,
                'attachment' => $attachmentId,
                'error' => $migrationApiException->getMessage(),
            ]);

            return null;
        }

        $path = $this->assets->importImage(
            $attachmentId,
            $this->site,
            $this->elements->elements($records),
            $this->output,
            SameSitePolicy::ALWAYS_IMPORT,
            null,
            self::CONTAINER,
            false
        );

        // An attachment row whose file is gone answers an empty path, which no field can hold
        return $path === null || $path === '' ? null : $path;
    }
}
