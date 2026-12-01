Feature: Value objects
  An order takes optional blocks typed with the msstc4php value objects: currency, buyer, items and payment.
  orders validates them through vo-base-bundle, stores them with its Doctrine types, sends them to billing over AMQP
  and indexes their canonical form; the gateway proxies the lookup by VAT number.

  Scenario: An order with a buyer, items and a bank account makes the round trip through billing
    When I create an order for 1999 "PLN" with a buyer, two items and a bank account
    Then the response status is 201
    And the order shows the buyer, the items and the bank account in canonical form
    And the order becomes "paid" within 15 seconds
    And the paid order carries a creditor reference

  Scenario: An invalid VAT number is rejected without being echoed
    When I create an order for a buyer with VAT number "DE12345"
    Then the response status is 422
    And the violation is on "buyer.vatNumber"
    And the response does not contain "DE12345"

  Scenario: Orders are found by the buyer's VAT number through the gateway
    When I create an order for a buyer with a VAT number of this run
    Then the response status is 201
    When I look up the orders of that VAT number
    Then the response status is 200
    And the orders found are the order I created

  Scenario: An invalid VAT number in the path is not found and not echoed
    When I look up the orders of VAT number "XX12345"
    Then the response status is 404
    And the response does not contain "XX12345"

  Scenario: A card number never appears in clear
    When I create an order for 5000 paid by card "4111 1111 1111 1111"
    Then the response status is 201
    And the response does not contain "4111111111111111"
    And the response does not contain "4111 1111 1111 1111"
    And the order shows the card as "411111******1111"
    And the order becomes "paid" within 15 seconds
    And looking the order up does not show "4111111111111111"

  Scenario: Russian bank details with a valid control key are paid and the account is shown masked
    When I create an order for 5000 paid by Russian account "40702810138250123017" with BIK "044525225"
    Then the response status is 201
    And the response does not contain "40702810138250123017"
    And the order shows the Russian account as "40**************3017" with BIK "044525225"
    And the order becomes "paid" within 15 seconds
    And looking the order up does not show "40702810138250123017"

  Scenario: Russian bank details with a wrong control key are declined
    When I create an order for 5000 paid by Russian account "40702810238250123017" with BIK "044525225"
    Then the response status is 201
    And the order becomes "declined" within 15 seconds
    And looking the order up does not show "40702810238250123017"

  Scenario: A treasury account is not declined for its control key
    When I create an order for 5000 paid by Russian account "03100643000000017300" with BIK "044525225"
    Then the response status is 201
    And the order becomes "paid" within 15 seconds

  Scenario: An invalid Russian account number is rejected without being echoed
    When I create an order for 5000 paid by Russian account "4070281013825012301" with BIK "044525225"
    Then the response status is 422
    And the violation is on "payment.ruAccount"
    And the response does not contain "4070281013825012301"
