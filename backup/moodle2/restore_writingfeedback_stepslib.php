<?php
// SPDX-License-Identifier: GPL-3.0-or-later
/** Restore structure. @package mod_writingfeedback */
defined('MOODLE_INTERNAL') || die();

/** Restore drafts and submissions, remapping revision lineage. */
class restore_writingfeedback_activity_structure_step extends restore_activity_structure_step {
    /** @var array Deferred source-attempt references. */
    private array $sources = [];

    /** XML paths. */
    protected function define_structure() {
        $paths = [new restore_path_element('writingfeedback', '/activity/writingfeedback')];
        if ($this->get_setting_value('userinfo')) {
            $paths[] = new restore_path_element('writingfeedback_attempt', '/activity/writingfeedback/attempts/attempt');
            $paths[] = new restore_path_element('writingfeedback_draft', '/activity/writingfeedback/drafts/draft');
        }
        return $this->prepare_activity_structure($paths);
    }

    /** Restore activity; never restore credentials. */
    protected function process_writingfeedback($data) {
        global $DB;
        $data = (object)$data;
        $data->course = $this->get_courseid();
        $data->timecreated = $this->apply_date_offset($data->timecreated);
        $data->timemodified = $this->apply_date_offset($data->timemodified);
        $this->apply_activity_instance($DB->insert_record('writingfeedback', $data));
    }

    /** Restore submission. */
    protected function process_writingfeedback_attempt($data) {
        $this->restore_writing((object)$data, false);
    }

    /** Restore draft. */
    protected function process_writingfeedback_draft($data) {
        $this->restore_writing((object)$data, true);
    }

    /** Remap users, dates, and identifiers. */
    private function restore_writing(\stdClass $data, bool $draft): void {
        global $DB;
        $oldid = $data->id;
        $sourceid = $data->sourceattemptid;
        $data->sourceattemptid = 0;
        $data->writingfeedbackid = $this->get_new_parentid('writingfeedback');
        $data->userid = $this->get_mappingid('user', $data->userid);
        if (!$data->userid) {
            return;
        }
        $data->timecreated = $this->apply_date_offset($data->timecreated);
        $data->timemodified = $this->apply_date_offset($data->timemodified);
        if ($draft) {
            $data->deadline = $data->deadline ? $this->apply_date_offset($data->deadline) : 0;
        } else {
            $data->token = bin2hex(random_bytes(24));
            if ($data->status === 'generating') {
                $data->status = 'saved';
            }
            $data->retryafter = 0;
            $data->timesubmitted = $this->apply_date_offset($data->timesubmitted);
        }
        $type = $draft ? 'draft' : 'attempt';
        $table = 'writingfeedback_' . $type . 's';
        $newid = $DB->insert_record($table, $data);
        $this->set_mapping('writingfeedback_' . $type, $oldid, $newid);
        $this->sources[] = [$table, $newid, $sourceid];
    }

    /** Resolve source references after all submissions have been restored. */
    protected function after_execute() {
        global $DB;
        foreach ($this->sources as [$table, $id, $sourceid]) {
            $mapped = $sourceid ? $this->get_mappingid('writingfeedback_attempt', $sourceid, 0) : 0;
            $DB->set_field($table, 'sourceattemptid', $mapped, ['id' => $id]);
        }
        $this->add_related_files('mod_writingfeedback', 'intro', null);
        $this->add_related_files('mod_writingfeedback', 'instructions', null);
    }
}
