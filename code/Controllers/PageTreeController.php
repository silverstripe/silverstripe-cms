<?php

namespace SilverStripe\CMS\Controllers;

use SilverStripe\Admin\AdminController;
use SilverStripe\CMS\Model\VirtualPage;
use SilverStripe\Control\HTTPRequest;
use SilverStripe\Control\HTTPResponse;
use SilverStripe\Control\HTTPResponse_Exception;
use SilverStripe\Core\ClassInfo;
use SilverStripe\Core\Convert;
use SilverStripe\Core\Validation\ValidationException;
use SilverStripe\Model\List\SS_List;
use SilverStripe\ORM\DataObject;
use SilverStripe\ORM\DB;
use SilverStripe\ORM\Hierarchy\Hierarchy;
use SilverStripe\Security\InheritedPermissions;
use SilverStripe\Security\PermissionCheckable;
use SilverStripe\Security\SecurityToken;

/**
 * This controller serves JSON endpoints at admin/pages/tree that read and move the records in the page tree of CMSMain.
 *
 * @internal The React tree view in admin is the only supported client. The routes and the responses can change in a
 * minor release.
 */
class PageTreeController extends AdminController
{
    /**
     * Siblings whose sort values are written per query by a move, kept within the bound-parameter limits of every
     * supported database.
     */
    private const SIBLING_SORT_BATCH_SIZE = 300;

    private static string $url_segment = 'pages/tree';

    /**
     * The routes match every HTTP method, so a request with another method gets a JSON 405. A route also matches a
     * longer URL, so the types route comes before the children route and the move route comes before the record route.
     */
    private static array $url_handlers = [
        'children/$ItemID/types' => 'apiReadChildTypes',
        'children/$ItemID' => 'apiReadChildren',
        '$ItemID!/move' => 'apiMove',
        '$ItemID!' => 'apiRead',
    ];

    private static array $allowed_actions = [
        'apiReadChildTypes',
        'apiReadChildren',
        'apiMove',
        'apiRead',
    ];

    private ?CMSMain $cmsMain = null;

    /**
     * The number of children of each record that the tree lists, for a record with hide_from_cms_tree classes.
     */
    private array $treeChildrenCounts = [];

    public function index(HTTPRequest $request): void
    {
        $this->jsonError(404);
    }

    /**
     * Respond with one level of the tree: the child nodes of a record. An ID of 0 gives the top level.
     *
     * This method also lists the children that the member cannot view, so the member can reach a viewable page below
     * them.
     */
    public function apiReadChildren(HTTPRequest $request): HTTPResponse
    {
        $this->requireGetRequest($request);
        $parentID = $this->getRequestID($request);
        $parent = $parentID ? $this->getRecordByID($parentID) : $this->getModelClass()::create();
        if ($this->isTreeNodeLimited($parent)) {
            return $this->jsonSuccess(200, ['nodes' => [], 'limited' => true]);
        }

        /** @var DataObject&Hierarchy $parent */
        $childrenMethod = $parent->getHierarchyBaseClass()::config()->get('tree_children_method');
        $children = $parent->$childrenMethod();
        // Hierarchy::showingCMSTree() recognises only the tree actions of LeftAndMain, so the children method keeps the
        // hide_from_cms_tree classes and this method excludes them.
        $hiddenClasses = $parent->config()->get('hide_from_cms_tree');
        if ($hiddenClasses) {
            $children = $children->exclude('ClassName', $hiddenClasses);
        }

        $this->prepopulateTreeData($children);
        $nodes = [];
        foreach ($children as $child) {
            $nodes[] = $this->getTreeNodeData($child, $parent);
        }
        return $this->jsonSuccess(200, ['nodes' => $nodes, 'limited' => false]);
    }

    /**
     * Respond with the page types that the member can create as children of a record.
     *
     * The list has the same types in the same order as the add page submenu of the legacy tree. A type has the icon
     * classes of a node without updateTreeIconClasses(), which is a hook for records in the tree. The legacy submenu
     * does not call that hook either.
     */
    public function apiReadChildTypes(HTTPRequest $request): HTTPResponse
    {
        $this->requireGetRequest($request);
        $parent = $this->getRecordByID($this->getRequestID($request));
        if (!$parent->canView()) {
            $this->jsonError(403);
        }

        $types = [];
        foreach ($this->getCreatableChildClasses($parent) as $class) {
            $singleton = DataObject::singleton($class);
            $types[] = [
                'recordClass' => $class,
                'title' => $singleton->i18n_singular_name(),
                'iconClasses' => implode(' ', array_filter($this->getRecordIconClasses($singleton))),
            ];
        }
        return $this->jsonSuccess(200, ['types' => $types]);
    }

