<?php

namespace SilverStripe\CMS\Tests\Controllers;

use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionMethod;
use ReflectionProperty;
use SilverStripe\CMS\Controllers\CMSMain;
use SilverStripe\CMS\Controllers\PageTreeController;
use SilverStripe\CMS\Model\SiteTree;
use SilverStripe\CMS\Model\VirtualPage;
use SilverStripe\CMS\Tests\Controllers\CMSTreeTest\SiblingSortRecorderExtension;
use SilverStripe\CMS\Tests\Controllers\PageTreeControllerTest\DenyAccessExtension;
use SilverStripe\CMS\Tests\Controllers\PageTreeControllerTest\EmptyTreeTitlePage;
use SilverStripe\CMS\Tests\Controllers\PageTreeControllerTest\HiddenFromTreePage;
use SilverStripe\CMS\Tests\Controllers\PageTreeControllerTest\JsonErrorExtension;
use SilverStripe\CMS\Tests\Controllers\PageTreeControllerTest\NoChildrenPage;
use SilverStripe\CMS\Tests\Controllers\PageTreeControllerTest\OneChildTypePage;
use SilverStripe\CMS\Tests\Controllers\PageTreeControllerTest\RemoveChildTypeExtension;
use SilverStripe\CMS\Tests\Controllers\PageTreeControllerTest\TreeNodeDataExtension;
use SilverStripe\Control\HTTPResponse;
use SilverStripe\Core\Config\Config;
use SilverStripe\Core\Injector\Injector;
use SilverStripe\Dev\CliDebugView;
use SilverStripe\Dev\FunctionalTest;
use SilverStripe\ORM\Connect\Database;
use SilverStripe\ORM\DataObject;
use SilverStripe\ORM\Hierarchy\Hierarchy;
use SilverStripe\Security\SecurityToken;
use SilverStripe\SiteConfig\SiteConfig;
use SilverStripe\Versioned\Versioned;

class PageTreeControllerTest extends FunctionalTest
{
    protected static $fixture_file = 'PageTreeControllerTest.yml';

    protected static $required_extensions = [
        SiteTree::class => [
            SiblingSortRecorderExtension::class,
        ],
    ];

    protected static $extra_dataobjects = [
        NoChildrenPage::class,
        HiddenFromTreePage::class,
        EmptyTreeTitlePage::class,
        OneChildTypePage::class,
    ];

    protected function setUp(): void
    {
        parent::setUp();
        SiblingSortRecorderExtension::$watchedID = 0;
        SiblingSortRecorderExtension::$siblingSorts = [];

        // Hierarchy never clears its static caches of tree children, so these caches keep values from the fixtures of
        // earlier tests.
        foreach (['children_for_tree_ids_cache', 'children_for_tree_obj_cache'] as $property) {
            (new ReflectionProperty(Hierarchy::class, $property))->setValue(null, []);
        }
    }

    public function testApiReadChildrenAtTheTopLevel(): void
    {
        $this->logInWithPermission('CMS_ACCESS_CMSMain');

        $response = $this->ajaxGet('admin/pages/tree/children/0');
        $this->assertSame('application/json', $response->getHeader('Content-Type'));
        $nodes = $this->decodeSuccess($response)['nodes'];

        $this->assertSame($this->idsOf(['home', 'parent', 'limitedParent', 'menuTitle']), array_column($nodes, 'id'));
        $parentPage = $this->findNode($nodes, 'parent');
        $this->assertSame('(Record type: Page) Parent', $parentPage['tooltip']);
        $this->assertSame('admin/pages?ParentID=' . $parentPage['id'], $parentPage['listViewUrl']);
        $this->assertSame('admin/pages/edit/show/' . $parentPage['id'], $parentPage['editUrl']);

        $home = $this->findNode($nodes, 'home');
        $this->assertSame(
            'record-icon font-icon-page class-SilverStripe_CMS_Model_SiteTree homepage',
            $home['iconClasses']
        );
        $this->assertNull($home['listViewUrl']);
        $this->assertSame('Menu title', $this->findNode($nodes, 'menuTitle')['treeTitle']);
    }

    public static function provideApiReadChildrenOfALimitedParent(): array
    {
        return [
            'more children than the threshold' => [2, true, 0],
            'as many children as the threshold' => [3, false, 3],
        ];
    }

    #[DataProvider('provideApiReadChildrenOfALimitedParent')]
    public function testApiReadChildrenOfALimitedParent(int $threshold, bool $expectedLimited, int $expectedCount): void
    {
        Config::modify()->set(SiteTree::class, 'node_threshold_leaf', $threshold);
        $this->logInWithPermission('CMS_ACCESS_CMSMain');

        $limitedParent = $this->findNode($this->getNodes('admin/pages/tree/children/0'), 'limitedParent');
        $this->assertSame($expectedLimited, $limitedParent['limited']);
        $this->assertTrue($limitedParent['hasChildren']);
        $this->assertSame('admin/pages?ParentID=' . $limitedParent['id'], $limitedParent['listViewUrl']);
        $children = $this->decodeSuccess($this->ajaxGet('admin/pages/tree/children/' . $limitedParent['id']));
        $this->assertSame($expectedLimited, $children['limited']);
        $this->assertCount($expectedCount, $children['nodes']);
    }

