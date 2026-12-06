Feature: Value objects
  An order takes optional blocks typed with the msstc4php value objects: currency, invoice type code, buyer (with a
  postal and an electronic address), items and payment (also a USDT payout address).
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

  Scenario: A postal address is shown to the sender and only masked afterwards
    When I create an order for a buyer in "DE" at "Musterstraße 1" in "12345" "Musterstadt"
    Then the response status is 201
    And the order shows the postal address with the line "Musterstraße 1" and the postal code "12345"
    And looking the order up shows the postal address only as "***, Musterstadt, 12***, DE"
    And looking the order up does not show "Musterstra"
    And looking the order up does not show "12345"

  Scenario: A postal code of another country is rejected without being echoed
    When I create an order for a buyer in "DE" at "Musterstraße 1" in "EC1A 1BB" "Musterstadt"
    Then the response status is 422
    And the violation is on "buyer.address.postalCode"
    And the response does not contain "EC1A"
    And the response does not contain "Musterstra"

  Scenario: An electronic address and an invoice type code make the round trip
    When I create an order for a buyer with electronic address "em:buyer@example.com" and invoice type code "381"
    Then the response status is 201
    And the order shows the electronic address "EM:buyer@example.com" and invoice type code "381"
    And looking the order up shows the electronic address as "EM:***"
    And looking the order up does not show "buyer@example.com"

  Scenario: A USDT payout on Tron is paid
    When I create an order for 5000 paid in USDT on "tron" to "TA5DvvvmYbS75o3DKtgy2ATAGVHhpFkRLe"
    Then the response status is 201
    And the order becomes "paid" within 15 seconds
    And the order shows the USDT payout on "tron" to "TA5DvvvmYbS75o3DKtgy2ATAGVHhpFkRLe"

  Scenario: A USDT payout on Ethereum is paid and its address comes back in EIP-55 case
    When I create an order for 5000 paid in USDT on "ethereum" to "0x0123456789abcdef0123456789abcdef01234567"
    Then the response status is 201
    And the order becomes "paid" within 15 seconds
    And the order shows the USDT payout on "ethereum" to "0x0123456789abcDEF0123456789abCDef01234567"

  Scenario: An address of another network is rejected without being echoed
    When I create an order for 5000 paid in USDT on "tron" to "0x0123456789abcdef0123456789abcdef01234567"
    Then the response status is 422
    And the violation is on "payment.usdt.address"
    And the response does not contain "0123456789abcdef0123456789abcdef01234567"
