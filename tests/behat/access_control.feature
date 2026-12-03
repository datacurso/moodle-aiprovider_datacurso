@aiprovider @aiprovider_datacurso
Feature: Restricted access to the reports page
  In order to protect AI usage data
  As the platform
  I must expose the reports navigation link and page only to users with the view-reports permission

  Background:
    Given the following "users" exist:
      | username | firstname | lastname | email                |
      | manager  | Meg       | Manager  | manager@example.com  |
      | teacher  | Tom       | Teacher  | teacher@example.com  |
    And the following "system role assigns" exist:
      | user    | role    | contextlevel |
      | manager | manager | System       |

  Scenario: A user with the permission can reach the reports page
    Given I log in as "manager"
    When I visit "/ai/provider/datacurso/admin/report_sections.php"
    Then I should see "Credits consumption history"
    And I should see "General report"

  Scenario: A user without the permission is denied the reports page
    Given I log in as "teacher"
    When I visit "/ai/provider/datacurso/admin/report_sections.php"
    Then I should see "Sorry, but you do not currently have permissions to do that"
    And "Datacurso AI Provider" "link" should not exist

  Scenario: A user with the manage-configuration permission but without site configuration manages the credit limit of the provider
    Given the following "core_ai > ai providers" exist:
      | provider             | name                  | enabled | licensekey |
      | aiprovider_datacurso | Datacurso AI provider | 1       | testkey123 |
    And the following "permission overrides" exist:
      | capability                        | permission | role    | contextlevel | reference |
      | aiprovider/datacurso:manageconfig | Allow      | manager | System       |           |
    And I log in as "manager"
    When I visit "/ai/provider/datacurso/admin/plugin_settings.php?component=aiprovider_datacurso"
    Then I should see "Credit limit"
    And "License key" "field" should not exist
    And I should not see "testkey123"
    And I press "Save changes"
    And I should see "have been saved"

  Scenario: A user with the manage-configuration permission but without site configuration cannot open the provider instance
    Given the following "core_ai > ai providers" exist:
      | provider             | name                  | enabled | licensekey |
      | aiprovider_datacurso | Datacurso AI provider | 1       | testkey123 |
    And the following "permission overrides" exist:
      | capability                        | permission | role    | contextlevel | reference |
      | aiprovider/datacurso:manageconfig | Allow      | manager | System       |           |
    And I log in as "manager"
    And I visit "/ai/provider/datacurso/admin/plugin_settings.php?component=aiprovider_datacurso"
    When I click on "Datacurso provider instance" "link"
    Then I should see "Sorry, but you do not currently have permissions to do that"
    And I should not see "testkey123"

  Scenario: A user with only the view-reports permission cannot open the settings of the provider
    Given I log in as "manager"
    When I visit "/ai/provider/datacurso/admin/plugin_settings.php?component=aiprovider_datacurso"
    Then I should see "Sorry, but you do not currently have permissions to do that"
