@aiprovider @aiprovider_datacurso @MDL-E2E-004
Feature: Datacurso plugins list tab
  In order to know which suite plugins are installed and switch them, and the provider itself, on or off
  As an administrator
  I need the plugins list to show each plugin, its install status, an "Enabled" switch and a link to its settings

  Background:
    Given I log in as "admin"
    And I visit "/ai/provider/datacurso/admin/report_sections.php?tab=pluginslist"

  Scenario: The provider and the nine suite plugins are listed with their switch and moodle.org link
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
    And "Forum AI link" "link" should exist in the "Forum AI" "table_row"
    And "Settings" "link" should exist in the "Forum AI" "table_row"
    And I should not see "https://moodle.org/plugins/local_forum_ai"

  @javascript
  Scenario: Disable and enable a suite plugin from its switch without leaving the tab
    Given the following config values are set as admin:
      | version | 2026010100 | local_forum_ai |
    And I reload the page
    When I toggle the "Disable Forum AI" admin switch "off"
    Then I should see "Forum AI disabled."
    And I reload the page
    And "Enable Forum AI" "checkbox" should exist in the "Forum AI" "table_row"
    And I toggle the "Enable Forum AI" admin switch "on"
    And I should see "Forum AI enabled."
    And I reload the page
    And "Disable Forum AI" "checkbox" should exist in the "Forum AI" "table_row"

  Scenario: Disable and enable a suite plugin from its settings page
    Given the following config values are set as admin:
      | version | 2026010100 | local_forum_ai |
    When I visit "/ai/provider/datacurso/admin/plugin_settings.php?component=local_forum_ai"
    Then I should see "Forum AI settings"
    And I set the field "Enabled" to "0"
    And I press "Save changes"
    And I should see "The settings of Forum AI have been saved."
    And "Enable Forum AI" "checkbox" should exist in the "Forum AI" "table_row"
    And I visit "/ai/provider/datacurso/admin/plugin_settings.php?component=local_forum_ai"
    And I set the field "Enabled" to "1"
    And I press "Save changes"
    And "Disable Forum AI" "checkbox" should exist in the "Forum AI" "table_row"

  Scenario: Cancelling the settings page returns to the plugins list without changes
    Given the following config values are set as admin:
      | version | 2026010100 | local_forum_ai |
    When I visit "/ai/provider/datacurso/admin/plugin_settings.php?component=local_forum_ai"
    And I set the field "Enabled" to "0"
    And I press "Cancel"
    Then "Disable Forum AI" "checkbox" should exist in the "Forum AI" "table_row"

  Scenario: On the site scope the provider is the first row, installed, disabled by default and with its settings link
    Then "Datacurso AI Provider" "text" should appear before "Course Creator AI" "text"
    And "Enable Datacurso AI Provider" "checkbox" should exist in the "Datacurso AI Provider" "table_row"
    And "Settings" "link" should exist in the "Datacurso AI Provider" "table_row"
    And "Datacurso AI Provider link" "link" should exist in the "Datacurso AI Provider" "table_row"

  @javascript
  Scenario: On the site scope the provider switch enables and disables the core AI provider without leaving the tab
    When I toggle the "Enable Datacurso AI Provider" admin switch "on"
    Then I should see "Datacurso AI Provider enabled."
    And I reload the page
    And "Disable Datacurso AI Provider" "checkbox" should exist in the "Datacurso AI Provider" "table_row"
    And I toggle the "Disable Datacurso AI Provider" admin switch "off"
    And I should see "Datacurso AI Provider disabled."
    And I reload the page
    And "Enable Datacurso AI Provider" "checkbox" should exist in the "Datacurso AI Provider" "table_row"

  Scenario: On the site scope the settings page of the provider holds only its credit limit
    When I click on "Settings" "link" in the "Datacurso AI Provider" "table_row"
    Then I should see "Datacurso AI Provider settings"
    And I should see "Credit limit"
    And I should not see "License key"
    And I should not see "Request limit"
    And "Enabled" "field" should not exist
    And I press "Save changes"
    And I should see "The settings of Datacurso AI Provider have been saved."
    And I visit "/admin/settings.php?section=aiprovider_datacurso"
    And I should see "License key"

  @javascript
  Scenario: On a tenant scope the provider row links to the tenant configuration page
    Given the following config values are set as admin:
      | enabled | 1 | aiprovider_datacurso |
    When I set the field "Scope" to "Current tenant"
    Then "Disable Datacurso AI Provider" "checkbox" should exist in the "Datacurso AI Provider" "table_row"
    And I click on "Settings" "link" in the "Datacurso AI Provider" "table_row"
    And I should see "License key"
    And I should see "Credit limit"

  @javascript
  Scenario: On a tenant scope the provider row offers no switch while the provider is disabled for the whole site
    When I set the field "Scope" to "Current tenant"
    Then "Enable Datacurso AI Provider" "checkbox" should not exist in the "Datacurso AI Provider" "table_row"
    And I should see "Disabled for the whole site" in the "Datacurso AI Provider" "table_row"