    public function testApiReadChildrenWithAnEmptyTreeTitle(): void
    {
        $menuTitlePage = $this->objFromFixture(SiteTree::class, 'menuTitle');
        (new EmptyTreeTitlePage(['Title' => 'Has a title', 'ParentID' => $menuTitlePage->ID]))->write();
        $this->logInWithPermission('CMS_ACCESS_CMSMain');

        $nodes = $this->getNodes('admin/pages/tree/children/' . $menuTitlePage->ID);

        $this->assertSame('(no title)', $nodes[0]['treeTitle']);
    }

    public static function provideIndex(): array
    {
        return [
            'no action' => ['admin/pages/tree', 404],
            'index action' => ['admin/pages/tree/index', 400],
        ];
    }

    #[DataProvider('provideIndex')]
    public function testIndex(string $url, int $expectedCode): void
    {
        $this->logInWithPermission('CMS_ACCESS_CMSMain');

        $this->assertJsonError($expectedCode, $this->ajaxGet($url));
    }

    public function testApiReadChildrenLeavesOutHiddenClasses(): void
    {
        Config::modify()->set(SiteTree::class, 'hide_from_cms_tree', [HiddenFromTreePage::class]);
        Config::modify()->set(SiteTree::class, 'node_threshold_leaf', 2);
        $parentPage = $this->objFromFixture(SiteTree::class, 'parent');
        $menuTitlePage = $this->objFromFixture(SiteTree::class, 'menuTitle');
        for ($i = 1; $i <= 3; $i++) {
            (new HiddenFromTreePage(['Title' => "Hidden child $i", 'ParentID' => $parentPage->ID]))->write();
        }
        (new HiddenFromTreePage(['Title' => 'Hidden only child', 'ParentID' => $menuTitlePage->ID]))->write();
        (new HiddenFromTreePage(['Title' => 'Hidden top level', 'Sort' => 5]))->write();
        $this->logInWithPermission('CMS_ACCESS_CMSMain');

        $nodes = $this->getNodes('admin/pages/tree/children/0');
        $this->assertSame($this->idsOf(['home', 'parent', 'limitedParent', 'menuTitle']), array_column($nodes, 'id'));
        $parentNode = $this->findNode($nodes, 'parent');
        $this->assertTrue($parentNode['hasChildren']);
        $this->assertFalse($parentNode['limited']);
        $menuTitleNode = $this->findNode($nodes, 'menuTitle');
        $this->assertFalse($menuTitleNode['hasChildren']);
        $this->assertNull($menuTitleNode['listViewUrl']);

        $children = $this->decodeSuccess($this->ajaxGet('admin/pages/tree/children/' . $parentPage->ID));
        $this->assertFalse($children['limited']);
        $this->assertSame($this->idsOf(['child', 'cannotEdit']), array_column($children['nodes'], 'id'));
    }

    public static function provideApiReadErrors(): array
    {
        return [
            'children of an unknown parent' => ['children/999999', 404],
            'children of a parent that is not a number' => ['children/abc', 400],
            'children of a negative number' => ['children/-1', 400],
            'children without a parent' => ['children', 400],
            'children action URL' => ['apiReadChildren/0', 400],
            'unknown record' => ['999999', 404],
            'top level' => ['0', 404],
            'record that is not a number' => ['abc', 400],
            'negative number' => ['-1', 400],
            'read action URL' => ['apiRead/1', 400],
            'types of an unknown record' => ['children/999999/types', 404],
            'types at the top level' => ['children/0/types', 404],
            'types of a record that is not a number' => ['children/abc/types', 400],
        ];
    }

    #[DataProvider('provideApiReadErrors')]
    public function testApiReadErrors(string $route, int $expectedCode): void
    {
        $this->logInWithPermission('CMS_ACCESS_CMSMain');

        $this->assertJsonError($expectedCode, $this->ajaxGet('admin/pages/tree/' . $route));
    }

    public function testApiRead(): void
    {
        $this->logInWithPermission('CMS_ACCESS_CMSMain');

        $grandchildID = $this->idFromFixture(SiteTree::class, 'grandchild');
        $parentID = $this->idFromFixture(SiteTree::class, 'parent');

        $grandchild = $this->decodeSuccess($this->ajaxGet('admin/pages/tree/' . $grandchildID));
        $this->assertSame($this->idsOf(['parent', 'child']), $grandchild['path']);
        $children = $this->getNodes('admin/pages/tree/children/' . $this->idFromFixture(SiteTree::class, 'child'));
        $this->assertSame($this->findNode($children, 'grandchild'), $grandchild['node']);

        $parent = $this->decodeSuccess($this->ajaxGet('admin/pages/tree/' . $parentID));
        $this->assertSame([], $parent['path']);
        $topLevel = $this->getNodes('admin/pages/tree/children/0');
        $this->assertSame($this->findNode($topLevel, 'parent'), $parent['node']);
    }

    public function testApiReadOfAPageTheMemberCannotView(): void
    {
        $this->logInWithPermission('CMS_ACCESS_CMSMain');

        $cannotViewID = $this->idFromFixture(SiteTree::class, 'cannotView');
        $cannotView = $this->decodeSuccess($this->ajaxGet('admin/pages/tree/' . $cannotViewID));
        $this->assertSame($this->idsOf(['parent', 'child']), $cannotView['path']);
        $this->assertFalse($cannotView['node']['canView']);
    }

