<?php
// This file is part of Moodle - https://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// Moodle is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle.  If not, see <https://www.gnu.org/licenses/>.

namespace enrol_arlo\local\job;

use enrol_arlo\local\client;
use enrol_arlo\local\persistent\registration_persistent;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;

/**
 * Tests pushing a single registration outcome to Arlo.
 *
 * @package   enrol_arlo
 * @copyright 2026 Moodle US
 * @license   https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class outcomes_job_test extends \advanced_testcase {
    /** @var registration_persistent Registration of a learner who completed the course. */
    private registration_persistent $registration;

    /** @var \stdClass Data passed to the push. */
    private \stdClass $registrationinfo;

    protected function setUp(): void {
        global $CFG;
        require_once("{$CFG->dirroot}/enrol/arlo/lib.php");
        require_once("{$CFG->libdir}/completionlib.php");
        parent::setUp();
        $this->resetAfterTest();

        $generator = $this->getDataGenerator()->get_plugin_generator('enrol_arlo');
        $generator->enable_plugin();
        $generator->setup_plugin();
        $course = $this->getDataGenerator()->create_course(['enablecompletion' => 1]);
        $user = $this->getDataGenerator()->create_user();
        $event = $generator->create_event($generator->create_event_template());
        $instance = $generator->create_event_enrolment_instance($course, $event);
        $contact = $generator->create_contact((object) ['userid' => $user->id]);
        $this->registration = $generator->create_event_registration($contact, $event, $instance);
        $this->registration->set('updatesource', 1)->save();
        $this->getDataGenerator()->enrol_user($user->id, $course->id, 'student', 'arlo');
        (new \completion_completion(['course' => $course->id, 'userid' => $user->id]))->mark_complete();
        $this->registrationinfo = (object) ['id' => $this->registration->get('id'), 'courseid' => $course->id];
    }

    protected function tearDown(): void {
        client::set_test_handler(null);
        parent::tearDown();
    }

    /**
     * Queue the Arlo responses of one push: the registration, then the PATCH result.
     *
     * @param int $status PATCH response status.
     * @param callable|null $duringpush Runs while the PATCH is in flight.
     */
    private function mock_push(int $status, ?callable $duringpush = null): void {
        $xml = '<Registration><RegistrationID>' . $this->registration->get('sourceid') . '</RegistrationID>' .
            '<UniqueIdentifier>' . $this->registration->get('sourceguid') . '</UniqueIdentifier></Registration>';
        $patch = function () use ($status, $duringpush) {
            if ($duringpush) {
                $duringpush();
            }
            return new Response($status);
        };
        $responses = [new Response(200, ['Content-Type' => 'application/xml'], $xml), $patch];
        client::set_test_handler(HandlerStack::create(new MockHandler($responses)));
    }

    /**
     * A successful push clears the flag and records when it was pushed.
     *
     * @covers \enrol_arlo\local\job\outcomes_job::process_single_outcome
     */
    public function test_process_single_outcome(): void {
        $this->mock_push(200);
        $before = time();

        outcomes_job::process_single_outcome($this->registrationinfo, new \null_progress_trace());

        $this->registration->read();
        $this->assertEquals(0, $this->registration->get('updatesource'));
        $this->assertGreaterThanOrEqual($before, $this->registration->get('timeoutcomepushed'));
    }

    /**
     * A change flagged while the push is in flight stays flagged.
     *
     * @covers \enrol_arlo\local\job\outcomes_job::process_single_outcome
     */
    public function test_flag_set_during_push_is_kept(): void {
        global $DB;
        $id = $this->registration->get('id');
        $this->mock_push(200, fn() => $DB->set_field('enrol_arlo_registration', 'updatesource', 1, ['id' => $id]));

        outcomes_job::process_single_outcome($this->registrationinfo, new \null_progress_trace());

        $this->assertEquals(1, $this->registration->read()->get('updatesource'));
    }

    /**
     * A failed push keeps the flag and records no push time.
     *
     * @covers \enrol_arlo\local\job\outcomes_job::process_single_outcome
     */
    public function test_failed_push_keeps_flag(): void {
        $this->mock_push(500);

        outcomes_job::process_single_outcome($this->registrationinfo, new \null_progress_trace());

        $this->registration->read();
        $this->assertEquals(1, $this->registration->get('updatesource'));
        $this->assertEquals(0, $this->registration->get('timeoutcomepushed'));
        $this->assertEquals(1, get_config('enrol_arlo', 'enablecommunication'));
    }

    /**
     * Reaching the maximum number of failed pushes halts communication with Arlo.
     *
     * @covers \enrol_arlo\local\job\outcomes_job::process_single_outcome
     */
    public function test_max_failed_pushes_halt_communication(): void {
        set_config('maxretries', 1, 'enrol_arlo');
        $this->mock_push(500);

        outcomes_job::process_single_outcome($this->registrationinfo, new \null_progress_trace());

        $this->assertEquals(0, get_config('enrol_arlo', 'enablecommunication'));
    }

    /**
     * A second task queued for a registration already pushed sends nothing.
     *
     * @covers \enrol_arlo\local\job\outcomes_job::process_single_outcome
     */
    public function test_pushed_registration_is_not_pushed_again(): void {
        $this->mock_push(200);
        outcomes_job::process_single_outcome($this->registrationinfo, new \null_progress_trace());
        $history = [];
        $stack = HandlerStack::create(new MockHandler([new Response(500)]));
        $stack->push(\GuzzleHttp\Middleware::history($history));
        client::set_test_handler($stack);

        outcomes_job::process_single_outcome($this->registrationinfo, new \null_progress_trace());

        $this->assertCount(0, $history);
    }

    /**
     * A registration still flagged is not queued again while its task is waiting.
     *
     * @covers \enrol_arlo\local\job\outcomes_job::run
     */
    public function test_flagged_registration_is_queued_once(): void {
        \enrol_arlo\api::run_outcome_jobs();
        \enrol_arlo\api::run_outcome_jobs();

        $this->assertCount(1, \core\task\manager::get_adhoc_tasks(\enrol_arlo\task\outcome_adhoc::class));
    }
}
