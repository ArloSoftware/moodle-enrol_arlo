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

namespace enrol_arlo\task;

use enrol_arlo\local\client;
use enrol_arlo\local\job\outcomes_job;
use enrol_arlo\local\persistent\registration_persistent;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;

/**
 * Tests the task that flags course completions never pushed to Arlo.
 *
 * @package   enrol_arlo
 * @copyright 2026 Moodle US
 * @license   https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class flag_unpushed_completions_test extends \advanced_testcase {
    /** @var \stdClass Course with an Arlo enrolment instance. */
    private \stdClass $course;

    protected function setUp(): void {
        global $CFG;
        require_once("{$CFG->dirroot}/enrol/arlo/lib.php");
        require_once("{$CFG->libdir}/completionlib.php");
        parent::setUp();
        $this->resetAfterTest();
        $this->course = $this->getDataGenerator()->create_course(['enablecompletion' => 1]);
    }

    protected function tearDown(): void {
        client::set_test_handler(null);
        parent::tearDown();
    }

    /**
     * Enrol a new learner through Arlo and complete the course for them.
     *
     * @return registration_persistent
     */
    private function create_completed_registration(): registration_persistent {
        $generator = $this->getDataGenerator()->get_plugin_generator('enrol_arlo');
        $generator->enable_plugin();
        $generator->setup_plugin();
        $user = $this->getDataGenerator()->create_user();
        $event = $generator->create_event($generator->create_event_template());
        $instance = $generator->create_event_enrolment_instance($this->course, $event);
        $contact = $generator->create_contact((object) ['userid' => $user->id]);
        $registration = $generator->create_event_registration($contact, $event, $instance);
        $this->getDataGenerator()->enrol_user($user->id, $this->course->id, 'student', 'arlo');
        (new \completion_completion(['course' => $this->course->id, 'userid' => $user->id]))->mark_complete();
        return $registration;
    }

    /**
     * Only completions newer than the last successful push are flagged.
     *
     * @covers \enrol_arlo\task\flag_unpushed_completions::execute
     */
    public function test_execute(): void {
        $unpushed = $this->create_completed_registration();
        $pushed = $this->create_completed_registration();
        $pushed->set('timeoutcomepushed', time() + MINSECS)->save();

        $this->expectOutputRegex('/1 unpushed/');
        (new flag_unpushed_completions())->execute();

        $this->assertEquals(1, $unpushed->read()->get('updatesource'));
        $this->assertEquals(0, $pushed->read()->get('updatesource'));
    }

    /**
     * A completion whose flag was lost is flagged again, pushed, and then left alone.
     *
     * @covers \enrol_arlo\task\flag_unpushed_completions::execute
     * @covers \enrol_arlo\local\job\outcomes_job::process_single_outcome
     */
    public function test_lost_completion_is_pushed_once(): void {
        $registration = $this->create_completed_registration();
        $xml = '<Registration><RegistrationID>' . $registration->get('sourceid') . '</RegistrationID>' .
            '<UniqueIdentifier>' . $registration->get('sourceguid') . '</UniqueIdentifier></Registration>';
        $history = [];
        $stack = HandlerStack::create(new MockHandler([
            new Response(200, ['Content-Type' => 'application/xml'], $xml),
            new Response(200),
        ]));
        $stack->push(\GuzzleHttp\Middleware::history($history));
        client::set_test_handler($stack);
        $this->expectOutputRegex('/1 unpushed.*0 unpushed/s');

        (new flag_unpushed_completions())->execute();
        $this->waitForSecond();
        $registrationinfo = (object) ['id' => $registration->get('id'), 'courseid' => $this->course->id];
        outcomes_job::process_single_outcome($registrationinfo, new \null_progress_trace());

        $this->assertStringContainsString('CompletedDateTime', (string) $history[1]['request']->getBody());
        $this->assertEquals(0, $registration->read()->get('updatesource'));
        (new flag_unpushed_completions())->execute();
        $this->assertEquals(0, $registration->read()->get('updatesource'));
    }
}
