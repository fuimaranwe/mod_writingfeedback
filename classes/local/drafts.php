<?php
// SPDX-License-Identifier: GPL-3.0-or-later
/** Draft persistence and submission. @package mod_writingfeedback */
namespace mod_writingfeedback\local;
defined('MOODLE_INTERNAL') || die();

/** One versioned draft per learner, independent of immutable submissions. */
class drafts {
    /** Technical input limit, in Unicode characters. */
    public const MAXCHARS = 50000;

    /** Count plain text using the same Unicode separators as the browser. */
    public static function words(string $essay): int {
        return count(preg_split('/[\p{Z}\p{Cc}\x{2013}\x{2014}]+/u', $essay, -1, PREG_SPLIT_NO_EMPTY));
    }

    /** Validate size without stripping literal text or interpreting HTML. */
    public static function validate_text(string $essay): void {
        if (\core_text::strlen($essay) > self::MAXCHARS || strpos($essay, "\0") !== false) {
            throw new \moodle_exception('essaytoolong', 'writingfeedback');
        }
    }

    /** Read the learner's single draft. This operation never starts a timer. */
    public static function get(int $activityid, int $userid): ?\stdClass {
        global $DB;
        return $DB->get_record('writingfeedback_drafts', ['writingfeedbackid' => $activityid, 'userid' => $userid]) ?: null;
    }

    /** Require a matching version, including the draft identity after replacement. */
    private static function check(?\stdClass $draft, int $id, int $revision): void {
        if (($draft && ((int)$draft->id !== $id || (int)$draft->revision !== $revision)) || (!$draft && $id)) {
            throw new \moodle_exception('draftconflict', 'writingfeedback');
        }
    }

    /** Start or replace a draft. Restart/revise require client confirmation and version matching. */
    public static function start(\stdClass $activity, int $userid, int $id = 0, int $revision = 0,
            bool $replace = false, int $sourceid = 0): \stdClass {
        global $DB;
        $lock = attempts::lock('user:' . $activity->id . ':' . $userid);
        try {
            $current = self::get($activity->id, $userid);
            if ($current && !$replace) {
                return $current;
            }
            self::check($current, $id, $revision);
            attempts::check_limit($activity, $userid);
            $essay = '';
            if ($sourceid) {
                $source = attempts::get($sourceid);
                if ((int)$source->writingfeedbackid !== (int)$activity->id || (int)$source->userid !== $userid) {
                    throw new \moodle_exception('invalidrequest', 'writingfeedback');
                }
                $essay = $source->essay;
            }
            $transaction = $DB->start_delegated_transaction();
            if ($current) {
                $DB->delete_records('writingfeedback_drafts', ['id' => $current->id]);
            }
            $draft = (object)[
                'writingfeedbackid' => $activity->id, 'userid' => $userid, 'essay' => $essay, 'revision' => 1,
                'sourceattemptid' => $sourceid, 'minwords' => $activity->minwords, 'maxwords' => $activity->maxwords,
                'writingtime' => $activity->writingtime, 'deadline' => $activity->writingtime ? time() + 60 * $activity->writingtime : 0,
                'instructions' => html_to_text($activity->instructions, 0, false), 'feedbackprompt' => $activity->feedbackprompt,
                'timecreated' => time(), 'timemodified' => time(),
            ];
            $draft->id = $DB->insert_record('writingfeedback_drafts', $draft);
            $transaction->allow_commit();
            return $draft;
        } finally {
            $lock->release();
        }
    }

    /** Save before the deadline; stale browser tabs cannot overwrite accepted text. */
    public static function save(\stdClass $activity, int $userid, int $id, int $revision, string $essay): \stdClass {
        global $DB;
        self::validate_text($essay);
        $lock = attempts::lock('user:' . $activity->id . ':' . $userid);
        try {
            $draft = self::get($activity->id, $userid);
            self::check($draft, $id, $revision);
            if (!$draft) {
                throw new \moodle_exception('invalidrequest', 'writingfeedback');
            }
            if ($draft->deadline && time() >= $draft->deadline) {
                throw new \moodle_exception('timeexpired', 'writingfeedback');
            }
            $draft->essay = $essay;
            $draft->revision++;
            $draft->timemodified = time();
            $DB->update_record('writingfeedback_drafts', $draft);
            return $draft;
        } finally {
            $lock->release();
        }
    }

    /** Freeze exactly the saved draft once. Retries with the same token return the same submission. */
    public static function submit(\stdClass $activity, int $userid, int $id, int $revision, string $token,
            \context_module $context): \stdClass {
        global $DB;
        if (!preg_match('/^[a-zA-Z0-9-]{16,64}$/D', $token)) {
            throw new \moodle_exception('invalidrequest', 'writingfeedback');
        }
        $lock = attempts::lock('user:' . $activity->id . ':' . $userid);
        try {
            $conditions = ['writingfeedbackid' => $activity->id, 'userid' => $userid, 'token' => $token];
            if ($existing = $DB->get_record('writingfeedback_attempts', $conditions)) {
                return $existing;
            }
            $draft = self::get($activity->id, $userid);
            self::check($draft, $id, $revision);
            if (!$draft) {
                throw new \moodle_exception('invalidrequest', 'writingfeedback');
            }
            $count = self::words($draft->essay);
            if (!$count || $count < $draft->minwords || $count > $draft->maxwords) {
                throw new \moodle_exception('wordlimit', 'writingfeedback', '',
                    (object)['min' => max(1, $draft->minwords), 'max' => $draft->maxwords]);
            }
            attempts::check_limit($activity, $userid);
            if (!credentials::exists($activity->id)) {
                throw new \moodle_exception('keymissing', 'writingfeedback');
            }
            $record = clone $draft;
            unset($record->id, $record->revision, $record->deadline);
            $record->token = $token;
            $record->wordcount = $count;
            $record->status = 'saved';
            $record->errorcode = '';
            $record->retryafter = 0;
            $record->timesubmitted = $record->timemodified = time();
            $transaction = $DB->start_delegated_transaction();
            $record->id = $DB->insert_record('writingfeedback_attempts', $record);
            $DB->delete_records('writingfeedback_drafts', ['id' => $draft->id]);
            \mod_writingfeedback\event\attempt_submitted::create([
                'context' => $context, 'objectid' => $record->id, 'relateduserid' => $userid,
            ])->trigger();
            $transaction->allow_commit();
            return $record;
        } finally {
            $lock->release();
        }
    }

    /** Export only learner-visible state. */
    public static function export(?\stdClass $draft): ?array {
        if (!$draft) {
            return null;
        }
        return ['id' => (int)$draft->id, 'revision' => (int)$draft->revision, 'essay' => $draft->essay,
            'wordcount' => self::words($draft->essay), 'minwords' => (int)$draft->minwords,
            'maxwords' => (int)$draft->maxwords, 'deadline' => (int)$draft->deadline,
            'sourceattemptid' => (int)$draft->sourceattemptid, 'servertime' => time(),
            'expired' => $draft->deadline && time() >= $draft->deadline];
    }
}
