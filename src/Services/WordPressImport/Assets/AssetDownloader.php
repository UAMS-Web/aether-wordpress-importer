<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Assets;

use ErrorException;
use Exception;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Illuminate\Http\Client\StrayRequestException;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Sleep;
use RuntimeException;
use Statamic\Assets\Asset;
use Statamic\Assets\AssetContainer as StatamicAssetContainer;
use Statamic\Facades\AssetContainer as AssetContainerFacade;
use Statamic\Facades\Glide;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\AttachmentFocalPointCalculator;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\GuardedFetchRefusal;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\GuardedRedirectWalk;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\ImportWarningManager;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\LogContextHelper;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\OutboundUrlGuard;

/**
 * Handles downloading and storing assets from URLs into Statamic containers.
 */
class AssetDownloader
{
    /**
     * Seconds to wait for a connection to be established on any one hop of an
     * asset download.
     *
     * Distinct from the download's own time budget: this bounds only the TCP
     * and TLS handshake, so an unresponsive host fails fast while a slow but
     * live transfer keeps whatever is left of the chain budget.
     *
     * A constant is not a line coverage can reach, so a mutant here always reads
     * as uncovered. AssetDownloaderPathsTest pins 30, and changing it by hand
     * fails that test. That the walk is handed it is not asserted: the HTTP fake does
     * not expose the connect timeout a request was sent with.
     */
    // @pest-mutate-ignore: IncrementInteger, DecrementInteger
    public const CONNECT_TIMEOUT_SECONDS = 30;

    /**
     * The query key added to an image's address so the request misses the source network's
     * cache and reaches the server that holds the original (#1270).
     */
    public const ORIGINAL_QUERY_KEY = 'importer-original';

    /**
     * Matches the path of an image type a content delivery network recompresses.
     */
    private const string RECOMPRESSED_PATH = '/\.(?:jpe?g|png|gif|webp)\z/i';

    /**
     * Matches a `cf-polished` value that means the network left the file as it was.
     */
    private const string UNCHANGED_IMAGE_STATUS = '/^(?:status=)?(?:not_compressed|not_needed|input_too_large|cannot_optimize|internal_error|format_not_supported|vary_header_present)\b/i';

    /**
     * The address each asset this run has written came from, by `container::path`.
     *
     * An overwrite keeps the details only of an asset in here, so a second pass over one
     * attachment in a run keeps what the first wrote while edits made by hand before the
     * run are replaced (#820). A second pass with the same address keeps the file without
     * downloading it again (#1270). The import command clears it at the start of each run.
     *
     * @var array<string, string>
     */
    private static array $writtenThisRun = [];

