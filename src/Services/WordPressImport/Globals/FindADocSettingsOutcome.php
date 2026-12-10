<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Globals;

/**
 * What writing the Find-a-Doc removal rules did for a run (#71).
 */
enum FindADocSettingsOutcome: string
{
    /**
     * The rules were written to `uams_fad_settings`.
     */
    case Written = 'written';

    /**
     * The global already held exactly these rules, so nothing was written.
     */
    case Unchanged = 'unchanged';

    /**
     * The site has no removal options page, so the global was left as it is.
     */
    case NoOptionsPage = 'no_options_page';

    /**
     * The `uams_fad_settings` global set does not exist, or has no default-site variables.
     */
    case GlobalMissing = 'global_missing';
}
