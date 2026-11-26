/**
 * This file holds the requests and callbacks that TreeViewEntwine.js passes to `TreeView` as props.
 * `SilverStripe\CMS\Controllers\PageTreeController` serves the requests.
 *
 * Departures from the legacy context menu in client/src/legacy/CMSMain.Tree.js:
 * - The menu sends a duplicate or add request as a POST outside the browser history. The legacy menu sent a GET
 *   through `loadPanel()`.
 * - The menu shows Duplicate only when the member can duplicate the page.
 * - The menu shows "Show children as list" only on a page with children. The legacy menu showed that item on every
 *   page that the member could add children to.
 * - The menu shows "Add new page here" on every page that the member can add children to. The legacy menu showed that
 *   item only on a page with a page type to add.
 * - A page that the member cannot view has no menu.
 * - The first item does nothing on the current page, as a click on the page does.
 *
 * Departures from the legacy drag and drop in admin's client/src/legacy/LeftAndMain.Tree.js and its `canMove()` in
 * client/src/legacy/CMSMain.Tree.js:
 * - The home page prompt shows before the tree changes. The legacy tree moved the row first.
 * - The tree reloads after every move. After a failed move, the toast shows the message from the server, where the
 *   legacy toast showed the HTTP status text.
 */

import backend from 'lib/Backend';
import i18n from 'i18n';
import { joinUrlPaths } from 'lib/urls';

