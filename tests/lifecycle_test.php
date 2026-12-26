<?php
// SPDX-License-Identifier: GPL-3.0-or-later
/** Lifecycle and authorization tests. @package mod_writingfeedback */
namespace mod_writingfeedback;
use mod_writingfeedback\local\{attempts, credentials, drafts, groq_client, provider_exception, access};
defined('MOODLE_INTERNAL') || die();

/** Test real Moodle persistence with fake provider responses. */
#[\PHPUnit\Framework\Attributes\CoversNothing]
final class lifecycle_test extends \advanced_testcase {
    /** Create an enrolled learner and configured activity. */
    private function activity(array $settings = []): array {
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course(['enablecompletion' => 1]);
        $user = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user($user->id, $course->id, 'student');
        $activity = $this->getDataGenerator()->create_module('writingfeedback', $settings + ['course' => $course->id]);
        credentials::save($activity->id, 'test-only-secret');
        $this->setUser($user);
        return [$activity, $user, get_fast_modinfo($course)->get_cm($activity->cmid), $course];
    }

    /** Persist and submit a short essay. */
    private function submit($activity, $user, $cm, string $essay = 'My essay has four words.'): \stdClass {
        $draft = drafts::start($activity, $user->id);
        $draft = drafts::save($activity, $user->id, $draft->id, $draft->revision, $essay);
        return drafts::submit($activity, $user->id, $draft->id, $draft->revision, bin2hex(random_bytes(16)),
            \context_module::instance($cm->id));
    }

    /** Check an expected localized failure without ending the test. */
    private function fails(string $code, callable $operation): void {
        try {
            $operation();
            $this->fail('Expected ' . $code);
        } catch (\moodle_exception $e) {
            $this->assertSame($code, $e->errorcode);
        }
    }

    /** Draft reads do not start a timer, settings are snapshotted, and stale saves fail. */
    public function test_draft_persistence_and_conflicts(): void {
        [$a, $u] = $this->activity(['writingtime' => 2, 'maxwords' => 30]);
        $this->assertNull(drafts::get($a->id, $u->id));
        $d = drafts::start($a, $u->id);
        $a->maxwords = 10;
        $same = drafts::start($a, $u->id);
        $this->assertEquals($d->id, $same->id);
        $this->assertEquals($d->deadline, $same->deadline);
        $this->assertEquals(30, $same->maxwords);
        $saved = drafts::save($a, $u->id, $d->id, 1, "First paragraph.\n\nSecond paragraph.");
        $this->assertSame($saved->essay, drafts::get($a->id, $u->id)->essay);
        $this->fails('draftconflict', fn() => drafts::save($a, $u->id, $d->id, 1, 'Stale text'));
        $replacement = drafts::start($a, $u->id, $saved->id, $saved->revision, true);
        $this->assertSame('', $replacement->essay);
        $this->assertEquals(10, $replacement->maxwords);
        $this->fails('draftconflict', fn() => drafts::save($a, $u->id, $saved->id, $saved->revision, 'Old tab'));
        $this->assertSame(0, attempts::count($a->id, $u->id));
    }

    /** Expired drafts freeze saved text, can be submitted, and cannot be extended by reload. */
    public function test_timer_freeze_and_restart(): void {
        global $DB;
        [$a, $u, $cm] = $this->activity(['writingtime' => 1]);
        $d = drafts::start($a, $u->id);
        $d = drafts::save($a, $u->id, $d->id, 1, 'Saved before expiry.');
        $DB->set_field('writingfeedback_drafts', 'deadline', time() - 1, ['id' => $d->id]);
        $this->fails('timeexpired', fn() => drafts::save($a, $u->id, $d->id, $d->revision, 'Too late.'));
        $this->assertTrue(drafts::export(drafts::start($a, $u->id))['expired']);
        $record = drafts::submit($a, $u->id, $d->id, $d->revision, str_repeat('a', 32),
            \context_module::instance($cm->id));
        $this->assertSame('Saved before expiry.', $record->essay);
        $new = drafts::start($a, $u->id);
        $this->assertGreaterThan(time(), $new->deadline);
    }

    /** Word rules reject empty, short, and long essays but not draft saves. */
    public function test_word_limits_and_character_cap(): void {
        [$a, $u, $cm] = $this->activity(['minwords' => 2, 'maxwords' => 3]);
        $d = drafts::start($a, $u->id);
        foreach (['', 'one', 'one two three four'] as $text) {
            $d = drafts::save($a, $u->id, $d->id, $d->revision, $text);
            $this->fails('wordlimit', fn() => drafts::submit($a, $u->id, $d->id, $d->revision,
                str_repeat('b', 32), \context_module::instance($cm->id)));
        }
        $this->fails('essaytoolong', fn() => drafts::save($a, $u->id, $d->id, $d->revision, str_repeat('é', 50001)));
        $this->assertSame(4, drafts::words("one\u{00a0}two—three\nfour"));
        $this->assertSame(2, drafts::words('<b>literal</b> text'));
        $this->assertSame(0, drafts::words(" \n\t"));
    }

