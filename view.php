<?php
// SPDX-License-Identifier: GPL-3.0-or-later
/** Activity page. @package mod_writingfeedback */
require_once(__DIR__ . '/../../config.php');
require_once($CFG->libdir . '/completionlib.php');
$id = required_param('id', PARAM_INT);
$page = max(0, optional_param('page', 0, PARAM_INT));
[$cm, $course, $context, $activity] = \mod_writingfeedback\local\access::activity($id);
$PAGE->set_url('/mod/writingfeedback/view.php', ['id' => $id]);
$PAGE->set_title(format_string($activity->name));
$PAGE->set_heading(format_string($course->fullname));
$PAGE->set_context($context);
$PAGE->set_cm($cm, $course);
(new completion_info($course))->set_module_viewed($cm);
\mod_writingfeedback\event\course_module_viewed::create(['context' => $context, 'objectid' => $activity->id])->trigger();
$cansubmit = has_capability('mod/writingfeedback:submit', $context);
$count = \mod_writingfeedback\local\attempts::count($activity->id, $USER->id);
$instructions = file_rewrite_pluginfile_urls($activity->instructions, 'pluginfile.php', $context->id,
    'mod_writingfeedback', 'instructions', 0);
$records = $DB->get_records('writingfeedback_attempts', ['writingfeedbackid' => $activity->id, 'userid' => $USER->id],
    'id DESC', '*', $page * 25, 25);
$attempts = \mod_writingfeedback\local\attempts::export_many($records, $context);
foreach ($attempts as &$entry) {
    $entry['canrevise'] = $cansubmit;
}
unset($entry);
$data = [
    'cmid' => $id, 'instructions' => format_text($instructions, $activity->instructionsformat, ['context' => $context]),
    'timing' => get_string($activity->writingtime ? 'timednotice' : 'untimed', 'writingfeedback', $activity->writingtime),
    'cansubmit' => $cansubmit, 'attempts' => $attempts, 'hasattempts' => (bool)$records,
    'keymissing' => !\mod_writingfeedback\local\credentials::exists($activity->id),
    'pagination' => $OUTPUT->paging_bar($count, $page, 25, $PAGE->url),
    'reporturl' => has_capability('mod/writingfeedback:viewreports', $context)
        ? (new moodle_url('/mod/writingfeedback/report.php', ['id' => $id]))->out(false) : '',
];
if ($cansubmit) {
    $PAGE->requires->js_call_amd('mod_writingfeedback/editor', 'init', [[
        'cmid' => $id, 'maxattempts' => (int)$activity->maxattempts, 'count' => $count,
        'minwords' => (int)$activity->minwords, 'maxwords' => (int)$activity->maxwords,
    ]]);
}
echo $OUTPUT->header();
echo $OUTPUT->render_from_template('mod_writingfeedback/activity', $data);
echo $OUTPUT->footer();