    public static function provideApiReadOnlyAllowsGet(): array
    {
        return [
            'children route' => ['admin/pages/tree/children/0'],
            'record route' => ['admin/pages/tree/1'],
            'children action URL' => ['admin/pages/tree/apiReadChildren/0'],
            'read action URL' => ['admin/pages/tree/apiRead/1'],
            'types route' => ['admin/pages/tree/children/1/types'],
        ];
    }

    #[DataProvider('provideApiReadOnlyAllowsGet')]
    public function testApiReadOnlyAllowsGet(string $url): void
    {
        $this->logInWithPermission('CMS_ACCESS_CMSMain');

        $this->assertJsonError(405, $this->post($url, []));
    }

    public function testJsonErrorRunsTheHooks(): void
    {
        PageTreeController::add_extension(JsonErrorExtension::class);
        $this->logInWithPermission('CMS_ACCESS_CMSMain');

        $this->assertSame('404', $this->ajaxGet('admin/pages/tree/children/999999')->getHeader('X-Tree-Error'));
        $this->assertSame('400', $this->ajaxGet('admin/pages/tree/abc')->getHeader('X-Tree-Error'));
    }

    public function testApiReadChildrenStatusFlags(): void
    {
        $childPage = $this->objFromFixture(SiteTree::class, 'child');
        $childPage->publishSingle();
        $childPage->Content = '<p>Changed in draft</p>';
        $childPage->write();
        $this->logInWithPermission('CMS_ACCESS_CMSMain');
        $parentPage = $this->objFromFixture(SiteTree::class, 'parent');

        $nodes = $this->getNodes('admin/pages/tree/children/' . $parentPage->ID);
        $cannotEditNode = $this->findNode($nodes, 'cannotEdit');
        $this->assertSame(['addedtodraft'], array_column($cannotEditNode['statusFlags'], 'key'));
        $this->assertContains('status-addedtodraft', $this->words($cannotEditNode));
        $child = $this->findNode($nodes, 'child');
        $this->assertSame(['modified'], array_column($child['statusFlags'], 'key'));
        $this->assertContains('status-modified', $this->words($child));
    }

    public function testApiReadChildrenListsAPageTheMemberCannotView(): void
    {
        $this->logInWithPermission('CMS_ACCESS_CMSMain');
        $child = $this->objFromFixture(SiteTree::class, 'child');

        $nodes = $this->getNodes('admin/pages/tree/children/' . $child->ID);
        $this->assertSame($this->idsOf(['grandchild', 'cannotView']), array_column($nodes, 'id'));
        $cannotViewNode = $this->findNode($nodes, 'cannotView');
        $this->assertFalse($cannotViewNode['canView']);
        $this->assertContains('disabled', $this->words($cannotViewNode));

        $children = $this->getNodes('admin/pages/tree/children/' . $cannotViewNode['id']);
        $this->assertSame($this->idsOf(['viewableUnderCannotView']), array_column($children, 'id'));
        $this->assertTrue($children[0]['canView']);
    }

    public function testApiReadChildrenEditUrlKeepsTheSearch(): void
    {
        $this->logInWithPermission('CMS_ACCESS_CMSMain');

        $parentPage = $this->findNode($this->getNodes('admin/pages/tree/children/0?q%5BTerm%5D=Parent'), 'parent');
        $this->assertSame('admin/pages/edit/show/' . $parentPage['id'] . '?q%5BTerm%5D=Parent', $parentPage['editUrl']);
    }

    public function testApiReadChildrenUpdateTreeNodeDataHookSeesThePageFields(): void
    {
        PageTreeController::add_extension(TreeNodeDataExtension::class);
        $this->logInWithPermission('CMS_ACCESS_CMSMain');

        $parentPage = $this->findNode($this->getNodes('admin/pages/tree/children/0'), 'parent');

        $this->assertSame('(Record type: Page) Parent', $parentPage['tooltipSeen']);
    }

    public function testApiReadChildrenClassesUseTheCMSMainOverrides(): void
    {
        $section = new class extends CMSMain {
            public function getTreeNodeClasses(DataObject $node): string
            {
                return parent::getTreeNodeClasses($node) . ' node-from-section';
            }
        };
        Injector::inst()->load([CMSMain::class => ['class' => get_class($section)]]);
        $this->logInWithPermission('CMS_ACCESS_CMSMain');

        $home = $this->findNode($this->getNodes('admin/pages/tree/children/0'), 'home');

        $this->assertContains('node-from-section', explode(' ', $home['classes']));
    }

    public function testApiReadChildrenCanDuplicateAtTheTopLevel(): void
    {
        $this->logInWithPermission('CMS_ACCESS_CMSMain');
        $config = SiteConfig::current_site_config();

        $parentPage = $this->findNode($this->getNodes('admin/pages/tree/children/0'), 'parent');
        $this->assertTrue($parentPage['canDuplicate']);

        $config->CanCreateTopLevelType = 'OnlyTheseUsers';
        $config->write();
        $parentPage = $this->findNode($this->getNodes('admin/pages/tree/children/0'), 'parent');
        $this->assertTrue($parentPage['canEdit']);
        $this->assertFalse($parentPage['canDuplicate']);
    }

