<?php
// SPDX-License-Identifier: GPL-3.0-or-later
/**
 * Attempt lifecycle.
 *
 * @package mod_writingfeedback
 * @copyright 2026
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
namespace mod_writingfeedback\local;
defined('MOODLE_INTERNAL') || die();

/** Persistent, idempotent attempts and bounded synchronous processing. */
class attempts {
    /** Resolve a module-owned attempt. */
    public static function get(int $id): \stdClass {
        global $DB;
        return $DB->get_record('writingfeedback_attempts', ['id' => $id], '*', MUST_EXIST);
    }

    /** Obtain a short-wait cross-process lock. */
    public static function lock(string $resource): \core\lock\lock {
        $lock = \core\lock\lock_config::get_lock_factory('mod_writingfeedback')->get_lock($resource, 0, 180);
        if (!$lock) {
            throw new \moodle_exception('busy', 'writingfeedback');
        }
        return $lock;
    }

    /** Count accepted submissions, not drafts or retries. */
    public static function count(int $activityid, int $userid): int {
        global $DB;
        return $DB->count_records_select('writingfeedback_attempts',
            'writingfeedbackid = ? AND userid = ? AND timesubmitted > 0', [$activityid, $userid]);
    }

    /** Enforce the current teacher limit under the per-user lock. */
    public static function check_limit(\stdClass $activity, int $userid): void {
        if ($activity->maxattempts && self::count($activity->id, $userid) >= $activity->maxattempts) {
            throw new \moodle_exception('limitreached', 'writingfeedback');
        }
    }

    /** Execute one persisted stage. Callers must close the session first. */
    public static function process(int $id, \cm_info $cm, string $stage = 'feedback', ?groq_client $client = null): \stdClass {
        global $DB;
        $attempt = self::get($id);
        access::attempt($attempt, $cm, true);
        if ($stage !== 'feedback' || !$attempt->timesubmitted) {
            throw new \moodle_exception('invalidrequest', 'writingfeedback');
        }
        $userlock = self::lock('user:' . $attempt->writingfeedbackid . ':' . $attempt->userid);
        $slot = null;
        try {
            $attempt = self::get($id);
            if ($attempt->status === 'complete') {
                return $attempt;
            }
            if ($attempt->retryafter > time()) {
                return $attempt;
            }
            $factory = \core\lock\lock_config::get_lock_factory('mod_writingfeedback');
            for ($i = 0; $i < 2; $i++) {
                $slot = $factory->get_lock('provider:' . $attempt->writingfeedbackid . ':' . $i, 0, 180);
                if ($slot) {
                    break;
                }
            }
            if (!$slot) {
                throw new \moodle_exception('busy', 'writingfeedback');
            }
            $attempt->status = 'generating';
            $attempt->errorcode = '';
            $attempt->timemodified = time();
            $DB->update_record('writingfeedback_attempts', $attempt);
            try {
                \core_php_time_limit::raise(120);
                $key = credentials::get($attempt->writingfeedbackid);
                $client = $client ?? new groq_client();
                $attempt->feedback = $client->feedback($attempt, $key);
                $attempt->status = 'complete';
                $attempt->retryafter = 0;
            } catch (\moodle_exception $e) {
                $allowed = ['credentialerror', 'keymissing', 'providererror', 'ratelimited', 'invalidresponse'];
                $attempt->errorcode = in_array($e->errorcode, $allowed, true) ? $e->errorcode : 'providererror';
                $attempt->status = 'saved';
                $attempt->retryafter = time() + ($e instanceof provider_exception ? $e->delay : 10);
            } catch (\Throwable $e) {
                $attempt->status = 'saved';
                $attempt->errorcode = 'providererror';
                $attempt->retryafter = time() + 10;
            }
            $attempt->timemodified = time();
            $DB->update_record('writingfeedback_attempts', $attempt);
            if ($attempt->status === 'complete') {
                $completion = new \completion_info($cm->get_course());
                if ($completion->is_enabled($cm) == COMPLETION_TRACKING_AUTOMATIC) {
                    $completion->update_state($cm, COMPLETION_COMPLETE, $attempt->userid);
                }
                \mod_writingfeedback\event\feedback_received::create([
                    'context' => \context_module::instance($cm->id), 'objectid' => $id,
                    'relateduserid' => $attempt->userid,
                ])->trigger();
            }
            return $attempt;
        } finally {
            if ($slot) {
                $slot->release();
            }
            $userlock->release();
        }
    }

    /** Safe output; never include prompts or credentials. */
    public static function export(\stdClass $attempt, \context_module $context): array {
        $error = $attempt->errorcode ? get_string($attempt->errorcode, 'writingfeedback') : '';
        if ($attempt->retryafter > time()) {
            $error .= ' ' . get_string('retryat', 'writingfeedback', userdate($attempt->retryafter));
        }
        return [
            'id' => (int)$attempt->id, 'status' => $attempt->status,
            'statuslabel' => get_string($attempt->status, 'writingfeedback'),
            'date' => userdate($attempt->timesubmitted ?: $attempt->timecreated),
            'essay' => $attempt->essay ?? '', 'wordcount' => (int)$attempt->wordcount, 'sourceattemptid' => (int)$attempt->sourceattemptid,
            'feedback' => format_text($attempt->feedback ?? '', FORMAT_MARKDOWN,
                ['context' => $context, 'filter' => false, 'noclean' => false, 'para' => false]),
            'error' => $error, 'retryafter' => (int)$attempt->retryafter,
            'canretry' => (bool)$attempt->timesubmitted && $attempt->status !== 'complete',
        ];
    }

    /** Export a page of submitted essays. */
    public static function export_many(array $records, \context_module $context): array {
        if (!$records) {
            return [];
        }
        return array_map(static fn($record) => self::export($record, $context), array_values($records));
    }

    /** Delete a single attempt as an authorized teacher, without racing processing or saving. */
    public static function delete_attempt(int $id, \cm_info $cm): void {
        global $DB;
        $attempt = self::get($id);
        access::delete_attempt($attempt, $cm);
        $lock = self::lock('user:' . $attempt->writingfeedbackid . ':' . $attempt->userid);
        try {
            $attempt = self::get($id);
            access::delete_attempt($attempt, $cm);
            $context = \context_module::instance($cm->id);
            $transaction = $DB->start_delegated_transaction();
            $DB->set_field('writingfeedback_attempts', 'sourceattemptid', 0, ['sourceattemptid' => $id]);
            $DB->set_field('writingfeedback_drafts', 'sourceattemptid', 0, ['sourceattemptid' => $id]);
            $DB->delete_records('writingfeedback_attempts', ['id' => $id]);
            $completion = new \completion_info($cm->get_course());
            if ($completion->is_enabled($cm) == COMPLETION_TRACKING_AUTOMATIC) {
                $completion->update_state($cm, COMPLETION_UNKNOWN, $attempt->userid);
            }
            \mod_writingfeedback\event\attempt_deleted::create([
                'context' => $context, 'objectid' => $id, 'relateduserid' => $attempt->userid,
            ])->trigger();
            $transaction->allow_commit();
        } finally {
            $lock->release();
        }
    }

    /** Delete personal records and their files. Caller supplies authorized activity/user scope. */
    public static function delete(int $activityid, \context_module $context, ?int $userid = null): void {
        global $DB;
        $conditions = ['writingfeedbackid' => $activityid];
        if ($userid !== null) {
            $conditions['userid'] = $userid;
        }
        $DB->delete_records('writingfeedback_drafts', $conditions);
        $DB->delete_records('writingfeedback_attempts', $conditions);
    }
}
