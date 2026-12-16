<?php

declare(strict_types=1);

use Illuminate\Support\Collection;
use Statamic\Facades\Term as TermFacade;
use Statamic\Taxonomies\Term;
use Symfony\Component\Console\Output\BufferedOutput;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\AudioSeries\AudioSeriesConfig;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\AudioSeries\AudioSeriesManager;
use UAMSWeb\Aether\WordPressImporter\Tests\StatamicTestCase;

/**
 * Tests that `AudioSeriesManager` writes the series kind onto the terms it creates
 * (issue wordpress-importer-archive#443).
 *
 * `UAMS-Web/uams-statamic-archive#1611` folded podcast into `audio_series` as a
 * multi-select `subtype`. The shared `audio` blueprint gates its podcast-episode
 * fields and the `PodcastEpisode` / `PodcastSeries` JSON-LD on that value, so a
 * term created WITHOUT one — which is what the importer did — is silently treated
 * as neither kind.
 *
 * `subtype` is reconciled on an existing term as well as written on a new one, so
 * a term left over from an import that predates this change is repaired rather
 * than kept untagged.
 *
 * @command  php vendor/bin/pest tests/Integration/AudioSeriesTermSubtypeTest.php
 */
uses(StatamicTestCase::class);

afterEach(function (): void {
    Mockery::close();
});

/**
 * An in-memory `Term` that records what the manager writes to it.
 */
final class AudioSeriesProbeTerm extends Term
{
    /**
     * @var array<mixed> The data last written
     */
    public array $written = [];

    /**
     * @var mixed The blueprint the term is saved with
     */
    public mixed $savedBlueprint = null;

    /**
     * @var int How many times the manager persisted this term
     */
    public int $saves = 0;

    /**
     * @var array<string, mixed> Values a pre-existing term already holds
     */
    private array $existing = [];

    /**
     * Seed the values a pre-existing term already holds.
     *
     * @param  array<string, mixed>  $existing  Field values already on the term
     */
    public function seed(array $existing): self
    {
        $this->existing = $existing;

        return $this;
    }

    /**
     * The one site the term is in.
     *
     * @return string The site
     */
    public function defaultLocale()
    {
        return 'default';
    }

    /**
     * This term, in the one site it is in.
     *
     * @return Collection<string, self> The term, keyed by its site
     */
    public function localizations()
    {
        return new Collection(['default' => $this]);
    }

    /**
     * Read the seeded data, or record written data.
     *
     * @param  mixed  $locale  The site
     * @param  mixed  $data  The data to write, or nothing to read
     * @return mixed The seeded data as a collection, or this term
     */
    public function dataForLocale($locale, $data = null)
    {
        if (\func_num_args() === 1) {
            return new Collection($this->existing);
        }

        $this->written = \is_array($data) ? $data : [];

        return $this;
    }

    /**
     * Record the blueprint the term is saved with.
     *
     * @param  mixed  $blueprint  The blueprint handle
     * @return self This term
     */
    public function blueprint($blueprint = null)
    {
        $this->savedBlueprint = $blueprint;

        return $this;
    }

    /**
     * Record the save instead of writing to the content tree.
     *
     * @return bool Always true
     */
    public function save()
    {
        $this->saves++;

        return true;
    }
}

/**
 * Run `createAudioSeriesTerm()` against a probe term and return it.
 *
 * @param  AudioSeriesConfig  $config  The series being created
 * @param  ?array<string, mixed>  $existing  Seed values when an existing term should be found
 */
function audioSeriesProbeTerm(
    AudioSeriesConfig $config,
    ?array $existing = null
): AudioSeriesProbeTerm {
    $probe = new AudioSeriesProbeTerm;

    if ($existing !== null) {
        $probe->seed($existing);
    }

    // An existing term is returned by find(); a new one comes from make()
    TermFacade::shouldReceive('find')->andReturn($existing === null ? null : $probe);
    TermFacade::shouldReceive('make')->andReturn($probe);

    AudioSeriesManager::createAudioSeriesTerm(
        $config,
        'site',
        new BufferedOutput
    );

    return $probe;
}

it('tags a newly created radio series term with its subtype', function (): void {
    $probe = audioSeriesProbeTerm(AudioSeriesConfig::createHeresToYourHealth());

    expect($probe->written['subtype'] ?? null)->toBe(['radio']);
    expect($probe->written['title'] ?? null)->toBe("Here's To Your Health");
    expect($probe->written['blueprint'] ?? null)->toBe('audio_series');
    expect($probe->saves)->toBe(1);
})->group('audio-series');

it('writes no description for a radio series', function (): void {
    // The `description` field is itself conditional on `subtype: contains podcast`
    $probe = audioSeriesProbeTerm(AudioSeriesConfig::createHeresToYourHealth());

    expect($probe->written)->not->toHaveKey('description');
})->group('audio-series');

it('tags a newly created podcast series term and folds in its description', function (): void {
    $probe = audioSeriesProbeTerm(
        AudioSeriesConfig::createPodcastSeries(
            'uams-health-talk',
            'UAMS Health Talk',
            'Conversations with UAMS experts.'
        )
    );

    expect($probe->written['subtype'] ?? null)->toBe(['podcast']);
    expect($probe->written['description'] ?? null)->toBe('Conversations with UAMS experts.');
})->group('audio-series');

it('repairs an existing term that predates the subtype model', function (): void {
    // A term imported before wordpress-importer-archive#443 has the right title and blueprint but no subtype,
    // which the audio blueprint reads as neither kind. It must be updated, not
    // skipped as already-correct.
    $probe = audioSeriesProbeTerm(
        AudioSeriesConfig::createHeresToYourHealth(),
        [
            'title' => "Here's To Your Health",
            'blueprint' => 'audio_series',
        ]
    );

    expect($probe->written['subtype'] ?? null)->toBe(['radio']);
    expect($probe->saves)->toBe(1);
})->group('audio-series');

it('leaves an existing term alone once its subtype is already correct', function (): void {
    // Re-running the import must not rewrite a term that is already right.
    $probe = audioSeriesProbeTerm(
        AudioSeriesConfig::createHeresToYourHealth(),
        [
            'title' => "Here's To Your Health",
            'blueprint' => 'audio_series',
            'subtype' => ['radio'],
        ]
    );

    expect($probe->saves)->toBe(0);
    expect($probe->written)->toBe([]);
})->group('audio-series');

it('repairs an existing podcast term whose description drifted', function (): void {
    $probe = audioSeriesProbeTerm(
        AudioSeriesConfig::createPodcastSeries(
            'uams-health-talk',
            'UAMS Health Talk',
            'Conversations with UAMS experts.'
        ),
        [
            'title' => 'UAMS Health Talk',
            'blueprint' => 'audio_series',
            'subtype' => ['podcast'],
            'description' => 'An older description.',
        ]
    );

    expect($probe->written['description'] ?? null)->toBe('Conversations with UAMS experts.');
    expect($probe->saves)->toBe(1);
})->group('audio-series');