    /**
     * Downloads an asset from a URL and stores it in a Statamic container.
     *
     * Streams the asset content via HTTP to a temporary file, then uploads
     * it to the specified Statamic container. Logs progress and errors via the
     * console output. Ensures temporary resources are cleaned up immediately
     * after use to minimize memory usage.
     *
     * An asset an earlier run stored from the same address records what identified the file
     * there. The source server is then asked to send the file only if it changed, and the
     * stored file is kept when it did not (#1271).
     *
     * Statamic measures the length of audio and video itself, into the asset's
     * meta, so none is stored here.
     *
     * @param  string  $url  The URL of the asset to download
     * @param  string  $path  The target path in the Statamic container
     * @param  string  $container  The Statamic asset container ID
     * @param  OutputInterface  $output  Console output for logging
     * @param  int  $timeout  Timeout in seconds for the HTTP request (default: 60)
     * @param  int  $maxRetries  Maximum number of retry attempts (default: 3)
     * @param  bool  $skipOnFailure  Whether to skip failed downloads and return the original URL (default: false)
     * @param  ?string  $pageUrl  The URL of the page/post where this asset was referenced (default: null)
     * @return ?string The actual final path that Statamic created, or null if failed
     */
    public function download(
        string $url,
        string $path,
        string $container,
        OutputInterface $output,
        // A second either way only moves the deadline of a fetch no test lets run
        // that long
        // @pest-mutate-ignore: IncrementInteger, DecrementInteger
        int $timeout = 60,
        int $maxRetries = 3,
        // A default value is never a covered line. 'returns null after a failure when not
        // told to continue past it' asserts it
        // @pest-mutate-ignore: FalseToTrue
        bool $skipOnFailure = false,
        ?string $pageUrl = null
    ): ?string {
        // Construct asset ID using container and path format
        $assetId = "{$container}::{$path}";

        // Find existing asset by ID, handling asset metadata DB errors
        $existingAsset = AssetUtils::findAssetSafely(
            $assetId,
            $container,
            $path,
            $pageUrl,
            'AssetDownloader::download'
        );

        // This run already stored this address at this path, so its file is current (#1270)
        if (
            (self::$writtenThisRun[$assetId] ?? null) === $url
            && $existingAsset instanceof Asset
        ) {
            $output->writeln('      - <info>Already downloaded in this run. Keeping the stored file.</info>');

            return $path;
        }

        // What an earlier run recorded about the file this asset holds, if it can be kept (#1271)
        $stored = $existingAsset instanceof Asset
            ? $this->storedSourceFile($existingAsset, $url)
            : null;

        // Create a temporary file for streaming the download
        $tempPath = tempnam(
            sys_get_temp_dir(),
            'wp_import_'
        );

        // Attempt download with retry logic
        $response = $this->downloadWithRetry(
            $url,
            $tempPath,
            $timeout,
            $maxRetries,
            $output,
            $stored?->conditions() ?? []
        );

        // Check if download failed; any answer handed back is the file or says it is unchanged
        if (! $response instanceof Response) {
            // Log failure and clean up temporary file
            $output->writeln("      - <error>Failed to download asset from '$url' after $maxRetries attempts.</error>");

            // Add failed URL to collector for end-of-import reporting
            FailedAssetCollector::addFailedUrl(
                $url,
                $pageUrl
            );

            // ---
            // Remove temporary file to prevent disk clutter
            // ---

            // Check if temporary file exists before attempting to delete
            if (\file_exists($tempPath)) {
                // Delete temporary file
                unlink($tempPath);
            }

            // Free response object
            unset($response);

            // ---
            // If skipOnFailure is true, return the original URL instead of null
            // ---

            // Check if skipOnFailure flag is enabled
            if ($skipOnFailure) {
                // Log that we're continuing with original URL
                $output->writeln('      - <comment>Continuing with original URL due to skip-failed-assets setting.</comment>');

                // Return original URL for direct linking
                return $url;
            }

            return null;
        }

        // A server asked about the stored file says so when it has not changed
        $kept = $response->notModified() ? $stored : null;

        // Report an image that is still not the original, and do not record it, so that a
        // later run asks for the original again
        $source = $this->reportOptimizedImage(
            $response,
            $url,
            $path,
            $container,
            $output,
            $pageUrl
        ) ? null : StoredSourceFile::fromResponse($response, $url);

        // Free response object immediately after use
        unset(
            $response
        );

        // An existing asset takes the new file in place, keeping its ID and path (#820)
        if ($existingAsset instanceof Asset) {
            $replacedPath = $this->replaceExistingAsset(
                $existingAsset,
                $tempPath,
                $url,
                $path,
                $container,
                $output,
                $skipOnFailure,
                $pageUrl,
                $source,
                $kept
            );

            // An image an earlier release stored without its extension keeps that name (#1301)
            if ($replacedPath === $path && ImageFileName::needsExtension($container, $path)) {
                ImageFileName::report($url, $path, $pageUrl);
            }

            return $replacedPath;
        }

        // Name an image by its content when its address has no image extension (#1301)
        if (ImageFileName::needsExtension($container, $path)) {
            $path = ImageFileName::fromContent($path, $tempPath) ?? $path;
        }

        // Extract the filename from the target path
        $filename = basename($path);

        // ---
        // Create a new asset instance for the specified container and path
        // ---

        // Find the asset container by ID
        $containerObj = AssetContainerFacade::find($container);

        // Check if the asset container exists
        if (! $containerObj instanceof StatamicAssetContainer) {
            // Enhance log context with entry information
            $logData = LogContextHelper::enhanceWithEntryContext(
                [
                    'url' => $url,
                    'path' => $path,
                    'container' => $container,
                ],
                $pageUrl
            );

            // Log error for missing asset container
            Log::error(
                LogContextHelper::formatMessageWithEntry(
                    "AssetDownloader::download: Asset container '$container' not found. Skipping asset import.",
                    $logData['page_url']
                ),
                $logData['context']
            );

            // Output error to console
            $output->writeln("      - <error>Asset container '$container' not found. Skipping asset import.</error>");

            // Add failed URL to collector for end-of-import reporting
            FailedAssetCollector::addFailedUrl(
                $url,
                $pageUrl
            );

            // Check if temporary file exists before attempting to delete
            if (\file_exists($tempPath)) {
                // Delete temporary file
                unlink($tempPath);
            }

            // Check if skipOnFailure flag is enabled
            if ($skipOnFailure) {
                // Log that we're continuing with original URL
                $output->writeln('      - <comment>Continuing with original URL due to skip-failed-assets setting.</comment>');

                // Return original URL for direct linking
                return $url;
            }

            // Return null to indicate failure
            return null;
        }

        // Create new asset instance for the specified path
        $asset = $containerObj->makeAsset($path);

        // Create an UploadedFile instance for Statamic upload
        $detectedMimeType = \mime_content_type($tempPath);
        $mimeType = \is_string($detectedMimeType)
            ? $detectedMimeType
            : AssetUtils::guessMimeType($filename);

        $uploadedFile = new UploadedFile(
            $tempPath,
            $filename,
            $mimeType,
            null,
            true
        );

        // Attempt to upload and save the asset, handling validation errors gracefully
        try {
            // Upload the file to the Statamic asset container
            $asset->upload($uploadedFile);

            // Add the original WordPress URL to what the site's listeners wrote during the
            // upload (#1261)
            $details = self::readAssetData($asset);
            $asset->data([
                ...$details,
                'original_wordpress_url' => $url,
                ...$this->sourceRecord($asset, $source, $details),
            ]);

            // Save the asset with all metadata
            $asset->save();

            // Get the actual final path that Statamic created (after sanitization)
            $savedPath = $asset->path();
            $finalPath = is_string($savedPath) ? $savedPath : null;

            // A later pass over this asset in the same run keeps what this run wrote
            if ($finalPath !== null) {
                self::$writtenThisRun["{$container}::{$finalPath}"] = $url;

                // Its content did not say what type of image it is either (#1301)
                if (ImageFileName::needsExtension($container, $finalPath)) {
                    ImageFileName::report($url, $finalPath, $pageUrl);
                }
            }

            // Free asset object immediately after use
            unset(
                $asset
            );
        }

        // Handle exceptions that occur during upload or validation
        catch (Exception $exception) {
            // Check if this is an image validation error
            $isImageValidationError = \str_contains(
                $exception->getMessage(),
                'does not actually appear to be a valid image'
            );

            // ---
            // Gather diagnostic information for image validation errors
            // ---

            // Initialize diagnostics array
            $diagnostics = [];

            // Check if this is an image validation error and file exists
            if (
                $isImageValidationError
                && \file_exists($tempPath)
            ) {
                // Gather diagnostic information about the file
                $diagnostics = $this->gatherImageDiagnostics(
                    $tempPath,
                    $filename,
                    $uploadedFile
                );
            }

            // ---
            // Decide whether the source is worth keeping before deleting anything
            // ---

            // Whether the source file reached the container before the exception.
            //
            // **This is the whole of wordpress-importer-archive#1161.** `$asset->upload()` writes the source first and only
            // then saves, which dispatches `AssetUploaded` and runs Statamic's preset generator. A
            // Glide write failing there throws *after* the source is safely stored — and the
            // cleanup below, written for an invalid download, then deleted it. A regenerable
            // derivative was costing the irreplaceable original, roughly once per 160 assets.
            $sourceStored = $this->sourceReachedContainer($asset);

            // Clear the half-written derivative cache either way. A failed Glide write leaves an
            // empty directory under the glide cache root, and a later attempt then reads a
            // directory that exists and is empty rather than regenerating cleanly (wordpress-importer-archive#1161).
            $this->clearFailedDerivativeCache($asset);

            // Delete only what is genuinely not worth keeping: a file that failed validation, or
            // one that never landed. A stored source outlives its failed derivatives.
            if ($isImageValidationError || ! $sourceStored) {
                // Attempt to delete the invalid asset if it was created
                try {
                    // Delete the invalid asset to prevent orphaned files
                    $asset->delete();
                }

                // Ignore errors during cleanup
                catch (Exception) {
                    // Silently ignore cleanup errors
                }
            }

            // Free asset object
            unset($asset);

            // Enhance log context with entry information
            $logData = LogContextHelper::enhanceWithEntryContext(
                [
                    'url' => $url,
                    'path' => $path,
                    'container' => $container,
                    'error' => $exception->getMessage(),
                ],
                $pageUrl
            );

            // ---
            // Add diagnostic information to log context if available
            // ---

            // Check if diagnostics are available
            if ($diagnostics !== []) {
                // Merge diagnostics into log context
                $logData['context'] = [
                    ...$logData['context'],
                    ...$diagnostics,
                ];
            }

            // Check if this is an image validation error to log appropriately
            if ($isImageValidationError) {
                // ---
                // Build detailed error message with diagnostics
                // ---

                // Initialize error details message
                $errorDetails = "Downloaded file from '$url' does not appear to be a valid image file.";

                // Check if diagnostics are available
                if ($diagnostics !== []) {
                    // Append diagnostics label to error message
                    $errorDetails .= ' Diagnostics: ';

                    // Initialize array for diagnostic detail parts
                    $detailParts = [];

                    // Check if file size is available
                    if (\is_int($diagnostics['file_size_bytes'] ?? null)) {
                        // Add file size to detail parts
                        $detailParts[] = 'size='.number_format(
                            $diagnostics['file_size_bytes']
                        ).' bytes';
                    }

                    // Check if detected MIME type is available
                    if (\is_string($diagnostics['detected_mime_type'] ?? null)) {
                        // Add detected MIME type to detail parts
                        $detailParts[] = 'detected_mime='.$diagnostics['detected_mime_type'];
                    }

                    // Check if uploaded file MIME type is available
                    if (\is_string($diagnostics['uploaded_file_mime_type'] ?? null)) {
                        // Add uploaded file MIME type to detail parts
                        $detailParts[] = 'uploaded_file_mime='.$diagnostics['uploaded_file_mime_type'];
                    }

                    // Check if file extension is available
                    if (\is_string($diagnostics['file_extension'] ?? null)) {
                        // Add file extension to detail parts
                        $detailParts[] = 'extension='.$diagnostics['file_extension'];
                    }

                    // Check if getimagesize result is available
                    if (isset($diagnostics['getimagesize_result'])) {
                        // Add getimagesize result to detail parts
                        $detailParts[] = 'getimagesize='.(
                            $diagnostics['getimagesize_result'] === true
                                ? 'success'
                                : 'failed'
                        );
                    }

                    // Check if actual file type is available
                    if (\is_string($diagnostics['actual_file_type'] ?? null)) {
                        // Add actual file type to detail parts
                        $detailParts[] = 'actual_type='.$diagnostics['actual_file_type'];
                    }

                    // Join detail parts and append to error message
                    $errorDetails .= implode(', ', $detailParts);
                }

                // Log warning for invalid image files
                Log::warning(
                    LogContextHelper::formatMessageWithEntry(
                        "AssetDownloader::download: $errorDetails Skipping asset import.",
                        $logData['page_url']
                    ),
                    $logData['context']
                );

                // Output warning to console
                $output->writeln(
                    '      - <error>Downloaded file does not appear to be a valid image. Skipping asset import.</error>'
                );
            } else { // Handle other types of exceptions
                // Log error for non-image validation exceptions
                Log::error(
                    LogContextHelper::formatMessageWithEntry(
                        "AssetDownloader::download: Exception occurred during asset upload: {$exception->getMessage()}",
                        $logData['page_url']
                    ),
                    $logData['context']
                );

                // Output error to console
                $output->writeln(
                    "      - <error>Failed to upload asset: {$exception->getMessage()}</error>"
                );
            }

            // Add failed URL to collector for end-of-import reporting
            FailedAssetCollector::addFailedUrl(
                $url,
                $pageUrl
            );

            // ---
            // Clean up temporary file
            // ---

            // Check if temporary file exists before attempting to delete
            if (\file_exists($tempPath)) {
                // Delete temporary file
                unlink($tempPath);
            }

            // ---
            // If skipOnFailure is true, return the original URL instead of null
            // ---

            // Check if skipOnFailure flag is enabled
            if ($skipOnFailure) {
                // Log that we're continuing with original URL
                $output->writeln('      - <comment>Continuing with original URL due to skip-failed-assets setting.</comment>');

                // Return original URL for direct linking
                return $url;
            }

            // Return null to indicate failure
            return null;
        }

        // ---
        // Clean up temporary file (success path)
        // ---

        // Check if temporary file exists before attempting to delete
        if (\file_exists($tempPath)) {
            // Delete temporary file
            unlink($tempPath);
        }

        // Force garbage collection to free memory. It changes nothing a test can see
        // @pest-mutate-ignore: RemoveFunctionCall
        gc_collect_cycles();

        // Log successful import
        $output->writeln('      - <info>Asset imported successfully.</info>');

        // Return the final path that Statamic created
        return $finalPath;
    }

