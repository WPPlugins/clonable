<?php

namespace Clonable\Objects;

class CircuitBreaker
{
    private const TIME_WINDOW = 60;
    private const FAILURE_RATE_THRESHOLD = 5;
    private const SUCCESS_RATE_THRESHOLD = 5;

    private $success_count = 0;
    private $fail_count = 0;

    public function __construct()
    {
        $this->success_count = get_option("clonable-circuit-breaker-success-count", 0);
        $this->fail_count = get_option("clonable-circuit-breaker-fail-count", 0);
    }

    /**
     * Return true if the circuit breaker is open.
     * @return bool
     */
    public function isOpen()
    {
        return get_Transient("clonable-circuit-breaker-open") !== false;
    }

    /**
     * Handles the circuit breaker logic based on the success parameter.
     * This will handle the different states for the circuit breaker.
     *
     * @param $is_successful bool
     * @return void
     */
    public function handle($is_successful)
    {
        if ($this->isOpen()) {
            return; // if the circuit breaker is open, do not handle.
        }

        if ($is_successful) {
            update_option('clonable-circuit-breaker-success-count', ++$this->success_count);
        } else {
            update_option('clonable-circuit-breaker-fail-count', ++$this->fail_count);
        }

        if ($this->fail_count >= self::FAILURE_RATE_THRESHOLD) {
            if (!$is_successful) {
                update_option('clonable-circuit-breaker-success-count', 0);
                set_transient('clonable-circuit-breaker-open', true, self::TIME_WINDOW);
            } elseif ($this->success_count >= self::SUCCESS_RATE_THRESHOLD) {
                update_option('clonable-circuit-breaker-success-count', false);
                update_option('clonable-circuit-breaker-fail-count', 0);
            }
        }
    }

    /**
     * Prints the debug information for the circuit breaker.
     * @return void
     */
    public function debug()
    {
        echo "<p style='max-width: 50vw'>The circuit breaker is implemented as a performance measure for the subfolder 
communication between your site and Clonable. The circuit breaker checks for consecutive errors, if more than five 
consecutive occur, the circuit breaker will activate and stop the communication with Clonable to save on performance.
The first lockout will stay in place for 60 seconds. After sixty seconds, Clonable will check for five consecutive
 successful requests. After five successful requests, the circuit breaker will deactivate, and the clone will be reachable.</p>";
        echo "<p>Circuit breaker active: <strong>" . ($this->isOpen() ? 'true' : 'false') . "</strong></p>";
        echo "<p>Consecutive failures: <strong>" . $this->fail_count . "</strong></p>";
        echo "<p>Consecutive successes: <strong>" . $this->success_count . "</strong></p>";
    }
}