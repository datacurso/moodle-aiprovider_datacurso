@aiprovider @aiprovider_datacurso @MDL-E2E-001
Feature: Configure the credit limit and the request limit of a plugin
  In order to control AI consumption per plugin
  As an administrator
  I need to set and persist the credit limit and the request limit on the settings page of each plugin

  Background:
    Given I log in as "admin"
    And I visit "/ai/provider/datacurso/admin/plugin_settings.php?component=local_coursegen"

  Scenario: Enable the credit limit, set its values and persist them
    When I set the field "creditlimit_enable" to "1"
    And I set the field "creditlimit_limit" to "2000"
    And I set the field "creditlimit_windowvalue" to "2"
    And I set the field "creditlimit_windowunit" to "hours"
    And I set the field "creditperaction[course_image]" to "1800"
    And I press "Save changes"
    Then I should see "have been saved"
    When I visit "/ai/provider/datacurso/admin/plugin_settings.php?component=local_coursegen"
    Then the field "creditlimit_limit" matches value "2000"
    And the field "creditlimit_windowvalue" matches value "2"
    And the field "creditperaction[course_image]" matches value "1800"

  Scenario: Enable the request limit of Share Certificate AI, set its values and persist them
    Given I visit "/ai/provider/datacurso/admin/plugin_settings.php?component=local_socialcert"
    When I set the field "requestlimit_enable" to "1"
    And I set the field "requestlimit_limit" to "3"
    And I set the field "requestlimit_windowvalue" to "2"
    And I set the field "requestlimit_windowunit" to "days"
    And I press "Save changes"
    Then I should see "have been saved"
    When I visit "/ai/provider/datacurso/admin/plugin_settings.php?component=local_socialcert"
    Then the field "requestlimit_limit" matches value "3"
    And the field "requestlimit_windowvalue" matches value "2"
    And the field "requestlimit_windowunit" matches value "Days"

  Scenario: The request limit must be at least 1
    Given I visit "/ai/provider/datacurso/admin/plugin_settings.php?component=local_socialcert"
    When I set the field "requestlimit_enable" to "1"
    And I set the field "requestlimit_limit" to "0"
    And I press "Save changes"
    Then I should see "The value must be a positive number."

  Scenario: The settings page of a plugin does not ask for the license key
    Then I should not see "License key"

  Scenario: Only Share Certificate AI has a request limit
    Then I should not see "Request limit"
    And I should see "Credit limit"

  @javascript
  Scenario: Disabling a limit hides its dependent fields
    Given I visit "/ai/provider/datacurso/admin/plugin_settings.php?component=local_socialcert"
    And I set the field "creditlimit_enable" to "1"
    And I set the field "requestlimit_enable" to "1"
    Then "creditlimit_limit" "field" should be visible
    And "requestlimit_limit" "field" should be visible
    When I set the field "creditlimit_enable" to "0"
    And I set the field "requestlimit_enable" to "0"
    Then "creditlimit_limit" "field" should not be visible
    And "requestlimit_limit" "field" should not be visible

  Scenario: The provider settings page only holds the license key
    When I visit "/admin/settings.php?section=aiprovider_datacurso"
    Then I should see "License key"
    And I should not see "Credit limit"
    And I should not see "Request limit"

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
