<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\WordPressImporter\Tests\Support;

use Statamic\Fieldtypes\Link;

/**
 * Stands in for the Link field of `uams-web/aether-fieldtypes`, which this package does not install.
 */
final class EndingLinkFieldtype extends Link
{
    /**
     * The handle it replaces.
     *
     * @var string
     */
    protected static $handle = 'link';

    /**
     * The component by which the importer knows it.
     */
    public function component(): string
    {
        return 'aether_link';
    }
}