    /**
     * Respond with the node of a record and the IDs of the ancestors of the record, top level first.
     */
    public function apiRead(HTTPRequest $request): HTTPResponse
    {
        $this->requireGetRequest($request);
        /** @var DataObject&Hierarchy $record */
        $record = $this->getRecordByID($this->getRequestID($request));
        $ancestors = $record->getAncestors();
        $parent = $ancestors->first() ?? $this->getModelClass()::create();
        $ancestorIDs = array_map('intval', $ancestors->column('ID'));
        return $this->jsonSuccess(200, [
            'node' => $this->getTreeNodeData($record, $parent),
            'path' => array_reverse($ancestorIDs),
        ]);
    }

    /**
     * Move a record to a parent and a position, as CMSMain::savetreenode() does.
     *
     * The JSON body has `parentId`, 0 for the top level, and `siblingIds`. The `siblingIds` value lists every child of
     * the new parent in the new order, the moved record included. A `siblingIds` value of null puts the record last.
     * The response has the `id` and the `parentId` of the record, and `modifiedIds` has the ID of the moved record. A
     * success and an error both have a message in the X-Status header.
     */
    public function apiMove(HTTPRequest $request): HTTPResponse
    {
        try {
            $response = $this->moveRecord($request);
        } catch (HTTPResponse_Exception $exception) {
            $errorResponse = $exception->getResponse();
            $body = json_decode($errorResponse->getBody(), true);
            $this->addStatusHeader($errorResponse, $body['errors'][0]['value'] ?? '');
            throw $exception;
        }
        $this->addStatusHeader(
            $response,
            _t(CMSMain::class . '.REORGANISATIONSUCCESSFUL2', 'Reorganised the tree successfully.')
        );
        return $response;
    }

    /**
     * Check access as CMSMain does, so the permission codes of CMSMain and an alternateAccessCheck extension on CMSMain
     * apply to the tree too.
     */
    public function canView($member = null): bool
    {
        return $this->getCMSMain()->canView($member);
    }

    /**
     * Get the fields of a node. An extension changes the fields in updateTreeNodeData().
     *
     * A node at the top level has no parent, so $parent is an unsaved record.
     */
    private function getTreeNodeData(DataObject $node, DataObject $parent): array
    {
        /** @var DataObject&Hierarchy $node */
        $cmsMain = $this->getCMSMain();
        $hasChildren = $this->getTreeChildrenCount($node) > 0;
        $data = [
            'id' => (int) $node->ID,
            'parentId' => (int) $node->ParentID,
            'treeTitle' => $this->getTreeNodeTitle($node),
            'tooltip' => _t(
                CMSMain::class . '.RECORD_TYPE_TITLE',
                '(Record type: {type}) {title}',
                [
                    'type' => $node->i18n_singular_name(),
                    'title' => $node->Title,
                ]
            ),
            'recordClass' => $node->ClassName,
            'classes' => $cmsMain->getTreeNodeClasses($node),
            'iconClasses' => $this->getTreeNodeIconClasses($node),
            'statusFlags' => $this->getTreeNodeStatusFlags($node),
            'hasChildren' => $hasChildren,
            'limited' => $this->isTreeNodeLimited($node),
            'listViewUrl' => $hasChildren ? $cmsMain->LinkListViewChildren($node->ID) : null,
            'editUrl' => $cmsMain->LinkRecordEdit($node->ID),
            'canView' => (bool) $node->canView(),
            'canEdit' => (bool) $node->canEdit(),
            'canAddChildren' => (bool) $node->canAddChildren(),
            // CMSMain::duplicate() and CMSMain::duplicatewithchildren() make the same check.
            'canDuplicate' => (bool) $node->canCreate(null, ['Parent' => $parent]),
            'canBeRoot' => $this->canBeRoot($node),
        ];
        $this->extend('updateTreeNodeData', $data, $node, $parent);
        return $data;
    }

    /**
     * Check whether the record can be at the top level.
     *
     * A virtual page also needs a copied record that can be at the top level, as VirtualPage::validate() checks.
     */
    private function canBeRoot(DataObject $node): bool
    {
        if (!$node->config()->get('can_be_root')) {
            return false;
        }
        if (!$node instanceof VirtualPage) {
            return true;
        }
        $copied = $node->CopyContentFrom();
        return !$copied->exists() || (bool) $copied->config()->get('can_be_root');
    }

