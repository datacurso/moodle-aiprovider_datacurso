@aiprovider @aiprovider_datacurso
Feature: Configure per-plugin credit limits
  In order to control AI credit consumption per plugin
  As an administrator
  I need to enable, set and persist the limits from the settings page of each plugin

  Background:
    Given the following "core_ai > ai providers" exist:
      | provider             | name                  | enabled | licensekey |
      | aiprovider_datacurso | Datacurso AI provider | 1       | testkey123 |
    And I log in as "admin"
    And I visit "/ai/provider/datacurso/admin/report_sections.php?tab=pluginslist"
    And I click on "Settings" "link" in the "Course Creator AI" "table_row"

  Scenario: Enable a plugin limit, set its values and persist them
    When I set the field "creditlimit_enable" to "1"
    And I set the field "creditlimit_limit" to "2000"
    And I set the field "creditlimit_windowvalue" to "2"
    And I set the field "creditlimit_windowunit" to "Hours"
    And I set the field "creditperaction[course_image]" to "1800"
    And I press "Save changes"
    Then I should see "The settings of Course Creator AI have been saved."
    When I click on "Settings" "link" in the "Course Creator AI" "table_row"
    Then the field "creditlimit_limit" matches value "2000"
    And the field "creditlimit_windowvalue" matches value "2"
    And the field "creditperaction[course_image]" matches value "1800"

  Scenario: The server rejects a negative credit limit
    When I set the field "creditlimit_enable" to "1"
    And I set the field "creditlimit_limit" to "-5"
    And I press "Save changes"
    Then I should see "The value must be a positive number."

  @javascript
  Scenario: Disabling the limit hides its dependent fields
    Given I set the field "creditlimit_enable" to "1"
    Then I should see "Credit limit per window"
    When I set the field "creditlimit_enable" to "0"
    Then "creditlimit_limit" "field" should not be visible
    And "creditperaction[course_image]" "field" should not be visible

  Scenario: Only Share Certificate AI has the request limit
    Then I should not see "Request limit"
    When I visit "/ai/provider/datacurso/admin/plugin_settings.php?component=local_socialcert"
    Then I should see "Request limit"
    And I should see "Enable request limit"

  Scenario: The Configuration tab has no form and opens the provider in a new tab
    When I visit "/ai/provider/datacurso/admin/report_sections.php?tab=config"
    Then I should see "The Datacurso AI provider is enabled."
    And I should see "Open the provider settings"
    And "form" "css_element" should not exist in the "[data-region='aiprovider_datacurso/config']" "css_element"

  Scenario: The credit limit of the provider's own actions is set on its settings page of the plugins list
    Given I visit "/ai/provider/datacurso/admin/plugin_settings.php?component=aiprovider_datacurso"
    When I set the field "creditlimit_enable" to "1"
    And I set the field "creditlimit_limit" to "45"
    And I set the field "creditperaction[text]" to "3"
    And I set the field "creditperaction[image]" to "40"
    And I press "Save changes"
    Then I should see "have been saved"
    When I visit "/ai/provider/datacurso/admin/plugin_settings.php?component=aiprovider_datacurso"
    Then the field "creditlimit_limit" matches value "45"
    And the field "creditperaction[text]" matches value "3"
    And the field "creditperaction[image]" matches value "40"

  Scenario: Saving the license key in the provider instance keeps the credit limit of the provider
    Given I visit "/ai/provider/datacurso/admin/plugin_settings.php?component=aiprovider_datacurso"
    And I set the field "creditlimit_enable" to "1"
    And I set the field "creditlimit_limit" to "45"
    And I set the field "creditperaction[image]" to "40"
    And I press "Save changes"
    When I visit "/ai/provider/datacurso/admin/plugin_settings.php?component=aiprovider_datacurso"
    And I click on "Datacurso provider instance" "link"
    Then I should not see "Credit limit per window"
    And I set the field "License key" to "newkey456"
    And I press "Update instance"
    And I should see "Datacurso AI Provider settings"
    And the field "creditlimit_limit" matches value "45"
    And the field "creditperaction[image]" matches value "40"
