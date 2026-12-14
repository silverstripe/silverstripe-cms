<?php

namespace SilverStripe\CMS\Tests\Controllers\CMSTreeTest;

use SilverStripe\Core\Extension;
use SilverStripe\Dev\TestOnly;
use SilverStripe\ORM\Queries\SQLSelect;

/**
 * Records the stored sort value of every sibling at the moment a watched record is written,
 * so tests can assert which siblings were renumbered before the record's write hooks ran.
 */
class SiblingSortRecorderExtension extends Extension implements TestOnly
{
    public static int $watchedID = 0;

    /**
     * @var array<int, int> Stored sort value of each sibling by ID, as seen from onAfterWrite
     */
    public static array $siblingSorts = [];

    protected function onAfterWrite(): void
    {
        if ((int) $this->owner->ID !== static::$watchedID) {
            return;
        }
        $sorts = SQLSelect::create(['"ID"', '"Sort"'], '"SiteTree"', ['"ParentID"' => $this->owner->ParentID])
            ->execute()
            ->map();
        static::$siblingSorts = array_map('intval', $sorts);
    }
}