    /** Duplicate submissions are idempotent and a revision consumes a new allowance. */
    public function test_submission_idempotency_revisions_and_limit(): void {
        [$a, $u, $cm] = $this->activity(['maxattempts' => 2]);
        $d = drafts::start($a, $u->id);
        $d = drafts::save($a, $u->id, $d->id, 1, 'Original essay.');
        $context = \context_module::instance($cm->id);
        $first = drafts::submit($a, $u->id, $d->id, $d->revision, str_repeat('c', 32), $context);
        $duplicate = drafts::submit($a, $u->id, $d->id, $d->revision, str_repeat('c', 32), $context);
        $this->assertEquals($first->id, $duplicate->id);
        $this->assertNull(drafts::get($a->id, $u->id));
        $revision = drafts::start($a, $u->id, 0, 0, true, $first->id);
        $this->assertSame('Original essay.', $revision->essay);
        $revision = drafts::save($a, $u->id, $revision->id, 1, 'Improved essay.');
        $second = drafts::submit($a, $u->id, $revision->id, $revision->revision, str_repeat('d', 32), $context);
        $this->assertEquals($first->id, $second->sourceattemptid);
        $this->assertSame('Original essay.', attempts::get($first->id)->essay);
        $this->assertSame(2, attempts::count($a->id, $u->id));
        $this->fails('limitreached', fn() => drafts::start($a, $u->id));
    }

    /** Provider retry preserves text and completed results are not generated twice. */
    public function test_feedback_retry_and_completion(): void {
        global $DB;
        [$a, $u, $cm] = $this->activity(['completion' => COMPLETION_TRACKING_AUTOMATIC, 'completionfeedback' => 1]);
        $attempt = $this->submit($a, $u, $cm);
        $client = $this->createMock(groq_client::class);
        $calls = 0;
        $client->expects($this->exactly(2))->method('feedback')->willReturnCallback(function() use (&$calls) {
            if (++$calls === 1) {
                throw new provider_exception('ratelimited', 60);
            }
            return '## Strengths' . "\nClear writing.";
        });
        $failed = attempts::process($attempt->id, $cm, 'feedback', $client);
        $this->assertSame('saved', $failed->status);
        $this->assertSame($attempt->essay, $failed->essay);
        $this->assertSame('ratelimited', attempts::process($attempt->id, $cm, 'feedback', $client)->errorcode);
        $DB->set_field('writingfeedback_attempts', 'retryafter', 0, ['id' => $attempt->id]);
        $done = attempts::process($attempt->id, $cm, 'feedback', $client);
        $this->assertSame('complete', $done->status);
        attempts::process($attempt->id, $cm, 'feedback', $client);
        $this->assertEquals(COMPLETION_COMPLETE, $DB->get_field('course_modules_completion', 'completionstate',
            ['coursemoduleid' => $cm->id, 'userid' => $u->id]));
        $this->assertSame(1, attempts::count($a->id, $u->id));
    }

    /** Missing credentials never lose a draft or consume an allowance. */
    public function test_missing_key_preserves_draft(): void {
        [$a, $u, $cm] = $this->activity();
        credentials::save($a->id, '', true);
        $d = drafts::start($a, $u->id);
        $d = drafts::save($a, $u->id, $d->id, 1, 'Some writing.');
        $this->fails('keymissing', fn() => drafts::submit($a, $u->id, $d->id, $d->revision,
            str_repeat('k', 32), \context_module::instance($cm->id)));
        $this->assertSame($d->essay, drafts::get($a->id, $u->id)->essay);
        $this->assertSame(0, attempts::count($a->id, $u->id));
    }

    /** Other students cannot inspect submissions or copy them into drafts. */
    public function test_ownership(): void {
        [$a, $u, $cm, $course] = $this->activity();
        $attempt = $this->submit($a, $u, $cm);
        $other = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user($other->id, $course->id, 'student');
        $this->setUser($other);
        $this->fails('nopermissions', fn() => access::attempt($attempt, $cm, true));
        $this->fails('invalidrequest', fn() => drafts::start($a, $other->id, 0, 0, true, $attempt->id));
        $otheractivity = $this->getDataGenerator()->create_module('writingfeedback', ['course' => $course->id]);
        $othercm = get_fast_modinfo($course)->get_cm($otheractivity->cmid);
        $this->fails('invalidrequest', fn() => access::attempt($attempt, $othercm, true));
    }

