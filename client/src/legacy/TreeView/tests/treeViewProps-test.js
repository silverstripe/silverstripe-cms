/* global jest, test, expect, beforeEach */
import backend from 'lib/Backend';
import {
  createCallbackProps,
  createLoginDialogGuard,
  getLinkQuery,
  loadPanelAndReport,
  postMoveRequest,
  postWriteRequest,
} from '../treeViewProps';

jest.mock('lib/Backend', () => ({
  __esModule: true,
  default: { get: jest.fn() },
}));

beforeEach(() => {
  backend.get.mockReset();
});

const baseItem = { id: 3, editUrl: 'admin/pages/edit/show/3?stage=Stage', listViewUrl: 'admin/pages?ParentID=3' };
const homePage = { ...baseItem, parentId: 0, iconClasses: 'record-icon font-icon-page homepage' };

function makeProps(overrides = {}) {
  const options = {
    endpointUrl: 'admin/pages/tree',
    duplicateUrl: 'admin/pages/duplicate',
    duplicateWithChildrenUrl: 'admin/pages/duplicatewithchildren',
    addFormUrl: 'admin/pages/AddForm',
    getCurrentId: () => '12',
    getQueryString: () => '?locale=en_NZ',
    baseUrl: '/',
    loadPanel: jest.fn(() => true),
    showListView: jest.fn(),
    showLoginDialog: jest.fn(),
    postWrite: jest.fn(),
    postMove: jest.fn(() => Promise.resolve({ id: 3 })),
    confirm: jest.fn(() => Promise.resolve(true)),
    reload: jest.fn(),
    setCurrentParentId: jest.fn(),
    ...overrides,
  };
  return { props: createCallbackProps(options), options };
}

// Create the error that `Backend` rejects with for a response outside 2xx.
function makeHttpError(status, headers = {}) {
  const error = new Error('Forbidden');
  error.response = { status, headers: new Headers(headers) };
  return error;
}

