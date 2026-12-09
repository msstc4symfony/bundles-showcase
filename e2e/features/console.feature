Feature: A console command run outside Messenger is measured by its SLO

  Scenario: A successful run is a good event
    Given I remember the current metric values
    When billing closes the day
    Then within 30 seconds "symfony_slo_events_total{slo='billing.close_day',objective='availability',result='good'}" grows by at least 1
    And within 30 seconds "symfony_slo_scheduled_task_finished_total{task='command:app:billing:close-day',outcome='success'}" grows by at least 1
    And within 30 seconds the scheduled task "command:app:billing:close-day" started at most 120 seconds ago

  Scenario: A failed run is a bad event
    Given I remember the current metric values
    When billing fails to close the day
    Then within 30 seconds "symfony_slo_events_total{slo='billing.close_day',objective='availability',result='bad'}" grows by at least 1
    And within 30 seconds "symfony_slo_scheduled_task_finished_total{task='command:app:billing:close-day',outcome='error'}" grows by at least 1
