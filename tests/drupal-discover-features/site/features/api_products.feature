Feature: API products
  Scenario: Partner views API products
    Given I am logged in as a partner
    When I visit "/api-products"
    Then the response status code should be 200