    /**
     * What an asset records about the file an address held when it was stored (#1271).
     *
     * @param  Asset  $asset  The asset at the path
     * @param  string  $url  The address about to be downloaded
     * @return ?StoredSourceFile The record, or null when the file has to be downloaded, because the
     *                           asset holds no record for this address, or its file is gone or was
     *                           replaced since
     */
    private function storedSourceFile(Asset $asset, string $url): ?StoredSourceFile
    {
        $stored = StoredSourceFile::fromAssetData(self::readAssetData($asset), $url);

        return $stored instanceof StoredSourceFile && self::storedSize($asset) === $stored->size
            ? $stored
            : null;
    }

    /**
     * The record to keep on an asset whose file was just stored (#1271).
     *
     * @param  Asset  $asset  The asset
     * @param  ?StoredSourceFile  $source  What identifies the download, or null when nothing does
     * @param  array<int|string, mixed>  $details  What the site's listeners read from the file
     * @return array<int|string, mixed> The record under its key, or nothing when there is none to keep
     */
    private function sourceRecord(Asset $asset, ?StoredSourceFile $source, array $details): array
    {
        $size = self::storedSize($asset);

        return ! $source instanceof StoredSourceFile || $size === null
            ? []
            : $source->stored($details, $size)->record();
    }

