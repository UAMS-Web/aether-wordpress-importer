<?php

declare(strict_types=1);

/**
 * Tests that an image a Find-a-Doc settings page names is read from the migration API by its
 * attachment id and imported through the asset importer (#692): the read asks for that one id on
 * the run's site, the importer is handed the record as a WXR item in the `images` container with
 * no fallback URL, its path is answered, and an empty path, a refused import or a failed read
 * answers null, the last one logged.
 *
 * @command  php vendor/bin/pest tests/Integration/FindADocSettingsImagesTest.php
 */

use Illuminate\Support\Facades\Log;
use Mockery\MockInterface;
use Symfony\Component\Console\Output\BufferedOutput;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Assets\AssetImporter;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Assets\SameSitePolicy;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Globals\Creators\FindADocSettingsImages;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\MigrationApi\Client;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\MigrationApi\MigrationApiException;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\XpathHelper;
use UAMSWeb\Aether\WordPressImporter\Tests\StatamicTestCase;

uses(StatamicTestCase::class);

/**
 * A migration API client serving attachment records, or failing every read.
 */
final class FindADocSettingsImagesClient extends Client
{
    /**
     * The reads asked for: path, site and query.
     *
     * @var list<array{0: string, 1: int|null, 2: array<string, mixed>}>
     */
    public array $reads = [];

    /**
     * @param  list<mixed>|null  $records  The records to serve, or null to fail the read
     */
    public function __construct(
        private readonly ?array $records
    ) {
        parent::__construct('https://example.test', 'shhh');
    }

    /**
     * {@inheritDoc}
     */
    public function paginate(string $path, ?int $site = null, array $query = []): array
    {
        $this->reads[] = [$path, $site, $query];

        return $this->records ?? throw new MigrationApiException('The attachment endpoint answered 503.');
    }
}

/**
 * An attachment record in the shape `posts/attachment` serves it.
 *
 * @return array<string, mixed>
 */
function fadImagesRecord(): array
{
    return [
        'id' => 4521,
        'type' => 'attachment',
        'title' => 'Provider archive',
        'attachment' => ['url' => 'https://example.test/wp-content/uploads/2024/05/provider-archive.jpg'],
    ];
}

it('reads the attachment by its id on the run site and imports it into the images container', function (): void {
    $client = new FindADocSettingsImagesClient([fadImagesRecord()]);
    $output = new BufferedOutput;
    /** @var AssetImporter&MockInterface $assets */
    $assets = Mockery::mock(AssetImporter::class);
    $assets->shouldReceive('importImage')
        ->once()
        ->withArgs(static function (string $id, string $site, array $attachments, $out, SameSitePolicy $policy, ?string $pageUrl, string $container, bool $fallback) use ($output): bool {
            $found = XpathHelper::findAttachmentById($attachments, '4521');

            return $id === '4521'
                && $site === 'default'
                && count($attachments) === 1
                && $found instanceof SimpleXMLElement
                && XpathHelper::extractAttachmentData($found)['url'] === 'https://example.test/wp-content/uploads/2024/05/provider-archive.jpg'
                && $out === $output
                && $policy === SameSitePolicy::ALWAYS_IMPORT
                && $pageUrl === null
                && $container === 'images'
                && $fallback === false;
        })
        ->andReturn('fad/provider-archive.jpg');

    $path = new FindADocSettingsImages($client, 50, $assets, 'default', $output)->import('4521');

    expect($path)->toBe('fad/provider-archive.jpg')
        ->and($client->reads)->toBe([['posts/attachment', 50, ['include' => ['4521']]]]);
});

it('answers null when the image cannot be imported', function (?string $imported): void {
    /** @var AssetImporter&MockInterface $assets */
    $assets = Mockery::mock(AssetImporter::class);
    $assets->shouldReceive('importImage')->once()->andReturn($imported);

    expect(new FindADocSettingsImages(new FindADocSettingsImagesClient([]), null, $assets, 'default', new BufferedOutput)->import('77'))->toBeNull();
})->with([
    'a refused import' => [null],
    'an attachment whose file is gone' => [''],
]);

it('logs a failed read, answers null, and imports nothing', function (): void {
    $log = Log::spy();
    /** @var AssetImporter&MockInterface $assets */
    $assets = Mockery::mock(AssetImporter::class);
    $assets->shouldNotReceive('importImage');

    $path = new FindADocSettingsImages(new FindADocSettingsImagesClient(null), 50, $assets, 'default', new BufferedOutput)->import('4521');

    expect($path)->toBeNull();
    $log->shouldHaveReceived('warning')->once()->with('FindADocSettingsImages::import could not read the attachment', [
        'site' => 'default',
        'attachment' => '4521',
        'error' => 'The attachment endpoint answered 503.',
    ]);
});