    public function testApiReadChildrenCanDuplicateMatchesTheDuplicateActions(): void
    {
        $cannotEditPage = $this->objFromFixture(SiteTree::class, 'cannotEdit');
        $timelineID = (new SiteTree([
            'Title' => 'Timeline',
            'ParentID' => $cannotEditPage->ID,
            'CanEditType' => 'LoggedInUsers',
        ]))->write();
        $this->logInWithPermission('CMS_ACCESS_CMSMain');

        $nodes = $this->getNodes('admin/pages/tree/children/' . $cannotEditPage->ID);
        $timeline = array_column($nodes, null, 'id')[$timelineID];
        $this->assertTrue($timeline['canEdit']);
        $this->assertFalse($timeline['canDuplicate'], 'A page under a parent the member cannot edit');
        $this->assertSame($timeline, $this->decodeSuccess($this->ajaxGet('admin/pages/tree/' . $timelineID))['node']);
        $home = $this->findNode($this->getNodes('admin/pages/tree/children/0'), 'home');
        $this->assertTrue($home['canDuplicate']);

        foreach ([$timeline, $home] as $node) {
            foreach (['duplicate', 'duplicatewithchildren'] as $action) {
                $count = SiteTree::get()->count();
                $this->get("admin/pages/$action/" . $node['id']);
                $this->assertSame(
                    $node['canDuplicate'],
                    SiteTree::get()->count() > $count,
                    "$action {$node['treeTitle']}"
                );
            }
        }
    }

    public function testApiReadChildrenOfAPageTypeWithoutChildren(): void
    {
        $this->logInWithPermission('ADMIN');
        $menuTitlePage = $this->objFromFixture(SiteTree::class, 'menuTitle');
        (new NoChildrenPage(['Title' => 'No children', 'ParentID' => $menuTitlePage->ID]))->write();

        $noChildrenNode = $this->getNodes('admin/pages/tree/children/' . $menuTitlePage->ID)[0];
        $this->assertTrue($noChildrenNode['canEdit']);
        $this->assertFalse($noChildrenNode['canAddChildren']);
    }

    public function testApiReadChildrenTreeTitleIsPlainText(): void
    {
        $this->logInWithPermission('CMS_ACCESS_CMSMain');
        $title = '<b>Bold</b> "q" & \'a\' </script> &amp; a < b ünï';
        $home = $this->objFromFixture(SiteTree::class, 'home');
        (new SiteTree(['Title' => $title, 'ParentID' => $home->ID]))->write();

        $nodes = $this->getNodes('admin/pages/tree/children/' . $home->ID);
        $this->assertSame($title, $nodes[0]['treeTitle']);
        $this->assertSame('(Record type: Page) ' . $title, $nodes[0]['tooltip']);
    }

    public function testApiReadChildrenOfALiveOnlyPage(): void
    {
        $this->logInWithPermission('CMS_ACCESS_CMSMain');
        $liveOnly = $this->objFromFixture(SiteTree::class, 'limitedChild1');
        $liveOnly->publishSingle();
        $liveOnly->deleteFromStage(Versioned::DRAFT);

        $this->assertSame(404, $this->ajaxGet('admin/pages/tree/children/' . $liveOnly->ID)->getStatusCode());
    }

    public function testCanViewWithoutAccessToTheSection(): void
    {
        $this->logInWithPermission('CMS_ACCESS_AssetAdmin');
        $this->assertSame(403, $this->ajaxGet('admin/pages/tree/children/0')->getStatusCode());
    }

    public function testCanViewWhenLoggedOut(): void
    {
        $this->logOut();

        $response = $this->ajaxGet('admin/pages/tree/children/0');

        $this->assertSame(403, $response->getStatusCode());
        $this->assertSame('1', $response->getHeader('X-Reauthenticate'));
    }

    public static function provideUrlSegmentLeavesTheOtherPagesRoutesAlone(): array
    {
        return [
            'pages section' => ['admin/pages', null],
            'legacy tree' => ['admin/pages/treeview', null],
            'edit form' => ['admin/pages/edit/show/', 'parent'],
        ];
    }

    #[DataProvider('provideUrlSegmentLeavesTheOtherPagesRoutesAlone')]
    public function testUrlSegmentLeavesTheOtherPagesRoutesAlone(string $url, ?string $fixtureName): void
    {
        $this->logInWithPermission('ADMIN');
        if ($fixtureName) {
            $url .= $this->idFromFixture(SiteTree::class, $fixtureName);
        }

        $response = $this->get($url);
        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringStartsWith('text/html', $response->getHeader('Content-Type'));
    }

    public function testCanViewUsesTheCMSMainAccessCheck(): void
    {
        $this->logInWithPermission('CMS_ACCESS_CMSMain');
        $this->assertSame(200, $this->ajaxGet('admin/pages/tree/children/0')->getStatusCode());

        CMSMain::add_extension(DenyAccessExtension::class);
        $this->assertSame(403, $this->ajaxGet('admin/pages/tree/children/0')->getStatusCode());
    }

