<?php
// SPDX-License-Identifier: GPL-3.0-or-later
/**
 * Moodle integration tests.
 *
 * @package mod_writingfeedback
 * @copyright 2026
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
namespace mod_writingfeedback;
defined('MOODLE_INTERNAL') || die();

/** Cross-subsystem integration checks. */
#[\PHPUnit\Framework\Attributes\CoversNothing]
final class integration_test extends \advanced_testcase {
    /** Duplication round-trips settings without transferring the key. */
    public function test_duplicate_excludes_credentials(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course();
        $activity = $this->getDataGenerator()->create_module('writingfeedback', ['course' => $course->id,
            'instructions' => '<p>Tell a story.</p>', 'minwords' => 45, 'maxwords' => 90]);
        \mod_writingfeedback\local\credentials::save($activity->id, 'secret-not-to-copy');
        $copy = \core_courseformat\formatactions::cm($course->id)->duplicate($activity->cmid);
        $this->assertNotNull($copy);
        $restored = $DB->get_record('writingfeedback', ['id' => $copy->instance], '*', MUST_EXIST);
        $this->assertSame($activity->instructions, $restored->instructions);
        $this->assertEquals(45, $restored->minwords);
        $this->assertEquals(90, $restored->maxwords);
        $this->assertFalse(\mod_writingfeedback\local\credentials::exists($restored->id));
        $this->assertTrue(\mod_writingfeedback\local\credentials::exists($activity->id));
    }

    /** Templates escape student text and render all controls. */
    public function test_templates(): void {
        global $OUTPUT, $PAGE;
        $this->resetAfterTest();
        $this->setAdminUser();
        $PAGE->set_context(\context_system::instance());
        $PAGE->set_url('/');
        $html = $OUTPUT->render_from_template('mod_writingfeedback/activity', [
            'cmid' => 1, 'instructions' => '<p>Task</p>', 'cansubmit' => true, 'canrecord' => true,
            'hasattempts' => true, 'attempts' => [[
                'id' => 5, 'date' => 'Today', 'essay' => '<script>alert(1)</script>',
                'statuslabel' => 'Saved', 'canretry' => true,
            ]],
        ]);
        $this->assertStringContainsString('data-action="start"', $html);
        $this->assertStringContainsString('data-action="retry"', $html);
        $this->assertStringContainsString('Attempt 5', $html);
        $this->assertStringNotContainsString('<script>alert(1)</script>', $html);
    }

    /** Teacher form includes all native settings and validates ranges. */
    public function test_configuration_form(): void {
        global $CFG, $PAGE, $COURSE;
        require_once($CFG->dirroot . '/mod/writingfeedback/mod_form.php');
        $this->resetAfterTest();
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course(['enablecompletion' => 1]);
        $COURSE = $course;
        $activity = $this->getDataGenerator()->create_module('writingfeedback', ['course' => $course->id]);
        $cm = get_coursemodule_from_id('writingfeedback', $activity->cmid);
        $PAGE->set_course($course);
        $PAGE->set_context(\context_module::instance($cm->id));
        $PAGE->set_url('/course/modedit.php');
        $current = (object)((array)$activity + ['instance' => $activity->id, 'coursemodule' => $cm->id,
            'modulename' => 'writingfeedback', 'completion' => 0]);
        $form = new \mod_writingfeedback_mod_form($current, 0, $cm, $course);
        $data = ['minwords' => '-1', 'maxwords' => '5001', 'writingtime' => '181', 'maxattempts' => '1.5',
            'feedbackprompt' => 'Feedback', 'apikey' => 'newkey', 'clearkey' => 1, 'name' => 'Practice',
            'modulename' => 'writingfeedback', 'instance' => $activity->id, 'coursemodule' => $cm->id, 'cmidnumber' => '',
            'availabilityconditionsjson' => '{"op":"&","c":[],"showc":[]}'];
        $errors = $form->validation($data, []);
        foreach (['minwords', 'maxwords', 'writingtime', 'maxattempts', 'apikey'] as $field) {
            $this->assertArrayHasKey($field, $errors);
        }
    }
}