    /**
     * The size of the file an asset has on its disk.
     *
     * The disk itself is asked, because Statamic caches both the size and the list of files.
     *
     * @param  Asset  $asset  The asset
     * @return ?int The size in bytes, or null when there is no file or the disk cannot answer
     */
    private static function storedSize(Asset $asset): ?int
    {
        // Either answer means the file is downloaded, which reports a disk that is unwell
        try {
            $size = $asset->disk()->size($asset->path());
        } catch (\Throwable) {
            return null;
        }

        return \is_int($size) ? $size : null;
    }

    /**
     * Forget which assets this run has written, at the start of a run.
     */
    public static function forgetWrittenAssets(): void
    {
        self::$writtenThisRun = [];
    }

    /**
     * Replace an existing asset's file in place and write its details from this import (#820).
     *
     * The asset keeps its ID and path, so references to it still resolve, and it is never
     * deleted. Its details are replaced: what was added to it by hand does not survive. What
     * this run already wrote to it does, so an attachment imported as a featured image and
     * again as an inline body image keeps what the first pass wrote
     * (wordpress-importer-archive#489). So does the asset's focal point, whoever set it (#1311).
     *
     * Details the site's listeners read from the new file are kept too. The old details are
     * cleared before the file is replaced, so a listener that fills only empty fields sees
     * them empty (#1261).
     *
     * When the source server says the file has not changed, the stored file is kept and its
     * details are written as a new download would have left them: the ones the site's listeners
     * read from it when it was stored, and nothing added by hand since but the focal point (#1271).
     *
     * A download that is not a readable image does not replace an image, and a file that
     * cannot be written leaves the asset as it was.
     *
     * @param  Asset  $asset  The existing asset
     * @param  string  $tempPath  The downloaded file
     * @param  string  $url  The URL it was downloaded from
     * @param  string  $path  The asset's path in its container
     * @param  string  $container  The asset container handle
     * @param  OutputInterface  $output  Console output
     * @param  bool  $skipOnFailure  Whether a failure returns the URL instead of null
     * @param  ?string  $pageUrl  The page the asset was referenced from
     * @param  ?StoredSourceFile  $source  What identifies the download, or null when nothing does
     * @param  ?StoredSourceFile  $kept  The stored file's record when it has not changed, or null to replace it
     * @return ?string The asset's path, the URL after a failure when told to continue past
     *                 failures, or null after a failure
     */
    private function replaceExistingAsset(
        Asset $asset,
        string $tempPath,
        string $url,
        string $path,
        string $container,
        OutputInterface $output,
        bool $skipOnFailure,
        ?string $pageUrl,
        ?StoredSourceFile $source,
        ?StoredSourceFile $kept
    ): ?string {
        $assetKey = "{$container}::{$path}";

        // Keep what this run wrote; anything else, edits by hand included, is replaced
        $previous = self::readAssetData($asset);
        $carried = isset(self::$writtenThisRun[$assetKey])
            ? \array_diff_key($previous, [StoredSourceFile::KEY => null])
            : [];
        // The focal point is kept from any run: it may be an editor's, and an import cannot tell
        $focus = AttachmentFocalPointCalculator::isChosen($previous['focus'] ?? null)
            ? ['focus' => $previous['focus']]
            : [];
        $cleared = false;

        try {
            // An image keeps its file unless the download really is one
            if (! $kept instanceof StoredSourceFile && $asset->isImage() && $this->readImageSize($tempPath) === false) {
                throw new RuntimeException('The downloaded file does not appear to be a valid image.');
            }

            // Clear what is not kept first, so the site's listeners fill in the new file's details
            $cleared = true;
            $asset->data($kept instanceof StoredSourceFile
                ? [...$kept->details, ...$focus, 'original_wordpress_url' => $url, ...$kept->record()]
                : $carried);

            if (! $kept instanceof StoredSourceFile) {
                // Write the new file over the old one, under the same path
                $asset->reupload(new DownloadedReplacementFile($tempPath, $path));

                // Write the details from this import over what the listeners wrote. Beside details
                // carried from this run, what the listeners wrote cannot be told apart, so the
                // file is not recorded and the next run downloads it
                $details = self::readAssetData($asset);
                $asset->data([
                    ...$details,
                    ...$carried,
                    ...$focus,
                    'original_wordpress_url' => $url,
                    ...($carried === [] ? $this->sourceRecord($asset, $source, $details) : []),
                ]);
            }

            $asset->save();
        } catch (Exception $exception) {
            // Put the old details back, which a failure after the write would have lost
            if ($cleared) {
                try {
                    $asset->data($previous);
                    $asset->save();
                } catch (Exception) {
                    // The first failure is the one reported below
                }
            }

            $logData = LogContextHelper::enhanceWithEntryContext(
                [
                    'url' => $url,
                    'path' => $path,
                    'container' => $container,
                    'error' => $exception->getMessage(),
                ],
                $pageUrl
            );

            Log::error(
                LogContextHelper::formatMessageWithEntry(
                    "AssetDownloader::download: The existing asset was left as it was: {$exception->getMessage()}",
                    $logData['page_url']
                ),
                $logData['context']
            );

            $output->writeln("      - <error>Failed to replace asset '$path', so it was left as it was: {$exception->getMessage()}</error>");

            FailedAssetCollector::addFailedUrl(
                $url,
                $pageUrl
            );

            if (\file_exists($tempPath)) {
                unlink($tempPath);
            }

            if ($skipOnFailure) {
                $output->writeln('      - <comment>Continuing with original URL due to skip-failed-assets setting.</comment>');

                return $url;
            }

            return null;
        }

        // A later pass over this asset in the same run keeps what this run wrote
        self::$writtenThisRun[$assetKey] = $url;

        if (\file_exists($tempPath)) {
            unlink($tempPath);
        }

        $output->writeln($kept instanceof StoredSourceFile
            ? '      - <info>The source file has not changed. Keeping the stored file.</info>'
            : '      - <info>Asset replaced successfully.</info>');

        return $path;
    }