    public static function provideApiReadChildrenQueryCount(): array
    {
        return [
            'without hidden classes' => [[]],
            'with hidden classes' => [[HiddenFromTreePage::class]],
        ];
    }

    #[DataProvider('provideApiReadChildrenQueryCount')]
    public function testApiReadChildrenQueryCount(array $hiddenClasses): void
    {
        Config::modify()->set(SiteTree::class, 'hide_from_cms_tree', $hiddenClasses);
        $menuTitlePage = $this->objFromFixture(SiteTree::class, 'menuTitle');
        $limitedParent = $this->objFromFixture(SiteTree::class, 'limitedParent');
        for ($i = 1; $i <= 50; $i++) {
            (new SiteTree(['Title' => "Child $i", 'ParentID' => $menuTitlePage->ID]))->write();
        }
        // Each listed node gets a child, so the count includes each query that runs only for a node with children.
        $listed = SiteTree::get()->filter('ParentID', [$menuTitlePage->ID, $limitedParent->ID]);
        foreach ($listed->column('ID') as $id) {
            (new SiteTree(['Title' => "Grandchild of $id", 'ParentID' => $id]))->write();
        }
        // The check for the modified flag compares draft and live versions, so the test publishes each listed page
        // and changes one draft in each list.
        foreach ($listed as $page) {
            $page->publishSingle();
        }
        foreach ([$menuTitlePage, $limitedParent] as $parent) {
            $child = $listed->filter('ParentID', $parent->ID)->first();
            $child->Content = '<p>Changed in draft</p>';
            $child->write();
        }
        $this->logInWithPermission('CMS_ACCESS_CMSMain');
        // This request fills the caches that every request shares, so both counts start from the same state.
        $this->getNodes('admin/pages/tree/children/0');

        $threeChildren = $this->countQueries('admin/pages/tree/children/' . $limitedParent->ID);
        $fiftyChildren = $this->countQueries('admin/pages/tree/children/' . $menuTitlePage->ID);
        $this->assertGreaterThan(0, $threeChildren);
        $this->assertSame($threeChildren, $fiftyChildren);
    }

    /**
     * Count the database queries of a request.
     *
     * With showqueries, Database::displayQuery() reports each query through CliDebugView, so the CliDebugView subclass
     * below counts each query.
     */
    private function countQueries(string $url): int
    {
        $counter = new class extends CliDebugView {
            public int $count = 0;

            public function renderMessage($message, $caller, $showHeader = true)
            {
                if (is_a($caller['class'] ?? '', Database::class, true) && $caller['function'] === 'displayQuery') {
                    $this->count++;
                    return '';
                }
                return parent::renderMessage($message, $caller, $showHeader);
            }
        };
        Injector::inst()->registerService($counter, CliDebugView::class);
        $this->getNodes($url . '?showqueries=1');
        Injector::inst()->unregisterNamedObject(CliDebugView::class);
        return $counter->count;
    }

    public function testApiReadChildTypes(): void
    {
        $this->logInWithPermission('CMS_ACCESS_CMSMain');
        $homeID = $this->idFromFixture(SiteTree::class, 'home');

        $types = $this->getTypes($homeID);

        $cmsMain = CMSMain::create();
        $cmsMain->clearCache();
        $legacyTypes = (new ReflectionMethod($cmsMain, 'getCreatableSubClasses'))
            ->invoke($cmsMain, SiteTree::get()->byID($homeID));
        $this->assertSame(array_column($legacyTypes, 'ClassName'), array_column($types, 'recordClass'));
        $this->assertSame(array_column($legacyTypes, 'Title'), array_column($types, 'title'));
        $this->assertSame(
            [
                'recordClass' => NoChildrenPage::class,
                'title' => 'No Children Page',
                'iconClasses' => 'record-icon font-icon-page '
                    . 'class-SilverStripe_CMS_Tests_Controllers_PageTreeControllerTest_NoChildrenPage',
            ],
            array_column($types, null, 'recordClass')[NoChildrenPage::class]
        );
    }

    public function testApiReadChildTypesFollowsAllowedChildren(): void
    {
        $this->logInWithPermission('ADMIN');
        $oneChildTypeID = (new OneChildTypePage(['Title' => 'One child type']))->write();
        $noChildrenID = (new NoChildrenPage(['Title' => 'No children']))->write();

        $this->assertSame([NoChildrenPage::class], array_column($this->getTypes($oneChildTypeID), 'recordClass'));
        $this->assertSame([], $this->getTypes($noChildrenID));
    }

    public function testApiReadChildTypesUpdateAllowedSubClassesHookRemovesAType(): void
    {
        SiteTree::add_extension(RemoveChildTypeExtension::class);
        $this->logInWithPermission('CMS_ACCESS_CMSMain');

        $types = $this->getTypes($this->idFromFixture(SiteTree::class, 'home'));

        $this->assertNotEmpty($types);
        $this->assertNotContains(NoChildrenPage::class, array_column($types, 'recordClass'));
    }

    public function testApiReadChildTypesOfAPageTheMemberCannotView(): void
    {
        $this->logInWithPermission('CMS_ACCESS_CMSMain');
        $cannotViewID = $this->idFromFixture(SiteTree::class, 'cannotView');

        $this->assertJsonError(403, $this->ajaxGet('admin/pages/tree/children/' . $cannotViewID . '/types'));
    }

