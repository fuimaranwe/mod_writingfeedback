<?php
// SPDX-License-Identifier: GPL-3.0-or-later
/** Backup round-trip tests. @package mod_writingfeedback */
namespace mod_writingfeedback;
use mod_writingfeedback\local\{drafts, credentials};
defined('MOODLE_INTERNAL') || die();
global $CFG;
require_once($CFG->dirroot . '/backup/tests/backup_restore_base_testcase.php');

/** Exercise Moodle's real backup engine. */
#[\PHPUnit\Framework\Attributes\CoversNothing]
final class backup_test extends \core_backup_backup_restore_base_testcase {
    /** Submitted essays, revision sources, and drafts survive; credentials do not. */
    public function test_restore_writing(): void {
        global $DB;
        $course = $this->getDataGenerator()->create_course();
        $user = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user($user->id, $course->id, 'student');
        $a = $this->getDataGenerator()->create_module('writingfeedback', ['course' => $course->id]);
        credentials::save($a->id, 'never-back-up-this-secret');
        $this->setUser($user);
        $context = \context_module::instance($a->cmid);
        $d = drafts::start($a, $user->id);
        $d = drafts::save($a, $user->id, $d->id, 1, 'First essay.');
        $first = drafts::submit($a, $user->id, $d->id, $d->revision, str_repeat('a', 32), $context);
        $first->feedback = 'Clear writing.';
        $first->status = 'complete';
        $DB->update_record('writingfeedback_attempts', $first);
        $d = drafts::start($a, $user->id, 0, 0, true, $first->id);
        $second = drafts::submit($a, $user->id, $d->id, $d->revision, str_repeat('b', 32), $context);
        $d = drafts::start($a, $user->id, 0, 0, true, $second->id);
        $d = drafts::save($a, $user->id, $d->id, $d->revision, 'My unfinished revision.');
        $this->setAdminUser();
        $backupid = $this->perform_backup($course);
        $destination = $this->getDataGenerator()->create_course();
        $this->perform_restore($backupid, $destination);
        $restored = $DB->get_record('writingfeedback', ['course' => $destination->id], '*', MUST_EXIST);
        $records = array_values($DB->get_records('writingfeedback_attempts', ['writingfeedbackid' => $restored->id], 'id'));
        $this->assertCount(2, $records);
        $this->assertSame($first->essay, $records[0]->essay);
        $this->assertSame($first->feedback, $records[0]->feedback);
        $this->assertNotEquals($first->token, $records[0]->token);
        $this->assertEquals($records[0]->id, $records[1]->sourceattemptid);
        $restoredraft = $DB->get_record('writingfeedback_drafts', ['writingfeedbackid' => $restored->id], '*', MUST_EXIST);
        $this->assertSame($d->essay, $restoredraft->essay);
        $this->assertEquals($records[1]->id, $restoredraft->sourceattemptid);
        $this->assertFalse(credentials::exists($restored->id));
    }
}