function fetchJson(url, onReauthenticate) {
  // With `X-Requested-With`, an expired session responds 403 with `X-Reauthenticate`, like a jQuery request of the CMS.
  // Without `X-Requested-With`, the response is a redirect to the log-in page.
  return backend.get(url, { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' })
    .then((response) => response.json())
    .catch((error) => {
      // `Backend` rejects with the response in `error.response`.
      if (error.response && error.response.headers.get('X-Reauthenticate')) {
        onReauthenticate();
      }
      throw error;
    });
}

// Load a panel through `container.loadPanel()` and report whether a state change started. The return value is `false`
// when no state change started, for example after the member cancels the unsaved-changes prompt. Otherwise the return
// value is the panel request, or `true` when the state change has no request.
export function loadPanelAndReport(container, url) {
  let hasStateChangeStarted = false;
  const handleBeforeStateChange = () => {
    hasStateChangeStarted = true;
  };
  container.on('beforestatechange', handleBeforeStateChange);
  try {
    container.loadPanel(url);
  } finally {
    container.off('beforestatechange', handleBeforeStateChange);
  }
  if (!hasStateChangeStarted) {
    return false;
  }
  return container.getStateChangeXHR() || true;
}

// Return a function that shows the log-in dialog once, until `isDialogShown()` is true or `frameLimit` frames pass.
export function createLoginDialogGuard({ isDialogShown, show, requestFrame, frameLimit = 60 }) {
  let isPending = false;
  const clearPendingWhenShown = (framesLeft) => {
    if (isDialogShown() || framesLeft === 0) {
      isPending = false;
    } else {
      requestFrame(() => clearPendingWhenShown(framesLeft - 1));
    }
  };
  return () => {
    if (isPending || isDialogShown()) {
      return;
    }
    isPending = true;
    show();
    clearPendingWhenShown(frameLimit);
  };
}

// Return the query string of `link`, without the question mark and the fragment.
export function getLinkQuery(link) {
  const query = String(link || '').split('#')[0].split('?')[1];
  return query || '';
}

// Every mount shares this flag. A second write request before the first one settles would send the same change twice.
let isWritePending = false;

// Post a write request outside the browser history, so Back and Forward cannot send the request again.
// Return the request, or `false` when nothing is sent.
// The `ajaxComplete` handler in admin's client/src/legacy/LeftAndMain.js follows the `X-ControllerURL` of the response.
export function postWriteRequest(container, ajax, url, securityId, fields = {}) {
  if (isWritePending || !container.checkCanNavigate()) {
    return false;
  }
  // Admin's client/src/legacy/LeftAndMain.js shows the loading overlay on `.cms-content.loading`.
  const content = container.find('.cms-content');
  const setWritePending = (isPending) => {
    isWritePending = isPending;
    content.toggleClass('loading', isPending);
  };
  setWritePending(true);
  try {
    return ajax({
      url,
      type: 'POST',
      headers: { 'X-Pjax': 'Content' },
      data: { ...fields, SecurityID: securityId },
    })
      // jQuery skips a callback registered after a `done` callback that throws, so `always` comes first.
      .always(() => setWritePending(false))
      .done((data, status, xhr) => {
        // A form with a failed validation responds with the form and no `X-ControllerURL`.
        if (!xhr.getResponseHeader('X-ControllerURL')) {
          container.handleAjaxResponse(data, status, xhr);
        }
      });
  } catch (error) {
    setWritePending(false);
    throw error;
  }
}

// Post a move to `PageTreeController` as JSON. The token goes in a header because the controller reads no JSON field
// for it. The `ajaxComplete` handler in admin's client/src/legacy/LeftAndMain.js shows the `X-Status` message as a
// toast, and opens the log-in dialog when the session expired.
export function postMoveRequest(ajax, url, securityId, move) {
  return ajax({
    url,
    type: 'POST',
    contentType: 'application/json',
    dataType: 'json',
    headers: { 'X-SecurityID': securityId },
    data: JSON.stringify(move),
  });
}

// Build the callback props of `TreeView`. `endpointUrl` is the URL of `PageTreeController`, and `treeQueryString` is
// the query that `CMSMain::LinkWithSearch()` adds, as the legacy tree URL carried.
export function createCallbackProps({
  endpointUrl,
  treeQueryString,
  duplicateUrl,
  duplicateWithChildrenUrl,
  addFormUrl,
  getCurrentId,
  getQueryString,
  baseUrl,
  loadPanel,
  postWrite,
  postMove,
  confirm,
  reload,
  setCurrentParentId,
  showListView,
  showLoginDialog,
}) {
  const fetchJsonKey = (key, ...urlParts) => {
    const url = joinUrlPaths(endpointUrl, ...urlParts);
    return fetchJson(treeQueryString ? `${url}?${treeQueryString}` : url, showLoginDialog)
      .then((body) => body[key]);
  };

  // Open the item like a legacy tree click: drop the query string of `item.editUrl` and add the current query string.
  // Return the result of `loadPanel()`, or `false` when nothing loads.
  const openItem = (item) => {
    if (!item.editUrl || String(item.id) === String(getCurrentId())) {
      return false;
    }
    const url = item.editUrl.split('?')[0];
    const query = getQueryString().replace(/^\?/, '');
    return loadPanel(query ? `${url}?${query}` : url);
  };
  const showAsList = (item) => {
    showListView(joinUrlPaths(baseUrl, item.listViewUrl));
  };
  const duplicateItem = (item) => postWrite(joinUrlPaths(duplicateUrl, String(item.id)));
  const duplicateItemWithChildren = (item) => postWrite(joinUrlPaths(duplicateWithChildrenUrl, String(item.id)));
  // `CMSMainAddForm` reads these fields. The legacy menu sent the same fields in the query string.
  const addChildItem = (item, recordClass) => postWrite(addFormUrl, {
    action_doAdd: '1',
    ParentID: String(item.id),
    RecordType: recordClass,
    ParentModeField: 'child',
  });
  const fetchChildTypeMenuItems = (item) => fetchJsonKey('types', 'children', String(item.id), 'types')
    .then((types) => types.map((type) => ({
      id: type.recordClass,
      label: type.title,
      iconClassName: type.iconClasses,
      onSelect: () => addChildItem(item, type.recordClass),
    })));

  const getMenuItems = (item, { open }) => {
    if (!item.canView) {
      return [];
    }
    // The legacy tree marks a page as `edit-disabled` when the member can neither edit the page nor add children.
    const isEditDisabled = !item.canEdit && !item.canAddChildren;
    const menuItems = [{
      id: 'edit',
      // The legacy menu shows Edit on an `edit-disabled` page, and View on other pages. This menu keeps the legacy
      // labels.
      label: isEditDisabled ? i18n._t('CMS.EditPage', 'Edit') : i18n._t('CMS.ViewPage', 'View'),
      onSelect: open,
    }];
    if (item.hasChildren) {
      menuItems.push({
        id: 'show-as-list',
        label: i18n._t('CMS.ShowAsList', 'Show children as list'),
        onSelect: showAsList,
      });
    }
    if (item.canAddChildren) {
      menuItems.push({
        id: 'add-child',
        label: i18n._t('CMS.AddSubPage', 'Add new page here'),
        loadItems: () => fetchChildTypeMenuItems(item),
        emptyLabel: i18n._t('CMS.NO_PAGE_TYPES_ALLOWED', 'No page types allowed'),
      });
    }
    // `canDuplicate` matches the permission check of the duplicate actions.
    // The legacy menu also hides Duplicate on an `edit-disabled` page.
    if (item.canDuplicate && !isEditDisabled) {
      menuItems.push({
        id: 'duplicate',
        label: i18n._t('CMS.Duplicate', 'Duplicate'),
        items: [
          {
            id: 'duplicate-page',
            label: i18n._t('CMS.ThisPageOnly', 'This page only'),
            onSelect: duplicateItem,
          },
          {
            id: 'duplicate-with-children',
            label: i18n._t('CMS.ThisPageAndSubpages', 'This page and subpages'),
            onSelect: duplicateItemWithChildren,
          },
        ],
      });
    }
    return menuItems;
  };

  // `SiteTree::updateTreeIconClasses()` gives the home page the `homepage` class.
  const isHomePage = (item) => (item.iconClasses || '').split(/\s+/).includes('homepage');
  const confirmHomePageMove = () => confirm({
    title: i18n._t('CMS.RemoveHomePageWarningTitle', 'Remove your home page?'),
    message: i18n._t(
      'CMS.RemoveHomePageWarningMessage',
      'Warning: This page is the home page. By changing the URL segment visitors will not be able to view it.'
    ),
    confirmText: i18n._t('CMS.RemoveHomePageWarningLabel', 'Remove'),
    confirmColor: 'danger',
  });

  // The server checks the move again and responds with a message when it refuses the move.
  const canDrop = (item, { parentId, parentItem }) => {
    if (item.statusFlags?.some(({ key }) => key === 'archived')) {
      return false;
    }
    if (parentItem && !parentItem.canAddChildren) {
      return false;
    }
    return parentId !== 0 || Boolean(item.canBeRoot);
  };

  // Resolve to `false` after the member cancels the home page prompt, so the tree knows that nothing moved. Resolve
  // after the move. Reject when the move fails.
  const moveItem = async (item, { parentId, siblingIds }) => {
    const isParentChange = Number(parentId) !== Number(item.parentId);
    if (isParentChange && isHomePage(item) && !(await confirmHomePageMove())) {
      return false;
    }
    try {
      await postMove(joinUrlPaths(endpointUrl, String(item.id), 'move'), { parentId, siblingIds });
      // The edit form posts its `ParentID` field on save. A stale value would move the page back.
      if (String(item.id) === String(getCurrentId())) {
        setCurrentParentId(parentId);
      }
      return true;
    } finally {
      reload();
    }
  };

  return {
    fetchChildren: (parentId) => fetchJsonKey('nodes', 'children', String(parentId)),
    fetchPath: (id) => fetchJsonKey('path', String(id)),
    onOpen: openItem,
    onShowAsList: showAsList,
    getMenuItems,
    onMove: moveItem,
    canDrop,
  };
}