    public function testApiMoveReordersTheSiblings(): void
    {
        $this->logInWithPermission('ADMIN');
        foreach (['limitedChild1', 'limitedChild2', 'limitedChild3'] as $name) {
            $this->objFromFixture(SiteTree::class, $name)->publishSingle();
        }
        $parentID = $this->idFromFixture(SiteTree::class, 'limitedParent');
        $movedID = $this->idFromFixture(SiteTree::class, 'limitedChild3');
        $order = $this->idsOf(['limitedChild3', 'limitedChild1', 'limitedChild2']);

        $response = $this->postMove($movedID, ['parentId' => $parentID, 'siblingIds' => $order]);

        $this->assertSame(
            ['id' => $movedID, 'parentId' => $parentID, 'modifiedIds' => [$movedID]],
            $this->decodeSuccess($response)
        );
        $this->assertSame('Reorganised the tree successfully.', rawurldecode($response->getHeader('X-Status')));
        $this->assertSame($order, $this->childIDs($parentID));
        $nodes = $this->getNodes('admin/pages/tree/children/' . $parentID);
        $this->assertSame($order, array_column($nodes, 'id'));
        $this->assertSame(['modified'], array_column($this->findNode($nodes, 'limitedChild3')['statusFlags'], 'key'));
        $this->assertSame([], $this->findNode($nodes, 'limitedChild1')['statusFlags']);
    }

    public function testApiMoveWritesEarlierSiblingsBeforeTheMovedRecord(): void
    {
        $this->logInWithPermission('ADMIN');
        $parentID = $this->idFromFixture(SiteTree::class, 'limitedParent');
        $movedID = $this->idFromFixture(SiteTree::class, 'limitedChild1');
        SiblingSortRecorderExtension::$watchedID = $movedID;
        [$child1ID, $child2ID, $child3ID] = $this->idsOf(['limitedChild1', 'limitedChild2', 'limitedChild3']);
        $child2SortBefore = SiteTree::get()->byID($child2ID)->Sort;
        $this->assertNotSame(2, SiteTree::get()->byID($child1ID)->Sort);
        $this->assertNotSame(3, $child2SortBefore);

        $this->decodeSuccess(
            $this->postMove($movedID, ['parentId' => $parentID, 'siblingIds' => [$child3ID, $child1ID, $child2ID]])
        );

        $sortsOnWrite = SiblingSortRecorderExtension::$siblingSorts;
        $this->assertSame(1, $sortsOnWrite[$child3ID], 'Siblings before the record are renumbered first');
        $this->assertSame(2, $sortsOnWrite[$child1ID], 'The record is written with its new sort');
        $this->assertSame($child2SortBefore, $sortsOnWrite[$child2ID], 'Siblings after the record are renumbered afterwards');
        $this->assertSame([$child3ID, $child1ID, $child2ID], $this->childIDs($parentID));
    }

    public function testApiMoveToANewParentInOrder(): void
    {
        $this->logInWithPermission('ADMIN');
        $parentID = $this->idFromFixture(SiteTree::class, 'parent');
        $movedID = $this->idFromFixture(SiteTree::class, 'limitedChild1');
        $order = $this->idsOf(['child', 'limitedChild1', 'cannotEdit']);

        $this->decodeSuccess($this->postMove($movedID, ['parentId' => $parentID, 'siblingIds' => $order]));

        $this->assertSame($order, $this->childIDs($parentID));
    }

    public function testApiMoveLeavesTheSortOfAPageUnderAnotherParent(): void
    {
        $this->logInWithPermission('ADMIN');
        $parentID = $this->idFromFixture(SiteTree::class, 'limitedParent');
        $movedID = $this->idFromFixture(SiteTree::class, 'limitedChild3');
        $order = $this->idsOf(['limitedChild3', 'limitedChild1', 'limitedChild2', 'grandchild']);

        $this->decodeSuccess($this->postMove($movedID, ['parentId' => $parentID, 'siblingIds' => $order]));

        $this->assertSame($this->idsOf(['limitedChild3', 'limitedChild1', 'limitedChild2']), $this->childIDs($parentID));
        $this->assertSame(1, SiteTree::get()->byID($this->idFromFixture(SiteTree::class, 'grandchild'))->Sort);
    }

    public function testApiMoveToANewParentWithoutSiblingsPutsTheRecordLast(): void
    {
        $this->logInWithPermission('ADMIN');
        $parentID = $this->idFromFixture(SiteTree::class, 'parent');
        $movedPage = $this->objFromFixture(SiteTree::class, 'limitedChild1');
        $movedPage->Sort = 1;
        $movedPage->write();
        $movedID = $movedPage->ID;

        $this->decodeSuccess($this->postMove($movedID, ['parentId' => $parentID, 'siblingIds' => null]));

        $this->assertSame($this->idsOf(['child', 'cannotEdit', 'limitedChild1']), $this->childIDs($parentID));
    }