    /**
     * Check the request, then move the record and renumber the sort order of its siblings.
     *
     * The checks have the same order as in CMSMain::savetreenode(). This method never calls the
     * updateSaveTreeNodeStatusUpdates() hook, because SiteTree implements that hook with a method that only CMSMain has.
     */
    private function moveRecord(HTTPRequest $request): HTTPResponse
    {
        if (!$request->isPOST()) {
            $this->jsonError(405);
        }
        if (!SecurityToken::inst()->checkRequest($request)) {
            $this->jsonError(400);
        }
        $cmsMain = $this->getCMSMain();
        if (!$cmsMain->canOrganiseTree()) {
            $this->jsonError(403, _t(
                CMSMain::class . '.CANT_REORGANISE2',
                'You do not have permission to rearange the tree. Your change was not saved.'
            ));
        }
        $id = $this->getRequestID($request);
        if (!is_array(json_decode($request->getBody(), true))) {
            $this->jsonError(400);
        }
        $parentID = $this->getPostedJsonValue($request, 'parentId');
        $siblingIDs = $this->getPostedJsonValue($request, 'siblingIds');
        if (!is_int($parentID) || $parentID < 0 || !$this->isValidSiblingList($siblingIDs, $id)) {
            $this->jsonError(400);
        }

        /** @var DataObject&Hierarchy $record */
        $record = $this->getRecordByID($id);
        $isTopLevelChange = $parentID === 0 || !$record->ParentID;
        if ($isTopLevelChange && !$cmsMain->canCreateTopLevel()) {
            $this->jsonError(403, _t(
                CMSMain::class . '.CANT_REORGANISE_TOPLEVEL',
                'You do not have permission to alter Top level records. Your change was not saved.'
            ));
        }
        if (!$record->canEdit()) {
            $this->jsonError(403, _t(
                CMSMain::class . '.CANT_REORGANISE_PAGE',
                'You do not have permission to move this page. Your change was not saved.'
            ));
        }
        // CMSMain::savetreenode() leaves this check to the legacy tree on the client.
        if ($parentID && !$this->getRecordByID($parentID)->canAddChildren()) {
            $this->jsonError(403, _t(
                CMSMain::class . '.CANT_REORGANISE_PARENT',
                'You do not have permission to add or reorder children of this parent. Your change was not saved.'
            ));
        }

        try {
            $this->writeMove($record, $parentID, $siblingIDs);
        } catch (ValidationException $exception) {
            // ValidationException::getMessage() adds the record ID and the class to the messages.
            $messages = array_column($exception->getResult()->getMessages(), 'message');
            $this->jsonError(400, implode(' ', $messages));
        }
        return $this->jsonSuccess(200, [
            'id' => $id,
            'parentId' => $parentID,
            'modifiedIds' => [$id],
        ]);
    }

    /**
     * Check whether the sibling IDs are null, or a list of IDs that has the moved record.
     */
    private function isValidSiblingList(mixed $siblingIDs, int $id): bool
    {
        if ($siblingIDs === null) {
            return true;
        }
        if (!is_array($siblingIDs) || !array_is_list($siblingIDs) || !in_array($id, $siblingIDs, true)) {
            return false;
        }
        foreach ($siblingIDs as $siblingID) {
            if (!is_int($siblingID) || $siblingID < 1) {
                return false;
            }
        }
        return true;
    }

    /**
     * Write the new parent, then the new sort order.
     *
     * Unlike CMSMain::savetreenode(), null sibling IDs put the record last and the update skips a record under another
     * parent. A new parent gives the record two versions, because the record is written once for the parent and once
     * for the sort order. The siblings get a direct SQL update, so they get no new version.
     */
    private function writeMove(DataObject $record, int $parentID, ?array $siblingIDs): void
    {
        /** @var DataObject&Hierarchy $record */
        if ((int) $record->ParentID !== $parentID) {
            $record->ParentID = $parentID;
            $record->write();
        }
        $sortField = $record->getSortField();
        if (!$sortField) {
            return;
        }
        $table = DataObject::getSchema()->baseDataTable($this->getModelClass());
        if ($siblingIDs === null) {
            $lastSort = DB::prepared_query(
                "SELECT MAX(\"$sortField\") FROM \"$table\" WHERE \"ParentID\" = ? AND \"ID\" <> ?",
                [$parentID, $record->ID]
            )->value();
            $record->$sortField = (int) $lastSort + 1;
            $record->write();
            return;
        }
        // The write hooks of the record see the siblings above it renumbered and those below it not yet, as in
        // CMSMain::savetreenode().
        $sort = 0;
        $siblingSorts = [];
        foreach ($siblingIDs as $siblingID) {
            $sort++;
            if ($siblingID === (int) $record->ID) {
                $this->updateSiblingSorts($table, $sortField, $parentID, $siblingSorts);
                $siblingSorts = [];
                $record->$sortField = $sort;
                $record->write();
            } else {
                $siblingSorts[$siblingID] = $sort;
            }
        }
        $this->updateSiblingSorts($table, $sortField, $parentID, $siblingSorts);
    }

