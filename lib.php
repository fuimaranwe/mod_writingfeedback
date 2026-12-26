<?php
// SPDX-License-Identifier: GPL-3.0-or-later
/**
 * Moodle callbacks.
 *
 * @package mod_writingfeedback
 * @copyright 2026
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
defined('MOODLE_INTERNAL') || die();

/** Supported activity features. */
function writingfeedback_supports($feature) {
    return match ($feature) {
        FEATURE_MOD_INTRO, FEATURE_SHOW_DESCRIPTION, FEATURE_GROUPS, FEATURE_GROUPINGS,
        FEATURE_COMPLETION_TRACKS_VIEWS, FEATURE_COMPLETION_HAS_RULES, FEATURE_BACKUP_MOODLE2 => true,
        FEATURE_GRADE_HAS_GRADE, FEATURE_GRADE_OUTCOMES => false,
        FEATURE_MOD_PURPOSE => MOD_PURPOSE_ASSESSMENT,
        default => null,
    };
}

/** Persist editor files after the course module exists. */
function writingfeedback_save_editor($data): void {
    global $DB;
    if (isset($data->instructions_editor)) {
        $context = context_module::instance($data->coursemodule);
        $text = file_save_draft_area_files($data->instructions_editor['itemid'], $context->id,
            'mod_writingfeedback', 'instructions', 0, ['subdirs' => true, 'maxfiles' => EDITOR_UNLIMITED_FILES],
            $data->instructions_editor['text']);
        $DB->update_record('writingfeedback', (object)['id' => $data->id, 'instructions' => $text,
            'instructionsformat' => $data->instructions_editor['format']]);
    }
    \mod_writingfeedback\local\credentials::save($data->id, $data->apikey ?? '', !empty($data->clearkey));
    \core_completion\api::update_completion_date_event($data->coursemodule, 'writingfeedback', $data->id,
        $data->completionexpected ?? null);
}

/** Create an activity. */
function writingfeedback_add_instance($data, $mform = null) {
    global $DB;
    $data->timecreated = $data->timemodified = time();
    $data->instructions = $data->instructions ?? '';
    $data->instructionsformat = $data->instructionsformat ?? FORMAT_HTML;
    $data->id = $DB->insert_record('writingfeedback', $data);
    writingfeedback_save_editor($data);
    return $data->id;
}

/** Update an activity without returning its key to the form. */
function writingfeedback_update_instance($data, $mform = null) {
    global $DB;
    $data->id = $data->instance;
    $data->timemodified = time();
    $DB->update_record('writingfeedback', $data);
    writingfeedback_save_editor($data);
    return true;
}

/** Delete activity data and protected files. */
function writingfeedback_delete_instance($id) {
    global $DB;
    if (!$DB->record_exists('writingfeedback', ['id' => $id])) {
        return false;
    }
    $cm = get_coursemodule_from_instance('writingfeedback', $id);
    if ($cm) {
        $context = context_module::instance($cm->id);
        \mod_writingfeedback\local\attempts::delete($id, $context);
        get_file_storage()->delete_area_files($context->id, 'mod_writingfeedback');
    }
    $DB->delete_records('writingfeedback_drafts', ['writingfeedbackid' => $id]);
    $DB->delete_records('writingfeedback_attempts', ['writingfeedbackid' => $id]);
    $DB->delete_records('writingfeedback_keys', ['writingfeedbackid' => $id]);
    $DB->delete_records('writingfeedback', ['id' => $id]);
    return true;
}

/** Serve instruction files after authorization. */
function writingfeedback_pluginfile($course, $cm, $context, $filearea, $args, $forcedownload, array $options = []) {
    if ($context->contextlevel !== CONTEXT_MODULE || !in_array($filearea, ['instructions'])) {
        return false;
    }
    [$cm] = \mod_writingfeedback\local\access::activity($cm->id);
    $itemid = (int)array_shift($args);
    if ($itemid !== 0) {
        return false;
    }
    $filename = array_pop($args);
    $filepath = '/' . ($args ? implode('/', $args) . '/' : '');
    $file = get_file_storage()->get_file($context->id, 'mod_writingfeedback', $filearea, $itemid, $filepath, $filename);
    if (!$file || $file->is_directory()) {
        return false;
    }
    // Instruction files use Moodle access control.
    send_stored_file($file, 86400, 0, $forcedownload, $options);
}

/** Course module completion metadata. */
function writingfeedback_get_coursemodule_info($cm) {
    global $DB;
    $activity = $DB->get_record('writingfeedback', ['id' => $cm->instance], 'id, name, intro, introformat, completionfeedback');
    if (!$activity) {
        return null;
    }
    $info = new cached_cm_info();
    $info->name = $activity->name;
    if ($cm->showdescription) {
        $info->content = format_module_intro('writingfeedback', $activity, $cm->id, false);
    }
    if ($cm->completion == COMPLETION_TRACKING_AUTOMATIC) {
        $info->customdata['customcompletionrules']['completionfeedback'] = $activity->completionfeedback;
    }
    return $info;
}

/** Custom completion description. */
function mod_writingfeedback_get_completion_active_rule_descriptions($cm) {
    return !empty($cm->customdata['customcompletionrules']['completionfeedback'])
        ? [get_string('completionfeedback', 'writingfeedback')] : [];
}

/** Course reset option. */
function writingfeedback_reset_course_form_definition(&$mform) {
    $mform->addElement('header', 'writingfeedbackheader', get_string('pluginname', 'writingfeedback'));
    $mform->addElement('advcheckbox', 'reset_writingfeedback', get_string('resetattempts', 'writingfeedback'));
}

/** Reset default. */
function writingfeedback_reset_course_form_defaults($course) {
    return ['reset_writingfeedback' => 1];
}

/** Delete attempts on course reset; preserve settings and key. */
function writingfeedback_reset_userdata($data) {
    global $DB;
    if (empty($data->reset_writingfeedback)) {
        return [];
    }
    foreach ($DB->get_records('writingfeedback', ['course' => $data->courseid]) as $activity) {
        $cm = get_coursemodule_from_instance('writingfeedback', $activity->id);
        \mod_writingfeedback\local\attempts::delete($activity->id, context_module::instance($cm->id));
        $completion = new completion_info(get_course($data->courseid));
        $completion->reset_all_state($cm);
    }
    return [['component' => get_string('pluginname', 'writingfeedback'),
        'item' => get_string('resetattempts', 'writingfeedback'), 'error' => false]];
}