test('createCallbackProps fetches children and paths as XHR from the endpoint URL', async () => {
  backend.get.mockResolvedValue({ json: () => Promise.resolve({ nodes: [], path: [] }) });
  const { props } = makeProps();

  await props.fetchChildren(0);
  await props.fetchPath(14);

  expect(backend.get.mock.calls).toEqual([
    ['admin/pages/tree/children/0', { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' }],
    ['admin/pages/tree/14', { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' }],
  ]);
});

test('createCallbackProps adds the tree query string to the requests for children and paths', async () => {
  backend.get.mockResolvedValue({ json: () => Promise.resolve({ nodes: [], path: [] }) });
  const { props } = makeProps({ treeQueryString: 'ParentID=3&Scope=12' });

  await props.fetchChildren(0);
  await props.fetchPath(14);

  expect(backend.get.mock.calls.map(([url]) => url)).toEqual([
    'admin/pages/tree/children/0?ParentID=3&Scope=12',
    'admin/pages/tree/14?ParentID=3&Scope=12',
  ]);
});

test('createCallbackProps resolves with the value under each response key', async () => {
  const { props } = makeProps();
  backend.get.mockResolvedValueOnce({ json: () => Promise.resolve({ nodes: [{ id: 1 }] }) });
  await expect(props.fetchChildren(0)).resolves.toEqual([{ id: 1 }]);

  backend.get.mockResolvedValueOnce({ json: () => Promise.resolve({ nodes: [], limited: true }) });
  await expect(props.fetchChildren(3)).resolves.toEqual([]);

  backend.get.mockResolvedValueOnce({ json: () => Promise.resolve({ node: { id: 14 }, path: [2, 3] }) });
  await expect(props.fetchPath(14)).resolves.toEqual([2, 3]);
});

test('createCallbackProps rejects a failed fetch, and opens the log-in dialog only when the session expired', async () => {
  const { props, options } = makeProps();
  backend.get.mockRejectedValueOnce(new Error('Not Found'));
  await expect(props.fetchPath(999)).rejects.toThrow('Not Found');
  expect(options.showLoginDialog).not.toHaveBeenCalled();

  backend.get.mockRejectedValueOnce(makeHttpError(403));
  await expect(props.fetchChildren(0)).rejects.toThrow('Forbidden');
  expect(options.showLoginDialog).not.toHaveBeenCalled();

  backend.get.mockRejectedValueOnce(makeHttpError(403, { 'X-Reauthenticate': '1' }));
  await expect(props.fetchChildren(0)).rejects.toThrow('Forbidden');
  expect(options.showLoginDialog).toHaveBeenCalledTimes(1);
});

test("onOpen loads the page with the current query string in place of the item's", () => {
  const request = {};
  const { props, options } = makeProps({ loadPanel: jest.fn(() => request) });
  expect(props.onOpen(baseItem)).toBe(request);
  expect(options.loadPanel).toHaveBeenCalledWith('admin/pages/edit/show/3?locale=en_NZ');
  expect(makeProps({ loadPanel: () => false }).props.onOpen(baseItem)).toBe(false);

  const noQuery = makeProps({ getQueryString: () => '' });
  noQuery.props.onOpen(baseItem);
  expect(noQuery.options.loadPanel).toHaveBeenCalledWith('admin/pages/edit/show/3');
});

test('onOpen reads the open page when clicked and skips it, returning false', () => {
  let currentId = '12';
  const { props, options } = makeProps({ getCurrentId: () => currentId });
  currentId = '3';

  expect(props.onOpen(baseItem)).toBe(false);
  expect(props.onOpen({ id: 4, editUrl: null })).toBe(false);

  expect(options.loadPanel).not.toHaveBeenCalled();
});

// Create a jQuery-like container.
// The `loadPanel()` of this container starts a state change or not, like the legacy `loadPanel()`.
function makePanelContainer({ hasStateChangeStarted = true, request = null } = {}) {
  const handlers = new Set();
  return {
    handlers,
    on: jest.fn((name, handler) => handlers.add(handler)),
    off: jest.fn((name, handler) => handlers.delete(handler)),
    loadPanel: jest.fn(() => {
      if (hasStateChangeStarted) {
        handlers.forEach((handler) => handler());
      }
    }),
    getStateChangeXHR: () => request,
  };
}

test('loadPanelAndReport returns the panel request once a state change starts, true without one, else false', () => {
  const request = { then: () => {} };
  const started = makePanelContainer({ request });
  expect(loadPanelAndReport(started, 'admin/pages/edit/show/3')).toBe(request);
  expect(started.loadPanel).toHaveBeenCalledWith('admin/pages/edit/show/3');
  expect(started.handlers.size).toBe(0);

  expect(loadPanelAndReport(makePanelContainer(), 'admin/pages/edit/show/3')).toBe(true);

  const cancelled = makePanelContainer({ hasStateChangeStarted: false, request });
  expect(loadPanelAndReport(cancelled, 'admin/pages/edit/show/3')).toBe(false);
  expect(cancelled.handlers.size).toBe(0);
});

test('onShowAsList opens the list view URL joined to the base', () => {
  const { props, options } = makeProps();
  props.onShowAsList(baseItem);
  expect(options.showListView).toHaveBeenCalledWith('/admin/pages?ParentID=3');
});

function makeLoginDialogGuard({ frameLimit } = {}) {
  const frames = [];
  let isShown = false;
  const show = jest.fn();
  const guard = createLoginDialogGuard({
    isDialogShown: () => isShown,
    show,
    requestFrame: (callback) => frames.push(callback),
    frameLimit,
  });
  const runFrame = () => frames.shift()();
  return { guard, show, runFrame, setShown: (value) => { isShown = value; } };
}

test('createLoginDialogGuard shows the dialog once for failures before the dialog renders', () => {
  const { guard, show, runFrame } = makeLoginDialogGuard();
  guard();
  runFrame();
  guard();
  guard();
  expect(show).toHaveBeenCalledTimes(1);
});

test('createLoginDialogGuard shows the dialog again after it closes', () => {
  const { guard, show, runFrame, setShown } = makeLoginDialogGuard();
  guard();
  setShown(true);
  runFrame();
  guard();
  setShown(false);
  guard();
  expect(show).toHaveBeenCalledTimes(2);
});

test('createLoginDialogGuard shows the dialog again when it never renders within the frame limit', () => {
  const { guard, show, runFrame } = makeLoginDialogGuard({ frameLimit: 2 });
  guard();
  runFrame();
  runFrame();
  guard();
  expect(show).toHaveBeenCalledTimes(2);
});

test.each([
  ['admin/pages/edit/tree?ParentID=3&Scope=12', 'ParentID=3&Scope=12'],
  ['admin/pages/edit/tree?ParentID=3#top', 'ParentID=3'],
  ['admin/pages/edit/tree', ''],
  [undefined, ''],
])('getLinkQuery returns the query string of %p', (link, query) => {
  expect(getLinkQuery(link)).toBe(query);
});

// Describe menu items as `[id, label]` pairs, with the pairs of a submenu after its label.
function describeMenu(menuItems) {
  return menuItems.map(({ id, label, items }) => (items ? [id, label, describeMenu(items)] : [id, label]));
}

const addChildPair = ['add-child', 'Add new page here'];

const duplicatePair = ['duplicate', 'Duplicate', [
  ['duplicate-page', 'This page only'],
  ['duplicate-with-children', 'This page and subpages'],
]];

test.each([
  ['an editable page', { canEdit: true }, [['edit', 'View']]],
  ['a page to add children to only', { canEdit: false, canAddChildren: true }, [['edit', 'View'], addChildPair]],
  ['a read-only page', { canEdit: false }, [['edit', 'Edit']]],
  ['a page with children', { canEdit: true, hasChildren: true }, [['edit', 'View'], ['show-as-list', 'Show children as list']]],
  ['a page to duplicate', { canEdit: true, canDuplicate: true }, [['edit', 'View'], duplicatePair]],
  ['a read-only page to duplicate', { canEdit: false, canDuplicate: true }, [['edit', 'Edit']]],
  [
    'a page to add children to only and to duplicate',
    { canEdit: false, canAddChildren: true, canDuplicate: true },
    [['edit', 'View'], addChildPair, duplicatePair],
  ],
  [
    'a page with children to add children to and to duplicate',
    { canEdit: true, hasChildren: true, canAddChildren: true, canDuplicate: true },
    [['edit', 'View'], ['show-as-list', 'Show children as list'], addChildPair, duplicatePair],
  ],
  ['a page the member cannot view', { canView: false, canEdit: true, hasChildren: true, canDuplicate: true }, []],
])('getMenuItems returns the items for %s', (description, permissions, expected) => {
  const item = {
    ...baseItem,
    canView: true,
    canAddChildren: false,
    hasChildren: false,
    canDuplicate: false,
    ...permissions,
  };
  expect(describeMenu(makeProps().props.getMenuItems(item, { open: jest.fn() }))).toEqual(expected);
});

test('getMenuItems items open, list and duplicate the item they are selected on', () => {
  const { props, options } = makeProps();
  const item = { ...baseItem, canView: true, canEdit: true, hasChildren: true, canDuplicate: true };
  const open = jest.fn();
  const event = new MouseEvent('click');

  const [editMenuItem, showAsListMenuItem, duplicateMenuItem] = props.getMenuItems(item, { open });
  editMenuItem.onSelect(item, event);
  expect(open).toHaveBeenCalledWith(item, event);
  expect(options.loadPanel).not.toHaveBeenCalled();

  showAsListMenuItem.onSelect(item, event);
  expect(options.showListView).toHaveBeenCalledWith('/admin/pages?ParentID=3');

  const [duplicatePageMenuItem, duplicateWithChildrenMenuItem] = duplicateMenuItem.items;
  duplicatePageMenuItem.onSelect(item, event);
  duplicateWithChildrenMenuItem.onSelect(item, event);
  expect(options.postWrite.mock.calls).toEqual([
    ['admin/pages/duplicate/3'],
    ['admin/pages/duplicatewithchildren/3'],
  ]);
});

test('getMenuItems loads the page types of the item, and a type adds a child page of that type', async () => {
  backend.get.mockResolvedValue({
    json: () => Promise.resolve({
      types: [{ recordClass: 'Page', title: 'Page', iconClasses: 'record-icon font-icon-page class-Page' }],
    }),
  });
  const { props, options } = makeProps();
  const item = { ...baseItem, canView: true, canEdit: true, canAddChildren: true };
  const [, addChildMenuItem] = props.getMenuItems(item, { open: jest.fn() });

  const typeMenuItems = await addChildMenuItem.loadItems();
  expect(backend.get).toHaveBeenCalledWith(
    'admin/pages/tree/children/3/types',
    { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' }
  );
  expect(typeMenuItems).toEqual([{
    id: 'Page',
    label: 'Page',
    iconClassName: 'record-icon font-icon-page class-Page',
    onSelect: expect.any(Function),
  }]);

  typeMenuItems[0].onSelect(item, new MouseEvent('click'));
  expect(options.postWrite.mock.calls).toEqual([[
    'admin/pages/AddForm',
    { action_doAdd: '1', ParentID: '3', RecordType: 'Page', ParentModeField: 'child' },
  ]]);
});

// Create a jQuery-like `ajax` whose request settles when the test calls `settle()`.
// `settle(headers)` succeeds with a response that has those headers. As in jQuery, the callbacks run in the order of
// their registration, and a callback that throws stops the callbacks after it.
function makeAjax() {
  const callbacks = [];
  const request = {};
  const register = (callback) => {
    callbacks.push(callback);
    return request;
  };
  request.done = register;
  request.always = register;
  const settle = (headers = { 'X-ControllerURL': 'admin/pages/edit/show/4' }) => {
    const xhr = { getResponseHeader: (name) => headers[name] || null };
    callbacks.forEach((callback) => callback('<form></form>', 'success', xhr));
  };
  return { ajax: jest.fn(() => request), request, settle };
}

// Create a jQuery-like container that records the class changes of its `.cms-content` element.
function makeWriteContainer({ canNavigate = true } = {}) {
  const classChanges = [];
  const content = { toggleClass: (name, isOn) => classChanges.push([name, isOn]) };
  return {
    classChanges,
    checkCanNavigate: jest.fn(() => canNavigate),
    find: jest.fn(() => content),
    handleAjaxResponse: jest.fn(),
  };
}

test('postWriteRequest posts the security token as Pjax and shows the loading overlay until the request settles', () => {
  const { ajax, request, settle } = makeAjax();
  const container = makeWriteContainer();

  expect(postWriteRequest(container, ajax, 'admin/pages/duplicate/3', 'a+b')).toBe(request);
  expect(ajax.mock.calls).toEqual([[{
    url: 'admin/pages/duplicate/3',
    type: 'POST',
    headers: { 'X-Pjax': 'Content' },
    data: { SecurityID: 'a+b' },
  }]]);
  expect(container.find).toHaveBeenCalledWith('.cms-content');
  expect(container.classChanges).toEqual([['loading', true]]);

  settle();
  expect(container.classChanges).toEqual([['loading', true], ['loading', false]]);
});

test('postWriteRequest sends nothing when the member cancels the unsaved-changes prompt', () => {
  const { ajax } = makeAjax();
  const container = makeWriteContainer({ canNavigate: false });

  expect(postWriteRequest(container, ajax, 'admin/pages/duplicate/3', 'a+b')).toBe(false);
  expect(ajax).not.toHaveBeenCalled();
  expect(container.classChanges).toEqual([]);
});

test('postWriteRequest sends nothing while an earlier write is pending, and sends again after it settles', () => {
  const { ajax, settle } = makeAjax();
  const container = makeWriteContainer();

  postWriteRequest(container, ajax, 'admin/pages/duplicate/3', 'a+b');
  expect(postWriteRequest(makeWriteContainer(), ajax, 'admin/pages/duplicate/4', 'a+b')).toBe(false);
  expect(ajax).toHaveBeenCalledTimes(1);

  settle();
  postWriteRequest(container, ajax, 'admin/pages/duplicate/4', 'a+b');
  expect(ajax).toHaveBeenCalledTimes(2);
  settle();
});

test('postWriteRequest clears the loading overlay and allows a later write when the request throws', () => {
  const container = makeWriteContainer();
  const throwOffline = jest.fn(() => {
    throw new Error('offline');
  });

  expect(() => postWriteRequest(container, throwOffline, 'admin/pages/duplicate/3', 'a+b')).toThrow('offline');
  expect(container.classChanges).toEqual([['loading', true], ['loading', false]]);

  const { ajax, settle } = makeAjax();
  postWriteRequest(container, ajax, 'admin/pages/duplicate/3', 'a+b');
  expect(ajax).toHaveBeenCalledTimes(1);
  settle();
});

test('postWriteRequest allows a later write when showing a response without X-ControllerURL throws', () => {
  const { ajax, settle } = makeAjax();
  const container = makeWriteContainer();
  container.handleAjaxResponse.mockImplementation(() => {
    throw new Error('broken form');
  });

  postWriteRequest(container, ajax, 'admin/pages/AddForm', 'a+b');
  expect(() => settle({})).toThrow('broken form');
  expect(container.classChanges).toEqual([['loading', true], ['loading', false]]);

  const later = makeAjax();
  postWriteRequest(container, later.ajax, 'admin/pages/duplicate/3', 'a+b');
  expect(later.ajax).toHaveBeenCalledTimes(1);
  later.settle();
});

test('postWriteRequest posts the fields with the token, and shows a response without X-ControllerURL', () => {
  const { ajax, settle } = makeAjax();
  const container = makeWriteContainer();

  postWriteRequest(container, ajax, 'admin/pages/AddForm', 'a+b', { ParentID: '3', SecurityID: 'forged' });
  expect(ajax.mock.calls[0][0].data).toEqual({ ParentID: '3', SecurityID: 'a+b' });
  settle({});
  expect(container.handleAjaxResponse).toHaveBeenCalledWith('<form></form>', 'success', expect.anything());

  postWriteRequest(container, ajax, 'admin/pages/duplicate/3', 'a+b');
  settle();
  expect(container.handleAjaxResponse).toHaveBeenCalledTimes(1);
});

test('postMoveRequest posts the move as JSON with the security token in a header', () => {
  const request = {};
  const ajax = jest.fn(() => request);

  const move = { parentId: 2, siblingIds: [5, 3] };
  expect(postMoveRequest(ajax, 'admin/pages/tree/3/move', 'a+b', move)).toBe(request);
  expect(ajax.mock.calls).toEqual([[{
    url: 'admin/pages/tree/3/move',
    type: 'POST',
    contentType: 'application/json',
    dataType: 'json',
    headers: { 'X-SecurityID': 'a+b' },
    data: '{"parentId":2,"siblingIds":[5,3]}',
  }]]);
});

test('onMove posts the parent and the sibling IDs to the move URL of the item, then reloads the tree', async () => {
  let respond;
  const postMove = jest.fn(() => new Promise((resolve) => {
    respond = resolve;
  }));
  const { props, options } = makeProps({ postMove });

  const move = props.onMove({ ...baseItem, parentId: 0 }, { parentId: 7, position: 'inside', targetId: 7, siblingIds: null });
  await Promise.resolve();

  expect(postMove.mock.calls).toEqual([['admin/pages/tree/3/move', { parentId: 7, siblingIds: null }]]);
  expect(options.confirm).not.toHaveBeenCalled();
  expect(options.reload).not.toHaveBeenCalled();

  respond({ id: 3 });
  await move;
  expect(options.reload).toHaveBeenCalledTimes(1);
});

test('onMove rejects and still reloads the tree when the move fails', async () => {
  const failure = { status: 403 };
  const { props, options } = makeProps({ postMove: jest.fn(() => Promise.reject(failure)) });

  await expect(props.onMove({ ...baseItem, parentId: 0 }, { parentId: 0, siblingIds: [3, 4] })).rejects.toBe(failure);

  expect(options.reload).toHaveBeenCalledTimes(1);
  expect(options.setCurrentParentId).not.toHaveBeenCalled();
});

test('onMove sets the ParentID field of the edit form only when the moved page is the open page', async () => {
  const { props, options } = makeProps({ getCurrentId: () => '12' });

  await props.onMove({ ...baseItem, parentId: 0 }, { parentId: 7, siblingIds: [3] });
  expect(options.setCurrentParentId).not.toHaveBeenCalled();

  await props.onMove({ ...baseItem, id: 12, parentId: 0 }, { parentId: 7, siblingIds: [12] });
  expect(options.setCurrentParentId.mock.calls).toEqual([[7]]);
});

test('onMove asks before the home page moves to another parent, and Cancel sends nothing and resolves to false', async () => {
  const { props, options } = makeProps({ confirm: jest.fn(() => Promise.resolve(false)) });

  await expect(props.onMove(homePage, { parentId: 7, siblingIds: [3] })).resolves.toBe(false);

  expect(options.confirm.mock.calls).toEqual([[{
    title: 'Remove your home page?',
    message: 'Warning: This page is the home page. By changing the URL segment visitors will not be able to view it.',
    confirmText: 'Remove',
    confirmColor: 'danger',
  }]]);
  expect(options.postMove).not.toHaveBeenCalled();
  expect(options.reload).not.toHaveBeenCalled();
});

test('onMove moves the home page after the member confirms, and asks nothing for a reorder', async () => {
  const { props, options } = makeProps();

  await props.onMove(homePage, { parentId: 0, siblingIds: [4, 3] });
  expect(options.confirm).not.toHaveBeenCalled();

  await props.onMove(homePage, { parentId: 7, siblingIds: [3] });
  expect(options.confirm).toHaveBeenCalledTimes(1);
  expect(options.postMove).toHaveBeenCalledTimes(2);
});

test('canDrop refuses a parent that the member cannot add children to, and the top level for a page that cannot be root', () => {
  const { props } = makeProps();
  const item = { ...baseItem, canBeRoot: true };
  const parent = { id: 7, canAddChildren: true };
  const lockedParent = { id: 8, canAddChildren: false };
  const childOfParent = { id: 9, parentId: 7 };
  const childOfLockedParent = { id: 10, parentId: 8 };

  expect(props.canDrop(item, { parentId: 7, position: 'inside', targetItem: parent, parentItem: parent })).toBe(true);
  expect(props.canDrop(item, { parentId: 8, position: 'inside', targetItem: lockedParent, parentItem: lockedParent }))
    .toBe(false);
  expect(props.canDrop(item, { parentId: 7, position: 'after', targetItem: childOfParent, parentItem: parent }))
    .toBe(true);
  expect(props.canDrop(item, { parentId: 8, position: 'before', targetItem: childOfLockedParent, parentItem: lockedParent }))
    .toBe(false);
  expect(props.canDrop(item, { parentId: 8, position: 'after', targetItem: childOfLockedParent, parentItem: lockedParent }))
    .toBe(false);
  expect(props.canDrop(item, { parentId: 0, position: 'after', targetItem: lockedParent, parentItem: null })).toBe(true);
  expect(props.canDrop({ ...item, canBeRoot: false }, { parentId: 0, position: 'before', targetItem: parent, parentItem: null }))
    .toBe(false);
  expect(props.canDrop({ ...item, canBeRoot: false }, { parentId: 7, position: 'inside', targetItem: parent, parentItem: parent }))
    .toBe(true);
});

test('canDrop refuses every place for an archived page, as the legacy tree did', () => {
  const { props } = makeProps();
  const parent = { id: 7, canAddChildren: true };
  const archived = { ...baseItem, canBeRoot: true, statusFlags: [{ key: 'archived', text: 'Archived' }] };
  const modified = { ...baseItem, canBeRoot: true, statusFlags: [{ key: 'modified', text: 'Modified' }] };

  expect(props.canDrop(archived, { parentId: 7, position: 'inside', targetItem: parent, parentItem: parent })).toBe(false);
  expect(props.canDrop(archived, { parentId: 0, position: 'after', targetItem: parent, parentItem: null })).toBe(false);
  expect(props.canDrop(modified, { parentId: 7, position: 'inside', targetItem: parent, parentItem: parent })).toBe(true);
});