    /**
     * Write the sort value of each sibling with one UPDATE per batch.
     *
     * The ParentID condition keeps a record that is not a sibling out of the update.
     *
     * @param array<int, int> $sortByID New sort value of each sibling, by ID
     */
    private function updateSiblingSorts(string $table, string $sortField, int $parentID, array $sortByID): void
    {
        foreach (array_chunk($sortByID, PageTreeController::SIBLING_SORT_BATCH_SIZE, true) as $batch) {
            // Sort values are integer literals, because PostgreSQL won't assign an untyped CASE parameter to an
            // integer column.
            $cases = [];
            $ids = [];
            foreach ($batch as $id => $sort) {
                $cases[] = 'WHEN ? THEN ' . (int) $sort;
                $ids[] = $id;
            }
            DB::prepared_query(
                "UPDATE \"$table\" SET \"$sortField\" = CASE \"ID\" " . implode(' ', $cases) . ' END'
                . ' WHERE "ID" IN (' . DB::placeholders($ids) . ') AND "ParentID" = ?',
                array_merge($ids, $ids, [$parentID])
            );
        }
    }

    /**
     * Add the X-Status header, which the ajaxComplete handler in admin's client/src/legacy/LeftAndMain.js decodes and
     * shows as a toast.
     */
    private function addStatusHeader(HTTPResponse $response, string $message): void
    {
        if ($message !== '') {
            $response->addHeader('X-Status', rawurlencode($message));
        }
    }

    /**
     * @return class-string<DataObject>
     */
    private function getModelClass(): string
    {
        return $this->getCMSMain()->getModelClass();
    }

    /**
     * Get a CMSMain with the request of this controller, so the edit links keep the search of the request.
     */
    private function getCMSMain(): CMSMain
    {
        if (!$this->cmsMain) {
            $this->cmsMain = CMSMain::create();
            $this->cmsMain->setRequest($this->getRequest());
        }
        return $this->cmsMain;
    }

    private function requireGetRequest(HTTPRequest $request): void
    {
        if (!$request->isGET()) {
            $this->jsonError(405);
        }
    }

    private function getRequestID(HTTPRequest $request): int
    {
        $value = $request->param('ItemID');
        if (!is_string($value) || !ctype_digit($value)) {
            $this->jsonError(400);
        }
        return (int) $value;
    }

    private function getRecordByID(int $id): DataObject
    {
        $record = DataObject::get($this->getModelClass())->byID($id);
        if (!$record) {
            $this->jsonError(404);
        }
        return $record;
    }

    /**
     * Check whether a node has too many children to list.
     *
     * The limit is the node_threshold_leaf of the node, so a page type can set its own limit.
     */
    private function isTreeNodeLimited(DataObject $node): bool
    {
        $isTopLevel = !$node->ID;
        if ($isTopLevel) {
            return false;
        }
        $threshold = $node->config()->get('node_threshold_leaf');
        return $this->getTreeChildrenCount($node) > $threshold;
    }

    /**
     * Count the children of a record that the tree lists.
     *
     * Hierarchy::numChildren() leaves out the hide_from_cms_tree classes only in the tree actions of LeftAndMain.
     */
    private function getTreeChildrenCount(DataObject $node): int
    {
        /** @var DataObject&Hierarchy $node */
        if (!$node->config()->get('hide_from_cms_tree')) {
            return $node->numChildren();
        }
        if (!array_key_exists($node->ID, $this->treeChildrenCounts)) {
            $this->prepopulateTreeChildrenCounts([$node]);
        }
        return $this->treeChildrenCounts[$node->ID];
    }