    /**
     * Remove the derivative cache a failed Glide write left behind.
     *
     * A preset write that fails still creates its directory under the glide cache root, leaving a
     * directory that exists and holds nothing. Statamic's own `clearAsset()` is used rather than
     * deleting a path parsed out of the exception message, which would be a directory removal
     * driven by an error string.
     *
     * Best-effort by design: this runs inside a `catch`, and a cleanup that throws would replace
     * the real failure with its own.
     */
    private function clearFailedDerivativeCache(mixed $asset): void
    {
        if (! \is_object($asset)) {
            return;
        }

        try {
            Glide::clearAsset($asset);
        } catch (\Throwable) {
            // A cache that cannot be cleared is not worth losing the original error over.
        }
    }

    /**
     * Whether the source file reached the container before an exception was thrown.
     *
     * **Asked rather than assumed, because the answer decides whether cleanup destroys the
     * original (wordpress-importer-archive#1161).** `Asset::upload()` writes the file and *then* saves, and saving dispatches
     * `AssetUploaded`, whose listener generates Glide presets. A preset write failing throws from
     * inside `upload()` with the source already on disk, which is indistinguishable at the catch
     * site from a download that never landed.
     *
     * Defensive on purpose: `exists()` is on Statamic's concrete `Asset` rather than its contract,
     * and the asset here comes from a container that tests replace with a mock. Anything that
     * cannot answer is treated as **not** stored, so an unknown state falls back to the previous
     * behavior rather than silently keeping a file that is not there.
     */
    private function sourceReachedContainer(object $asset): bool
    {
        // Resolved as a callable rather than probed with `method_exists()`: an asset supplied
        // through a proxy answers `exists()` via `__call` and reports no such method, which would
        // send every such asset down the delete path, the failure this guard exists to prevent.
        $probe = [$asset, 'exists'];

        // Calling a probe that is not callable throws, and the catch below answers false the
        // same way, so this return is here for the call's type rather than for the result
        if (! \is_callable($probe)) {
            // @pest-mutate-ignore: RemoveEarlyReturn
            return false;
        }

        try {
            return $probe() === true;
        } catch (\Throwable) {
            // Anything that cannot answer is not evidence the source is there.
            return false;
        }
    }

    /**
     * Downloads an asset with retry logic and exponential backoff.
     *
     * Attempts to download the asset multiple times with increasing delays
     * between attempts. Uses configurable timeout and retry count.
     *
     * An image is asked for at an address the source network has not cached, so the original
     * is served rather than a recompressed copy without its embedded details (#1270). A host
     * that refuses that address is asked again with the plain one in the same attempt, and
     * the last of several attempts always uses the plain one.
     *
     * With conditions, the answer can also be that the file has not changed, without a body.
     *
     * @param  string  $url  The URL of the asset to download
     * @param  string  $tempPath  The temporary file path to stream to
     * @param  int  $timeout  Timeout in seconds for each HTTP request
     * @param  int  $maxRetries  Maximum number of retry attempts
     * @param  OutputInterface  $output  Console output for logging
     * @param  array<string, string>  $conditions  Headers that ask for the file only if it changed
     * @return ?Response The file, or the answer that it has not changed, or null if all attempts failed
     */
    private function downloadWithRetry(
        string $url,
        string $tempPath,
        int $timeout,
        int $maxRetries,
        OutputInterface $output,
        array $conditions
    ): ?Response {
        // Refuse internal/loopback/link-local/private targets up front so an
        // attacker-authored WXR cannot make the importer read internal services
        // and store the response as an asset (SSRF). The https-upgrade and http
        // fallback share this host, so one check covers every attempt.
        if (! OutboundUrlGuard::isAllowedUrl($url)) {
            $output->writeln("      - <comment>Skipping non-public asset URL: $url</comment>");

            return null;
        }

        // Initialize attempt counter for retry logic
        $attempt = 0;

        // Ask for the original of an image, until a host refuses the changed address
        $asksForOriginal = self::isRecompressedType($url);

        // Initialize HTTPS version of URL (null if not applicable)
        $httpsUrl = null;

        // Check if URL uses http:// protocol to enable HTTPS fallback
        if (
            \str_starts_with(
                $url,
                'http://'
            )
        ) {
            // Create HTTPS version of the URL for first attempt
            $httpsUrl = \str_replace(
                'http://',
                'https://',
                $url
            );
        }

        // Retry download until max retries reached
        while ($attempt < $maxRetries) {
            // Increment attempt counter
            // A decrement never ends the loop, so every covering test whose download fails runs to the mutation timeout; 'stops after the attempts allowed' pins the count
            // @pest-mutate-ignore: PostIncrementToPostDecrement
            $attempt++;

            // Reset current URL to original for this attempt
            $currentUrl = $url;

            // Check if this is the first attempt and we have an HTTPS version to try
            if (
                $attempt === 1
                && $httpsUrl !== null
            ) {
                // Use HTTPS version for the first attempt
                $currentUrl = $httpsUrl;

                // Log that we're attempting the HTTPS version first
                $output->writeln("      - <comment>Attempting HTTPS version first: $currentUrl</comment>");
            }

            // The last of several attempts asks plainly, for a host that drops a changed address
            if (
                $attempt > 1
                && $attempt === $maxRetries
            ) {
                $asksForOriginal = false;
            }

            // Attempt to download the asset
            try {
                // Stream the response to the temporary file, following redirects
                // manually so the egress guard re-validates every hop. A public
                // URL that 30x-redirects to an internal host is refused at that
                // hop and the internal host is never requested (SSRF — wordpress-importer-archive#394).
                $response = $this->fetchFollowingRedirects(
                    $currentUrl,
                    $tempPath,
                    $timeout,
                    $output,
                    $asksForOriginal,
                    $conditions
                );

                // Ask again with the plain address when the host answered the changed one with
                // an error, as it does where the address is signed
                if (
                    $asksForOriginal
                    && $response instanceof Response
                    && ! self::isAnswer($response, $conditions)
                ) {
                    $asksForOriginal = false;
                    $response = $this->fetchFollowingRedirects(
                        $currentUrl,
                        $tempPath,
                        $timeout,
                        $output,
                        false,
                        $conditions
                    );
                }

                if (
                    $response instanceof Response
                    && self::isAnswer($response, $conditions)
                ) {
                    return $response;
                }

            }

            // Log HTTP error but continue to retry (no output to reduce noise)
            catch (ConnectionException $e) {
                // Get human-readable error type from exception
                $errorType = $this->getConnectionErrorType($e);

                // Check if this was the HTTPS attempt that failed
                if (
                    $attempt === 1
                    && $currentUrl === $httpsUrl
                ) {
                    // Log that HTTPS failed and we're falling back to HTTP
                    $output->writeln("      - <comment>HTTPS attempt failed ($errorType). Trying original HTTP URL...</comment>");

                    // Retry straight away; the next attempt resets to the original HTTP URL
                    continue;
                }

                // Log connection error and retry attempt
                $output->writeln("      - <comment>Connection error on attempt $attempt ($errorType). Retrying...</comment>");

                // Check if more retry attempts are available
                if ($attempt < $maxRetries) {
                    // Calculate exponential backoff delay
                    $retryDelay = $attempt * 2;

                    // Wait before next retry attempt
                    Sleep::sleep($retryDelay); // Exponential backoff: 2, 4, 6 seconds
                }
            }

            // Handle HTTP request exceptions
            catch (RequestException) {
                // If this was the HTTPS attempt and it failed, try original HTTP URL next
                if (
                    $attempt === 1
                    && $currentUrl === $httpsUrl
                ) {
                    // Log HTTPS failure and fallback to HTTP
                    $output->writeln('      - <comment>HTTPS attempt failed. Trying original HTTP URL...</comment>');

                    // Retry straight away; the next attempt resets to the original HTTP URL
                    continue;
                }

                // Log HTTP request error and retry attempt
                $output->writeln("      - <comment>HTTP request error on attempt $attempt. Retrying...</comment>");

                // Check if more retry attempts are available
                if ($attempt < $maxRetries) {
                    // Calculate exponential backoff delay
                    $retryDelay = $attempt * 2;

                    // Wait before next retry attempt
                    Sleep::sleep($retryDelay);
                }
            }

            // A request a test left unfaked is refused by the stray-request guard. Let it
            // through rather than retrying, so the test fails at the request instead of
            // passing without the asset (#881)
            catch (StrayRequestException $strayRequest) {
                throw $strayRequest;
            }

            // Handle any other unexpected exceptions
            catch (Exception) {
                // If this was the HTTPS attempt and it failed, try original HTTP URL next
                if (
                    $attempt === 1
                    && $currentUrl === $httpsUrl
                ) {
                    // Log HTTPS failure and fallback to HTTP
                    $output->writeln('      - <comment>HTTPS attempt failed. Trying original HTTP URL...</comment>');

                    // Retry straight away; the next attempt resets to the original HTTP URL
                    continue;
                }

                // Log unexpected error and retry attempt
                $output->writeln("      - <comment>Unexpected error on attempt $attempt. Retrying...</comment>");

                // Check if more retry attempts are available
                if ($attempt < $maxRetries) {
                    // Calculate exponential backoff delay
                    $retryDelay = $attempt * 2;

                    // Wait before next retry attempt
                    Sleep::sleep($retryDelay);
                }
            }
        }

        // All attempts failed
        return null;
    }

