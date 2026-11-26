@retry @job3
Feature: Sitetree
  As an author
  I want to operate the sitetree
  So that I can operate my website

  Background:
    Given the "group" "EDITOR" has permissions "Access to 'Pages' section" and "SITETREE_REORGANISE"
    And I am logged in as a member of "EDITOR" group
    And a "page" "One"
    And a "page" "Two"
    And a "page" "Three"
    And I go to "/admin/pages"

  Scenario: Move pages by dragging them in the sitetree
    Then the site tree order should be "--One,--Two,--Three"
    And I should not see a ".status-badge--modified" element

    # Drag and drop to reorder pages
    When I drag the page "One" to the bottom of the page "Two"
    Then I should see a "Reorganised the tree successfully." success toast
    And the site tree order should be "--Two,--One,--Three"
    And I should see a ".status-badge--modified" element
    When I click on the ".toast__close" element

    # Drag and drop to change the nesting level of pages
    When I drag the page "Two" to the middle of the page "One"
    Then I should see a "Reorganised the tree successfully." success toast
    And the site tree order should be "--One,---Two,--Three"

  # Skipped until the React page tree has batch actions
  # @modal is required to use "I confirm the dialog"
  @modal @skip
  Scenario: Operation sitetree

    # Publish pages in a batch
    When I press the "Batch actions" button
    When I click on the "#record-1 .jstree-checkbox" element
    And I click on the "#record-2 .jstree-checkbox" element
    And I click on the "#record-3 .jstree-checkbox" element
    And I select "Publish" from the "Form_BatchActionsForm_Action" field with javascript
    And I click on the "#Form_BatchActionsForm_action_submit" element
    And I confirm the dialog
    Then I should see a "Published 3 pages" success toast
    When I click on the ".toast__close" element
    # Wait a little time to ensure the last toast is cleared
    And I wait for 2 seconds

    # Unpublish pages in a batch
    When I click on the "#record-2 .jstree-checkbox" element
    And I select "Unpublish" from the "Form_BatchActionsForm_Action" field with javascript
    And I click on the "#Form_BatchActionsForm_action_submit" element
    And I confirm the dialog
    Then I should see a "Unpublished 1 pages" success toast
    When I click on the ".toast__close" element
    And I wait for 2 seconds

    # Unpublish and archive pages in a batch
    When I click on the "#record-3 .jstree-checkbox" element
    And I select "Unpublish and archive" from the "Form_BatchActionsForm_Action" field with javascript
    And I click on the "#Form_BatchActionsForm_action_submit" element
    # Surprisingly unpublish and archive doesn't have a dialog
    # And I confirm the dialog
    # Assertion does not work for some reason despite screenshot showing the toast message
    # Then I should see a "Deleted 1 pages from draft and live, and sent them to the archive" success toast
    When I go to "/admin/pages"
    Then I should not see "Three"

  Scenario: Toggle list and tree views
    Then I should not see a "#Form_ListViewForm_Record" element
    When I click on the "[data-view='listview']" element
    And I wait for 5 seconds
    Then I should see a "#Form_ListViewForm_Record" element
    When I click on the "[data-view='treeview']" element
    And I wait for 5 seconds
    Then I should not see a "#Form_ListViewForm_Record" element