    /**
     * Count the children without the hide_from_cms_tree classes, with one query for each list of hidden classes.
     */
    private function prepopulateTreeChildrenCounts(iterable $nodes): void
    {
        $groups = [];
        foreach ($nodes as $node) {
            $hiddenClasses = (array) $node->config()->get('hide_from_cms_tree');
            if ($hiddenClasses) {
                $key = implode(',', $hiddenClasses);
                $groups[$key]['hiddenClasses'] = $hiddenClasses;
                $groups[$key]['ids'][] = (int) $node->ID;
            }
        }
        /** @var DataObject&Hierarchy $singleton */
        $singleton = DataObject::singleton($this->getModelClass());
        foreach ($groups as $group) {
            $parentIDs = $singleton->stageChildren(true, true)
                ->filter('ParentID', $group['ids'])
                ->exclude('ClassName', $group['hiddenClasses'])
                ->column('ParentID');
            $counts = array_count_values($parentIDs);
            foreach ($group['ids'] as $id) {
                $this->treeChildrenCounts[$id] = $counts[$id] ?? 0;
            }
        }
    }

    /**
     * Fill the caches of the child counts, the version numbers and the edit permissions, so these run no query for each
     * child.
     *
     * A view check of a page with its own viewer groups still runs queries for each child.
     */
    private function prepopulateTreeData(SS_List $children): void
    {
        $ids = $children->column('ID');
        if (empty($ids)) {
            return;
        }
        $this->prepopulateTreeChildrenCounts($children);
        /** @var DataObject&Hierarchy $singleton */
        $singleton = DataObject::singleton($this->getModelClass());
        $baseClass = $singleton->getHierarchyBaseClass();
        $singleton->prepopulateTreeDataCache($ids, [
            'childrenMethod' => $baseClass::config()->get('tree_children_method'),
            'numChildrenMethod' => 'numChildren',
        ]);
        // This call counts the children again for the whole table and marks the cache complete. A count for $ids alone
        // caches nothing for a childless record, so each childless record would run a query of its own.
        Hierarchy::prepopulate_numchildren_cache($baseClass);
        if (is_a($this->getModelClass(), PermissionCheckable::class, true)) {
            $checker = $singleton->getPermissionChecker();
            if ($checker instanceof InheritedPermissions) {
                $checker->prePopulatePermissionCache(InheritedPermissions::EDIT, $ids);
            }
        }
    }

    /**
     * Get the tree title as plain text, because getTreeTitle() can return escaped text or markup.
     */
    private function getTreeNodeTitle(DataObject $node): string
    {
        /** @var DataObject&Hierarchy $node */
        $title = Convert::xml2raw(strip_tags($node->getTreeTitle()));
        $title = trim(str_replace(["\n", "\r"], '', $title));
        if ($title === '') {
            return _t(CMSMain::class . '.TREE_NO_TITLE', '(no title)');
        }
        return $title;
    }

    /**
     * Get the icon classes of a node, as CMSMain::getRecordTreeMarkup() builds them without the legacy tree class.
     */
    private function getTreeNodeIconClasses(DataObject $node): string
    {
        $iconClasses = $this->getRecordIconClasses($node);
        $node->invokeWithExtensions('updateTreeIconClasses', $iconClasses);
        return implode(' ', array_filter($iconClasses));
    }

    /**
     * Get the icon classes of a record or of a singleton.
     */
    private function getRecordIconClasses(DataObject $record): array
    {
        return [
            'record-icon',
            $this->getCMSMain()->getRecordIconCssClass($record),
            'class-' . Convert::raw2htmlid(get_class($record)),
        ];
    }

    private function getTreeNodeStatusFlags(DataObject $node): array
    {
        $flags = [];
        foreach ($node->getStatusFlags() as $key => $flag) {
            if (is_string($flag)) {
                $flag = ['text' => $flag];
            }
            $flags[] = [
                'key' => (string) $key,
                'text' => $flag['text'],
                'title' => $flag['title'] ?? null,
            ];
        }
        return $flags;
    }

    /**
     * Get the classes that the member can create as children of a record.
     *
     * This method repeats CMSMain::getAllowedSubClasses() and CMSMain::getCreatableSubClasses(), so an override of
     * either method in a CMSMain subclass does not apply here. Hierarchy::canCreate() applies allowed_children and
     * canAddChildren() of the parent, so this method needs no check of its own.
     *
     * @return array<class-string<DataObject>>
     */
    private function getCreatableChildClasses(DataObject $parent): array
    {
        $modelClass = $this->getModelClass();
        $classes = ClassInfo::getValidSubClasses($modelClass);
        DataObject::singleton($modelClass)->invokeWithExtensions('updateAllowedSubClasses', $classes);
        $creatableClasses = [];
        foreach ($classes as $class) {
            if (DataObject::singleton($class)->canCreate(null, ['Parent' => $parent])) {
                $creatableClasses[] = $class;
            }
        }
        return $creatableClasses;
    }
}
