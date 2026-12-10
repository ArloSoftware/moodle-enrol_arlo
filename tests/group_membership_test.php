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

namespace enrol_arlo;

/**
 * Tests group membership when a learner is unenrolled from one of several instances in a course.
 *
 * @package   enrol_arlo
 * @copyright 2026 Moodle US
 * @license   https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \enrol_arlo_plugin
 */
final class group_membership_test extends \advanced_testcase {
    /** @var \enrol_arlo_plugin Enrolment plugin. */
    private \enrol_arlo_plugin $plugin;

    /** @var \stdClass Learner. */
    private \stdClass $user;

    /** @var \stdClass[] Two enrolment instances of the same course, each with its own group. */
    private array $instances = [];

    protected function setUp(): void {
        global $CFG;
        require_once("{$CFG->dirroot}/enrol/arlo/lib.php");
        require_once("{$CFG->dirroot}/group/lib.php");
        parent::setUp();
        $this->resetAfterTest();
        $this->setAdminUser();
        $generator = $this->getDataGenerator()->get_plugin_generator('enrol_arlo');
        $generator->enable_plugin();
        $generator->setup_plugin();
        $this->plugin = enrol_get_plugin('arlo');
        $this->user = $this->getDataGenerator()->create_user();
        $course = $this->getDataGenerator()->create_course();
        $template = $generator->create_event_template();
        foreach ([0, 1] as $index) {
            $group = $this->getDataGenerator()->create_group(['courseid' => $course->id]);
            $this->instances[$index] = $generator->create_event_enrolment_instance(
                $course,
                $generator->create_event($template),
                ['customint2' => $group->id]
            );
        }
    }

    /**
     * Unenrol actions to test.
     *
     * @return array
     */
    public static function unenrol_action_provider(): array {
        return [
            'suspend' => [ENROL_EXT_REMOVED_SUSPENDNOROLES],
            'unenrol' => [ENROL_EXT_REMOVED_UNENROL],
        ];
    }

    /**
     * Unenrolling from one instance removes its group only.
     *
     * @dataProvider unenrol_action_provider
     * @param int $action
     */
    public function test_unenrol_removes_instance_group(int $action): void {
        $this->plugin->enrol($this->instances[0], $this->user);
        $this->plugin->enrol($this->instances[1], $this->user);

        $this->plugin->unenrol($this->instances[0], $this->user, $action);

        $this->assertFalse(groups_is_member($this->instances[0]->customint2, $this->user->id));
        $this->assertTrue(groups_is_member($this->instances[1]->customint2, $this->user->id));
    }

    /**
     * A membership stored without the instance id is removed too.
     *
     * @dataProvider unenrol_action_provider
     * @param int $action
     */
    public function test_unenrol_removes_untagged_group_membership(int $action): void {
        groups_add_member($this->instances[0]->customint2, $this->user->id, 'enrol_arlo');
        $this->plugin->enrol($this->instances[0], $this->user);
        $this->plugin->enrol($this->instances[1], $this->user);

        $this->plugin->unenrol($this->instances[0], $this->user, $action);

        $this->assertFalse(groups_is_member($this->instances[0]->customint2, $this->user->id));
        $this->assertTrue(groups_is_member($this->instances[1]->customint2, $this->user->id));
    }
}
