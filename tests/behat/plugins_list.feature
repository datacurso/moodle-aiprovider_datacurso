@aiprovider @aiprovider_datacurso
Feature: Datacurso plugins list tab
  In order to know which suite plugins are installed and switch them, and the provider itself, on or off
  As an administrator
  I need the plugins list to show each plugin, its install status, an "Enabled" switch and a link to its settings

  Background:
    Given I log in as "admin"
    And I visit "/ai/provider/datacurso/admin/report_sections.php?tab=pluginslist"

  Scenario: The provider and the nine suite plugins are listed with their switch, settings and moodle.org link
    Then I should see "Datacurso AI Provider"
    And I should see "Course Creator AI"
    And I should see "Ranking Activities AI"
    And I should see "Forum AI"
    And I should see "Assign AI"
    And I should see "Tutor AI"
    And I should see "Share Certificate AI"
    And I should see "Student Life Story AI"
    And I should see "SmartRules AI"
    And I should see "Jedomi"
    And I should see "Enabled"
    And "Disable Forum AI" "checkbox" should exist in the "Forum AI" "table_row"
    And "Settings" "link" should exist in the "Forum AI" "table_row"
    And "Settings" "link" should exist in the "Jedomi" "table_row"
    And "Jedomi link" "link" should exist in the "Jedomi" "table_row"
    And I should not see "https://moodle.org/plugins/local_jedomi"

  @javascript
  Scenario: Disable and enable a suite plugin from its switch without leaving the tab
    When I toggle the "Disable Forum AI" admin switch "off"
    Then I should see "Forum AI disabled."
    And I reload the page
    And "Enable Forum AI" "checkbox" should exist in the "Forum AI" "table_row"
    And I toggle the "Enable Forum AI" admin switch "on"
    And I should see "Forum AI enabled."
    And I reload the page
    And "Disable Forum AI" "checkbox" should exist in the "Forum AI" "table_row"

  Scenario: Disable and enable a suite plugin from its settings page
    When I click on "Settings" "link" in the "Jedomi" "table_row"
    Then I should see "Jedomi settings"
    And I set the field "Enabled" to "0"
    And I press "Save changes"
    And I should see "The settings of Jedomi have been saved."
    And "Enable Jedomi" "checkbox" should exist in the "Jedomi" "table_row"
    And I click on "Settings" "link" in the "Jedomi" "table_row"
    And I set the field "Enabled" to "1"
    And I press "Save changes"
    And "Disable Jedomi" "checkbox" should exist in the "Jedomi" "table_row"

  Scenario: Cancelling the settings page returns to the plugins list without changes
    When I click on "Settings" "link" in the "Jedomi" "table_row"
    And I set the field "Enabled" to "0"
    And I press "Cancel"
    Then "Disable Jedomi" "checkbox" should exist in the "Jedomi" "table_row"

  Scenario: The provider is the first row, installed and, without an instance, disabled and without a switch
    Then "Datacurso AI Provider" "table_row" should appear before "Course Creator AI" "table_row"
    And "Yes" "text" should exist in the "Datacurso AI Provider" "table_row"
    And "Enable Datacurso AI Provider" "checkbox" should not exist
    And "Settings" "link" should exist in the "Datacurso AI Provider" "table_row"
    And "Datacurso AI Provider link" "link" should exist in the "Datacurso AI Provider" "table_row"
    And I click on "Settings" "link" in the "Datacurso AI Provider" "table_row"
    And I should see "Datacurso AI Provider settings"
    And I should see "there is none enabled"
    And "creditlimit_limit" "field" should not exist
    And "Site administration > AI > AI providers" "link" should exist

  Scenario: The settings page of the provider holds only its credit limit and links to its instance for the license key
    Given the following "core_ai > ai providers" exist:
      | provider             | name                  | enabled | licensekey |
      | aiprovider_datacurso | Datacurso AI provider | 1       | testkey123 |
    And I reload the page
    When I click on "Settings" "link" in the "Datacurso AI Provider" "table_row"
    Then I should see "Datacurso AI Provider settings"
    And I should see "Credit limit"
    And "creditlimit_limit" "field" should exist
    And "License key" "field" should not exist
    And "Enabled" "field" should not exist
    And I should not see "Request limit"
    And I press "Save changes"
    And I should see "The settings of Datacurso AI Provider have been saved."
    And I click on "Settings" "link" in the "Datacurso AI Provider" "table_row"
    And I click on "Datacurso provider instance" "link"
    And the field "License key" matches value "testkey123"
    And I press "Cancel"
    And I should see "Datacurso AI Provider settings"

  @javascript
  Scenario: Enable and disable the provider instance from its switch without leaving the tab
    Given the following "core_ai > ai providers" exist:
      | provider             | name                  | enabled | licensekey |
      | aiprovider_datacurso | Datacurso AI provider | 0       | testkey123 |
    And I reload the page
    When I toggle the "Enable Datacurso AI Provider" admin switch "on"
    Then I should see "Datacurso AI Provider enabled."
    And I reload the page
    And "Disable Datacurso AI Provider" "checkbox" should exist in the "Datacurso AI Provider" "table_row"
    And I toggle the "Disable Datacurso AI Provider" admin switch "off"
    And I should see "Datacurso AI Provider disabled."
    And I reload the page
    And "Enable Datacurso AI Provider" "checkbox" should exist in the "Datacurso AI Provider" "table_row"