    /** Separate groups and the independent deletion capability apply. */
    public function test_teacher_groups_and_deletion(): void {
        global $DB;
        [$a, $u, $cm, $course] = $this->activity(['groupmode' => SEPARATEGROUPS,
            'completion' => COMPLETION_TRACKING_AUTOMATIC, 'completionfeedback' => 1]);
        $record = $this->submit($a, $u, $cm);
        $client = $this->createMock(groq_client::class);
        $client->method('feedback')->willReturn('Well organized.');
        attempts::process($record->id, $cm, 'feedback', $client);
        $revision = drafts::start($a, $u->id, 0, 0, true, $record->id);
        $this->fails('nopermissions', fn() => attempts::delete_attempt($record->id, $cm));
        $teacher = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user($teacher->id, $course->id, 'teacher');
        $this->setUser($teacher);
        $this->assertFalse(access::can_review_user($cm, $u->id));
        $this->fails('nopermissions', fn() => attempts::delete_attempt($record->id, $cm));
        $group = $this->getDataGenerator()->create_group(['courseid' => $course->id]);
        foreach ([$u, $teacher] as $person) {
            $this->getDataGenerator()->create_group_member(['groupid' => $group->id, 'userid' => $person->id]);
        }
        attempts::delete_attempt($record->id, $cm);
        $this->assertFalse($DB->record_exists('writingfeedback_attempts', ['id' => $record->id]));
        $this->assertEquals(0, drafts::get($a->id, $u->id)->sourceattemptid);
        $this->assertSame($revision->essay, drafts::get($a->id, $u->id)->essay);
        $this->assertEquals(COMPLETION_INCOMPLETE, $DB->get_field('course_modules_completion', 'completionstate',
            ['coursemoduleid' => $cm->id, 'userid' => $u->id]));
    }

    /** Locks reject overlapping mutations and provider calls. */
    public function test_concurrency(): void {
        global $CFG;
        [$a, $u, $cm] = $this->activity();
        $CFG->lock_factory = '\\core\\lock\\file_lock_factory';
        $record = $this->submit($a, $u, $cm);
        $lock = attempts::lock('user:' . $a->id . ':' . $u->id);
        try {
            $this->fails('busy', fn() => drafts::start($a, $u->id));
        } finally {
            $lock->release();
        }
        $one = attempts::lock('provider:' . $a->id . ':0');
        $two = attempts::lock('provider:' . $a->id . ':1');
        try {
            $client = $this->createMock(groq_client::class);
            $client->expects($this->never())->method('feedback');
            $this->fails('busy', fn() => attempts::process($record->id, $cm, 'feedback', $client));
        } finally {
            $one->release();
            $two->release();
        }
        $this->assertSame('saved', attempts::get($record->id)->status);
    }

    /** Privacy discovery includes draft-only users and deletion preserves credentials. */
    public function test_privacy_and_safe_output(): void {
        global $DB, $OUTPUT, $PAGE;
        [$a, $u, $cm] = $this->activity();
        $context = \context_module::instance($cm->id);
        drafts::start($a, $u->id);
        $contexts = privacy\provider::get_contexts_for_userid($u->id);
        $this->assertContains((int)$context->id, array_map('intval', $contexts->get_contextids()));
        $record = $this->submit($a, $u, $cm, '<script>alert(1)</script> literal text.');
        $record->feedback = '<script>alert(2)</script><b>Feedback</b>';
        $export = attempts::export($record, $context);
        $this->assertArrayNotHasKey('feedbackprompt', $export);
        $this->assertStringNotContainsString('<script>', $export['feedback']);
        $PAGE->set_context($context);
        $PAGE->set_url('/');
        $html = $OUTPUT->render_from_template('mod_writingfeedback/attempt', $export);
        $this->assertStringNotContainsString('<script>', $html);
        drafts::start($a, $u->id);
        $approved = new \core_privacy\local\request\approved_contextlist($u, 'mod_writingfeedback', [$context->id]);
        privacy\provider::delete_data_for_user($approved);
        $this->assertNull(drafts::get($a->id, $u->id));
        $this->assertFalse($DB->record_exists('writingfeedback_attempts', ['writingfeedbackid' => $a->id]));
        $this->assertTrue(credentials::exists($a->id));
    }

    /** Credentials are encrypted, never exported, and can be retained or cleared. */
    public function test_credentials(): void {
        global $DB;
        [$a, $u] = $this->activity();
        $stored = $DB->get_field('writingfeedback_keys', 'secret', ['writingfeedbackid' => $a->id]);
        $this->assertStringNotContainsString('test-only-secret', $stored);
        credentials::save($a->id, '');
        $this->assertSame('test-only-secret', credentials::get($a->id));
        $this->assertArrayNotHasKey('feedbackprompt', drafts::export(drafts::start($a, $u->id)));
        credentials::save($a->id, '', true);
        $this->assertFalse(credentials::exists($a->id));
    }
}
