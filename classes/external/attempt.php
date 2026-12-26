<?php
// SPDX-License-Identifier: GPL-3.0-or-later
/** AJAX operations. @package mod_writingfeedback */
namespace mod_writingfeedback\external;
use core_external\external_api;
use core_external\external_function_parameters;
use core_external\external_value;
use mod_writingfeedback\local\access;
use mod_writingfeedback\local\attempts;
use mod_writingfeedback\local\drafts;
defined('MOODLE_INTERNAL') || die();

/** Session-authenticated, owner-scoped draft and submission interface. */
class attempt extends external_api {
    /** Request schema. */
    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'cmid' => new external_value(PARAM_INT, 'Course module'),
            'action' => new external_value(PARAM_ALPHA, 'load, start, save, restart, revise, submit, feedback, status, list'),
            'draftid' => new external_value(PARAM_INT, 'Draft identity', VALUE_DEFAULT, 0),
            'revision' => new external_value(PARAM_INT, 'Expected draft revision', VALUE_DEFAULT, 0),
            'essay' => new external_value(PARAM_RAW, 'Plain-text essay', VALUE_DEFAULT, ''),
            'attemptid' => new external_value(PARAM_INT, 'Submission identity', VALUE_DEFAULT, 0),
            'token' => new external_value(PARAM_ALPHANUMEXT, 'Submission token', VALUE_DEFAULT, ''),
            'page' => new external_value(PARAM_INT, 'History page', VALUE_DEFAULT, 0),
        ]);
    }

    /** Dispatch with explicit context/capability checks. */
    public static function execute($cmid, $action, $draftid = 0, $revision = 0, $essay = '', $attemptid = 0,
            $token = '', $page = 0): string {
        global $USER, $DB;
        $params = self::validate_parameters(self::execute_parameters(),
            compact('cmid', 'action', 'draftid', 'revision', 'essay', 'attemptid', 'token', 'page'));
        $cm = get_coursemodule_from_id('writingfeedback', $params['cmid'], 0, false, MUST_EXIST);
        $context = \context_module::instance($cm->id);
        self::validate_context($context);
        require_sesskey();
        require_capability('mod/writingfeedback:view', $context);
        require_capability('mod/writingfeedback:submit', $context);
        $cm = get_fast_modinfo($cm->course)->get_cm($cm->id);
        $activity = $DB->get_record('writingfeedback', ['id' => $cm->instance], '*', MUST_EXIST);
        $result = [];
        if ($action === 'load') {
            $result['draft'] = drafts::export(drafts::get($activity->id, $USER->id));
        } else if (in_array($action, ['start', 'restart', 'revise'], true)) {
            $result['draft'] = drafts::export(drafts::start($activity, $USER->id, $draftid, $revision,
                $action !== 'start', $action === 'revise' ? $attemptid : 0));
        } else if ($action === 'save') {
            $result['draft'] = drafts::export(drafts::save($activity, $USER->id, $draftid, $revision, $essay));
        } else if ($action === 'submit') {
            $result['attempt'] = attempts::export(drafts::submit($activity, $USER->id, $draftid, $revision, $token,
                $context), $context);
        } else if (in_array($action, ['feedback', 'status'], true)) {
            $record = attempts::get($attemptid);
            access::attempt($record, $cm, true);
            if ($action === 'feedback') {
                \core\session\manager::write_close();
                $record = attempts::process($attemptid, $cm);
            }
            $result['attempt'] = attempts::export($record, $context);
        } else if ($action !== 'list') {
            throw new \moodle_exception('invalidrequest', 'writingfeedback');
        }
        $result['count'] = attempts::count($activity->id, $USER->id);
        if ($action === 'list') {
            $records = $DB->get_records('writingfeedback_attempts',
                ['writingfeedbackid' => $activity->id, 'userid' => $USER->id], 'id DESC', '*', max(0, $page) * 25, 25);
            $result['attempts'] = attempts::export_many($records, $context);
        }
        return json_encode($result, JSON_THROW_ON_ERROR);
    }

    /** JSON only contains deliberately exported learner data. */
    public static function execute_returns(): external_value {
        return new external_value(PARAM_RAW, 'Learner-visible draft, submission, or history');
    }
}