    public function testApiMoveOfAPageThatAVirtualPageCopiesSucceeds(): void
    {
        $this->logInWithPermission('ADMIN');
        $movedID = $this->idFromFixture(SiteTree::class, 'limitedChild1');
        (new VirtualPage(['Title' => 'Copy', 'CopyContentFromID' => $movedID]))->write();
        $parentID = $this->idFromFixture(SiteTree::class, 'parent');

        $response = $this->postMove($movedID, ['parentId' => $parentID, 'siblingIds' => null]);

        $this->assertSame([$movedID], $this->decodeSuccess($response)['modifiedIds']);
        $this->assertSame($parentID, SiteTree::get()->byID($movedID)->ParentID);
    }

    public static function provideApiMovePermissionErrors(): array
    {
        return [
            'no permission to reorganise' => [
                ['CMS_ACCESS_CMSMain'],
                'limitedChild1',
                'limitedParent',
                'You do not have permission to rearange the tree. Your change was not saved.',
            ],
            'no permission at the top level' => [
                ['CMS_ACCESS_CMSMain', 'SITETREE_REORGANISE'],
                'limitedChild1',
                null,
                'You do not have permission to alter Top level records. Your change was not saved.',
            ],
            'no permission to edit the page' => [
                ['CMS_ACCESS_CMSMain', 'SITETREE_REORGANISE'],
                'cannotEdit',
                'parent',
                'You do not have permission to move this page. Your change was not saved.',
            ],
            'no permission to move a page off the top level' => [
                ['CMS_ACCESS_CMSMain', 'SITETREE_REORGANISE'],
                'menuTitle',
                'parent',
                'You do not have permission to alter Top level records. Your change was not saved.',
            ],
            'no permission to add children to the new parent' => [
                ['CMS_ACCESS_CMSMain', 'SITETREE_REORGANISE'],
                'limitedChild1',
                'cannotEdit',
                'You do not have permission to add or reorder children of this parent. Your change was not saved.',
            ],
        ];
    }

    #[DataProvider('provideApiMovePermissionErrors')]
    public function testApiMovePermissionErrors(
        array $permissions,
        string $movedName,
        ?string $parentName,
        string $expectedMessage
    ): void {
        $config = SiteConfig::current_site_config();
        $config->CanCreateTopLevelType = 'OnlyTheseUsers';
        $config->write();
        $this->logInWithPermission($permissions);
        $movedID = $this->idFromFixture(SiteTree::class, $movedName);
        $parentID = $parentName ? $this->idFromFixture(SiteTree::class, $parentName) : 0;
        $version = SiteTree::get()->byID($movedID)->Version;

        $response = $this->postMove($movedID, ['parentId' => $parentID, 'siblingIds' => null]);

        $this->assertMoveError(403, $expectedMessage, $response);
        $this->assertSame($version, SiteTree::get()->byID($movedID)->Version);
    }

    public function testApiMoveRefusesAReorderUnderAParentThatCannotHaveChildrenAdded(): void
    {
        $parentID = $this->idFromFixture(SiteTree::class, 'cannotEdit');
        $movedID = (new SiteTree(['Title' => 'Editable child', 'ParentID' => $parentID, 'CanEditType' => 'LoggedInUsers']))
            ->write();
        $this->logInWithPermission(['CMS_ACCESS_CMSMain', 'SITETREE_REORGANISE']);
        $version = SiteTree::get()->byID($movedID)->Version;

        $response = $this->postMove($movedID, ['parentId' => $parentID, 'siblingIds' => [$movedID]]);

        $this->assertMoveError(403, 'You do not have permission to add or reorder children of this parent. Your change was not saved.', $response);
        $this->assertSame($version, SiteTree::get()->byID($movedID)->Version);
    }

    public function testApiMoveNeedsTheSecurityToken(): void
    {
        $this->logInWithPermission('ADMIN');
        SecurityToken::enable();
        $movedID = $this->idFromFixture(SiteTree::class, 'limitedChild1');
        $move = ['parentId' => 0, 'siblingIds' => null];

        $this->assertMoveError(400, null, $this->postMove($movedID, $move));
        $this->assertNotSame(0, SiteTree::get()->byID($movedID)->ParentID);

        $this->decodeSuccess($this->postMove($movedID, $move, ['X-SecurityID' => SecurityToken::inst()->getValue()]));
        $this->assertSame(0, SiteTree::get()->byID($movedID)->ParentID);
    }

    public function testApiMoveRefusedByAllowedChildren(): void
    {
        $this->logInWithPermission('ADMIN');
        $parentID = (new OneChildTypePage(['Title' => 'One child type']))->write();
        $movedID = $this->idFromFixture(SiteTree::class, 'limitedChild1');

        $response = $this->postMove($movedID, ['parentId' => $parentID, 'siblingIds' => [$movedID]]);

        $this->assertMoveError(400, 'Model type "Page" not allowed as child of this parent record', $response);
    }

    public function testApiMoveRefusedByCanBeRoot(): void
    {
        Config::modify()->set(NoChildrenPage::class, 'can_be_root', false);
        $this->logInWithPermission('ADMIN');
        $movedID = (new NoChildrenPage([
            'Title' => 'Not at the root',
            'ParentID' => $this->idFromFixture(SiteTree::class, 'home'),
        ]))->write();

        $response = $this->postMove($movedID, ['parentId' => 0, 'siblingIds' => null]);

        $this->assertMoveError(400, 'Model type "No Children Page" is not allowed on the root level', $response);
    }

