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

use core\task\scheduled_task;

/**
 * Flags recent course completions that were never pushed to Arlo.
 *
 * @package   enrol_arlo
 * @copyright 2026 Moodle US
 * @license   https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class flag_unpushed_completions extends scheduled_task {
    /**
     * Get task name.
     *
     * @return string
     */
    public function get_name(): string {
        return get_string('flagunpushedcompletionstask', 'enrol_arlo');
    }

    /**
     * Execute the task.
     */
    public function execute(): void {
        global $DB;
        if (!enrol_is_enabled('arlo')) {
            return;
        }
        $sql = "SELECT ear.id
                  FROM {enrol_arlo_registration} ear
                  JOIN {enrol} e ON e.id = ear.enrolid
                  JOIN {course_completions} cc ON cc.course = e.courseid AND cc.userid = ear.userid
                 WHERE e.enrol = :enrol
                   AND ear.updatesource = 0
                   AND cc.timecompleted >= :since
                   AND cc.timecompleted >= ear.timeoutcomepushed";
        // Two days, so a completion still waiting for its push on one run is checked again on the next.
        $ids = $DB->get_fieldset_sql($sql, ['enrol' => 'arlo', 'since' => time() - 2 * DAYSECS]);
        foreach (array_chunk($ids, 500) as $chunk) {
            [$insql, $params] = $DB->get_in_or_equal($chunk);
            $DB->set_field_select('enrol_arlo_registration', 'updatesource', 1, "id $insql", $params);
        }
        mtrace(count($ids) . ' unpushed course completions flagged.');
    }
}
