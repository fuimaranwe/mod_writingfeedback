<?php
// SPDX-License-Identifier: GPL-3.0-or-later
/** Backup structure. @package mod_writingfeedback */
defined('MOODLE_INTERNAL') || die();

/** Explicit allowlists exclude credentials. */
class backup_writingfeedback_activity_structure_step extends backup_activity_structure_step {
    /** Define activity and optional personal writing. */
    protected function define_structure() {
        $activity = new backup_nested_element('writingfeedback', ['id'], [
            'name', 'intro', 'introformat', 'instructions', 'instructionsformat', 'feedbackprompt',
            'minwords', 'maxwords', 'writingtime', 'maxattempts', 'completionfeedback', 'timecreated', 'timemodified',
        ]);
        $common = ['userid', 'instructions', 'feedbackprompt', 'minwords', 'maxwords', 'writingtime',
            'essay', 'sourceattemptid', 'timecreated', 'timemodified'];
        $attempts = new backup_nested_element('attempts');
        $attempt = new backup_nested_element('attempt', ['id'], array_merge($common,
            ['status', 'wordcount', 'feedback', 'errorcode', 'retryafter', 'timesubmitted']));
        $drafts = new backup_nested_element('drafts');
        $draft = new backup_nested_element('draft', ['id'], array_merge($common, ['revision', 'deadline']));
        $activity->add_child($attempts);
        $attempts->add_child($attempt);
        $activity->add_child($drafts);
        $drafts->add_child($draft);
        $activity->set_source_table('writingfeedback', ['id' => backup::VAR_ACTIVITYID]);
        if ($this->get_setting_value('userinfo')) {
            $attempt->set_source_table('writingfeedback_attempts', ['writingfeedbackid' => backup::VAR_PARENTID]);
            $draft->set_source_table('writingfeedback_drafts', ['writingfeedbackid' => backup::VAR_PARENTID]);
        }
        $attempt->annotate_ids('user', 'userid');
        $draft->annotate_ids('user', 'userid');
        $activity->annotate_files('mod_writingfeedback', 'intro', null);
        $activity->annotate_files('mod_writingfeedback', 'instructions', null);
        return $this->prepare_activity_structure($activity);
    }
}
