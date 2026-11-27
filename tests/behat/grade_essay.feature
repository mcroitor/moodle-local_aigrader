@local @local_essay_ai_grader @javascript
Feature: Grade student essay with AI assistant
  In order to draft constructive essay feedback efficiently while keeping grading under human control
  As a teacher
  I need to request an AI draft comment and advisory score without auto-filling the student's mark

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
      | questioncategory | qtype | name      | template | questiontext                       | defaultmark |
      | Test questions   | essay | Essay 001 | editor   | Discuss the benefits of solar energy. | 10          |
    And the following "activities" exist:
      | activity | name   | course | idnumber |
      | quiz     | Quiz 1 | C1     | quiz1    |
    And quiz "Quiz 1" contains the following questions:
      | question  | page |
      | Essay 001 | 1    |
    And the following "core_ai > ai providers" exist:
      | provider          | name            | enabled | apikey | orgid |
      | aiprovider_openai | Test AI Provider| 1       | 123    | abc   |
    And user "student1" has attempted "Quiz 1" with responses:
      | slot | response                                           |
      | 1    | Solar energy reduces greenhouse gas emissions.     |

  Scenario: Teacher sees Grade with AI button and mark field remains blank after drafting
    When I am on the "Quiz 1" "mod_quiz > Manual grading report" page logged in as "teacher1"
    And I follow "Also show questions that have been graded automatically"
    And I follow "grade" in the "Essay 001" "table_row"
    Then "Grade with AI" "button" should be visible
    And "Awaiting Review" "text" should be visible
    When I click on "Grade with AI" "button"
    Then I should see "AI suggested score"
    And the field with xpath "//input[contains(@name, '_-mark')]" matches value ""

  Scenario: Student does not see Grade with AI controls when reviewing attempt
    When I am on the "Quiz 1" "mod_quiz > View" page logged in as "student1"
    And I follow "Review"
    Then "Grade with AI" "button" should not exist
