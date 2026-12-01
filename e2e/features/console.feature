Feature: A console command run outside Messenger is measured by its SLO

  # The steps run "bin/console app:billing:close-day" in billing-scheduler through docker exec without a TTY, as
  # cron would; the run is the scheduled-task point "command:app:billing:close-day".
  Scenario: A successful run is a good event
    Given I remember the current metric values
    When billing closes the day
    Then within 30 seconds "symfony_slo_events_total{slo='billing.close_day',objective='availability',result='good'}" grows by at least 1
    And within 30 seconds "symfony_slo_scheduled_task_finished_total{task='command:app:billing:close-day',outcome='success'}" grows by at least 1

  Scenario: A failed run is a bad event
    Given I remember the current metric values
    When billing fails to close the day
    Then within 30 seconds "symfony_slo_events_total{slo='billing.close_day',objective='availability',result='bad'}" grows by at least 1
    And within 30 seconds "symfony_slo_scheduled_task_finished_total{task='command:app:billing:close-day',outcome='error'}" grows by at least 1