    /**
     * Whether a response is the file, or says that the file asked about has not changed.
     *
     * @param  Response  $response  The response
     * @param  array<string, string>  $conditions  Headers that asked for the file only if it changed
     */
    private static function isAnswer(Response $response, array $conditions): bool
    {
        return $response->successful()
            || ($conditions !== [] && $response->notModified());
    }

    /**
     * Whether an address names an image of a type a content delivery network recompresses.
     *
     * Other files are served as they are, so asking around the cache for them would only add
     * load to the source server.
     *
     * @param  string  $url  The file's address
     */
    private static function isRecompressedType(string $url): bool
    {
        $path = \parse_url($url, PHP_URL_PATH);

        return \is_string($path) && \preg_match(self::RECOMPRESSED_PATH, $path) === 1;
    }

    /**
     * The address to request so that the source network's cache holds no copy of it.
     *
     * Any query string the address has is kept as written, with the new key after it.
     *
     * @param  string  $url  The plain address
     */
    private static function originalAddress(string $url): string
    {
        // A fragment stays last
        $parts = \explode('#', $url);
        $parts[0] .= (\str_contains($parts[0], '?') ? '&' : '?')
            .self::ORIGINAL_QUERY_KEY.'='.\bin2hex(\random_bytes(8));

        return \implode('#', $parts);
    }

    /**
     * Report an image the source network says it recompressed, for the end-of-run summary.
     *
     * @param  Response  $response  The answer the file came from
     * @param  string  $url  The plain address
     * @param  string  $path  The asset's path in its container
     * @param  string  $container  The asset container handle
     * @param  OutputInterface  $output  Console output
     * @param  ?string  $pageUrl  The page the asset is for
     * @return bool Whether the network recompressed the image
     */
    private function reportOptimizedImage(
        Response $response,
        string $url,
        string $path,
        string $container,
        OutputInterface $output,
        ?string $pageUrl
    ): bool {
        // `cf-polished` starts with a status; `cf-bgj` names `imgq` when an image was recompressed
        $polished = $response->header('cf-polished');
        $optimized = $polished === ''
            ? \preg_match('/\bimgq\b/i', $response->header('cf-bgj')) === 1
            : \preg_match(self::UNCHANGED_IMAGE_STATUS, $polished) !== 1;

        if (! $optimized) {
            return false;
        }

        $output->writeln("      - <comment>The source network served an optimized copy of '$url', not the original.</comment>");

        ImportWarningManager::addWarning(
            'assets',
            'optimized_images',
            [
                'url' => $url,
                'container' => $container,
                'path' => $path,
                'page_url' => $pageUrl,
            ]
        );

        return true;
    }

