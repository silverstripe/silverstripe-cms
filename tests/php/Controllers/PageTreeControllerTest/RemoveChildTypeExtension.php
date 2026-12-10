<?php

namespace SilverStripe\CMS\Tests\Controllers\PageTreeControllerTest;

use SilverStripe\Core\Extension;
use SilverStripe\Dev\TestOnly;

class RemoveChildTypeExtension extends Extension implements TestOnly
{
    protected function updateAllowedSubClasses(array &$classes): void
    {
        $classes = array_diff($classes, [NoChildrenPage::class]);
    }
}
