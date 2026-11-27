@local @local_essay_ai_grader @javascript
Feature: Suggest grading rubric for Essay question
  In order to create clear grading instructions quickly
  As a teacher
  I need a Suggest Rubric button in the Essay question editing form that populates graderinfo

  Background:
    Given the following "users" exist:
      | username | firstname | lastname | email                |
      | teacher1 | Terry     | Teacher  | teacher1@example.com |
      | student1 | Sam       | Student  | student1@example.com |
    And the following "courses" exist:
      | fullname | shortname | category |
      | Course 1 | C1        | 0        |
    And the following "course enrolments" exist:
      | user     | course | role           |
      | teacher1 | C1     | editingteacher |
      | student1 | C1     | student        |
    And the following "question categories" exist:
      | contextlevel | reference | name           |
      | Course       | C1        | Test questions |
    And the following "questions" exist:
      | questioncategory | qtype | name      | template | questiontext                          | defaultmark |
      | Test questions   | essay | Essay 001 | editor   | Evaluate the causes of urbanization.  | 10          |
    And the following "core_ai > ai providers" exist:
      | provider          | name             | enabled | apikey | orgid |
      | aiprovider_openai | Test AI Provider | 1       | 123    | abc   |

  Scenario: Teacher sees Suggest Rubric button when editing an Essay question
    When I am on the "Course 1" "core_question > course question bank" page logged in as "teacher1"
    And I choose "Edit question" action for "Essay 001" in the question bank
    And I expand all fieldsets
    Then "Suggest Rubric" "button" should be visible
    When I click on "Suggest Rubric" "button"
    Then the "Information for graders" field should not match value ""