    /**
     * Streams a GET to the temporary file, following HTTP redirects manually so
     * every hop is re-validated by the egress guard.
     *
     * Guzzle's automatic redirect-following is disabled (`allow_redirects` =>
     * false). On each 3xx the `Location` target is resolved to an absolute URL
     * (handling relative and scheme-relative redirects) and re-checked against
     * {@see OutboundUrlGuard::isAllowedUrl()} before the next request is sent,
     * closing the redirect-based SSRF vector: a public URL that redirects to a
     * loopback/link-local/private host is refused at that hop and the internal
     * host is never requested (wordpress-importer-archive#394).
     *
     * Returns the first non-redirect response (the caller's `successful()` check
     * decides what to do with it), or null when a hop targets a non-public host,
     * the chain loops, or it exceeds {@see OutboundUrlGuard::MAX_REDIRECT_HOPS}.
     *
     * The walk itself lives in {@see GuardedRedirectWalk}, shared with the
     * existence-check and link-resolution paths (wordpress-importer-archive#542); this method only
     * supplies the download path's own console reporting and its
     * transport-failure policy.
     *
     * @param  string  $url  The URL to fetch (already allowed by the caller)
     * @param  string  $tempPath  The temporary file the body is streamed to
     * @param  int  $timeout  Time budget in seconds for the whole redirect chain
     * @param  OutputInterface  $output  Console output for logging
     * @param  bool  $asksForOriginal  Whether to request the address so that no cache holds it
     * @param  array<string, string>  $conditions  Headers that ask for the file only if it changed
     * @return ?Response The terminal response, or null if the fetch was refused
     */
    private function fetchFollowingRedirects(
        string $url,
        string $tempPath,
        int $timeout,
        OutputInterface $output,
        bool $asksForOriginal,
        array $conditions
    ): ?Response {
        $requestedUrl = $asksForOriginal ? self::originalAddress($url) : $url;

        // `downloadWithRetry()` reads `ConnectionException` to decide whether to
        // retry and whether to fall back from HTTPS to HTTP, so the walk must
        // let a transport failure through rather than reporting it as a refusal
        $result = new GuardedRedirectWalk(
            timeoutSeconds: $timeout,
            wantsBody: true,
            sink: $tempPath,
            connectTimeoutSeconds: self::CONNECT_TIMEOUT_SECONDS,
            onRefusal: static function (
                GuardedFetchRefusal $reason,
                string $rejectedUrl,
                string $originalUrl,
                ?string $detail
            ) use ($output, $timeout, $url, $requestedUrl): void {
                // Name the plain address, not the one changed for the request
                $rejectedUrl = \str_replace($requestedUrl, $url, $rejectedUrl);
                $originalUrl = \str_replace($requestedUrl, $url, $originalUrl);

                // Phrase the structured reason as this path's own console line
                $message = match ($reason) {
                    GuardedFetchRefusal::NonPublicTarget => "Refusing non-public redirect target: $rejectedUrl",
                    GuardedFetchRefusal::BudgetExhausted => "Exhausted the {$timeout}s fetch budget for: $rejectedUrl",
                    GuardedFetchRefusal::TransportFailure => "Transport failure fetching: $rejectedUrl ($detail)",
                    GuardedFetchRefusal::UnparseableLocation => "Unparseable redirect target from $originalUrl: $rejectedUrl",
                    GuardedFetchRefusal::RedirectLoop => "Redirect loop detected at: $rejectedUrl",
                    GuardedFetchRefusal::TooManyRedirects => 'Too many redirects (>'.OutboundUrlGuard::MAX_REDIRECT_HOPS.") for: $originalUrl",
                };

                $output->writeln("      - <comment>$message</comment>");
            },
            headers: $conditions,
            swallowsTransportFailures: false,
        )->follow($requestedUrl);

        return $result === null
            ? null
            : $result['response'];
    }

    /**
     * Determines the type of connection error for better error reporting.
     *
     * @param  ConnectionException  $e  The connection exception
     * @return string A human-readable error type description
     */
    private function getConnectionErrorType(
        ConnectionException $e
    ): string {
        // Get exception message for error type detection
        $message = $e->getMessage();

        // Check if error message indicates connection timeout
        if (
            str_contains(
                $message,
                'Connection timed out'
            )
        ) {
            // Return timeout error type
            return 'timeout';
        }

        // Check if error message indicates connection refused
        if (
            str_contains(
                $message,
                'Connection refused'
            )
        ) {
            // Return connection refused error type
            return 'connection refused';
        }

        // Check if error message indicates DNS resolution failure
        if (
            str_contains(
                $message,
                'Name or service not known'
            )
        ) {
            // Return DNS resolution failed error type
            return 'DNS resolution failed';
        }

        // Check if error message indicates SSL/TLS error
        if (
            str_contains(
                $message,
                'SSL'
            )
        ) {
            // Return SSL/TLS error type
            return 'SSL/TLS error';
        }

        // Return generic network error type as fallback
        return 'network error';
    }

    /**
     * Gathers diagnostic information about a file that failed image validation.
     *
     * Collects file size, MIME types, extension, getimagesize() result, and
     * actual file type from magic bytes to help diagnose why image validation
     * failed.
     *
     * @param  string  $tempPath  The temporary file path
     * @param  string  $filename  The filename
     * @param  ?UploadedFile  $uploadedFile  The UploadedFile instance, when still available
     * @return array<int|string, mixed> Diagnostic information about the file
     */
    private function gatherImageDiagnostics(
        string $tempPath,
        string $filename,
        ?UploadedFile $uploadedFile = null
    ): array {
        // Initialize diagnostics array
        $diagnostics = [];

        // ---
        // Get file size in bytes
        // ---

        // Check if file exists
        if (\file_exists($tempPath)) {
            // Get file size
            $fileSize = \filesize($tempPath);

            // Check if file size was retrieved successfully
            if (\is_int($fileSize)) {
                // Store file size in diagnostics
                $diagnostics['file_size_bytes'] = $fileSize;
            }
        }

        // ---
        // Get MIME type from mime_content_type()
        // ---

        // Detect MIME type using mime_content_type()
        $detectedMimeType = \mime_content_type($tempPath);

        // Check if MIME type was detected successfully
        if (\is_string($detectedMimeType)) {
            // Store detected MIME type in diagnostics
            $diagnostics['detected_mime_type'] = $detectedMimeType;
        }

        // Get MIME type from UploadedFile
        if ($uploadedFile instanceof UploadedFile) {
            try {
                // Get MIME type from UploadedFile instance
                $uploadedFileMimeType = $uploadedFile->getMimeType();

                // Check if MIME type is not null
                if ($uploadedFileMimeType !== null) {
                    // Store uploaded file MIME type in diagnostics
                    $diagnostics['uploaded_file_mime_type'] = $uploadedFileMimeType;
                }
            }

            // Ignore exceptions when getting MIME type
            catch (Exception) {
                // Silently ignore
            }
        }

        // Get file extension
        $extension = \pathinfo(
            $filename,
            PATHINFO_EXTENSION
        );

        // Check if extension is not empty
        if ($extension !== '') {
            // Store file extension in diagnostics
            $diagnostics['file_extension'] = \strtolower($extension);
        }

        // Try to get image dimensions using getimagesize()
        try {
            // Get image size and type information
            $imageSize = $this->readImageSize($tempPath);

            // Check if getimagesize succeeded
            if ($imageSize !== false) {
                // Mark getimagesize as successful
                $diagnostics['getimagesize_result'] = true;

                // Store image width in diagnostics
                $diagnostics['image_width'] = $imageSize[0];

                // Store image height in diagnostics
                $diagnostics['image_height'] = $imageSize[1];

                // Store image type in diagnostics
                $diagnostics['image_type'] = $imageSize[2];
            } else { // Otherwise
                $diagnostics['getimagesize_result'] = false;
            }
        }

        // Handle the notice getimagesize() raised on a file it could not read
        catch (ErrorException $errorException) {
            // Mark getimagesize as failed
            $diagnostics['getimagesize_result'] = false;

            // Store getimagesize error message in diagnostics
            $diagnostics['getimagesize_error'] = $errorException->getMessage();
        }

        // ---
        // Detect actual file type from magic bytes (first few bytes)
        // ---

        // Detect actual file type from magic bytes
        $actualFileType = $this->detectFileTypeFromMagicBytes($tempPath);

        // Check if file type was detected
        if ($actualFileType !== null) {
            // Store actual file type in diagnostics
            $diagnostics['actual_file_type'] = $actualFileType;
        }

        // Return diagnostics array
        return $diagnostics;
    }

