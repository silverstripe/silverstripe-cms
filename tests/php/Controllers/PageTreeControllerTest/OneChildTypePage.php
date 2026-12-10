<?php

namespace SilverStripe\CMS\Tests\Controllers\PageTreeControllerTest;

use SilverStripe\CMS\Model\SiteTree;
use SilverStripe\Dev\TestOnly;

class OneChildTypePage extends SiteTree implements TestOnly
{
    private static array $allowed_children = [
        NoChildrenPage::class,
    ];
}
