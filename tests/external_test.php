<?php
// SPDX-License-Identifier: GPL-3.0-or-later
/** External API authorization tests. @package mod_writingfeedback */
namespace mod_writingfeedback;
use mod_writingfeedback\external\attempt;
defined('MOODLE_INTERNAL') || die();

/** Verify the actual AJAX entrypoint rather than only its services. */
#[\PHPUnit\Framework\Attributes\CoversNothing]
final class external_test extends \advanced_testcase {
    /** Set up one learner, an activity, and a valid AJAX session. */
    private function activity(): array {
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $user = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user($user->id, $course->id, 'student');
        $activity = $this->getDataGenerator()->create_module('writingfeedback', ['course' => $course->id]);
        $this->setUser($user);
        $_POST['sesskey'] = sesskey();
        return [$activity, $user, $course];
    }

    /** Invalid CSRF tokens never create drafts. */
    public function test_invalid_sesskey(): void {
        global $DB;
        [$a] = $this->activity();
        $_POST['sesskey'] = 'invalid';
        try {
            attempt::execute($a->cmid, 'start');
            $this->fail('Expected sesskey rejection');
        } catch (\moodle_exception $e) {
            $this->assertSame('invalidsesskey', $e->errorcode);
        } finally {
            unset($_POST['sesskey']);
        }
        $this->assertFalse($DB->record_exists('writingfeedback_drafts', []));
    }

    /** The endpoint returns only own work and rejects another learner's draft identity. */
    public function test_draft_ownership_and_safe_fields(): void {
        [$a, $user, $course] = $this->activity();
        try {
            $data = json_decode(attempt::execute($a->cmid, 'start'), true);
            $this->assertArrayNotHasKey('feedbackprompt', $data['draft']);
            $draft = $data['draft'];
            $saved = json_decode(attempt::execute($a->cmid, 'save', $draft['id'], $draft['revision'], 'Literal <text>.'), true);
            $this->assertSame('Literal <text>.', $saved['draft']['essay']);
            $other = $this->getDataGenerator()->create_user();
            $this->getDataGenerator()->enrol_user($other->id, $course->id, 'student');
            $this->setUser($other);
            $_POST['sesskey'] = sesskey();
            $this->assertNull(json_decode(attempt::execute($a->cmid, 'load'), true)['draft']);
            try {
                attempt::execute($a->cmid, 'save', $draft['id'], $saved['draft']['revision'], 'Overwrite');
                $this->fail('Expected rejection');
            } catch (\moodle_exception $e) {
                $this->assertSame('draftconflict', $e->errorcode);
            }
        } finally {
            unset($_POST['sesskey']);
        }
    }

    /** Activity availability is enforced by context validation. */
    public function test_hidden_activity(): void {
        [$a] = $this->activity();
        set_coursemodule_visible($a->cmid, 0);
        try {
            $this->expectException(\moodle_exception::class);
            attempt::execute($a->cmid, 'start');
        } finally {
            unset($_POST['sesskey']);
        }
    }
}