    /**
     * Read an image file's dimensions and type with getimagesize().
     *
     * getimagesize() raises a notice on a file it cannot read. The notice is caught
     * here and thrown as an ErrorException, so the caller sees it whether or not an
     * error handler of the host's would have converted it.
     *
     * @param  string  $path  The file to read
     * @return array{0: int<0, max>, 1: int<0, max>, 2: int, 3: string, mime: string, channels?: int, bits?: int}|false The size details, or false when the file is not an image
     *
     * @throws ErrorException When getimagesize() raises a notice or warning
     */
    private function readImageSize(string $path): array|false
    {
        // Record the first notice or warning getimagesize() raises
        $notice = null;
        \set_error_handler(static function (int $severity, string $message) use (&$notice): bool {
            // An unreadable file raises one notice, so keeping the first and the last agree
            // @pest-mutate-ignore: CoalesceEqualToEqual
            $notice ??= $message;

            return true;
        });

        // Read the file, restoring the previous handler however the call ends
        try {
            $imageSize = \getimagesize($path);
        } finally {
            \restore_error_handler();
        }

        // Report the notice to the caller
        if ($notice !== null) {
            throw new ErrorException($notice);
        }

        return $imageSize;
    }

    /**
     * Detects the actual file type by examining magic bytes (file signature).
     *
     * Reads the first few bytes of the file to identify its actual type,
     * which may differ from the file extension or MIME type.
     *
     * @param  string  $filePath  The path to the file
     * @return ?string The detected file type, or null if unknown
     */
    private function detectFileTypeFromMagicBytes(
        string $filePath
    ): ?string {
        // Read the first 12 bytes, enough to identify most file types. A file that cannot be
        // read fails here, as a warning Laravel raises or a false the check below refuses
        try {
            $bytes = \file_get_contents($filePath, length: 12);
        } catch (Exception) {
            return null;
        }

        // Check the bytes were read and are enough to compare
        if (
            ! \is_string($bytes)
            || \strlen($bytes) < 4
        ) {
            return null;
        }

        // Convert bytes to hex for comparison
        $hex = \bin2hex($bytes);

        // ---
        // Check for common image file signatures
        // ---

        // PNG: 89 50 4E 47 0D 0A 1A 0A
        if (
            \str_starts_with(
                $hex,
                '89504e470d0a1a0a'
            )
        ) {
            // Return PNG file type
            return 'PNG';
        }

        // JPEG: FF D8 FF
        if (
            \str_starts_with(
                $hex,
                'ffd8ff'
            )
        ) {
            // Return JPEG file type
            return 'JPEG';
        }

        // GIF: 47 49 46 38 (GIF8)
        if (
            str_starts_with(
                $hex,
                '47494638'
            )
        ) {
            // Return GIF file type
            return 'GIF';
        }

        // WebP: RIFF ... WEBP
        if (
            \str_starts_with(
                $hex,
                '52494646'
            )
            && str_contains(
                $bytes,
                'WEBP'
            )
        ) {
            // Return WebP file type
            return 'WebP';
        }

        // BMP: 42 4D (BM)
        if (
            \str_starts_with(
                $hex,
                '424d'
            )
        ) {
            // Return BMP file type
            return 'BMP';
        }

        // SVG: Check for XML declaration or <svg tag
        if (
            \str_starts_with(
                $bytes,
                '<?xml'
            )
            || \str_starts_with(
                $bytes,
                '<svg'
            )
        ) {
            // Return SVG file type
            return 'SVG';
        }

        // Check if it's HTML/text (common when server returns error page)
        if (
            \str_starts_with(
                $bytes,
                '<!DOCTYPE'
            )
            || \str_starts_with(
                $bytes,
                '<html'
            )
            || \str_starts_with(
                $bytes,
                '<HTML'
            )
        ) {
            // Return HTML file type
            return 'HTML';
        }

        // Return null if type cannot be determined
        return null;
    }

    /**
     * Reads an asset's metadata as a plain array.
     *
     * Used to keep what this run already wrote to an asset when a later pass replaces
     * its file (wordpress-importer-archive#489, #820).
     *
     * @param  Asset  $asset  The asset whose data should be read
     * @return array<int|string, mixed> The asset's data, or an empty array when unreadable
     */
    private static function readAssetData(
        Asset $asset
    ): array {
        // Read the asset's current data object
        $assetData = $asset->data();

        // Return an empty array when data() did not yield a readable object
        if (
            ! \is_object($assetData)
            || ! \method_exists(
                $assetData,
                'all'
            )
        ) {
            return [];
        }

        // Collect existing values into a plain array
        $existingData = $assetData->all();

        return \is_array($existingData)
            ? $existingData
            : [];
    }
}