    public static function provideApiMoveRequestErrors(): array
    {
        return [
            'parent that is not a number' => [['parentId' => '1', 'siblingIds' => null]],
            'no sibling IDs' => [['parentId' => 0]],
            'sibling IDs without the moved record' => [['parentId' => 0, 'siblingIds' => [999999]]],
            'a sibling ID that is not a number' => [['parentId' => 0], ['a']],
            'a sibling ID given as a string' => [['parentId' => 0], ['5']],
            'a sibling ID of zero' => [['parentId' => 0], [0]],
        ];
    }

    #[DataProvider('provideApiMoveRequestErrors')]
    public function testApiMoveRequestErrors(array $body, ?array $otherSiblingIDs = null): void
    {
        $this->logInWithPermission('ADMIN');
        $homeID = $this->idFromFixture(SiteTree::class, 'home');
        if ($otherSiblingIDs !== null) {
            $body['siblingIds'] = [$homeID, ...$otherSiblingIDs];
        }

        $this->assertMoveError(400, null, $this->postMove($homeID, $body));
    }

    public function testApiMoveOnlyAllowsPost(): void
    {
        $this->logInWithPermission('ADMIN');

        $homeID = $this->idFromFixture(SiteTree::class, 'home');
        $this->assertMoveError(405, null, $this->ajaxGet('admin/pages/tree/' . $homeID . '/move'));
    }

    public function testApiReadChildrenCanBeRoot(): void
    {
        Config::modify()->set(NoChildrenPage::class, 'can_be_root', false);
        $this->logInWithPermission('ADMIN');
        $homeID = $this->idFromFixture(SiteTree::class, 'home');
        $noChildrenID = (new NoChildrenPage(['Title' => 'No children', 'ParentID' => $homeID, 'Sort' => 1]))->write();
        $virtualID = (new VirtualPage([
            'Title' => 'Copy',
            'ParentID' => $homeID,
            'Sort' => 2,
            'CopyContentFromID' => $noChildrenID,
        ]))->write();
        $emptyVirtualID = (new VirtualPage(['Title' => 'Empty copy', 'ParentID' => $homeID, 'Sort' => 3]))->write();

        $nodes = array_column($this->getNodes('admin/pages/tree/children/' . $homeID), null, 'id');
        $this->assertFalse($nodes[$noChildrenID]['canBeRoot']);
        $this->assertFalse($nodes[$virtualID]['canBeRoot']);
        $this->assertTrue($nodes[$emptyVirtualID]['canBeRoot']);
    }

    private function postMove(int $id, array $body, array $headers = []): HTTPResponse
    {
        return $this->post(
            'admin/pages/tree/' . $id . '/move',
            [],
            ['X-Requested-With' => 'XMLHttpRequest', 'Content-Type' => 'application/json'] + $headers,
            null,
            json_encode($body)
        );
    }

    private function childIDs(int $parentID): array
    {
        return array_map('intval', SiteTree::get()->filter('ParentID', $parentID)->sort('Sort')->column('ID'));
    }

    private function assertMoveError(int $code, ?string $message, HTTPResponse $response): void
    {
        $this->assertJsonError($code, $response);
        $value = json_decode($response->getBody(), true)['errors'][0]['value'];
        if ($message !== null) {
            $this->assertSame($message, $value);
        }
        $this->assertSame($value, rawurldecode($response->getHeader('X-Status') ?? ''));
    }

    private function ajaxGet(string $url): HTTPResponse
    {
        return $this->get($url, null, ['X-Requested-With' => 'XMLHttpRequest']);
    }

    private function getNodes(string $url): array
    {
        return $this->decodeSuccess($this->ajaxGet($url))['nodes'];
    }

    private function getTypes(int $parentID): array
    {
        return $this->decodeSuccess($this->ajaxGet('admin/pages/tree/children/' . $parentID . '/types'))['types'];
    }

    private function decodeSuccess(HTTPResponse $response): array
    {
        if ($response->getStatusCode() !== 200) {
            $this->fail('Status ' . $response->getStatusCode() . ': ' . $response->getBody());
        }
        return json_decode($response->getBody(), true, 512, JSON_THROW_ON_ERROR);
    }

    private function assertJsonError(int $code, HTTPResponse $response): void
    {
        $this->assertSame($code, $response->getStatusCode());
        $this->assertSame('application/json', $response->getHeader('Content-Type'));
        $body = json_decode($response->getBody(), true);
        $this->assertSame('error', $body['status']);
        $this->assertSame($code, $body['errors'][0]['code']);
    }

    private function idsOf(array $fixtureNames): array
    {
        return array_map(fn (string $name) => $this->idFromFixture(SiteTree::class, $name), $fixtureNames);
    }

    private function findNode(array $nodes, string $fixtureName): array
    {
        $id = $this->idFromFixture(SiteTree::class, $fixtureName);
        foreach ($nodes as $node) {
            if ($node['id'] === $id) {
                return $node;
            }
        }
        $this->fail("Node $fixtureName is not in the response");
    }

    private function words(array $node): array
    {
        return explode(' ', $node['classes']);
    }
}
